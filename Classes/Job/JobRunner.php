<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Validation\ResultException;

/**
 * Works on queued conversions for a while: the scheduler (converterstudio:work), the backend while
 * someone watches (file list, module) and the CLI all use this.
 */
class JobRunner implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /** Tries after a busy server or network before a job counts as failed. */
    private const MAX_ATTEMPTS = 8;
    /** A result that expired before it was stored is converted again this often. */
    private const MAX_RESTARTS = 2;

    public function __construct(
        private readonly JobRepository $repository,
        private readonly Pipeline $pipeline,
        private readonly ResultStore $store,
        private readonly ResourceFactory $resourceFactory,
    ) {}

    /**
     * Moves due jobs on until $seconds pass.
     *
     * @param list<int>|null $uids Only these jobs
     * @return array{worked: int, done: int, failed: int, active: int}
     */
    public function work(float $seconds, ?array $uids = null): array
    {
        $deadline = microtime(true) + $seconds;
        $summary = ['worked' => 0, 'done' => 0, 'failed' => 0, 'active' => 0];
        $seen = [];
        while (microtime(true) < $deadline - 3) {
            $jobs = array_values(array_filter(
                $this->repository->findDue(20, $uids),
                static fn(Job $job): bool => !isset($seen[$job->uid]),
            ));
            if ($jobs === []) {
                break;
            }
            foreach ($jobs as $job) {
                if (microtime(true) >= $deadline - 3) {
                    break 2;
                }
                $seen[$job->uid] = true;
                if (!$this->repository->claim($job, (int)ceil($deadline - microtime(true)) + 120)) {
                    continue;
                }
                $summary['worked']++;
                $this->advance($job, $deadline);
                if ($job->status === Job::DONE) {
                    $summary['done']++;
                } elseif ($job->status === Job::FAILED) {
                    $summary['failed']++;
                }
            }
        }
        $summary['active'] = count($this->repository->activeUids());
        return $summary;
    }

    /**
     * Moves one claimed job on, stores it and releases it.
     */
    public function advance(Job $job, float $deadline): void
    {
        $localCopy = null;
        $result = null;
        try {
            $file = $this->file($job);
            $result = $this->pipeline->advance($job, static function () use ($file, &$localCopy): string {
                // Remote storages hand out a temporary copy; local ones the file itself.
                $localCopy ??= $file->getForLocalProcessing(false);
                return $localCopy;
            }, $deadline);
            // A step worked: earlier trouble (a busy server) no longer counts against the job.
            $job->attempts = 0;
            if ($job->isActive()) {
                $job->errorCode = $job->errorMessage = '';
            }
            if ($result !== null) {
                $stored = match ($job->mode) {
                    Rule::REPLACE => $this->store->replace($file, $result),
                    Rule::SWAP => $this->store->swap($file, $result),
                    default => $this->store->addSibling($file, $result),
                };
                if ($job->mode === Rule::SWAP && $stored->getUid() !== $file->getUid()) {
                    // A field using the original would refuse the result: it went next to it.
                    $job->mode = Rule::SIBLING;
                    $this->logger?->info('Converted file added next to the original: a field using it would refuse the result', ['job' => $job->uid, 'file' => $job->fileUid]);
                }
                $job->resultFileUid = $stored->getUid();
                $job->status = Job::DONE;
                $job->errorCode = $job->errorMessage = '';
                $job->uploadQuery = '';
                $this->logger?->info('Converted file', ['job' => $job->uid, 'file' => $job->fileUid, 'to' => $job->targetFormat, 'credits' => $job->credits]);
            }
        } catch (ApiException $exception) {
            $result?->discard();
            $this->failOrRetry($job, $exception);
        } catch (FileDoesNotExistException) {
            $job->fail('fileMissing', 'The original file no longer exists.');
        } catch (ResultException) {
            // TYPO3 refused the file (its type or extension): the site's own rules.
            $result?->discard();
            $job->fail('notAccepted', 'TYPO3 does not accept this file type here (allowed file extensions and types).');
        } catch (\Throwable $exception) {
            $result?->discard();
            $job->fail('storeFailed', 'The converted file could not be stored in TYPO3.');
            $this->logger?->error('Storing a converted file failed', ['job' => $job->uid, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
        } finally {
            // A remote storage's temporary copy; a local storage's path is the original itself.
            if ($localCopy !== null && isset($file) && $file->getStorage()->getDriverType() !== 'Local' && is_file($localCopy)) {
                @unlink($localCopy);
            }
            $this->repository->release($job);
        }
    }

    private function failOrRetry(Job $job, ApiException $exception): void
    {
        $code = $exception->getErrorCode();
        // The result or the upload slot is gone (time ran out): start again, a few times.
        if (in_array($code, ['fileExpired', 'notFound'], true) && $job->restarts < self::MAX_RESTARTS) {
            $job->restarts++;
            $job->restart();
            return;
        }
        if ($exception->isTransient() && $job->attempts < self::MAX_ATTEMPTS) {
            $job->attempts++;
            $job->errorCode = $code;
            $job->errorMessage = $exception->getMessage();
            $job->nextAttempt = time() + min(900, 30 * 2 ** ($job->attempts - 1));
            return;
        }
        $job->fail($code, $exception->getMessage());
        $this->logger?->warning('A conversion failed', ['job' => $job->uid, 'file' => $job->fileUid, 'code' => $code]);
    }

    private function file(Job $job): File
    {
        $file = $this->resourceFactory->getFileObject($job->fileUid);
        if ($file->isMissing() || $file->isDeleted()) {
            throw new FileDoesNotExistException('The original file no longer exists.', 1763800020);
        }
        return $file;
    }
}
