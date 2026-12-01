<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Configuration;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ExtensionSettingsTest extends UnitTestCase
{
    private const KEY = 'cvs_live_abcdEFGH1234abcdEFGH1234abcdEFGH';

    protected function tearDown(): void
    {
        putenv(ExtensionSettings::ENV_API_KEY);
        putenv(ExtensionSettings::ENV_API_URL);
        unset($_ENV[ExtensionSettings::ENV_API_KEY], $_SERVER[ExtensionSettings::ENV_API_KEY]);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function settings(array $values): ExtensionSettings
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturnMap([['converter_studio', '', $values]]);
        return new ExtensionSettings($configuration);
    }

    #[Test]
    public function defaultsConvertPhotosOnlyAndNeedAKey(): void
    {
        $settings = $this->settings([]);
        self::assertFalse($settings->isConfigured());
        self::assertSame('', $settings->apiKeySource());
        self::assertTrue($settings->convertImagesOnUpload());
        self::assertFalse($settings->convertVideosOnUpload());
        self::assertFalse($settings->convertDocumentsOnUpload());
        self::assertFalse($settings->convertFrontendUploads());
        self::assertSame('jpg', $settings->imageTarget());
        self::assertSame('1080', $settings->videoMaxHeight());
        self::assertSame(20, $settings->maxCredits());
        self::assertSame(ExtensionSettings::DEFAULT_API_URL, $settings->apiUrl());
    }

    #[Test]
    public function theEnvironmentKeyWinsAndIsNeverShownInFull(): void
    {
        putenv(ExtensionSettings::ENV_API_KEY . '=' . self::KEY);
        $settings = $this->settings(['apiKey' => 'cvs_live_fromsettingsfromsettingsfromsett']);
        self::assertSame(self::KEY, $settings->apiKey());
        self::assertSame('environment', $settings->apiKeySource());
        self::assertSame('cvs_live_abcd…', $settings->maskedApiKey());
        self::assertStringNotContainsString(substr(self::KEY, 13), $settings->maskedApiKey());
    }

    #[Test]
    public function theSettingsKeyIsTrimmed(): void
    {
        $settings = $this->settings(['apiKey' => '  ' . self::KEY . "\n"]);
        self::assertSame(self::KEY, $settings->apiKey());
        self::assertSame('settings', $settings->apiKeySource());
    }

    #[Test]
    public function invalidValuesFallBackToDefaults(): void
    {
        $settings = $this->settings([
            'imageTarget' => 'exe',
            'videoMaxHeight' => '4320',
            'maxCredits' => '-5',
            'uploadWaitSeconds' => '9999',
            'convertImagesOnUpload' => '0',
            'videoMaxHeight2' => 'x',
        ]);
        self::assertSame('jpg', $settings->imageTarget());
        self::assertSame('1080', $settings->videoMaxHeight());
        self::assertSame(0, $settings->maxCredits());
        self::assertSame(120, $settings->uploadWaitSeconds());
        self::assertFalse($settings->convertImagesOnUpload());
        self::assertSame('', $this->settings(['videoMaxHeight' => 'keep'])->videoMaxHeight());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function apiUrls(): array
    {
        return [
            'https' => ['https://converter.studio/api', true],
            'test stack on this machine' => ['http://localhost:4391/api', true],
            'loopback address' => ['http://127.0.0.1:4391/api', true],
            'plain http elsewhere' => ['http://converter.studio/api', false],
            'credentials in the address' => ['https://user:pass@converter.studio/api', false],
            'a query' => ['https://converter.studio/api?x=1', false],
            'not a URL' => ['converter.studio', false],
            'another scheme' => ['ftp://converter.studio/api', false],
        ];
    }

    #[Test]
    #[DataProvider('apiUrls')]
    public function onlySafeApiAddressesAreUsed(string $url, bool $accepted): void
    {
        self::assertSame($accepted, ExtensionSettings::isAcceptableApiUrl($url));
        self::assertSame($accepted ? rtrim($url, '/') : ExtensionSettings::DEFAULT_API_URL, $this->settings(['apiUrl' => $url])->apiUrl());
    }
}
