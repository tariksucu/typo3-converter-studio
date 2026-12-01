<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Conversion;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;

/**
 * What happens to an uploaded file, by its extension:
 *
 * - photos browsers cannot show (HEIC/HEIF, camera RAW) are stored as JPEG (or PNG/WebP) instead,
 *   converted while the upload waits ("replace");
 * - videos (MOV, AVI, MKV, WMV, FLV, 3GP) are stored as they are and converted to MP4 in the
 *   background; the MP4 then takes the video's place (same file record, so content that uses the
 *   video shows the MP4) and the original is kept next to it ("swap"). Most browsers play a MOV
 *   badly or not at all, so content should not keep pointing at it;
 * - Office and OpenDocument files get a PDF next to them ("sibling"), converted in the background.
 *   A link to a DOCX still works (it downloads), and a site may offer the editable file on purpose,
 *   so references keep the document.
 *
 * TYPO3 itself already makes WebP and AVIF variants of web images (imagefile_ext,
 * imageFileConversionFormats) with GraphicsMagick or ImageMagick, so this extension does not.
 */
class UploadRules
{
    public const IMAGES = ['heic', 'heif', 'cr2', 'nef', 'arw', 'dng'];
    public const VIDEOS = ['mov', 'qt', 'avi', 'mkv', 'wmv', 'flv', '3gp', '3g2'];
    public const DOCUMENTS = ['doc', 'docx', 'odt', 'rtf', 'ppt', 'pptx', 'odp', 'xls', 'xlsx', 'ods'];

    public function __construct(private readonly ExtensionSettings $settings) {}

    /**
     * The conversion for an uploaded file, or null to store it as it is.
     */
    public function forUpload(string $fileName): ?Rule
    {
        if (!$this->settings->isConfigured()) {
            return null;
        }
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (in_array($extension, self::IMAGES, true) && $this->settings->convertImagesOnUpload()) {
            return new Rule($this->settings->imageTarget(), Rule::REPLACE, $this->imageOptions());
        }
        if (in_array($extension, self::VIDEOS, true) && $this->settings->convertVideosOnUpload()) {
            return new Rule('mp4', Rule::SWAP, $this->videoOptions());
        }
        if (in_array($extension, self::DOCUMENTS, true) && $this->settings->convertDocumentsOnUpload()) {
            return new Rule('pdf', Rule::SIBLING, []);
        }
        return null;
    }

    /**
     * Options for a conversion to $target, from the settings (the API's defaults otherwise).
     *
     * @return array<string, mixed>
     */
    public function optionsFor(string $target): array
    {
        return match ($target) {
            'jpg', 'png', 'webp', 'avif', 'tiff' => $this->imageOptions(),
            'mp4', 'webm', 'mov' => $this->videoOptions(),
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function imageOptions(): array
    {
        // The API removes EXIF and the GPS location unless asked; the location is never kept here.
        return $this->settings->keepImageMetadata() ? ['keepMetadata' => true] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function videoOptions(): array
    {
        $height = $this->settings->videoMaxHeight();
        return $height === '' ? [] : ['height' => $height];
    }
}
