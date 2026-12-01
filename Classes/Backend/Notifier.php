<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Backend;

use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Tells the backend user what happened to an upload: a flash message, which the file list's
 * uploader shows as a notification (never as an error: the upload itself worked).
 */
class Notifier
{
    public const LLL = 'LLL:EXT:converter_studio/Resources/Private/Language/locallang.xlf:';

    public function __construct(
        private readonly FlashMessageService $flashMessageService,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * @param list<string|int> $arguments
     */
    public function success(string $label, array $arguments = []): void
    {
        $this->add($label, $arguments, ContextualFeedbackSeverity::OK);
    }

    /**
     * @param list<string|int> $arguments
     */
    public function info(string $label, array $arguments = []): void
    {
        $this->add($label, $arguments, ContextualFeedbackSeverity::INFO);
    }

    /**
     * @param list<string|int> $arguments
     */
    public function warning(string $label, array $arguments = []): void
    {
        $this->add($label, $arguments, ContextualFeedbackSeverity::WARNING);
    }

    /**
     * A label in the backend user's language, with sprintf() arguments.
     *
     * @param list<string|int> $arguments
     */
    public function label(string $key, array $arguments = []): string
    {
        $text = $this->languageService()->sL(self::LLL . $key);
        if ($text === '') {
            $text = $key;
        }
        return $arguments === [] ? $text : vsprintf($text, $arguments);
    }

    /**
     * @param list<string|int> $arguments
     */
    private function add(string $label, array $arguments, ContextualFeedbackSeverity $severity): void
    {
        if (!isset($GLOBALS['BE_USER']) || !is_object($GLOBALS['BE_USER'])) {
            return;
        }
        $message = new FlashMessage($this->label($label, $arguments), 'Converter Studio', $severity, true);
        $this->flashMessageService->getMessageQueueByIdentifier()->addMessage($message);
    }

    private function languageService(): LanguageService
    {
        $service = $GLOBALS['LANG'] ?? null;
        if ($service instanceof LanguageService) {
            return $service;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user !== null
            ? $this->languageServiceFactory->createFromUserPreferences($user)
            : $this->languageServiceFactory->create('default');
    }
}
