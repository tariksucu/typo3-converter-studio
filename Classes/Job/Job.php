<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

/**
 * One conversion of a file in a storage: a row of tx_converterstudio_job, or (during an upload) one
 * that is not stored yet.
 *
 * queued → uploading → converting → done, or failed; quoted when it costs more than its credit
 * limit and waits for approval.
 */
final class Job
{
    public const QUEUED = 'queued';
    public const UPLOADING = 'uploading';
    public const CONVERTING = 'converting';
    public const QUOTED = 'quoted';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /** Statuses a worker moves on. */
    public const ACTIVE = [self::QUEUED, self::UPLOADING, self::CONVERTING];

    public const TRIGGER_UPLOAD = 'upload';
    public const TRIGGER_MANUAL = 'manual';
    public const TRIGGER_CLI = 'cli';

    public int $uid = 0;
    public int $crdate = 0;
    public int $tstamp = 0;
    public int $beUser = 0;
    public string $trigger = self::TRIGGER_MANUAL;
    public string $mode = '';
    public string $status = self::QUEUED;
    public int $fileUid = 0;
    public string $fileName = '';
    public string $targetFormat = '';
    /** @var array<string, mixed> */
    public array $options = [];
    public int $maxCredits = 20;
    public string $uploadId = '';
    public string $uploadQuery = '';
    public int $uploadOffset = 0;
    public int $uploadSize = 0;
    public string $conversionId = '';
    public int $credits = 0;
    public int $resultFileUid = 0;
    public string $errorCode = '';
    public string $errorMessage = '';
    public int $attempts = 0;
    public int $restarts = 0;
    public int $nextAttempt = 0;
    public int $lockedUntil = 0;

    /**
     * @param array<string, mixed> $options
     */
    public static function create(string $trigger, string $mode, string $fileName, string $target, array $options, int $maxCredits): self
    {
        $job = new self();
        $job->trigger = $trigger;
        $job->mode = $mode;
        $job->fileName = $fileName;
        $job->targetFormat = $target;
        $job->options = $options;
        $job->maxCredits = $maxCredits;
        $job->crdate = $job->tstamp = time();
        return $job;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $job = new self();
        $job->uid = (int)($row['uid'] ?? 0);
        $job->crdate = (int)($row['crdate'] ?? 0);
        $job->tstamp = (int)($row['tstamp'] ?? 0);
        $job->beUser = (int)($row['be_user'] ?? 0);
        $job->trigger = (string)($row['trigger_type'] ?? '');
        $job->mode = (string)($row['mode'] ?? '');
        $job->status = (string)($row['status'] ?? '');
        $job->fileUid = (int)($row['file_uid'] ?? 0);
        $job->fileName = (string)($row['file_name'] ?? '');
        $job->targetFormat = (string)($row['target_format'] ?? '');
        $options = json_decode((string)($row['options'] ?? ''), true);
        $job->options = is_array($options) ? $options : [];
        $job->maxCredits = (int)($row['max_credits'] ?? 0);
        $job->uploadId = (string)($row['upload_id'] ?? '');
        $job->uploadQuery = (string)($row['upload_query'] ?? '');
        $job->uploadOffset = (int)($row['upload_offset'] ?? 0);
        $job->uploadSize = (int)($row['upload_size'] ?? 0);
        $job->conversionId = (string)($row['conversion_id'] ?? '');
        $job->credits = (int)($row['credits'] ?? 0);
        $job->resultFileUid = (int)($row['result_file_uid'] ?? 0);
        $job->errorCode = (string)($row['error_code'] ?? '');
        $job->errorMessage = (string)($row['error_message'] ?? '');
        $job->attempts = (int)($row['attempts'] ?? 0);
        $job->restarts = (int)($row['restarts'] ?? 0);
        $job->nextAttempt = (int)($row['next_attempt'] ?? 0);
        $job->lockedUntil = (int)($row['locked_until'] ?? 0);
        return $job;
    }

    /**
     * @return array<string, int|string>
     */
    public function toRow(): array
    {
        return [
            'crdate' => $this->crdate,
            'tstamp' => $this->tstamp,
            'be_user' => $this->beUser,
            'trigger_type' => $this->trigger,
            'mode' => $this->mode,
            'status' => $this->status,
            'file_uid' => $this->fileUid,
            'file_name' => mb_substr($this->fileName, 0, 255),
            'target_format' => $this->targetFormat,
            'options' => (string)json_encode($this->options, JSON_UNESCAPED_SLASHES),
            'max_credits' => $this->maxCredits,
            'upload_id' => $this->uploadId,
            'upload_query' => mb_substr($this->uploadQuery, 0, 255),
            'upload_offset' => $this->uploadOffset,
            'upload_size' => $this->uploadSize,
            'conversion_id' => $this->conversionId,
            'credits' => $this->credits,
            'result_file_uid' => $this->resultFileUid,
            'error_code' => mb_substr($this->errorCode, 0, 64),
            'error_message' => mb_substr($this->errorMessage, 0, 1024),
            'attempts' => $this->attempts,
            'restarts' => $this->restarts,
            'next_attempt' => $this->nextAttempt,
            'locked_until' => $this->lockedUntil,
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function fail(string $code, string $message): void
    {
        $this->status = self::FAILED;
        $this->errorCode = $code;
        $this->errorMessage = $message;
        $this->nextAttempt = 0;
    }

    /**
     * Back to the start: a new upload and a new conversion (after a retry, or an expired result).
     */
    public function restart(): void
    {
        $this->status = self::QUEUED;
        $this->uploadId = $this->uploadQuery = $this->conversionId = '';
        $this->uploadOffset = $this->uploadSize = 0;
        $this->errorCode = $this->errorMessage = '';
        $this->attempts = 0;
        $this->nextAttempt = 0;
    }
}
