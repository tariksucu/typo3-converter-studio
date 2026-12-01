<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

use ConverterStudio\ConverterStudio\Api\ApiClient;
use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Api\Conversion;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Moves a job on, step by step, as far as a deadline allows: an upload slot, the file in parts,
 * the conversion, waiting for it, and the download. Every step is kept on the job, so a later
 * request (the scheduler, a backend page) goes on where this one stopped and a large video never
 * needs one long request.
 */
class Pipeline
{
    /** Seconds kept free before the deadline for storing the result. */
    private const MARGIN = 3;
    /** Parts sent again without progress before the upload counts as failed. */
    private const MAX_STALLS = 3;
    /** The largest result accepted when converter.studio does not say its size. */
    private const MAX_RESULT_BYTES = 4294967296;

    public function __construct(private readonly ApiClient $api) {}

    /**
     * @param callable(): string $localFile The original on this server (only read while uploading)
     * @param float $deadline When to stop (microtime)
     * @return Result|null The downloaded result, or null when time ran out or the job waits for approval
     * @throws ApiException When converter.studio refused or failed the conversion
     */
    public function advance(Job $job, callable $localFile, float $deadline): ?Result
    {
        while ($deadline - microtime(true) > self::MARGIN) {
            switch ($job->status) {
                case Job::QUEUED:
                    $path = $localFile();
                    $size = self::size($path);
                    $slot = $this->api->createUpload($job->fileName, $size);
                    $job->uploadId = $slot['id'];
                    $job->uploadQuery = $slot['query'];
                    $job->uploadOffset = 0;
                    $job->uploadSize = $size;
                    $job->status = Job::UPLOADING;
                    break;

                case Job::UPLOADING:
                    if (!$this->upload($job, $localFile(), $deadline)) {
                        return null;
                    }
                    $conversion = $this->api->startConversion($job->uploadId, $job->targetFormat, $job->options, $job->maxCredits);
                    $job->conversionId = $conversion->id;
                    $job->status = Job::CONVERTING;
                    $result = $this->settle($job, $conversion, $deadline);
                    if ($result !== false) {
                        return $result;
                    }
                    break;

                case Job::CONVERTING:
                    $wait = (int)floor($deadline - microtime(true)) - self::MARGIN - 2;
                    $conversion = $this->api->conversion($job->conversionId, max(0, min(25, $wait)));
                    $result = $this->settle($job, $conversion, $deadline);
                    if ($result !== false) {
                        return $result;
                    }
                    if ($wait <= 0) {
                        return null;
                    }
                    break;

                default:
                    // Quoted, done or failed: nothing to move on.
                    return null;
            }
        }
        return null;
    }

    /**
     * Sends what is left of the file. True when converter.studio has all of it.
     */
    private function upload(Job $job, string $path, float $deadline): bool
    {
        if (self::size($path) !== $job->uploadSize) {
            // The file changed since its upload began: start again.
            $job->restart();
            return false;
        }
        $stalls = 0;
        while ($job->uploadOffset < $job->uploadSize) {
            $left = $deadline - microtime(true) - self::MARGIN;
            if ($left < 5) {
                return false;
            }
            $length = min(ApiClient::PART_BYTES, $job->uploadSize - $job->uploadOffset);
            $received = $this->api->sendPart($job->uploadId, $job->uploadQuery, $path, $job->uploadOffset, $length, (int)min(120, $left));
            if ($received <= $job->uploadOffset) {
                if (++$stalls > self::MAX_STALLS) {
                    throw new ApiException('uploadFailed', 'The file could not be sent to converter.studio.');
                }
            } else {
                $stalls = 0;
            }
            $job->uploadOffset = min($job->uploadSize, max(0, $received));
        }
        return true;
    }

    /**
     * Acts on a conversion's state: the downloaded result when done, null when it waits for
     * approval, false while it is still on its way.
     *
     * @return Result|false|null
     */
    private function settle(Job $job, Conversion $conversion, float $deadline): Result|false|null
    {
        if ($conversion->credits !== null) {
            $job->credits = $conversion->credits;
        }
        if ($conversion->isQuoted()) {
            $job->status = Job::QUOTED;
            return null;
        }
        if ($conversion->isDone()) {
            $extension = strtolower(pathinfo((string)$conversion->outputName, PATHINFO_EXTENSION));
            if ($extension === '' || !preg_match('/^[a-z0-9]{1,8}$/', $extension)) {
                $extension = $job->targetFormat;
            }
            if (str_ends_with(strtolower((string)$conversion->outputName), '.tar.gz')) {
                $extension = 'tar.gz';
            }
            $path = GeneralUtility::tempnam('converterstudio_', '.' . $extension);
            $limit = $conversion->outputSize !== null && $conversion->outputSize > 0 ? $conversion->outputSize : self::MAX_RESULT_BYTES;
            $this->api->download((string)$conversion->downloadUrl, $path, $limit, (int)max(30, $deadline - microtime(true) + 60));
            return new Result($path, $extension, $job->credits);
        }
        if ($conversion->status === 'expired') {
            throw new ApiException('fileExpired', $conversion->errorMessage ?? 'The result was deleted before it was downloaded.');
        }
        if ($conversion->isFinal()) {
            throw new ApiException(
                $conversion->errorCode ?? 'conversionFailed',
                $conversion->errorMessage ?? 'converter.studio could not convert this file. No credits were charged for it.',
            );
        }
        return false;
    }

    private static function size(string $path): int
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false) {
            throw new ApiException('fileMissing', 'The file could not be read on this server.');
        }
        return $size;
    }
}
