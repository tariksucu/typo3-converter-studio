<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Functional\Job;

use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRunner;
use ConverterStudio\ConverterStudio\Tests\Functional\AbstractFunctionalTestCase;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use PHPUnit\Framework\Attributes\Test;

final class JobRunnerTest extends AbstractFunctionalTestCase
{
    private function work(): array
    {
        return $this->get(JobRunner::class)->work(30.0);
    }

    #[Test]
    public function aVideoGetsAnMp4NextToItWithItsMetadata(): void
    {
        $this->fake->result = self::mp4();
        $original = $this->addFile('clip.mov', self::mov());
        $original->getMetaData()->add(['title' => 'Our clip', 'alternative' => 'A short clip'])->save();
        $job = $this->queue($original, 'mp4', Rule::SIBLING, ['height' => '1080']);

        $summary = $this->work();

        self::assertSame(1, $summary['done']);
        $job = $this->jobs()->find($job->uid);
        self::assertSame(Job::DONE, $job->status);
        self::assertSame(1, $job->credits);
        $copy = $this->get(\TYPO3\CMS\Core\Resource\ResourceFactory::class)->getFileObject($job->resultFileUid);
        self::assertSame('clip.mp4', $copy->getName());
        self::assertSame('video/mp4', $copy->getMimeType());
        self::assertSame(self::mp4(), $copy->getContents());
        self::assertSame('Our clip', $copy->getMetaData()->get()['title']);
        self::assertSame('A short clip', $copy->getMetaData()->get()['alternative']);
        // The original stays as it was.
        self::assertSame(self::mov(), $this->reload($original)->getContents());
        self::assertSame(['height' => '1080'], json_decode($this->fake->requestsTo('POST', '/v1/conversions')[0]['body'], true)['options']);
    }

    #[Test]
    public function aVideoTakesItsPlaceAndTheOriginalIsKeptNextToIt(): void
    {
        $this->fake->result = self::mp4();
        $original = $this->addFile('clip.mov', self::mov());
        $original->getMetaData()->add(['title' => 'Our clip', 'alternative' => 'A short clip'])->save();
        $reference = $this->reference($original);
        $job = $this->queue($original, 'mp4', Rule::SWAP, ['height' => '1080']);

        self::assertSame(1, $this->work()['done']);

        $job = $this->jobs()->find($job->uid);
        self::assertSame([Job::DONE, Rule::SWAP, $original->getUid()], [$job->status, $job->mode, $job->resultFileUid], $job->errorMessage);
        // Same uid, now the MP4: what the content element shows.
        $shown = $this->referencedFile($reference);
        self::assertSame($original->getUid(), $shown->getUid());
        self::assertSame(['clip.mp4', '/clip.mp4', 'video/mp4'], [$shown->getName(), $shown->getIdentifier(), $shown->getMimeType()]);
        self::assertSame(self::mp4(), $shown->getContents());
        self::assertSame(strlen(self::mp4()), $shown->getSize());
        self::assertSame('Our clip', $shown->getMetaData()->get()['title']);
        self::assertSame('A short clip', $shown->getMetaData()->get()['alternative']);
        // The original is kept under its own name, as a file of its own that nothing references.
        $kept = $this->storage()->getFile('/clip.mov');
        self::assertNotSame($original->getUid(), $kept->getUid());
        self::assertSame(self::mov(), $kept->getContents());
        self::assertSame('video/quicktime', $kept->getMimeType());
        self::assertFileDoesNotExist($this->instancePath . '/fileadmin/clip_01.mov');
        self::assertSame(['height' => '1080'], json_decode($this->fake->requestsTo('POST', '/v1/conversions')[0]['body'], true)['options']);
    }

    #[Test]
    public function aSwappedVideoNeverOverwritesAnMp4OfTheSameName(): void
    {
        $this->fake->result = self::mp4();
        $other = $this->addFile('clip.mp4', self::mp4() . 'another video');
        $original = $this->addFile('clip.mov', self::mov());
        $this->queue($original, 'mp4', Rule::SWAP);

        $this->work();

        self::assertSame('clip_01.mp4', $this->reload($original)->getName());
        self::assertSame(self::mp4(), $this->reload($original)->getContents());
        self::assertSame(self::mp4() . 'another video', $this->reload($other)->getContents());
        self::assertSame(self::mov(), $this->storage()->getFile('/clip.mov')->getContents());
    }

    #[Test]
    public function aVideoUsedWhereMp4IsNotAllowedGetsItsMp4NextToItInstead(): void
    {
        // A content type whose media field takes MOV but not MP4: TYPO3 would drop the reference
        // the next time the content element is saved.
        $GLOBALS['TCA']['tt_content']['types']['textmedia']['columnsOverrides']['assets']['config']['allowed'] = 'mov,webm';
        $this->fake->result = self::mp4();
        $original = $this->addFile('clip.mov', self::mov());
        $reference = $this->reference($original);
        $job = $this->queue($original, 'mp4', Rule::SWAP);

        $this->work();

        $job = $this->jobs()->find($job->uid);
        self::assertSame([Job::DONE, Rule::SIBLING], [$job->status, $job->mode], $job->errorMessage);
        self::assertNotSame($original->getUid(), $job->resultFileUid);
        self::assertSame('clip.mp4', $this->get(\TYPO3\CMS\Core\Resource\ResourceFactory::class)->getFileObject($job->resultFileUid)->getName());
        $shown = $this->referencedFile($reference);
        self::assertSame([$original->getUid(), 'clip.mov', self::mov()], [$shown->getUid(), $shown->getName(), $shown->getContents()]);
    }

    #[Test]
    public function aCopyNeverOverwritesAFileOfTheSameName(): void
    {
        $this->fake->result = self::mp4();
        $this->addFile('clip.mp4', self::mp4());
        $job = $this->queue($this->addFile('clip.mov', self::mov()), 'mp4', Rule::SIBLING);
        $this->work();
        $copy = $this->get(\TYPO3\CMS\Core\Resource\ResourceFactory::class)->getFileObject($this->jobs()->find($job->uid)->resultFileUid);
        self::assertSame('clip_01.mp4', $copy->getName());
    }

    #[Test]
    public function aPhotoReplacedInPlaceKeepsItsUidAndGetsTheNewExtension(): void
    {
        $this->fake->result = FakeConverterStudio::jpeg(40, 30);
        $original = $this->addFile('IMG_0042.HEIC', self::heic());
        $uid = $original->getUid();
        $job = $this->queue($original, 'jpg', Rule::REPLACE);

        $this->work();

        $job = $this->jobs()->find($job->uid);
        self::assertSame(Job::DONE, $job->status, $job->errorMessage);
        self::assertSame($uid, $job->resultFileUid);
        $file = $this->reload($original);
        self::assertSame('IMG_0042.jpg', $file->getName());
        self::assertSame('/IMG_0042.jpg', $file->getIdentifier());
        self::assertSame('image/jpeg', $file->getMimeType());
        self::assertSame(40, (int)$file->getProperty('width'));
        self::assertSame(30, (int)$file->getProperty('height'));
        self::assertFileDoesNotExist($this->instancePath . '/fileadmin/IMG_0042.HEIC');
    }

    #[Test]
    public function aDearConversionWaitsAndGoesOnOnceApproved(): void
    {
        $this->fake->result = self::mp4();
        $this->fake->credits = 45;
        $job = $this->queue($this->addFile('long.mov', self::mov()), 'mp4', Rule::SIBLING);
        $this->work();
        $job = $this->jobs()->find($job->uid);
        self::assertSame(Job::QUOTED, $job->status);
        self::assertSame(45, $job->credits);

        // What the module's "Approve" does.
        $this->get(\ConverterStudio\ConverterStudio\Api\ApiClient::class)->confirm($job->conversionId);
        $job->status = Job::CONVERTING;
        $this->jobs()->update($job);
        $this->work();
        self::assertSame(Job::DONE, $this->jobs()->find($job->uid)->status);
    }

    #[Test]
    public function aBusyServerIsTriedAgainLater(): void
    {
        $job = $this->queue($this->addFile('clip.mov', self::mov()), 'mp4', Rule::SIBLING);
        $this->fake->outage = 503;
        $this->work();
        $job = $this->jobs()->find($job->uid);
        self::assertSame(Job::QUEUED, $job->status);
        self::assertSame(1, $job->attempts);
        self::assertGreaterThan(time(), $job->nextAttempt);
        self::assertSame(0, $job->lockedUntil);
    }

    #[Test]
    public function aRefusedConversionFailsWithTheApisReason(): void
    {
        $this->fake->conversionError = [402, 'notEnoughCredits', 'This needs 3 credits; 1 is left.'];
        $job = $this->queue($this->addFile('clip.mov', self::mov()), 'mp4', Rule::SIBLING);
        $this->work();
        $job = $this->jobs()->find($job->uid);
        self::assertSame(Job::FAILED, $job->status);
        self::assertSame('notEnoughCredits', $job->errorCode);
        self::assertSame('This needs 3 credits; 1 is left.', $job->errorMessage);
    }

    #[Test]
    public function aDeletedOriginalFailsTheJob(): void
    {
        $file = $this->addFile('gone.mov', self::mov());
        $job = $this->queue($file, 'mp4', Rule::SIBLING);
        $file->delete();
        $this->work();
        self::assertSame('fileMissing', $this->jobs()->find($job->uid)->errorCode);
    }

    #[Test]
    public function aClaimedJobIsLeftToWhoeverHasIt(): void
    {
        $job = $this->queue($this->addFile('clip.mov', self::mov()), 'mp4', Rule::SIBLING);
        self::assertTrue($this->jobs()->claim($job, 60));
        self::assertSame(0, $this->work()['worked']);
        self::assertFalse($this->jobs()->claim($this->jobs()->find($job->uid), 60));
    }
}
