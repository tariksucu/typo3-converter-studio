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
use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Page\PageRenderer;

/**
 * Media > Converter Studio: the account and its credits, what happens to uploads, and the
 * conversions (with retry, approve and remove). While the page is open it works on queued
 * conversions itself, so a site without the scheduler still gets them done.
 */
#[AsController]
final class ModuleController
{
    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ExtensionSettings $settings,
        private readonly ApiClient $api,
        private readonly JobRepository $repository,
        private readonly JobPresenter $presenter,
        private readonly PageRenderer $pageRenderer,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user();
        $owner = $user->isAdmin() ? null : (int)($user->user['uid'] ?? 0);
        $account = null;
        $accountError = '';
        if ($this->settings->isConfigured()) {
            try {
                $account = $this->api->account(8);
            } catch (ApiException $exception) {
                $accountError = $exception->getMessage();
            }
        }
        $jobs = array_map($this->presenter->present(...), $this->repository->findRecent(100, $owner));

        $this->pageRenderer->loadJavaScriptModule('@converter-studio/converter-studio/module.js');
        $this->pageRenderer->addInlineLanguageLabelFile('EXT:converter_studio/Resources/Private/Language/locallang.xlf', 'js.');

        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle('Converter Studio');
        $view->assignMultiple([
            'configured' => $this->settings->isConfigured(),
            'keySource' => $this->settings->apiKeySource(),
            'maskedKey' => $this->settings->maskedApiKey(),
            'apiUrl' => $this->settings->apiUrl(),
            'customApi' => $this->settings->apiUrl() !== ExtensionSettings::DEFAULT_API_URL,
            'account' => $account,
            'accountError' => $accountError,
            'isAdmin' => $user->isAdmin(),
            'isMaintainer' => $user->isSystemMaintainer(),
            'rules' => [
                'images' => $this->settings->convertImagesOnUpload(),
                'imageTarget' => strtoupper($this->settings->imageTarget()),
                'videos' => $this->settings->convertVideosOnUpload(),
                'videoHeight' => $this->settings->videoMaxHeight(),
                'documents' => $this->settings->convertDocumentsOnUpload(),
                'frontend' => $this->settings->convertFrontendUploads(),
                'maxCredits' => $this->settings->maxCredits(),
            ],
            'jobs' => $jobs,
            'activeCount' => count(array_filter($jobs, static fn(array $job): bool => (bool)$job['active'])),
            'quotedStatus' => Job::QUOTED,
        ]);
        return $view->renderResponse('Module/Index');
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
