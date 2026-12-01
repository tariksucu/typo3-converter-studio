<?php

// The TYPO3 coding guidelines (typo3/coding-standards: PSR-12 and TYPO3's own rules).
$config = \TYPO3\CodingStandards\CsFixerConfig::create();
$config->getFinder()
    ->in(dirname(__DIR__))
    ->exclude(['.Build', 'var'])
    ->name('*.php');
$config->setCacheFile(dirname(__DIR__) . '/.Build/.php-cs-fixer.cache');
return $config;
