<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Support;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * converter.studio's REST API as the tests need it, answering TYPO3's HTTP client in place of the
 * network ($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']). It keeps uploads and conversions the
 * way the real API does and logs every request.
 */
final class FakeConverterStudio
{
    public const BASE = 'https://api.example.test/api';

    /** @var list<array{method: string, path: string, query: string, headers: array<string, string>, body: string}> */
    public array $requests = [];

    /** @var array<string, array{name: string, size: int, bytes: string}> */
    public array $uploads = [];

    /** @var array<string, array{to: string, credits: int, statuses: list<string>, confirmed: bool}> */
    public array $conversions = [];

    /**
     * What each new conversion goes through, one status a request (POST, then each GET); the last
     * one stays.
     *
     * @var list<string>
     */
    public array $statuses = ['done'];

    /** What a conversion costs. */
    public int $credits = 1;

    /** An error for POST /v1/conversions: [status, code, message]. */
    public ?array $conversionError = null;

    /** The converted file's bytes (null: a small real JPEG). */
    public ?string $result = null;

    /** Answer every request with this HTTP status instead (a broken server). */
    public ?int $outage = null;

    private int $next = 1;

    /**
     * A Guzzle middleware that never calls the network.
     */
    public function middleware(): callable
    {
        return fn(callable $handler): callable => fn(RequestInterface $request, array $options): PromiseInterface => Create::promiseFor($this->handle($request, $options));
    }

    public function install(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['verify'] ??= true;
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['converter-studio-fake'] = $this->middleware();
    }

    /**
     * @return list<array{method: string, path: string, query: string, headers: array<string, string>, body: string}>
     */
    public function requestsTo(string $method, string $pathPrefix): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn(array $request): bool => $request['method'] === $method && str_starts_with($request['path'], $pathPrefix),
        ));
    }

    public static function jpeg(int $width = 8, int $height = 6): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 255, 84, 24));
        ob_start();
        imagejpeg($image, null, 80);
        return (string)ob_get_clean();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function handle(RequestInterface $request, array $options): Response
    {
        $uri = $request->getUri();
        $path = (string)preg_replace('#^/api#', '', $uri->getPath());
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }
        $body = (string)$request->getBody();
        $this->requests[] = ['method' => $request->getMethod(), 'path' => $path, 'query' => $uri->getQuery(), 'headers' => $headers, 'body' => $body];
        if ($this->outage !== null) {
            return new Response($this->outage, [], 'Bad gateway');
        }
        if ($uri->getHost() !== 'api.example.test') {
            return self::error(404, 'notFound', 'Not found.');
        }

        $method = $request->getMethod();
        if ($method === 'GET' && $path === '/v1/formats') {
            return self::json(200, ['formats' => self::formats()]);
        }
        if ($method === 'GET' && $path === '/v1/account') {
            return $this->authorized($headers) ? self::json(200, ['email' => 'editor@example.test', 'plan' => 'pro', 'credits' => 99]) : self::error(401, 'invalidApiKey', 'This API key does not work.');
        }
        if ($method === 'POST' && $path === '/v1/uploads') {
            if (!$this->authorized($headers)) {
                return self::error(401, 'invalidApiKey', 'This API key does not work.');
            }
            $data = json_decode($body, true);
            $id = 'upload' . str_pad((string)$this->next++, 6, '0', STR_PAD_LEFT);
            $this->uploads[$id] = ['name' => (string)($data['fileName'] ?? ''), 'size' => (int)($data['size'] ?? 0), 'bytes' => ''];
            return self::json(201, ['id' => $id, 'uploadUrl' => 'https://somewhere.example.test/api/v1/uploads/' . $id . '?token=tok_' . $id, 'method' => 'PUT', 'partBytes' => 99614720]);
        }
        if ($method === 'PUT' && preg_match('#^/v1/uploads/([A-Za-z0-9_-]+)$#', $path, $match)) {
            $id = $match[1];
            parse_str($uri->getQuery(), $query);
            if (!isset($this->uploads[$id]) || ($query['token'] ?? '') !== 'tok_' . $id || isset($headers['authorization'])) {
                return self::error(404, 'notFound', 'Not found.');
            }
            $offset = (int)($headers['upload-offset'] ?? 0);
            $have = strlen($this->uploads[$id]['bytes']);
            if ($offset !== $have) {
                return self::error(409, 'invalidRequest', 'Wrong offset.', ['received' => $have]);
            }
            $this->uploads[$id]['bytes'] .= $body;
            $have = strlen($this->uploads[$id]['bytes']);
            if ($have >= $this->uploads[$id]['size']) {
                return self::json(200, ['id' => $id, 'status' => 'ready', 'file' => ['name' => $this->uploads[$id]['name'], 'size' => $have]]);
            }
            return self::json(200, ['id' => $id, 'status' => 'partial', 'received' => $have]);
        }
        if ($method === 'POST' && $path === '/v1/conversions') {
            if (!$this->authorized($headers)) {
                return self::error(401, 'invalidApiKey', 'This API key does not work.');
            }
            if ($this->conversionError !== null) {
                [$status, $code, $message] = $this->conversionError;
                return self::error($status, $code, $message);
            }
            $data = json_decode($body, true);
            $id = (string)($data['uploadId'] ?? '');
            if (!isset($this->uploads[$id]) || strlen($this->uploads[$id]['bytes']) < $this->uploads[$id]['size']) {
                return self::error(409, 'invalidRequest', 'Upload the file first.');
            }
            $statuses = $this->statuses;
            if ($this->credits > (int)($data['maxCredits'] ?? 20)) {
                $statuses = ['quoted'];
            }
            $this->conversions[$id] = ['to' => (string)$data['to'], 'credits' => $this->credits, 'statuses' => $statuses, 'confirmed' => false];
            return self::json(201, $this->view($id));
        }
        if ($method === 'GET' && preg_match('#^/v1/conversions/([A-Za-z0-9_-]+)$#', $path, $match)) {
            if (!$this->authorized($headers) || !isset($this->conversions[$match[1]])) {
                return self::error(404, 'notFound', 'Not found.');
            }
            if (count($this->conversions[$match[1]]['statuses']) > 1) {
                array_shift($this->conversions[$match[1]]['statuses']);
            }
            return self::json(200, $this->view($match[1]));
        }
        if ($method === 'POST' && preg_match('#^/v1/conversions/([A-Za-z0-9_-]+)/confirm$#', $path, $match)) {
            if (!$this->authorized($headers) || !isset($this->conversions[$match[1]])) {
                return self::error(404, 'notFound', 'Not found.');
            }
            $this->conversions[$match[1]]['statuses'] = ['processing', 'done'];
            $this->conversions[$match[1]]['confirmed'] = true;
            return self::json(200, $this->view($match[1]));
        }
        if ($method === 'GET' && preg_match('#^/jobs/([A-Za-z0-9_-]+)/download$#', $path, $match)) {
            parse_str($uri->getQuery(), $query);
            if (!isset($this->conversions[$match[1]]) || ($query['token'] ?? '') !== 'dl_' . $match[1] || isset($headers['authorization'])) {
                return new Response(404);
            }
            $bytes = $this->resultBytes();
            $response = new Response(200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string)strlen($bytes)], $bytes);
            if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
                $options['on_headers']($response);
            }
            if (isset($options['sink']) && is_string($options['sink'])) {
                file_put_contents($options['sink'], $bytes);
            }
            return $response;
        }
        return self::error(404, 'notFound', 'Not found.');
    }

    /**
     * @return array<string, mixed>
     */
    private function view(string $id): array
    {
        $conversion = $this->conversions[$id];
        $status = $conversion['statuses'][0];
        $upload = $this->uploads[$id];
        $extension = $conversion['to'];
        $done = $status === 'done';
        return [
            'id' => $id,
            'status' => $status,
            'to' => $conversion['to'],
            'inputName' => $upload['name'],
            'credits' => $conversion['credits'],
            'outputName' => $done ? pathinfo($upload['name'], PATHINFO_FILENAME) . '.' . $extension : null,
            'outputSize' => $done ? strlen($this->resultBytes()) : null,
            'downloadUrl' => $done ? self::BASE . '/jobs/' . $id . '/download?token=dl_' . $id : null,
            'error' => $status === 'failed' ? ['code' => 'conversionFailed', 'message' => 'The file could not be converted.'] : null,
        ];
    }

    private function resultBytes(): string
    {
        return $this->result ?? self::jpeg();
    }

    /**
     * @param array<string, string> $headers
     */
    private function authorized(array $headers): bool
    {
        return preg_match('/^Bearer cvs_live_[A-Za-z0-9]{32}$/', $headers['authorization'] ?? '') === 1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function formats(): array
    {
        return [
            ['id' => 'heic', 'name' => 'HEIC', 'category' => 'image', 'extensions' => ['heic', 'heif'], 'to' => ['jpg', 'png', 'webp', 'pdf']],
            ['id' => 'jpg', 'name' => 'JPEG', 'category' => 'image', 'extensions' => ['jpg', 'jpeg'], 'to' => ['png', 'webp', 'pdf']],
            ['id' => 'png', 'name' => 'PNG', 'category' => 'image', 'extensions' => ['png'], 'to' => ['jpg', 'webp']],
            ['id' => 'webp', 'name' => 'WebP', 'category' => 'image', 'extensions' => ['webp'], 'to' => ['jpg', 'png']],
            ['id' => 'mov', 'name' => 'QuickTime', 'category' => 'video', 'extensions' => ['mov', 'qt'], 'to' => ['mp4', 'webm']],
            ['id' => 'mp4', 'name' => 'MP4', 'category' => 'video', 'extensions' => ['mp4', 'm4v'], 'to' => ['webm', 'mp3']],
            ['id' => 'docx', 'name' => 'Word', 'category' => 'document', 'extensions' => ['docx'], 'to' => ['pdf', 'txt']],
            ['id' => 'pdf', 'name' => 'PDF', 'category' => 'document', 'extensions' => ['pdf'], 'to' => ['jpg', 'docx']],
        ];
    }

    /**
     * @param array<string, int|string> $params
     */
    private static function error(int $status, string $code, string $message, array $params = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($params !== []) {
            $error['params'] = $params;
        }
        return self::json($status, ['error' => $error]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string)json_encode($body));
    }
}
