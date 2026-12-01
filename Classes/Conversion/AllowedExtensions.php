<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Conversion;

use TYPO3\CMS\Core\Configuration\Features;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Whether this site stores files of an extension. New TYPO3 installations accept only the
 * extensions listed in textfile_ext, mediafile_ext and miscfile_ext
 * (security.system.enforceAllowedFileExtensions): a result TYPO3 would refuse is not offered.
 */
class AllowedExtensions
{
    public function __construct(private readonly Features $features) {}

    public function isAllowed(string $extension): bool
    {
        if (!$this->features->isFeatureEnabled('security.system.enforceAllowedFileExtensions')) {
            return true;
        }
        $lists = [];
        foreach (['textfile_ext', 'mediafile_ext', 'miscfile_ext'] as $setting) {
            $lists[] = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS'][$setting] ?? '');
        }
        $allowed = array_map(strtolower(...), GeneralUtility::trimExplode(',', implode(',', $lists), true));
        // A ".tar.gz" result is stored as such; TYPO3 looks at its last extension.
        $parts = explode('.', strtolower($extension));
        return in_array(end($parts), $allowed, true);
    }
}
