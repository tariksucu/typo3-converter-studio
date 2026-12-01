<?php

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

return [
    'converter-studio-module' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:converter_studio/Resources/Public/Icons/Extension.svg',
    ],
    'converter-studio-convert' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:converter_studio/Resources/Public/Icons/convert.svg',
    ],
];
