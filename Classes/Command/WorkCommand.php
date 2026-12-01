<?php

declare(strict_types=1);

/*
 * This file is part of the "converter_studio" extension for TYPO3 CMS.
 *
 * It is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License, either version 2 of the License, or any later version.
 */

namespace ConverterStudio\ConverterStudio\Command;

use ConverterStudio\ConverterStudio\Configuration\ExtensionSettings;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use ConverterStudio\ConverterStudio\Job\JobRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;

/**
 * Works on queued conversions for a while, then stops. Run it every minute or few: the
 * scheduler's "Execute console commands" task, or cron.
 */
#[AsCommand(name: 'converterstudio:work', description: 'Works on queued Converter Studio conversions (videos, documents, photos that took longer than an upload waits).')]
final class WorkCommand extends Command
{
    public function __construct(
        private readonly JobRunner $runner,
        private readonly JobRepository $repository,
        private readonly ExtensionSettings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('seconds', 's', InputOption::VALUE_REQUIRED, 'How long to work at most', '50');
        $this->setHelp('Uploads queued files to converter.studio in parts, waits for their conversions and stores the results. Each run stops after --seconds; the next one goes on where it stopped.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->settings->isConfigured()) {
            $output->writeln('<comment>No converter.studio API key is set (extension configuration or CONVERTER_STUDIO_API_KEY).</comment>');
            return Command::SUCCESS;
        }
        Bootstrap::initializeBackendAuthentication();
        $seconds = max(5, min(3600, (int)$input->getOption('seconds')));
        $summary = $this->runner->work((float)$seconds);
        $removed = $this->repository->deleteOld();
        $output->writeln(sprintf(
            'Worked on %d conversion(s): %d done, %d failed, %d still in progress.%s',
            $summary['worked'],
            $summary['done'],
            $summary['failed'],
            $summary['active'],
            $removed > 0 ? sprintf(' Removed %d finished job(s) older than 30 days.', $removed) : '',
        ));
        return Command::SUCCESS;
    }
}
