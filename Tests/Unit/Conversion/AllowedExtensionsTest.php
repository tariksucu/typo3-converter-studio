<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Conversion;

use ConverterStudio\ConverterStudio\Conversion\AllowedExtensions;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\Features;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class AllowedExtensionsTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['textfile_ext'] = 'txt,csv';
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] = 'jpg,JPEG,png,mp4,pdf';
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['miscfile_ext'] = 'docx,zip,gz';
    }

    #[Test]
    public function everythingIsAcceptedUnlessTheSiteListsExtensions(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['features']['security.system.enforceAllowedFileExtensions'] = false;
        self::assertTrue((new AllowedExtensions(new Features()))->isAllowed('woff2'));
    }

    #[Test]
    public function onlyListedExtensionsWhenTheSiteListsThem(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['features']['security.system.enforceAllowedFileExtensions'] = true;
        $allowed = new AllowedExtensions(new Features());
        self::assertTrue($allowed->isAllowed('jpg'));
        self::assertTrue($allowed->isAllowed('jpeg'));
        self::assertTrue($allowed->isAllowed('PDF'));
        self::assertTrue($allowed->isAllowed('tar.gz'));
        self::assertFalse($allowed->isAllowed('woff2'));
        self::assertFalse($allowed->isAllowed('heic'));
    }
}
