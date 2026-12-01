<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Tests\Functional\Command;

use ConverterStudio\ConverterStudio\Command\ConvertCommand;
use ConverterStudio\ConverterStudio\Command\WorkCommand;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Tests\Functional\AbstractFunctionalTestCase;
use ConverterStudio\ConverterStudio\Tests\Support\FakeConverterStudio;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConvertCommandTest extends AbstractFunctionalTestCase
{
    #[Test]
    public function heicPhotosAlreadyInAFolderBecomeJpegsInPlace(): void
    {
        $this->fake->result = FakeConverterStudio::jpeg();
        $first = $this->addFile('a.heic', self::heic());
        $second = $this->addFile('b.HEIF', self::heic());
        $this->addFile('c.jpg', FakeConverterStudio::jpeg());
        $this->addFile('d.mov', self::mov());

        $tester = new CommandTester($this->get(ConvertCommand::class));
        $status = $tester->execute(['target' => '1:/', '--from' => 'heic,heif', '--to' => 'jpg', '--replace' => true, '--wait' => true]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertStringContainsString('2 file(s) queued', $tester->getDisplay());
        self::assertSame('a.jpg', $this->reload($first)->getName());
        self::assertSame('b.jpg', $this->reload($second)->getName());
        self::assertSame([Job::DONE, Job::DONE], array_map(static fn(Job $job): string => $job->status, $this->jobs()->findRecent()));
    }

    #[Test]
    public function aDryRunOnlyLists(): void
    {
        $this->addFile('a.heic', self::heic());
        $tester = new CommandTester($this->get(ConvertCommand::class));
        $tester->execute(['target' => '1:/', '--to' => 'jpg', '--dry-run' => true]);
        self::assertStringContainsString('Would convert 1:/a.heic → jpg', $tester->getDisplay());
        self::assertSame([], $this->jobs()->findRecent());
    }

    #[Test]
    public function replacingIsForPhotosOnly(): void
    {
        $this->addFile('d.mov', self::mov());
        $tester = new CommandTester($this->get(ConvertCommand::class));
        self::assertSame(Command::INVALID, $tester->execute(['target' => '1:/', '--to' => 'mp4', '--replace' => true]));
    }

    #[Test]
    public function theWorkerFinishesQueuedConversions(): void
    {
        $this->fake->result = self::mp4();
        $this->addFile('d.mov', self::mov());
        (new CommandTester($this->get(ConvertCommand::class)))->execute(['target' => '1:/d.mov', '--to' => 'mp4']);
        $tester = new CommandTester($this->get(WorkCommand::class));
        $tester->execute(['--seconds' => '20']);
        self::assertStringContainsString('1 done, 0 failed, 0 still in progress', $tester->getDisplay());
        self::assertFileExists($this->instancePath . '/fileadmin/d.mp4');
    }
}
