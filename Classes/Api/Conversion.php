<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Api;

/**
 * A conversion as the API describes it (POST /v1/conversions, GET /v1/conversions/:id).
 */
final readonly class Conversion
{
    /** Statuses after which nothing changes any more. */
    private const FINAL = ['done', 'failed', 'expired', 'canceled'];

    public function __construct(
        public string $id,
        public string $status,
        public ?int $credits,
        public ?string $outputName,
        public ?int $outputSize,
        public ?string $downloadUrl,
        public ?string $errorCode,
        public ?string $errorMessage,
    ) {}

    /**
     * @param array<string, mixed> $body
     */
    public static function fromArray(array $body): self
    {
        $id = $body['id'] ?? null;
        $status = $body['status'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($status) || $status === '') {
            throw new ApiException('unexpectedResponse', 'converter.studio sent an answer this extension does not understand.');
        }
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        return new self(
            $id,
            $status,
            is_numeric($body['credits'] ?? null) ? (int)$body['credits'] : null,
            is_string($body['outputName'] ?? null) ? $body['outputName'] : null,
            is_numeric($body['outputSize'] ?? null) ? (int)$body['outputSize'] : null,
            is_string($body['downloadUrl'] ?? null) ? $body['downloadUrl'] : null,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            is_string($error['message'] ?? null) ? $error['message'] : null,
        );
    }

    public function isDone(): bool
    {
        return $this->status === 'done' && $this->downloadUrl !== null;
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }

    /**
     * Waits for a go-ahead: it costs more than the credits allowed to go ahead on their own.
     */
    public function isQuoted(): bool
    {
        return $this->status === 'quoted';
    }
}
