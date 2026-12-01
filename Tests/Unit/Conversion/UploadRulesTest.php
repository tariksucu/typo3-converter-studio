<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Unit\Conversion;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Conversion\UploadRules;
use ConverterStudio\ConverterStudio\Job\Result;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UploadRulesTest extends UnitTestCase
{
    private const KEY = 'cvs_live_0123456789abcdefABCDEF0123456789';

    /**
     * @param array<string, mixed> $values
     */
    private function rules(array $values): UploadRules
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn($values);
        return new UploadRules(new ExtensionSettings($configuration));
    }

    #[Test]
    public function withoutAKeyNothingIsConverted(): void
    {
        self::assertNull($this->rules([])->forUpload('IMG_0042.HEIC'));
    }

    #[Test]
    public function photosBecomeJpegsInPlaceByDefault(): void
    {
        $rules = $this->rules(['apiKey' => self::KEY]);
        foreach (['IMG_0042.HEIC', 'a.heif', 'DSC_1.NEF', 'b.cr2', 'c.arw', 'd.dng'] as $name) {
            $rule = $rules->forUpload($name);
            self::assertNotNull($rule, $name);
            self::assertSame('jpg', $rule->target);
            self::assertSame(Rule::REPLACE, $rule->mode);
            self::assertSame([], $rule->options);
        }
        self::assertNull($rules->forUpload('photo.jpg'));
        self::assertNull($rules->forUpload('clip.mov'));
        self::assertNull($rules->forUpload('letter.docx'));
        self::assertNull($rules->forUpload('heic'));
    }

    #[Test]
    public function videosAreSwappedAndDocumentsGetCopiesWhenSwitchedOn(): void
    {
        $rules = $this->rules([
            'apiKey' => self::KEY,
            'convertVideosOnUpload' => '1',
            'videoMaxHeight' => '720',
            'convertDocumentsOnUpload' => '1',
            'imageTarget' => 'webp',
            'keepImageMetadata' => '1',
        ]);
        $video = $rules->forUpload('IMG_0001.MOV');
        self::assertNotNull($video);
        // The MP4 takes the video's place (content stops pointing at a MOV); the original is kept.
        self::assertSame(['mp4', Rule::SWAP, ['height' => '720']], [$video->target, $video->mode, $video->options]);
        $document = $rules->forUpload('offer.docx');
        self::assertNotNull($document);
        self::assertSame(['pdf', Rule::SIBLING], [$document->target, $document->mode]);
        $photo = $rules->forUpload('IMG_0042.HEIC');
        self::assertNotNull($photo);
        self::assertSame(['webp', ['keepMetadata' => true]], [$photo->target, $photo->options]);
        self::assertNull($rules->forUpload('clip.webm'));
    }

    #[Test]
    public function photosCanBeLeftAlone(): void
    {
        self::assertNull($this->rules(['apiKey' => self::KEY, 'convertImagesOnUpload' => '0'])->forUpload('IMG_0042.HEIC'));
    }

    #[Test]
    public function resultsAreNamedAfterTheOriginal(): void
    {
        self::assertSame('IMG_0042.jpg', (new Result('/tmp/x', 'jpg', 1))->nameFor('IMG_0042.HEIC'));
        self::assertSame('my.holiday.mp4', (new Result('/tmp/x', 'mp4', 1))->nameFor('my.holiday.mov'));
        self::assertSame('backup.zip', (new Result('/tmp/x', 'zip', 1))->nameFor('backup.tar.gz'));
        self::assertSame('converted.pdf', (new Result('/tmp/x', 'pdf', 1))->nameFor('.docx'));
    }
}
