<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\Service\ResourceConsistencyService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Puts a result where it belongs, through the File Abstraction Layer (so every storage driver
 * works): next to the original as a new file, into the original itself, or into the original with
 * the original kept next to it.
 */
class ResultStore
{
    /**
     * The largest result written into an original (it passes through PHP's memory): photos only.
     */
    public const MAX_REPLACE_BYTES = 67108864;

    /** Text the copy takes over from the original's metadata. */
    private const METADATA = ['title', 'description', 'alternative'];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
    ) {}

    /**
     * A new file next to the original ("clip.mov" → "clip.mp4", or "clip_01.mp4" when that exists),
     * with the original's title, description and alternative text.
     */
    public function addSibling(File $original, Result $result): File
    {
        $storage = $original->getStorage();
        $evaluate = $storage->getEvaluatePermissions();
        // Whoever started the job was allowed to (checked then); a worker run by someone else is too.
        $storage->setEvaluatePermissions(false);
        try {
            $file = $storage->addFile($result->path, $original->getParentFolder(), $result->nameFor($original->getName()), DuplicationBehavior::RENAME, true);
        } finally {
            $storage->setEvaluatePermissions($evaluate);
        }
        $this->copyMetadata($original, $file);
        return $file;
    }

    /**
     * The result becomes the original: same uid, so every reference (content elements, news,
     * links) shows the new file. The name changes to the new extension ("photo.heic" →
     * "photo.jpg"). For photos: the result passes through memory.
     */
    public function replace(File $original, Result $result): File
    {
        clearstatcache(true, $result->path);
        $size = (int)@filesize($result->path);
        if ($size === 0 || $size > self::MAX_REPLACE_BYTES) {
            throw new \RuntimeException('The converted file is too large to replace the original.', 1763800010);
        }
        $contents = file_get_contents($result->path);
        if ($contents === false) {
            throw new \RuntimeException('The converted file could not be read.', 1763800011);
        }
        $storage = $original->getStorage();
        $evaluate = $storage->getEvaluatePermissions();
        $storage->setEvaluatePermissions(false);
        try {
            // Contents first: TYPO3 checks that a file's type matches its extension, so the rename to
            // the new extension comes once the file is of that type.
            $storage->setFileContents($original, $contents);
            $renamed = $storage->renameFile($original, $result->nameFor($original->getName()), DuplicationBehavior::RENAME);
        } finally {
            $storage->setEvaluatePermissions($evaluate);
            $result->discard();
        }
        $file = $renamed instanceof File ? $renamed : $original;
        if ($this->isReferenced($file)) {
            // Pages showing the file still link to its old name.
            $this->cacheManager->flushCachesInGroup('pages');
        }
        return $file;
    }

    /**
     * The result takes the original's place and the original is kept next to it (uploaded videos):
     * "clip.mov" (uid 7) becomes "clip.mp4", still uid 7, so content elements, links and every other
     * reference show the MP4; the MOV stays as a new file "clip.mov" that nothing references. The
     * title, description and alternative text stay with uid 7. Nothing passes through PHP's memory,
     * so a video of any size works, on any storage driver.
     *
     * TYPO3 removes a file reference from a record when the record is saved and its field does not
     * allow the file's extension. So when a field that uses the original would refuse the result,
     * the result is added next to the original instead and references keep the original.
     */
    public function swap(File $original, Result $result): File
    {
        if (!$this->referencesAccept($original, $result->extension)) {
            return $this->addSibling($original, $result);
        }
        $storage = $original->getStorage();
        $originalName = $original->getName();
        $evaluate = $storage->getEvaluatePermissions();
        // Whoever started the job was allowed to (checked then); a worker run by someone else is too.
        $storage->setEvaluatePermissions(false);
        try {
            // The original's bytes are safe in a file of their own first ("clip_01.mov" for now).
            try {
                $kept = $storage->copyFile($original, $original->getParentFolder(), $originalName, DuplicationBehavior::RENAME);
            } catch (\Throwable) {
                // The storage refuses a copy (its rules changed since the upload): as before, the
                // result goes next to the original, and nothing is lost.
                return $this->addSibling($original, $result);
            }
            try {
                // TYPO3 checks that a file's contents match its extension. For a moment they do not
                // (an MP4 named .mov), so this one check is skipped, as core does for its own
                // "replace" command; the rename to .mp4 right after is checked as usual.
                $this->skipConsistencyCheck($storage, $result->path, $originalName);
                $storage->replaceFile($original, $result->path);
            } catch (\Throwable $exception) {
                $storage->deleteFile($kept);
                throw $exception;
            }
            try {
                $renamed = $storage->renameFile($original, $result->nameFor($originalName), DuplicationBehavior::RENAME);
            } catch (\Throwable $exception) {
                // The original goes back as it was.
                $storage->replaceFile($original, $kept->getForLocalProcessing(true));
                $storage->deleteFile($kept);
                throw $exception;
            }
            try {
                $storage->renameFile($kept, $originalName, DuplicationBehavior::CANCEL);
            } catch (\Throwable) {
                // Kept as "clip_01.mov" then: still there, only under another name.
            }
        } finally {
            $storage->setEvaluatePermissions($evaluate);
            $result->discard();
        }
        $file = $renamed instanceof File ? $renamed : $original;
        if ($this->isReferenced($file)) {
            // Pages showing the file still link to its old name.
            $this->cacheManager->flushCachesInGroup('pages');
        }
        return $file;
    }

    /**
     * Whether a file field's configuration (TCA type "file": its "allowed" and "disallowed" file
     * extensions) takes a file with this extension, as TYPO3's DataHandler checks it on save.
     *
     * @param array<string, mixed> $config
     */
    public static function fieldAccepts(array $config, string $extension): bool
    {
        if (($config['type'] ?? '') !== 'file') {
            return true;
        }
        $list = static fn(mixed $value): array => array_map(
            strtolower(...),
            GeneralUtility::trimExplode(',', is_array($value) ? implode(',', $value) : (string)$value, true),
        );
        $allowed = $list($config['allowed'] ?? '');
        $extension = strtolower($extension);
        return ($allowed === [] || in_array($extension, $allowed, true))
            && !in_array($extension, $list($config['disallowed'] ?? ''), true);
    }

    /**
     * Whether every field that uses the file (its sys_file_reference rows) takes a file with this
     * extension.
     */
    private function referencesAccept(File $file, string $extension): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        // Hidden references count too; deleted ones do not.
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $queryBuilder->select('uid_foreign', 'tablenames', 'fieldname')->from('sys_file_reference')
            ->where($queryBuilder->expr()->eq('uid_local', $queryBuilder->createNamedParameter($file->getUid(), Connection::PARAM_INT)))
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            $config = $this->fieldConfiguration((string)$row['tablenames'], (string)$row['fieldname'], (int)$row['uid_foreign']);
            if (!self::fieldAccepts($config, $extension)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A field's TCA configuration for one record: the column's, with its record type's
     * columnsOverrides.
     *
     * @return array<string, mixed>
     */
    private function fieldConfiguration(string $table, string $field, int $uid): array
    {
        $config = $GLOBALS['TCA'][$table]['columns'][$field]['config'] ?? null;
        if (!is_array($config)) {
            return [];
        }
        if (($GLOBALS['TCA'][$table]['ctrl']['type'] ?? '') !== '' && $uid > 0) {
            $record = BackendUtility::getRecord($table, $uid);
            if (is_array($record)) {
                $type = (string)BackendUtility::getTCAtypeValue($table, $record);
                $override = $GLOBALS['TCA'][$table]['types'][$type]['columnsOverrides'][$field]['config'] ?? null;
                if (is_array($override)) {
                    $config = array_replace_recursive($config, $override);
                }
            }
        }
        return $config;
    }

    /**
     * Skips TYPO3's contents-and-extension check for one replace (TYPO3 14 and the later 13.4
     * releases have it); releases without the check need nothing.
     */
    private function skipConsistencyCheck(ResourceStorage $storage, string $path, string $fileName): void
    {
        if (class_exists(ResourceConsistencyService::class)) {
            GeneralUtility::makeInstance(ResourceConsistencyService::class)->addExceptionItem($storage, $path, $fileName);
        }
    }

    private function copyMetadata(File $original, File $copy): void
    {
        $from = $original->getMetaData()->get();
        $values = [];
        foreach (self::METADATA as $field) {
            if (isset($from[$field]) && is_string($from[$field]) && $from[$field] !== '') {
                $values[$field] = $from[$field];
            }
        }
        if ($values !== []) {
            $copy->getMetaData()->add($values)->save();
        }
    }

    private function isReferenced(File $file): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        return (int)$queryBuilder->count('uid')->from('sys_file_reference')
            ->where($queryBuilder->expr()->eq('uid_local', $queryBuilder->createNamedParameter($file->getUid(), Connection::PARAM_INT)))
            ->executeQuery()->fetchOne() > 0;
    }
}
