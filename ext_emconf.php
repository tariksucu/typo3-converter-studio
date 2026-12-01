<?php

// Kept for TYPO3 v13 and the TER tools (tailor). TYPO3 v14 reads the same data from composer.json;
// keep both in sync.
$EM_CONF[$_EXTKEY] = [
    'title' => 'Converter Studio: HEIC to JPEG, video to MP4, file conversion',
    'description' => 'Converts HEIC and camera RAW photos to JPEG on upload, iPhone videos to MP4 and Office documents to PDF, and converts any file in the file list to one of 67 formats, through the Converter Studio API.',
    'category' => 'be',
    'state' => 'stable',
    'author' => 'Converter Studio',
    'author_email' => 'support@converter.studio',
    'author_company' => 'Converter Studio',
    'version' => '1.0.2',
    'constraints' => [
        'depends' => [
            'php' => '8.2.0-8.5.99',
            'typo3' => '13.4.0-14.4.99',
            'backend' => '13.4.0-14.4.99',
            'filelist' => '13.4.0-14.4.99',
            'fluid' => '13.4.0-14.4.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'scheduler' => '13.4.0-14.4.99',
        ],
    ],
];
