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
 * A call to converter.studio that did not work. The code is the API's own (notEnoughCredits,
 * invalidApiKey, unsupportedConversion…) or one of this extension's (network, notConfigured,
 * unexpectedResponse, downloadFailed, http_<status>); the message is plain English.
 */
final class ApiException extends \RuntimeException
{
    /**
     * Codes worth trying again later: converter.studio or the network was busy.
     */
    private const TRANSIENT = ['network', 'serverBusy', 'tooManyRequests', 'timeout'];

    /**
     * @param array<string, string|int|float> $params
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $httpStatus = 0,
        private readonly array $params = [],
    ) {
        parent::__construct($message, 1763800000);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * @return array<string, string|int|float>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    public function isTransient(): bool
    {
        return in_array($this->errorCode, self::TRANSIENT, true) || $this->httpStatus >= 500;
    }

    public static function notConfigured(): self
    {
        return new self('notConfigured', 'Add your converter.studio API key in the extension configuration first.');
    }
}
