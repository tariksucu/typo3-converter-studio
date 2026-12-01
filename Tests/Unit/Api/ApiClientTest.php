<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Api;

use ConverterStudio\ConverterStudio\Api\ApiClient;
use ConverterStudio\ConverterStudio\Api\ApiException;
use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ApiClientTest extends UnitTestCase
{
    private const KEY = 'cvs_live_0123456789abcdefABCDEF0123456789';

    private FakeConverterStudio $fake;
    private ApiClient $client;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP'] = ['verify' => true, 'handler' => []];
        $this->fake = new FakeConverterStudio();
        $this->fake->install();
        $this->client = $this->client(['apiKey' => self::KEY, 'apiUrl' => FakeConverterStudio::BASE]);
        $this->file = tempnam(sys_get_temp_dir(), 'cvs-test-');
        file_put_contents($this->file, str_repeat('0123456789', 100));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function client(array $values): ApiClient
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn($values);
        return new ApiClient(new RequestFactory(new GuzzleClientFactory()), new ExtensionSettings($configuration));
    }

    #[Test]
    public function anUploadSlotUsesTheKeyAndTheApisOwnAddress(): void
    {
        $slot = $this->client->createUpload('IMG_0042.HEIC', 1000);
        self::assertSame('upload000001', $slot['id']);
        self::assertSame('token=tok_upload000001', $slot['query']);
        $request = $this->fake->requestsTo('POST', '/v1/uploads')[0];
        self::assertSame('Bearer ' . self::KEY, $request['headers']['authorization']);
        self::assertSame(['fileName' => 'IMG_0042.HEIC', 'size' => 1000], json_decode($request['body'], true));
        self::assertStringStartsWith('ConverterStudioTYPO3/', $request['headers']['user-agent']);
        self::assertSame('typo3/' . ApiClient::VERSION, $request['headers']['x-converter-studio-client']);
    }

    #[Test]
    public function theVersionIsTheExtensionsOwn(): void
    {
        $root = dirname(__DIR__, 3);
        $_EXTKEY = 'converter_studio';
        $EM_CONF = [];
        require $root . '/ext_emconf.php';
        self::assertSame($EM_CONF[$_EXTKEY]['version'], ApiClient::VERSION);
        $composer = json_decode((string)file_get_contents($root . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame($composer['extra']['typo3/cms']['version'], ApiClient::VERSION);
    }

    #[Test]
    public function partsCarryOnlyTheirTokenAndTheirOffset(): void
    {
        $slot = $this->client->createUpload('a.heic', 1000);
        self::assertSame(400, $this->client->sendPart($slot['id'], $slot['query'], $this->file, 0, 400, 10));
        self::assertSame(1000, $this->client->sendPart($slot['id'], $slot['query'], $this->file, 400, 600, 10));
        $parts = $this->fake->requestsTo('PUT', '/v1/uploads/');
        self::assertCount(2, $parts);
        self::assertArrayNotHasKey('authorization', $parts[0]['headers']);
        self::assertArrayNotHasKey('x-converter-studio-client', $parts[0]['headers']);
        self::assertSame('400', $parts[1]['headers']['upload-offset']);
        self::assertSame(600, strlen($parts[1]['body']));
        self::assertSame(file_get_contents($this->file), $this->fake->uploads[$slot['id']]['bytes']);
    }

    #[Test]
    public function aLostPartSaysWhereToGoOnFrom(): void
    {
        $slot = $this->client->createUpload('a.heic', 1000);
        $this->client->sendPart($slot['id'], $slot['query'], $this->file, 0, 300, 10);
        // Sent again from the wrong place: the API says it has 300 bytes.
        self::assertSame(300, $this->client->sendPart($slot['id'], $slot['query'], $this->file, 600, 400, 10));
    }

    #[Test]
    public function theApisErrorsKeepTheirCodeAndMessage(): void
    {
        $this->fake->conversionError = [402, 'notEnoughCredits', 'This needs 3 credits; 1 is left.'];
        $slot = $this->client->createUpload('a.mov', 1000);
        $this->client->sendPart($slot['id'], $slot['query'], $this->file, 0, 1000, 10);
        try {
            $this->client->startConversion($slot['id'], 'mp4', [], 20);
            self::fail('No exception');
        } catch (ApiException $exception) {
            self::assertSame('notEnoughCredits', $exception->getErrorCode());
            self::assertSame('This needs 3 credits; 1 is left.', $exception->getMessage());
            self::assertSame(402, $exception->getHttpStatus());
            self::assertFalse($exception->isTransient());
        }
    }

    #[Test]
    public function aBrokenServerIsWorthTryingAgain(): void
    {
        $this->fake->outage = 502;
        try {
            $this->client->account();
            self::fail('No exception');
        } catch (ApiException $exception) {
            self::assertSame('http_502', $exception->getErrorCode());
            self::assertTrue($exception->isTransient());
        }
    }

    #[Test]
    public function nothingIsSentWithoutAKey(): void
    {
        $this->expectExceptionObject(ApiException::notConfigured());
        $this->client(['apiUrl' => FakeConverterStudio::BASE])->account();
    }

    #[Test]
    public function theFormatsNeedNoKey(): void
    {
        $formats = $this->client(['apiUrl' => FakeConverterStudio::BASE])->formats();
        self::assertSame('heic', $formats[0]['id']);
        self::assertArrayNotHasKey('authorization', $this->fake->requests[0]['headers']);
    }

    #[Test]
    public function aConversionIsDownloadedFromTheApiOnly(): void
    {
        $slot = $this->client->createUpload('a.heic', 1000);
        $this->client->sendPart($slot['id'], $slot['query'], $this->file, 0, 1000, 10);
        $conversion = $this->client->startConversion($slot['id'], 'jpg', [], 20);
        self::assertTrue($conversion->isDone());
        self::assertSame('a.jpg', $conversion->outputName);

        $target = tempnam(sys_get_temp_dir(), 'cvs-result-');
        try {
            $size = $this->client->download((string)$conversion->downloadUrl, $target, 1000000);
            self::assertSame(filesize($target), $size);
            self::assertStringStartsWith("\xFF\xD8", (string)file_get_contents($target));
            self::assertArrayNotHasKey('authorization', $this->fake->requestsTo('GET', '/jobs/')[0]['headers']);

            $this->expectException(ApiException::class);
            $this->client->download('https://elsewhere.example.test/jobs/x/download?token=y', $target, 1000000);
        } finally {
            @unlink($target);
        }
    }

    #[Test]
    public function aResultLargerThanAnnouncedIsRefused(): void
    {
        $this->fake->result = str_repeat('x', 5000);
        $slot = $this->client->createUpload('a.heic', 1000);
        $this->client->sendPart($slot['id'], $slot['query'], $this->file, 0, 1000, 10);
        $conversion = $this->client->startConversion($slot['id'], 'jpg', [], 20);
        $target = tempnam(sys_get_temp_dir(), 'cvs-result-');
        try {
            $this->client->download((string)$conversion->downloadUrl, $target, 100);
            self::fail('No exception');
        } catch (ApiException $exception) {
            self::assertSame('downloadFailed', $exception->getErrorCode());
            self::assertFileDoesNotExist($target);
        } finally {
            @unlink($target);
        }
    }

    #[Test]
    public function apiAddressesMustMatchSchemeHostAndPort(): void
    {
        self::assertTrue($this->client->isApiAddress('https://api.example.test/api/jobs/1/download?token=a'));
        self::assertFalse($this->client->isApiAddress('http://api.example.test/api/jobs/1/download'));
        self::assertFalse($this->client->isApiAddress('https://api.example.test:8443/api/jobs/1/download'));
        self::assertFalse($this->client->isApiAddress('https://user@api.example.test/api/jobs/1/download'));
    }
}
