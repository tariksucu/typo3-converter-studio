<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Configuration;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * The extension's settings (Admin Tools > Settings > Extension Configuration), with the API key and
 * address also taken from the environment. The key is never logged or shown in full.
 */
class ExtensionSettings
{
    public const EXTENSION_KEY = 'converter_studio';
    public const DEFAULT_API_URL = 'https://converter.studio/api';
    public const ENV_API_KEY = 'CONVERTER_STUDIO_API_KEY';
    public const ENV_API_URL = 'CONVERTER_STUDIO_API_URL';

    public const IMAGE_TARGETS = ['jpg', 'png', 'webp'];
    public const VIDEO_HEIGHTS = ['1080', '720', '480', 'keep'];

    /** @var array<string, mixed>|null */
    private ?array $values = null;

    public function __construct(private readonly ExtensionConfiguration $extensionConfiguration) {}

    public function apiKey(): string
    {
        $fromEnvironment = self::environment(self::ENV_API_KEY);
        return $fromEnvironment !== '' ? $fromEnvironment : trim($this->string('apiKey'));
    }

    /**
     * Where the key comes from: 'environment', 'settings' or '' (none).
     */
    public function apiKeySource(): string
    {
        if (self::environment(self::ENV_API_KEY) !== '') {
            return 'environment';
        }
        return trim($this->string('apiKey')) !== '' ? 'settings' : '';
    }

    /**
     * The key as people may see it: its first 13 characters ("cvs_live_" and four more).
     */
    public function maskedApiKey(): string
    {
        $key = $this->apiKey();
        return $key === '' ? '' : substr($key, 0, 13) . '…';
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    /**
     * The API's address without a trailing slash. Plain HTTP only for this machine (a test stack),
     * so the key never crosses a network unencrypted.
     */
    public function apiUrl(): string
    {
        $url = self::environment(self::ENV_API_URL);
        if ($url === '') {
            $url = trim($this->string('apiUrl'));
        }
        if ($url === '' || !self::isAcceptableApiUrl($url)) {
            return self::DEFAULT_API_URL;
        }
        return rtrim($url, '/');
    }

    public static function isAcceptableApiUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'https') {
            return true;
        }
        return $scheme === 'http' && in_array(strtolower(trim($parts['host'], '[]')), ['localhost', '127.0.0.1', '::1'], true);
    }

    public function convertImagesOnUpload(): bool
    {
        return $this->bool('convertImagesOnUpload', true);
    }

    public function imageTarget(): string
    {
        $target = $this->string('imageTarget', 'jpg');
        return in_array($target, self::IMAGE_TARGETS, true) ? $target : 'jpg';
    }

    public function keepImageMetadata(): bool
    {
        return $this->bool('keepImageMetadata', false);
    }

    public function convertVideosOnUpload(): bool
    {
        return $this->bool('convertVideosOnUpload', false);
    }

    /**
     * The largest video height ('1080', '720', '480'), or '' to keep the video's own.
     */
    public function videoMaxHeight(): string
    {
        $height = $this->string('videoMaxHeight', '1080');
        if (!in_array($height, self::VIDEO_HEIGHTS, true)) {
            return '1080';
        }
        return $height === 'keep' ? '' : $height;
    }

    public function convertDocumentsOnUpload(): bool
    {
        return $this->bool('convertDocumentsOnUpload', false);
    }

    public function convertFrontendUploads(): bool
    {
        return $this->bool('convertFrontendUploads', false);
    }

    /**
     * A conversion that costs more credits than this waits for approval (the API's maxCredits).
     */
    public function maxCredits(): int
    {
        return max(0, min(100000, $this->int('maxCredits', 20)));
    }

    public function uploadWaitSeconds(): int
    {
        return max(5, min(120, $this->int('uploadWaitSeconds', 40)));
    }

    private static function environment(string $name): string
    {
        foreach ([getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        if ($this->values === null) {
            try {
                $values = $this->extensionConfiguration->get(self::EXTENSION_KEY);
            } catch (\Throwable) {
                $values = [];
            }
            $this->values = is_array($values) ? $values : [];
        }
        return $this->values;
    }

    private function string(string $name, string $default = ''): string
    {
        $value = $this->values()[$name] ?? $default;
        return is_scalar($value) ? (string)$value : $default;
    }

    private function bool(string $name, bool $default): bool
    {
        $value = $this->values()[$name] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function int(string $name, int $default): int
    {
        $value = $this->values()[$name] ?? null;
        return is_numeric($value) ? (int)$value : $default;
    }
}
