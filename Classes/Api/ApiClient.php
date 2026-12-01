<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Api;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * The converter.studio REST API (https://converter.studio/developers), as this extension uses it:
 * upload slots filled in parts, conversions, their results, the account and the formats.
 *
 * Every call that spends credits carries the account's API key. Upload parts and result downloads
 * carry only the token in their own address (an Authorization header there would be read as the
 * token). Nothing about the site is sent except the files being converted and their names.
 */
class ApiClient
{
    /** The extension's version: ext_emconf.php's and composer.json's (a unit test holds them equal). */
    public const VERSION = '1.0.1';

    /** Names this extension on its API calls (converter.studio's statistics of its connectors). */
    public const CLIENT_HEADER = 'X-Converter-Studio-Client';

    /**
     * Bytes in one upload request. The API takes up to 95 MB a request, in order, with an
     * Upload-Offset header; smaller parts suit PHP's memory and slow uplinks.
     */
    public const PART_BYTES = 16777216;

    /** Seconds for an ordinary call and the longest a download may take. */
    private const TIMEOUT = 20;
    private const TRANSFER_TIMEOUT = 300;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly ExtensionSettings $settings,
    ) {}

    /**
     * The account of the API key: email, plan, credits, allowance, maxFileBytes…
     *
     * @return array<string, mixed>
     */
    public function account(int $timeout = self::TIMEOUT): array
    {
        return $this->json('GET', '/v1/account', null, $timeout);
    }

    /**
     * What the server converts right now (no key needed).
     *
     * @return list<array{id: string, name: string, category: string, extensions: list<string>, to: list<string>}>
     */
    public function formats(int $timeout = 10): array
    {
        $body = $this->json('GET', '/v1/formats', null, $timeout, false);
        $formats = [];
        foreach (is_array($body['formats'] ?? null) ? $body['formats'] : [] as $format) {
            if (!is_array($format) || !is_string($format['id'] ?? null)) {
                continue;
            }
            $formats[] = [
                'id' => $format['id'],
                'name' => is_string($format['name'] ?? null) ? $format['name'] : $format['id'],
                'category' => is_string($format['category'] ?? null) ? $format['category'] : '',
                'extensions' => array_values(array_filter((array)($format['extensions'] ?? []), is_string(...))),
                'to' => array_values(array_filter((array)($format['to'] ?? []), is_string(...))),
            ];
        }
        return $formats;
    }

    /**
     * Opens an upload slot for a file of $size bytes.
     *
     * @return array{id: string, query: string}
     */
    public function createUpload(string $fileName, int $size): array
    {
        $body = $this->json('POST', '/v1/uploads', ['fileName' => self::safeName($fileName), 'size' => $size]);
        $id = $body['id'] ?? null;
        $query = is_string($body['uploadUrl'] ?? null) ? parse_url($body['uploadUrl'], PHP_URL_QUERY) : null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) || !is_string($query) || $query === '') {
            throw new ApiException('unexpectedResponse', 'converter.studio sent an answer this extension does not understand.');
        }
        // The slot's own address carries its token. The base is ours: a test stack answers for
        // itself even when it calls itself something else.
        return ['id' => $id, 'query' => $query];
    }

    /**
     * Sends $length bytes of a local file from $offset. Returns how many bytes converter.studio has
     * now: more than $offset when the part arrived, or what it had before when a part was lost (the
     * caller goes on from there).
     */
    public function sendPart(string $uploadId, string $query, string $path, int $offset, int $length, int $timeout): int
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ApiException('fileMissing', 'The file could not be read on this server.');
        }
        $body = new LimitStream(new Stream($handle), $length, $offset);
        try {
            $response = $this->send('PUT', '/v1/uploads/' . rawurlencode($uploadId) . '?' . $query, [
                'headers' => [
                    'Content-Type' => 'application/octet-stream',
                    'Upload-Offset' => (string)$offset,
                ],
                'body' => $body,
                'timeout' => max(5, $timeout),
            ], false);
        } finally {
            $body->close();
        }
        $data = self::decode($response);
        $status = $response->getStatusCode();
        if ($status === 409 && is_numeric($data['error']['params']['received'] ?? null)) {
            return max(0, (int)$data['error']['params']['received']);
        }
        if ($status >= 400) {
            throw self::error($status, $data);
        }
        if (($data['status'] ?? null) === 'ready') {
            return is_numeric($data['file']['size'] ?? null) ? (int)$data['file']['size'] : $offset + $length;
        }
        if (is_numeric($data['received'] ?? null)) {
            return (int)$data['received'];
        }
        return $offset + $length;
    }

    /**
     * @param array<string, mixed> $options The API's conversion options (height, keepMetadata…)
     */
    public function startConversion(string $uploadId, string $to, array $options, int $maxCredits): Conversion
    {
        $body = ['uploadId' => $uploadId, 'to' => $to, 'maxCredits' => $maxCredits];
        if ($options !== []) {
            $body['options'] = $options;
        }
        return Conversion::fromArray($this->json('POST', '/v1/conversions', $body));
    }

    /**
     * A conversion's state, waiting up to $waitSeconds (at most 60) for it to settle.
     */
    public function conversion(string $id, int $waitSeconds = 0): Conversion
    {
        $wait = max(0, min(60, $waitSeconds));
        $path = '/v1/conversions/' . rawurlencode($id) . ($wait > 0 ? '?wait=' . $wait : '');
        return Conversion::fromArray($this->json('GET', $path, null, self::TIMEOUT + $wait));
    }

    /**
     * Goes ahead with a conversion that costs more than its credit limit.
     */
    public function confirm(string $id): Conversion
    {
        return Conversion::fromArray($this->json('POST', '/v1/conversions/' . rawurlencode($id) . '/confirm', []));
    }

    /**
     * Downloads a result to $targetPath. Only from the API's own address, without redirects, and
     * never more than $maxBytes.
     */
    public function download(string $url, string $targetPath, int $maxBytes, int $timeout = self::TRANSFER_TIMEOUT): int
    {
        if (!$this->isApiAddress($url)) {
            throw new ApiException('downloadFailed', 'converter.studio sent an unexpected download address.');
        }
        $tooLarge = static function (int $bytes) use ($maxBytes): void {
            if ($bytes > $maxBytes) {
                throw new \RuntimeException('The result is larger than expected.', 1763800001);
            }
        };
        try {
            $response = $this->requestFactory->request($url, 'GET', [
                'headers' => $this->headers(false),
                'http_errors' => false,
                'allow_redirects' => false,
                'connect_timeout' => 10,
                'timeout' => max(10, min(self::TRANSFER_TIMEOUT, $timeout)),
                'sink' => $targetPath,
                'on_headers' => static function (ResponseInterface $response) use ($tooLarge): void {
                    $length = $response->getHeaderLine('Content-Length');
                    if ($response->getStatusCode() === 200 && is_numeric($length)) {
                        $tooLarge((int)$length);
                    }
                },
                'progress' => static function ($total, $downloaded) use ($tooLarge): void {
                    $tooLarge((int)$downloaded);
                },
            ]);
        } catch (GuzzleException|\RuntimeException) {
            @unlink($targetPath);
            throw new ApiException('downloadFailed', 'The converted file could not be downloaded from converter.studio.');
        }
        if ($response->getStatusCode() !== 200) {
            @unlink($targetPath);
            $code = $response->getStatusCode() === 410 ? 'fileExpired' : 'downloadFailed';
            throw new ApiException($code, 'The converted file could not be downloaded from converter.studio.', $response->getStatusCode());
        }
        clearstatcache(true, $targetPath);
        $size = (int)@filesize($targetPath);
        if ($size === 0 || $size > $maxBytes) {
            @unlink($targetPath);
            throw new ApiException('downloadFailed', 'The converted file could not be downloaded from converter.studio.');
        }
        return $size;
    }

    /**
     * Whether an address is on the API's own scheme, host and port.
     */
    public function isApiAddress(string $url): bool
    {
        $api = parse_url($this->settings->apiUrl());
        $got = parse_url($url);
        if (!is_array($api) || !is_array($got) || isset($got['user']) || isset($got['pass'])) {
            return false;
        }
        foreach (['scheme', 'host', 'port'] as $part) {
            if (strtolower((string)($api[$part] ?? '')) !== strtolower((string)($got[$part] ?? ''))) {
                return false;
            }
        }
        return true;
    }

    /**
     * A JSON call; the decoded answer, or an ApiException with the API's error.
     *
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $data = null, int $timeout = self::TIMEOUT, bool $withKey = true): array
    {
        $options = ['timeout' => $timeout];
        if ($data !== null) {
            $options['body'] = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $options['headers'] = ['Content-Type' => 'application/json'];
        }
        $response = $this->send($method, $path, $options, $withKey);
        $body = self::decode($response);
        if ($response->getStatusCode() >= 400) {
            throw self::error($response->getStatusCode(), $body);
        }
        if ($body === []) {
            throw new ApiException('unexpectedResponse', 'converter.studio sent an answer this extension does not understand.', $response->getStatusCode());
        }
        return $body;
    }

    /**
     * @param array<string, mixed> $options Guzzle options
     */
    private function send(string $method, string $path, array $options, bool $withKey): ResponseInterface
    {
        $key = $this->settings->apiKey();
        if ($withKey && $key === '') {
            throw ApiException::notConfigured();
        }
        $options['headers'] = array_merge($this->headers($withKey), $options['headers'] ?? []);
        $options += [
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout' => 10,
        ];
        try {
            return $this->requestFactory->request($this->settings->apiUrl() . $path, $method, $options);
        } catch (GuzzleException) {
            // The exception's message may hold the request; the key must not reach a log.
            throw new ApiException('network', 'converter.studio could not be reached. Try again in a few minutes.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(bool $withKey): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'ConverterStudioTYPO3/' . self::VERSION . ' TYPO3/' . (new Typo3Version())->getBranch(),
        ];
        if ($withKey) {
            $headers['Authorization'] = 'Bearer ' . $this->settings->apiKey();
            $headers[self::CLIENT_HEADER] = 'typo3/' . self::VERSION;
        }
        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(ResponseInterface $response): array
    {
        try {
            $body = json_decode((string)$response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function error(int $status, array $body): ApiException
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = is_string($error['code'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $error['code'])
            ? $error['code']
            : 'http_' . $status;
        $message = is_string($error['message'] ?? null) && $error['message'] !== ''
            ? mb_substr($error['message'], 0, 500)
            : 'converter.studio answered with an error (HTTP ' . $status . ').';
        $params = [];
        foreach (is_array($error['params'] ?? null) ? $error['params'] : [] as $name => $value) {
            if (is_string($name) && is_scalar($value) && !is_bool($value)) {
                $params[$name] = $value;
            }
        }
        return new ApiException($code, $message, $status, $params);
    }

    /**
     * The file name the API sees: it reads the format from the extension.
     */
    private static function safeName(string $name): string
    {
        $name = trim(str_replace(["\0", '/', '\\'], '', $name));
        return mb_substr($name !== '' ? $name : 'file', -255);
    }
}
