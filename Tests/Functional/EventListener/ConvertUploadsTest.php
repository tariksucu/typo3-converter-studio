<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Functional\EventListener;

use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\EventListener\UploadDetector;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRunner;
use ConverterStudio\ConverterStudio\Tests\Functional\AbstractFunctionalTestCase;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Uploads as the backend's file list makes them (ResourceStorage::addFile with PHP's temporary
 * file); the detector stands in for is_uploaded_file(), which only real HTTP uploads pass.
 */
final class ConvertUploadsTest extends AbstractFunctionalTestCase
{
    private ?float $secondsLeft = null;

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->getContainer()->set(UploadDetector::class, new class ($test) extends UploadDetector {
            public function __construct(private readonly ConvertUploadsTest $test) {}

            public function isHttpUpload(string $path): bool
            {
                return str_contains(basename($path), 'php-upload-');
            }

            public function isBackendRequest(): bool
            {
                return true;
            }

            public function secondsLeft(): ?float
            {
                return $this->test->secondsLeft();
            }
        });
    }

    public function secondsLeft(): ?float
    {
        return $this->secondsLeft;
    }

    private function upload(string $name, string $bytes, DuplicationBehavior $conflict = DuplicationBehavior::CANCEL): File
    {
        $temporary = $this->instancePath . '/typo3temp/php-upload-' . bin2hex(random_bytes(4));
        file_put_contents($temporary, $bytes);
        return $this->storage()->addFile($temporary, $this->storage()->getRootLevelFolder(), $name, $conflict);
    }

    /**
     * @return list<array{0: string, 1: ContextualFeedbackSeverity}>
     */
    private function messages(): array
    {
        $messages = [];
        foreach ($this->get(FlashMessageService::class)->getMessageQueueByIdentifier()->getAllMessagesAndFlush() as $message) {
            $messages[] = [$message->getMessage(), $message->getSeverity()];
        }
        return $messages;
    }

    #[Test]
    public function aHeicPhotoIsStoredAsAJpeg(): void
    {
        $this->fake->result = FakeConverterStudio::jpeg(32, 24);
        $file = $this->upload('IMG_0042.HEIC', self::heic());

        self::assertSame('IMG_0042.jpg', $file->getName());
        self::assertSame('image/jpeg', $file->getMimeType());
        self::assertSame(32, (int)$file->getProperty('width'));
        self::assertStringStartsWith("\xFF\xD8", $file->getContents());
        self::assertFileDoesNotExist($this->instancePath . '/fileadmin/IMG_0042.HEIC');
        // The API saw the photo under its own name, and was asked for a JPEG without its details.
        self::assertSame('IMG_0042.HEIC', json_decode($this->fake->requestsTo('POST', '/v1/uploads')[0]['body'], true)['fileName']);
        self::assertArrayNotHasKey('options', json_decode($this->fake->requestsTo('POST', '/v1/conversions')[0]['body'], true));

        $jobs = $this->jobs()->findRecent();
        self::assertCount(1, $jobs);
        self::assertSame([Job::DONE, Job::TRIGGER_UPLOAD, 1, $file->getUid()], [$jobs[0]->status, $jobs[0]->trigger, $jobs[0]->credits, $jobs[0]->resultFileUid]);
        $messages = $this->messages();
        self::assertSame(ContextualFeedbackSeverity::OK, $messages[0][1]);
        self::assertStringContainsString('IMG_0042.jpg', $messages[0][0]);
    }

    #[Test]
    public function aSiteThatDoesNotAcceptHeicStillGetsTheJpeg(): void
    {
        // TYPO3 13's default list, with only listed extensions accepted (new installations).
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] = 'gif,jpg,jpeg,bmp,png,webp,pdf,svg,ai,mp3,wav,mp4,ogg,flac,opus,webm,youtube,vimeo';
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['features']['security.system.enforceAllowedFileExtensions'] = true;
        $this->fake->result = FakeConverterStudio::jpeg();
        self::assertSame('DSC_0001.jpg', $this->upload('DSC_0001.NEF', 'not really a raw photo')->getName());
    }

    #[Test]
    public function anExistingJpegOfTheSameNameIsNeverOverwritten(): void
    {
        $this->fake->result = FakeConverterStudio::jpeg();
        $this->addFile('IMG_0042.jpg', FakeConverterStudio::jpeg(2, 2));
        $file = $this->upload('IMG_0042.HEIC', self::heic());
        self::assertSame('IMG_0042_01.jpg', $file->getName());
    }

    #[Test]
    public function aPhotoThatCannotBeConvertedIsStoredAsItIs(): void
    {
        $this->fake->conversionError = [402, 'notEnoughCredits', 'This needs 1 credit; 0 are left.'];
        $file = $this->upload('IMG_0042.HEIC', self::heic());
        self::assertSame('IMG_0042.HEIC', $file->getName());
        self::assertSame([], $this->jobs()->findRecent());
        $messages = $this->messages();
        self::assertSame(ContextualFeedbackSeverity::WARNING, $messages[0][1]);
        self::assertStringContainsString('This needs 1 credit; 0 are left.', $messages[0][0]);
    }

    #[Test]
    public function aPhotoThatTakesTooLongIsConvertedInPlaceAfterwards(): void
    {
        // PHP lets this request run 12 more seconds: no time to wait for converter.studio.
        $this->secondsLeft = 12.0;
        $this->fake->result = FakeConverterStudio::jpeg();
        $file = $this->upload('IMG_0042.HEIC', self::heic());
        self::assertSame('IMG_0042.HEIC', $file->getName());
        $job = $this->jobs()->findRecent()[0];
        self::assertSame([Job::QUEUED, Rule::REPLACE, $file->getUid()], [$job->status, $job->mode, $job->fileUid]);
        self::assertSame(ContextualFeedbackSeverity::INFO, $this->messages()[0][1]);

        $this->secondsLeft = null;
        $this->get(JobRunner::class)->work(30.0);
        $file = $this->reload($file);
        self::assertSame('IMG_0042.jpg', $file->getName());
        self::assertSame(Job::DONE, $this->jobs()->find($job->uid)->status);
    }

    #[Test]
    public function aVideoIsStoredAndItsMp4TakesItsPlaceLater(): void
    {
        $file = $this->upload('IMG_0001.MOV', self::mov());
        // The upload never waits for a video.
        self::assertSame('IMG_0001.MOV', $file->getName());
        self::assertSame([], $this->fake->requests);
        $job = $this->jobs()->findRecent()[0];
        self::assertSame([Job::QUEUED, Rule::SWAP, 'mp4', ['height' => '1080']], [$job->status, $job->mode, $job->targetFormat, $job->options]);
        $messages = $this->messages();
        self::assertSame(ContextualFeedbackSeverity::INFO, $messages[0][1]);
        self::assertStringContainsString('takes its place', $messages[0][0]);
        $reference = $this->reference($file);

        $this->fake->result = self::mp4();
        $this->get(JobRunner::class)->work(30.0);

        // Content that used the MOV shows the MP4; the MOV is kept next to it.
        $shown = $this->referencedFile($reference);
        self::assertSame([$file->getUid(), 'IMG_0001.mp4', 'video/mp4'], [$shown->getUid(), $shown->getName(), $shown->getMimeType()]);
        self::assertSame(self::mov(), $this->storage()->getFile('/IMG_0001.MOV')->getContents());
    }

    #[Test]
    public function filesAddedByCodeAreLeftAlone(): void
    {
        $temporary = $this->instancePath . '/typo3temp/import-IMG_0042.HEIC';
        file_put_contents($temporary, self::heic());
        $file = $this->storage()->addFile($temporary, $this->storage()->getRootLevelFolder(), 'IMG_0042.HEIC', DuplicationBehavior::RENAME, false);
        self::assertSame('IMG_0042.HEIC', $file->getName());
        self::assertSame(self::heic(), (string)file_get_contents($temporary));
        self::assertSame([], $this->fake->requests);
        self::assertSame([], $this->jobs()->findRecent());
    }
}
