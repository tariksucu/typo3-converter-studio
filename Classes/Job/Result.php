<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Job;

/**
 * A downloaded result: a temporary file, its file extension and its price.
 */
final readonly class Result
{
    public function __construct(
        public string $path,
        public string $extension,
        public int $credits,
    ) {}

    /**
     * The result's name for an original's name: "IMG_0042.HEIC" → "IMG_0042.jpg".
     */
    public function nameFor(string $originalName): string
    {
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        if (str_ends_with(strtolower($originalName), '.tar.gz')) {
            $base = substr($originalName, 0, -7);
        }
        return ($base !== '' ? $base : 'converted') . '.' . $this->extension;
    }

    public function discard(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
