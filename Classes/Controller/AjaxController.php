<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Controller;

use ConverterStudio\ConverterStudio\Api\ApiClient;
use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Backend\JobPresenter;
use ConverterStudio\ConverterStudio\Backend\Notifier;
use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Conversion\AllowedExtensions;
use ConverterStudio\ConverterStudio\Conversion\FormatCatalog;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Conversion\UploadRules;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use ConverterStudio\ConverterStudio\Job\JobRunner;
use ConverterStudio\ConverterStudio\Job\ResultStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * The backend's calls (AJAX routes, Configuration/Backend/AjaxRoutes.php), all behind access to the
 * Converter Studio module: what a file converts to, starting a conversion, the state of
 * conversions (moving them on while someone watches), and retry, approve or remove.
 */
#[AsController]
final class AjaxController
{
    /** Seconds one status call may work on conversions (well within PHP's usual 30). */
    private const WORK_SECONDS = 12.0;

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly FormatCatalog $formats,
        private readonly UploadRules $rules,
        private readonly JobRepository $repository,
        private readonly JobRunner $runner,
        private readonly JobPresenter $presenter,
        private readonly ResourceFactory $resourceFactory,
        private readonly ApiClient $api,
        private readonly Notifier $notifier,
        private readonly AllowedExtensions $allowed,
    ) {}

    /**
     * GET ?file=<combined identifier>: what the file converts to, and where the result may go.
     */
    public function targetsAction(ServerRequestInterface $request): ResponseInterface
    {
        $file = $this->readableFile((string)($request->getQueryParams()['file'] ?? ''));
        if ($file === null) {
            return $this->error('error.noFile', 404);
        }
        if (!$this->settings->isConfigured()) {
            return $this->error('error.notConfigured', 409);
        }
        // Only what this site stores (its list of allowed file extensions).
        $targets = array_values(array_filter(
            $this->formats->targetsFor($file->getName()),
            fn(array $target): bool => $this->allowed->isAllowed($target['extension']),
        ));
        if ($targets === [] && !$this->formats->isAvailable()) {
            return $this->error('error.formatsUnavailable', 503);
        }
        if ($targets === []) {
            return $this->error('error.noTargets', 422);
        }
        $source = $this->formats->formatOf($file->getName());
        return new JsonResponse([
            'file' => ['name' => $file->getName(), 'size' => $file->getSize(), 'format' => $source['name'] ?? ''],
            'targets' => $targets,
            'canAddCopy' => $this->canAddCopy($file),
            'canReplace' => $this->canReplace($file),
            'imageTargets' => array_values(array_map(
                static fn(array $target): string => $target['id'],
                array_filter($targets, static fn(array $target): bool => $target['category'] === 'image'),
            )),
            'labels' => $this->labels(),
        ]);
    }

    /**
     * POST file, to, mode (sibling|replace): queues the conversion.
     */
    public function startAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array)$request->getParsedBody();
        $file = $this->readableFile((string)($body['file'] ?? ''));
        if ($file === null) {
            return $this->error('error.noFile', 404);
        }
        if (!$this->settings->isConfigured()) {
            return $this->error('error.notConfigured', 409);
        }
        $to = strtolower((string)($body['to'] ?? ''));
        $mode = ($body['mode'] ?? '') === Rule::REPLACE ? Rule::REPLACE : Rule::SIBLING;
        if (!$this->formats->canConvert($file->getName(), $to) || !$this->allowed->isAllowed($this->formats->extensionFor($to))) {
            return $this->error('error.unsupported', 422);
        }
        if ($mode === Rule::REPLACE ? !$this->canReplace($file) || !$this->formats->isImage($to) : !$this->canAddCopy($file)) {
            return $this->error('error.noPermission', 403);
        }
        $job = $this->repository->findOpen($file->getUid(), $to);
        if ($job === null) {
            $job = Job::create(Job::TRIGGER_MANUAL, $mode, $file->getName(), $to, $this->rules->optionsFor($to), $this->settings->maxCredits());
            $job->fileUid = $file->getUid();
            $job->beUser = (int)($this->user()->user['uid'] ?? 0);
            $this->repository->add($job);
        }
        return new JsonResponse(['job' => $this->presenter->present($job)]);
    }

    /**
     * POST jobs=1,2,3 and/or all=1 (every unfinished one): moves them on for a few seconds and
     * returns their state. Asking for known jobs too shows them finishing.
     */
    public function statusAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array)$request->getParsedBody();
        $owner = $this->user()->isAdmin() ? null : (int)($this->user()->user['uid'] ?? 0);
        $uids = array_map(intval(...), explode(',', (string)($body['jobs'] ?? '')));
        if (!empty($body['all'])) {
            $uids = array_merge($uids, $this->repository->activeUids($owner));
        }
        $uids = array_values(array_unique(array_filter($uids, static fn(int $uid): bool => $uid > 0)));
        $jobs = array_values(array_filter(
            $this->repository->findByUids(array_slice($uids, 0, 100)),
            static fn(Job $job): bool => $owner === null || $job->beUser === $owner,
        ));
        $active = array_values(array_map(static fn(Job $job): int => $job->uid, array_filter($jobs, static fn(Job $job): bool => $job->isActive())));
        if ($active !== [] && $this->settings->isConfigured()) {
            $this->runner->work(self::WORK_SECONDS, $active);
            $jobs = $this->repository->findByUids(array_map(static fn(Job $job): int => $job->uid, $jobs));
        }
        $views = array_map($this->presenter->present(...), $jobs);
        return new JsonResponse([
            'jobs' => $views,
            'active' => count(array_filter($views, static fn(array $view): bool => $view['active'])),
        ]);
    }

    /**
     * POST uid, action (retry|approve|remove).
     */
    public function jobAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array)$request->getParsedBody();
        $job = $this->repository->find((int)($body['uid'] ?? 0));
        if ($job === null || (!$this->user()->isAdmin() && $job->beUser !== (int)($this->user()->user['uid'] ?? 0))) {
            return $this->error('error.noJob', 404);
        }
        switch ((string)($body['action'] ?? '')) {
            case 'retry':
                if ($job->status === Job::FAILED) {
                    $job->restart();
                    $this->repository->update($job);
                }
                break;
            case 'approve':
                if ($job->status === Job::QUOTED && $job->conversionId !== '') {
                    try {
                        $this->api->confirm($job->conversionId);
                        $job->status = Job::CONVERTING;
                        $job->errorCode = $job->errorMessage = '';
                    } catch (ApiException $exception) {
                        $job->fail($exception->getErrorCode(), $exception->getMessage());
                    }
                    $this->repository->update($job);
                }
                break;
            case 'remove':
                if (!$job->isActive() || $job->lockedUntil < time()) {
                    $this->repository->delete($job);
                    return new JsonResponse(['removed' => $job->uid]);
                }
                return $this->error('error.busy', 409);
            default:
                return $this->error('error.invalid', 400);
        }
        return new JsonResponse(['job' => $this->presenter->present($job)]);
    }

    private function readableFile(string $identifier): ?File
    {
        if ($identifier === '') {
            return null;
        }
        try {
            $file = $this->resourceFactory->retrieveFileOrFolderObject($identifier);
        } catch (\Throwable) {
            return null;
        }
        return $file instanceof File && !$file->isMissing() && $file->checkActionPermission('read') ? $file : null;
    }

    private function canAddCopy(File $file): bool
    {
        try {
            // What TYPO3 itself asks of an upload: adding files, and writing to the folder.
            return $file->getStorage()->checkUserActionPermission('add', 'File')
                && $file->getParentFolder()->checkActionPermission('write');
        } catch (\Throwable) {
            return false;
        }
    }

    private function canReplace(File $file): bool
    {
        $source = $this->formats->formatOf($file->getName());
        return $source !== null && $source['category'] === 'image'
            && $file->getSize() <= ResultStore::MAX_REPLACE_BYTES
            && $file->checkActionPermission('write')
            && $file->checkActionPermission('rename');
    }

    /**
     * @return array<string, string>
     */
    private function labels(): array
    {
        $labels = [];
        foreach ([
            'dialog.title', 'dialog.format', 'dialog.where', 'dialog.copy', 'dialog.replace', 'dialog.replaceHelp',
            'dialog.credits', 'dialog.convert', 'dialog.cancel', 'notify.started', 'notify.done', 'notify.failed',
            'notify.quoted', 'notify.open', 'notify.reload', 'error.generic',
        ] as $key) {
            $labels[$key] = $this->notifier->label($key);
        }
        return $labels;
    }

    private function error(string $label, int $status): ResponseInterface
    {
        return new JsonResponse(['error' => $this->notifier->label($label)], $status);
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
