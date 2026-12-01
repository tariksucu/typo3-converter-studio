<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\EventListener;

use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Backend\Notifier;
use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Conversion\UploadRules;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use ConverterStudio\ConverterStudio\Job\Pipeline;
use ConverterStudio\ConverterStudio\Job\Result;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\Event\BeforeFileAddedEvent;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;

/**
 * Converts uploads as they arrive.
 *
 * Photos (HEIC, RAW) are converted before TYPO3 stores them: the upload waits, the temporary file
 * gets the JPEG's bytes and the new name, so the file is a JPEG from the start, with one sys_file
 * record and correct metadata. If converter.studio takes longer than the upload may wait, the
 * photo is stored as it is and converted in place shortly after (same uid). If it fails, the photo
 * is stored as it is and the editor is told why.
 *
 * Videos are stored as they are and converted to MP4 in the background; the MP4 then takes the
 * video's place (same uid, so content using it shows the MP4) and the original is kept next to it.
 * Documents are stored as they are and get a PDF next to them in the background.
 */
final class ConvertUploads implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * The upload between BeforeFileAddedEvent and AfterFileAddedEvent (TYPO3 dispatches them in turn
     * for one file).
     *
     * @var array{folder: string, name: string, rule: Rule, job: Job|null, converted: Result|null}|null
     */
    private ?array $current = null;

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly UploadRules $rules,
        private readonly UploadDetector $detector,
        private readonly Pipeline $pipeline,
        private readonly JobRepository $repository,
        private readonly Notifier $notifier,
    ) {}

    #[AsEventListener('converter-studio/convert-upload-before')]
    public function beforeFileAdded(BeforeFileAddedEvent $event): void
    {
        $this->current = null;
        $source = $event->getSourceFilePath();
        $name = $event->getFileName();
        if (!$this->detector->isHttpUpload($source)) {
            return;
        }
        if (!$this->detector->isBackendRequest() && !$this->settings->convertFrontendUploads()) {
            return;
        }
        $rule = $this->rules->forUpload($name);
        if ($rule === null) {
            return;
        }
        $this->current = [
            'folder' => $event->getTargetFolder()->getCombinedIdentifier(),
            'name' => $name,
            'rule' => $rule,
            'job' => null,
            'converted' => null,
        ];
        if ($rule->mode !== Rule::REPLACE) {
            return;
        }

        $job = Job::create(Job::TRIGGER_UPLOAD, Rule::REPLACE, $name, $rule->target, $rule->options, $this->settings->maxCredits());
        $job->beUser = $this->detector->backendUserId();
        try {
            $result = $this->pipeline->advance($job, static fn(): string => $source, $this->deadline());
        } catch (ApiException $exception) {
            $this->current = null;
            $this->notifier->warning('upload.failed', [$name, $exception->getMessage()]);
            $this->logger?->warning('Converting an upload failed', ['file' => $name, 'code' => $exception->getErrorCode()]);
            return;
        }
        if ($result === null) {
            // Still converting, or waiting for approval: finished in place once the file is stored.
            $this->current['job'] = $job;
            return;
        }
        if (!self::overwrite($source, $result->path)) {
            $result->discard();
            $this->current = null;
            $this->notifier->warning('upload.failed', [$name, $this->notifier->label('error.storeFailed')]);
            return;
        }
        $event->setFileName(self::uniqueName($event->getTargetFolder(), $result->nameFor($name)));
        $this->current['converted'] = $result;
    }

    #[AsEventListener('converter-studio/convert-upload-after')]
    public function afterFileAdded(AfterFileAddedEvent $event): void
    {
        $current = $this->current;
        $this->current = null;
        $file = $event->getFile();
        if ($current === null || !$file instanceof File || $event->getFolder()->getCombinedIdentifier() !== $current['folder']) {
            return;
        }
        $rule = $current['rule'];

        if ($current['converted'] !== null) {
            // Kept as a finished job: the module lists what each upload cost.
            $job = Job::create(Job::TRIGGER_UPLOAD, Rule::REPLACE, $current['name'], $rule->target, $rule->options, $this->settings->maxCredits());
            $job->beUser = $this->detector->backendUserId();
            $job->fileUid = $job->resultFileUid = $file->getUid();
            $job->credits = $current['converted']->credits;
            $job->status = Job::DONE;
            $this->repository->add($job);
            $this->notifier->success('upload.converted', [$current['name'], $file->getName(), $job->credits]);
            return;
        }

        if ($current['job'] !== null) {
            $job = $current['job'];
            $job->fileUid = $file->getUid();
            $job->fileName = $file->getName();
            $this->repository->add($job);
            $this->notifier->info($job->status === Job::QUOTED ? 'upload.quoted' : 'upload.later', [$file->getName(), $job->credits]);
            return;
        }

        $job = Job::create(Job::TRIGGER_UPLOAD, $rule->mode, $file->getName(), $rule->target, $rule->options, $this->settings->maxCredits());
        $job->beUser = $this->detector->backendUserId();
        $job->fileUid = $file->getUid();
        $this->repository->add($job);
        $this->notifier->info($rule->mode === Rule::SWAP ? 'upload.swapQueued' : 'upload.queued', [$file->getName(), strtoupper($rule->target)]);
    }

    /**
     * When the upload stops waiting: the setting, within PHP's own time limit for this request.
     */
    private function deadline(): float
    {
        $seconds = (float)$this->settings->uploadWaitSeconds();
        $left = $this->detector->secondsLeft();
        if ($left !== null) {
            $seconds = min($seconds, $left - 10);
        }
        return microtime(true) + max(0.0, $seconds);
    }

    /**
     * Puts the result's bytes where PHP keeps the upload, so TYPO3 stores them instead.
     */
    private static function overwrite(string $upload, string $result): bool
    {
        if (@rename($result, $upload)) {
            return true;
        }
        if (@copy($result, $upload)) {
            @unlink($result);
            return true;
        }
        return false;
    }

    /**
     * A name not taken in the folder: "photo.jpg", else "photo_01.jpg", "photo_02.jpg"… (as TYPO3
     * itself names copies), so an upload is never refused because the JPEG's name exists.
     */
    private static function uniqueName(Folder $folder, string $name): string
    {
        if (!$folder->hasFile($name)) {
            return $name;
        }
        $base = pathinfo($name, PATHINFO_FILENAME);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        for ($i = 1; $i < 100; $i++) {
            $candidate = $base . '_' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . ($extension !== '' ? '.' . $extension : '');
            if (!$folder->hasFile($candidate)) {
                return $candidate;
            }
        }
        return $base . '_' . bin2hex(random_bytes(4)) . ($extension !== '' ? '.' . $extension : '');
    }
}
