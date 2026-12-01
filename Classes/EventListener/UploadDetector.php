<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\EventListener;

use TYPO3\CMS\Core\Http\ApplicationType;

/**
 * Whether a file being added is a fresh upload of this request (PHP's temporary file), and from
 * where. Only uploads are converted when added: files added by code (imports, copies, this
 * extension's own results) are left as they are, and so is the caller's source file.
 */
class UploadDetector
{
    public function isHttpUpload(string $path): bool
    {
        return is_uploaded_file($path);
    }

    /**
     * Whether the current request is a backend one (an editor's upload).
     */
    public function isBackendRequest(): bool
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof \Psr\Http\Message\ServerRequestInterface || $request->getAttribute('applicationType') === null) {
            return false;
        }
        return ApplicationType::fromRequest($request)->isBackend();
    }

    /**
     * The backend user's uid, or 0.
     */
    public function backendUserId(): int
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return is_object($user) && isset($user->user['uid']) ? (int)$user->user['uid'] : 0;
    }

    /**
     * Seconds this request may still run (PHP's max_execution_time), or null for no limit.
     */
    public function secondsLeft(): ?float
    {
        $limit = (int)ini_get('max_execution_time');
        if ($limit <= 0) {
            return null;
        }
        $start = (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        return $limit - (microtime(true) - $start);
    }
}
