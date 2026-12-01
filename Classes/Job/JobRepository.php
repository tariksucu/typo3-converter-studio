<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * The conversions table. A job is worked on by one request at a time: claim() takes it for a while
 * (locked_until), so a scheduler run and a backend page never store the same result twice.
 */
class JobRepository
{
    public const TABLE = 'tx_converterstudio_job';
    /** Finished jobs are deleted after this many days. */
    private const KEEP_DAYS = 30;

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function add(Job $job): Job
    {
        $connection = $this->connection();
        $job->crdate = $job->crdate ?: time();
        $job->tstamp = time();
        $connection->insert(self::TABLE, $job->toRow());
        $job->uid = (int)$connection->lastInsertId();
        return $job;
    }

    public function update(Job $job): void
    {
        $job->tstamp = time();
        $this->connection()->update(self::TABLE, $job->toRow(), ['uid' => $job->uid]);
    }

    public function find(int $uid): ?Job
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return is_array($row) ? Job::fromRow($row) : null;
    }

    /**
     * Jobs a worker may move on now, oldest first.
     *
     * @param list<int>|null $uids Only these
     * @return list<Job>
     */
    public function findDue(int $limit = 20, ?array $uids = null): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->in('status', $queryBuilder->createNamedParameter(Job::ACTIVE, Connection::PARAM_STR_ARRAY)),
                $queryBuilder->expr()->lte('next_attempt', $queryBuilder->createNamedParameter(time(), Connection::PARAM_INT)),
                $queryBuilder->expr()->lt('locked_until', $queryBuilder->createNamedParameter(time(), Connection::PARAM_INT)),
            )
            ->orderBy('uid')
            ->setMaxResults($limit);
        if ($uids !== null) {
            if ($uids === []) {
                return [];
            }
            $queryBuilder->andWhere($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)));
        }
        return array_map(Job::fromRow(...), $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * The newest jobs, for the module (all of them, or one backend user's).
     *
     * @return list<Job>
     */
    public function findRecent(int $limit = 100, ?int $beUser = null): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->select('*')->from(self::TABLE)->orderBy('uid', 'DESC')->setMaxResults($limit);
        if ($beUser !== null) {
            $queryBuilder->where($queryBuilder->expr()->eq('be_user', $queryBuilder->createNamedParameter($beUser, Connection::PARAM_INT)));
        }
        return array_map(Job::fromRow(...), $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * Jobs by uid.
     *
     * @param list<int> $uids
     * @return list<Job>
     */
    public function findByUids(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->select('*')->from(self::TABLE)
            ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->orderBy('uid');
        return array_map(Job::fromRow(...), $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * Unfinished jobs (active or waiting for approval), of one backend user or everyone.
     *
     * @return list<int>
     */
    public function activeUids(?int $beUser = null): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->select('uid')->from(self::TABLE)
            ->where($queryBuilder->expr()->in('status', $queryBuilder->createNamedParameter(Job::ACTIVE, Connection::PARAM_STR_ARRAY)))
            ->orderBy('uid')
            ->setMaxResults(200);
        if ($beUser !== null) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('be_user', $queryBuilder->createNamedParameter($beUser, Connection::PARAM_INT)));
        }
        return array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn());
    }

    /**
     * An unfinished job for this file and target, if there is one (no duplicates).
     */
    public function findOpen(int $fileUid, string $target): ?Job
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $row = $queryBuilder->select('*')->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('file_uid', $queryBuilder->createNamedParameter($fileUid, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('target_format', $queryBuilder->createNamedParameter($target)),
                $queryBuilder->expr()->in('status', $queryBuilder->createNamedParameter([...Job::ACTIVE, Job::QUOTED], Connection::PARAM_STR_ARRAY)),
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        return is_array($row) ? Job::fromRow($row) : null;
    }

    /**
     * Takes a job for $seconds; false when another request has it.
     */
    public function claim(Job $job, int $seconds): bool
    {
        $now = time();
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $affected = $queryBuilder->update(self::TABLE)
            ->set('locked_until', $now + $seconds)
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($job->uid, Connection::PARAM_INT)),
                $queryBuilder->expr()->lt('locked_until', $queryBuilder->createNamedParameter($now, Connection::PARAM_INT)),
            )
            ->executeStatement();
        if ($affected !== 1) {
            return false;
        }
        $job->lockedUntil = $now + $seconds;
        return true;
    }

    public function release(Job $job): void
    {
        $job->lockedUntil = 0;
        $this->update($job);
    }

    public function delete(Job $job): void
    {
        $this->connection()->delete(self::TABLE, ['uid' => $job->uid]);
    }

    /**
     * Deletes finished jobs older than KEEP_DAYS.
     */
    public function deleteOld(): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return $queryBuilder->delete(self::TABLE)
            ->where(
                $queryBuilder->expr()->in('status', $queryBuilder->createNamedParameter([Job::DONE, Job::FAILED], Connection::PARAM_STR_ARRAY)),
                $queryBuilder->expr()->lt('tstamp', $queryBuilder->createNamedParameter(time() - self::KEEP_DAYS * 86400, Connection::PARAM_INT)),
            )
            ->executeStatement();
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
