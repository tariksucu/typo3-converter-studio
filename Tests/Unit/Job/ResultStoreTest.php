<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Job;

use ConverterStudio\ConverterStudio\Job\ResultStore;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ResultStoreTest extends UnitTestCase
{
    #[Test]
    public function aFileFieldTakesWhatItsAllowedAndDisallowedListsLetThrough(): void
    {
        // tt_content.assets ("common-media-types", as TYPO3 prepares it).
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => 'gif,jpg,mov,mp4,webm'], 'mp4'));
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => 'MOV, MP4'], 'mp4'));
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => ['mov', 'mp4']], 'mp4'));
        // No list: any file.
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'file'], 'mp4'));
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => ''], 'mp4'));
        // A field for MOV only, or one that rules MP4 out.
        self::assertFalse(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => 'mov,avi'], 'mp4'));
        self::assertFalse(ResultStore::fieldAccepts(['type' => 'file', 'disallowed' => 'mp4,webm'], 'mp4'));
        self::assertFalse(ResultStore::fieldAccepts(['type' => 'file', 'allowed' => 'mov,mp4', 'disallowed' => 'mp4'], 'mp4'));
        // Not a file field (unknown fields, older inline fields): nothing to check.
        self::assertTrue(ResultStore::fieldAccepts([], 'mp4'));
        self::assertTrue(ResultStore::fieldAccepts(['type' => 'group', 'allowed' => 'pages'], 'mp4'));
    }
}
