<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Conversion;

/**
 * One conversion to make: the target format, where the result goes, and the API's options.
 */
final readonly class Rule
{
    /** The result becomes the file itself (same uid, so every reference keeps working). */
    public const REPLACE = 'replace';
    /** The result is a new file next to the original, which stays as it is. */
    public const SIBLING = 'sibling';
    /**
     * The result takes the file's place (same uid, so every reference shows it) and the original is
     * kept as a new file next to it: uploaded videos. Converted in the background, never while the
     * upload waits.
     */
    public const SWAP = 'swap';

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $target,
        public string $mode,
        public array $options,
    ) {}
}
