<?php

use ConverterStudio\ConverterStudio\Controller\ModuleController;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * Media > Converter Studio (File > Converter Studio before TYPO3 v14). Access to it also gives a
 * backend user the context menu's "Convert with Converter Studio…": grant it to the groups that
 * may spend the site's credits.
 */
return [
    'media_converterstudio' => [
        'parent' => (new Typo3Version())->getMajorVersion() >= 14 ? 'media' : 'file',
        'position' => ['after' => 'media_management'],
        'access' => 'user',
        'path' => '/module/media/converter-studio',
        'iconIdentifier' => 'converter-studio-module',
        // The account and the conversions belong to no folder: no folder tree beside it.
        'inheritNavigationComponentFromMainModule' => false,
        'labels' => [
            'title' => 'LLL:EXT:converter_studio/Resources/Private/Language/locallang_mod.xlf:title',
            'description' => 'LLL:EXT:converter_studio/Resources/Private/Language/locallang_mod.xlf:description',
            'shortDescription' => 'LLL:EXT:converter_studio/Resources/Private/Language/locallang_mod.xlf:shortDescription',
        ],
        'routes' => [
            '_default' => [
                'target' => ModuleController::class . '::handleRequest',
            ],
        ],
    ],
];
