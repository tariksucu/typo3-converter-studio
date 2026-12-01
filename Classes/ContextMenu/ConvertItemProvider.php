<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\ContextMenu;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Conversion\FormatCatalog;
use TYPO3\CMS\Backend\ContextMenu\ItemProviders\AbstractProvider;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * "Convert with Converter Studio…" in a file's context menu (file list, element browser), for
 * backend users with access to the Converter Studio module, on files converter.studio converts.
 */
class ConvertItemProvider extends AbstractProvider
{
    public const MODULE = 'media_converterstudio';

    /**
     * @var array<string, array<string, string>>
     */
    protected $itemsConfiguration = [
        'converterStudioConvert' => [
            'type' => 'item',
            'label' => 'LLL:EXT:converter_studio/Resources/Private/Language/locallang.xlf:contextMenu.convert',
            'iconIdentifier' => 'converter-studio-convert',
            'callbackAction' => 'convert',
        ],
    ];

    private ?File $file = null;

    public function __construct(
        private readonly ExtensionSettings $settings,
        private readonly FormatCatalog $formats,
        private readonly ResourceFactory $resourceFactory,
    ) {
        parent::__construct();
    }

    public function canHandle(): bool
    {
        return $this->table === 'sys_file';
    }

    /**
     * After the file list's own items, which it places itself in. TYPO3 keeps one provider per
     * priority, so an unusual number.
     */
    public function getPriority(): int
    {
        return 47;
    }

    public function addItems(array $items): array
    {
        $this->initialize();
        if (!$this->file instanceof File) {
            return $items;
        }
        $ours = $this->prepareItems($this->itemsConfiguration);
        if ($ours === []) {
            return $items;
        }
        // Before the first divider (after edit, rename, info…), or at the end.
        $position = array_search('divider', array_keys($items), true);
        if ($position === false) {
            return $items + $ours;
        }
        return array_slice($items, 0, $position, true) + $ours + array_slice($items, $position, null, true);
    }

    protected function initialize(): void
    {
        parent::initialize();
        try {
            $resource = $this->resourceFactory->retrieveFileOrFolderObject($this->identifier);
        } catch (\Throwable) {
            $resource = null;
        }
        $this->file = $resource instanceof File && !$resource->isMissing() ? $resource : null;
    }

    protected function canRender(string $itemName, string $type): bool
    {
        if (in_array($itemName, $this->disabledItems, true) || !$this->file instanceof File) {
            return false;
        }
        if (!$this->backendUser->check('modules', self::MODULE) || !$this->file->checkActionPermission('read')) {
            return false;
        }
        if (!$this->settings->isConfigured()) {
            return false;
        }
        // When the list of formats cannot be had, offer it anyway: the dialog says what went wrong.
        return !$this->formats->isAvailable() || $this->formats->targetsFor($this->file->getName()) !== [];
    }

    /**
     * @return array<string, string>
     */
    protected function getAdditionalAttributes(string $itemName): array
    {
        return [
            // The context menu adds ".js" itself.
            'data-callback-module' => '@converter-studio/converter-studio/context-menu',
            'data-file' => $this->file?->getCombinedIdentifier() ?? '',
        ];
    }
}
