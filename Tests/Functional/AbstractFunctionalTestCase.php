<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Functional;

use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A TYPO3 instance (SQLite) with this extension, a local fileadmin storage, an administrator and
 * converter.studio's API answered by FakeConverterStudio.
 */
abstract class AbstractFunctionalTestCase extends FunctionalTestCase
{
    protected const KEY = 'cvs_live_0123456789abcdefABCDEF0123456789';

    protected array $testExtensionsToLoad = ['converter-studio/typo3-converter-studio'];
    protected array $coreExtensionsToLoad = ['filelist'];

    protected array $configurationToUseInTestInstance = [
        // New installations accept only listed extensions (security.system.enforceAllowedFileExtensions).
        // TYPO3 14 lists HEIC and MOV, 13 does not; the tests list them on both, as a site storing
        // originals would. ConvertUploadsTest checks a site that does not.
        'SYS' => [
            'mediafile_ext' => '3gp,aac,ai,aif,avif,bmp,flac,gif,heic,heif,ico,jpeg,jpg,m4a,m4v,mov,mp3,mp4,ogg,opus,pdf,png,psd,svg,wav,webm,webp',
        ],
        'EXTENSIONS' => [
            'converter_studio' => [
                'apiKey' => self::KEY,
                'apiUrl' => FakeConverterStudio::BASE,
                'convertImagesOnUpload' => '1',
                'imageTarget' => 'jpg',
                'convertVideosOnUpload' => '1',
                'videoMaxHeight' => '1080',
                'convertDocumentsOnUpload' => '0',
                'convertFrontendUploads' => '0',
                'keepImageMetadata' => '0',
                'maxCredits' => '20',
                'uploadWaitSeconds' => '30',
            ],
        ],
    ];

    protected FakeConverterStudio $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/base.csv');
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->setUpBackendUser(1));
        $this->fake = new FakeConverterStudio();
        $this->fake->install();
        // The instance (and its files) lives as long as the test class; the database does not.
        $fileadmin = $this->instancePath . '/fileadmin';
        @mkdir($fileadmin, 0777, true);
        foreach (glob($fileadmin . '/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    protected function storage(): ResourceStorage
    {
        return $this->get(StorageRepository::class)->findByUid(1);
    }

    protected function addFile(string $name, string $bytes): File
    {
        file_put_contents($this->instancePath . '/fileadmin/' . $name, $bytes);
        return $this->storage()->getFile('/' . $name);
    }

    /**
     * A text-and-media content element showing the file in its media field (tt_content.assets);
     * returns the reference's uid.
     */
    protected function reference(File $file): int
    {
        $pool = $this->get(ConnectionPool::class);
        $content = $pool->getConnectionForTable('tt_content');
        $content->insert('tt_content', ['pid' => 1, 'CType' => 'textmedia', 'header' => 'A video', 'assets' => 1]);
        $references = $pool->getConnectionForTable('sys_file_reference');
        $references->insert('sys_file_reference', [
            'pid' => 1,
            'uid_local' => $file->getUid(),
            'uid_foreign' => (int)$content->lastInsertId(),
            'tablenames' => 'tt_content',
            'fieldname' => 'assets',
        ]);
        return (int)$references->lastInsertId();
    }

    /**
     * The file a reference shows, read again from the database.
     */
    protected function referencedFile(int $reference): File
    {
        $uid = (int)$this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')
            ->select(['uid_local'], 'sys_file_reference', ['uid' => $reference])->fetchOne();
        return $this->get(ResourceFactory::class)->getFileObject($uid);
    }

    protected function reload(File $file): File
    {
        return $this->get(ResourceFactory::class)->getFileObject($file->getUid());
    }

    protected function jobs(): JobRepository
    {
        return $this->get(JobRepository::class);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function queue(File $file, string $to, string $mode, array $options = []): Job
    {
        $job = Job::create(Job::TRIGGER_MANUAL, $mode, $file->getName(), $to, $options, 20);
        $job->fileUid = $file->getUid();
        return $this->jobs()->add($job);
    }

    protected static function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
    }

    protected static function heic(): string
    {
        return "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic" . str_repeat("\x00", 64);
    }

    protected static function mov(): string
    {
        return "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  " . str_repeat("\x00", 64);
    }
}
