<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Conversion;

use ConverterStudio\ConverterStudio\Api\ApiClient;
use ConverterStudio\ConverterStudio\Api\ApiException;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * The formats converter.studio converts (GET /v1/formats), kept six hours in TYPO3's "hash" cache:
 * which format a file is (by its extension) and what it converts to.
 */
class FormatCatalog
{
    private const CACHE_ID = 'converterstudio_formats';
    private const LIFETIME = 21600;
    /** After a failed fetch, how long to wait before asking again. */
    private const RETRY_AFTER = 300;

    /** @var list<array{id: string, name: string, category: string, extensions: list<string>, to: list<string>}>|null */
    private ?array $formats = null;

    public function __construct(
        private readonly ApiClient $api,
        private readonly CacheManager $cacheManager,
    ) {}

    /**
     * The format of a file name, by its extension.
     *
     * @return array{id: string, name: string, category: string, extensions: list<string>, to: list<string>}|null
     */
    public function formatOf(string $fileName): ?array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($extension === '') {
            return null;
        }
        if (str_ends_with(strtolower($fileName), '.tar.gz')) {
            $extension = 'tar.gz';
        }
        foreach ($this->all() as $format) {
            if (in_array($extension, $format['extensions'], true)) {
                return $format;
            }
        }
        return null;
    }

    /**
     * @return array{id: string, name: string, category: string, extensions: list<string>, to: list<string>}|null
     */
    public function format(string $id): ?array
    {
        foreach ($this->all() as $format) {
            if ($format['id'] === $id) {
                return $format;
            }
        }
        return null;
    }

    /**
     * What a file converts to, most popular first: id, name and the file extension.
     *
     * @return list<array{id: string, name: string, extension: string, category: string}>
     */
    public function targetsFor(string $fileName): array
    {
        $source = $this->formatOf($fileName);
        if ($source === null) {
            return [];
        }
        $targets = [];
        foreach ($source['to'] as $id) {
            $format = $this->format($id);
            $targets[] = [
                'id' => $id,
                'name' => $format['name'] ?? strtoupper($id),
                'extension' => $this->extensionFor($id),
                'category' => $format['category'] ?? '',
            ];
        }
        return $targets;
    }

    public function canConvert(string $fileName, string $target): bool
    {
        $source = $this->formatOf($fileName);
        return $source !== null && in_array($target, $source['to'], true);
    }

    /**
     * The file extension of a format (its first one: "jpg", "tar.gz").
     */
    public function extensionFor(string $id): string
    {
        $format = $this->format($id);
        return $format['extensions'][0] ?? $id;
    }

    public function isImage(string $id): bool
    {
        return ($this->format($id)['category'] ?? '') === 'image';
    }

    /**
     * Whether the list could be had (from the cache or converter.studio).
     */
    public function isAvailable(): bool
    {
        return $this->all() !== [];
    }

    /**
     * @return list<array{id: string, name: string, category: string, extensions: list<string>, to: list<string>}>
     */
    private function all(): array
    {
        if ($this->formats !== null) {
            return $this->formats;
        }
        $cache = $this->cache();
        $cached = $cache?->get(self::CACHE_ID);
        if (is_array($cached) && isset($cached['formats']) && is_array($cached['formats'])) {
            return $this->formats = $cached['formats'];
        }
        try {
            $formats = $this->api->formats();
        } catch (ApiException) {
            $formats = [];
        }
        $cache?->set(self::CACHE_ID, ['formats' => $formats], [], $formats === [] ? self::RETRY_AFTER : self::LIFETIME);
        return $this->formats = $formats;
    }

    private function cache(): ?FrontendInterface
    {
        try {
            return $this->cacheManager->getCache('hash');
        } catch (\Throwable) {
            return null;
        }
    }
}
