<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\EventListener;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\ContextMenu\ConvertItemProvider;
use TYPO3\CMS\Backend\Template\Components\ModifyButtonBarEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Page\PageRenderer;

/**
 * Loads a small script on the file list: after an upload that queued a conversion (a video's MP4,
 * a document's PDF), and while conversions are in progress, it works on them and says when they
 * are ready. Nothing is loaded for users without the module or without an API key.
 */
final class FileListWatcher
{
    private const FILE_LIST = 'media_management';

    private bool $loaded = false;

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly PageRenderer $pageRenderer,
    ) {}

    #[AsEventListener('converter-studio/file-list-watcher')]
    public function __invoke(ModifyButtonBarEvent $event): void
    {
        if ($this->loaded || !$this->settings->isConfigured()) {
            return;
        }
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $module = is_object($request) && method_exists($request, 'getAttribute') ? $request->getAttribute('module') : null;
        if (!is_object($module) || !method_exists($module, 'getIdentifier') || $module->getIdentifier() !== self::FILE_LIST) {
            return;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!is_object($user) || !$user->check('modules', ConvertItemProvider::MODULE)) {
            return;
        }
        $this->loaded = true;
        $this->pageRenderer->loadJavaScriptModule('@converter-studio/converter-studio/file-list.js');
        $this->pageRenderer->addInlineLanguageLabelFile('EXT:converter_studio/Resources/Private/Language/locallang.xlf', 'js.');
    }
}
