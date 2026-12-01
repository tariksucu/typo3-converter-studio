<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Job;

use ConverterStudio\ConverterStudio\Api\ApiClient;
use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\Pipeline;
use ConverterStudio\ConverterStudio\Job\Result;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PipelineTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private FakeConverterStudio $fake;
    private Pipeline $pipeline;
    private string $file;

    /** @var list<string> */
    private array $results = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP'] = ['verify' => true, 'handler' => []];
        $this->fake = new FakeConverterStudio();
        $this->fake->install();
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn(['apiKey' => 'cvs_live_0123456789abcdefABCDEF0123456789', 'apiUrl' => FakeConverterStudio::BASE]);
        $this->pipeline = new Pipeline(new ApiClient(new RequestFactory(new GuzzleClientFactory()), new ExtensionSettings($configuration)));
        $this->file = (string)tempnam(sys_get_temp_dir(), 'cvs-test-');
        file_put_contents($this->file, 'not really a HEIC photo');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        foreach ($this->results as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function job(string $name = 'IMG_0042.HEIC', string $to = 'jpg', int $maxCredits = 20): Job
    {
        return Job::create(Job::TRIGGER_MANUAL, Rule::REPLACE, $name, $to, [], $maxCredits);
    }

    private function convert(Job $job, float $seconds = 30.0): ?Result
    {
        $result = $this->pipeline->advance($job, fn(): string => $this->file, microtime(true) + $seconds);
        if ($result !== null) {
            $this->results[] = $result->path;
        }
        return $result;
    }

    #[Test]
    public function aPhotoIsUploadedConvertedAndDownloadedInOneGo(): void
    {
        $job = $this->job();
        $result = $this->convert($job);
        self::assertNotNull($result);
        self::assertSame('jpg', $result->extension);
        self::assertSame(1, $result->credits);
        self::assertSame('IMG_0042.jpg', $result->nameFor('IMG_0042.HEIC'));
        self::assertStringStartsWith("\xFF\xD8", (string)file_get_contents($result->path));
        self::assertSame(Job::CONVERTING, $job->status);
        self::assertSame('upload000001', $job->conversionId);
        $start = json_decode($this->fake->requestsTo('POST', '/v1/conversions')[0]['body'], true);
        self::assertSame(['uploadId' => 'upload000001', 'to' => 'jpg', 'maxCredits' => 20], $start);
    }

    #[Test]
    public function aDearConversionWaitsForApproval(): void
    {
        $this->fake->credits = 40;
        $job = $this->job('clip.mov', 'mp4', 20);
        self::assertNull($this->convert($job));
        self::assertSame(Job::QUOTED, $job->status);
        self::assertSame(40, $job->credits);
    }

    #[Test]
    public function aLaterRequestGoesOnWhereTheLastStopped(): void
    {
        $this->fake->statuses = ['queued', 'processing', 'processing', 'done'];
        $job = $this->job();
        // Time enough to open the upload slot, not to send the file.
        self::assertNull($this->pipeline->advance($job, fn(): string => $this->file, microtime(true) + 3.5));
        self::assertSame(Job::UPLOADING, $job->status);

        self::assertNotNull($this->convert($job));
        self::assertCount(1, $this->fake->requestsTo('POST', '/v1/uploads'));
        self::assertCount(1, $this->fake->requestsTo('POST', '/v1/conversions'));
        self::assertGreaterThanOrEqual(3, count($this->fake->requestsTo('GET', '/v1/conversions/')));
    }

    #[Test]
    public function aBigFileGoesInParts(): void
    {
        file_put_contents($this->file, str_repeat('a', ApiClient::PART_BYTES + 10));
        $job = $this->job('RAW_0001.DNG');
        self::assertNotNull($this->convert($job));
        $parts = $this->fake->requestsTo('PUT', '/v1/uploads/');
        self::assertCount(2, $parts);
        self::assertSame((string)ApiClient::PART_BYTES, $parts[1]['headers']['upload-offset']);
        self::assertSame(ApiClient::PART_BYTES + 10, strlen($this->fake->uploads['upload000001']['bytes']));
    }

    #[Test]
    public function aFailedConversionSaysWhy(): void
    {
        $this->fake->statuses = ['processing', 'failed'];
        try {
            $this->convert($this->job());
            self::fail('No exception');
        } catch (ApiException $exception) {
            self::assertSame('conversionFailed', $exception->getErrorCode());
            self::assertSame('The file could not be converted.', $exception->getMessage());
        }
    }

    #[Test]
    public function anExpiredResultIsReported(): void
    {
        $this->fake->statuses = ['expired'];
        try {
            $this->convert($this->job());
            self::fail('No exception');
        } catch (ApiException $exception) {
            self::assertSame('fileExpired', $exception->getErrorCode());
        }
    }

    #[Test]
    public function aChangedFileStartsAgain(): void
    {
        $job = $this->job();
        $this->pipeline->advance($job, fn(): string => $this->file, microtime(true) + 3.5);
        self::assertSame(Job::UPLOADING, $job->status);
        file_put_contents($this->file, 'a different, longer file than before');
        self::assertNull($this->pipeline->advance($job, fn(): string => $this->file, microtime(true) + 30));
        self::assertSame(Job::QUEUED, $job->status);
        self::assertSame('', $job->uploadId);
    }
}
