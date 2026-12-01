<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Backend;

use ConverterStudio\ConverterStudio\Job\Job;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * A job as the backend shows it (the module's table and the JavaScript's notifications).
 */
class JobPresenter
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly ResourceFactory $resourceFactory,
        private readonly UriBuilder $uriBuilder,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Job $job): array
    {
        $result = $job->resultFileUid > 0 ? $this->file($job->resultFileUid) : null;
        $original = $job->fileUid > 0 ? $this->file($job->fileUid) : null;
        $folder = ($result ?? $original)?->getParentFolder();
        return [
            'uid' => $job->uid,
            'status' => $job->status,
            'statusLabel' => $this->notifier->label('status.' . $job->status),
            'active' => $job->isActive(),
            'done' => $job->status === Job::DONE,
            'failed' => $job->status === Job::FAILED,
            'quoted' => $job->status === Job::QUOTED,
            'retrying' => $job->isActive() && $job->errorCode !== '' && $job->nextAttempt > time(),
            'fileName' => $job->fileName,
            'target' => strtoupper($job->targetFormat),
            'mode' => $job->mode,
            'modeLabel' => $this->notifier->label('mode.' . $job->mode),
            'trigger' => $job->trigger,
            'credits' => $job->credits,
            'progress' => $job->status === Job::UPLOADING && $job->uploadSize > 0 ? (int)floor(100 * $job->uploadOffset / $job->uploadSize) : null,
            'error' => $job->errorMessage,
            'resultName' => $result?->getName() ?? '',
            'resultUrl' => $result !== null ? $this->editMetadataUrl($result) : '',
            'folderUrl' => $folder !== null ? (string)$this->uriBuilder->buildUriFromRoute('media_management', ['id' => $folder->getCombinedIdentifier()]) : '',
            'created' => $job->crdate,
            'createdText' => $job->crdate > 0 ? date('Y-m-d H:i', $job->crdate) : '',
        ];
    }

    private function file(int $uid): ?File
    {
        try {
            $file = $this->resourceFactory->getFileObject($uid);
            return $file->isMissing() ? null : $file;
        } catch (\Throwable) {
            return null;
        }
    }

    private function editMetadataUrl(File $file): string
    {
        $metadataUid = (int)($file->getMetaData()->get()['uid'] ?? 0);
        if ($metadataUid === 0) {
            return '';
        }
        try {
            return (string)$this->uriBuilder->buildUriFromRoute('record_edit', ['edit' => ['sys_file_metadata' => [$metadataUid => 'edit']]]);
        } catch (\Throwable) {
            return '';
        }
    }
}
