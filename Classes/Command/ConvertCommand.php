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
use ConverterStudio\ConverterStudio\Conversion\AllowedExtensions;
use ConverterStudio\ConverterStudio\Conversion\FormatCatalog;
use ConverterStudio\ConverterStudio\Conversion\Rule;
use ConverterStudio\ConverterStudio\Conversion\UploadRules;
use ConverterStudio\ConverterStudio\Job\Job;
use ConverterStudio\ConverterStudio\Job\JobRepository;
use ConverterStudio\ConverterStudio\Job\JobRunner;
use ConverterStudio\ConverterStudio\Job\ResultStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * Queues conversions of files already in a storage, for example every HEIC photo uploaded before
 * this extension was installed: converterstudio:convert 1:/user_upload/ --from=heic,heif --to=jpg --replace
 */
#[AsCommand(name: 'converterstudio:convert', description: 'Converts files already in a storage with Converter Studio (queued; uses credits).')]
final class ConvertCommand extends Command
{
    public function __construct(
        private readonly ResourceFactory $resourceFactory,
        private readonly FormatCatalog $formats,
        private readonly UploadRules $rules,
        private readonly JobRepository $repository,
        private readonly JobRunner $runner,
        private readonly ExtensionSettings $settings,
        private readonly AllowedExtensions $allowed,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::REQUIRED, 'A file or folder, as a combined identifier ("1:/user_upload/" or "1:/user_upload/photo.heic")')
            ->addOption('to', 't', InputOption::VALUE_REQUIRED, 'The format to convert to (jpg, png, webp, mp4, pdf…)')
            ->addOption('from', 'f', InputOption::VALUE_REQUIRED, 'Only files with these extensions, comma-separated (heic,heif)')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'Photos only: the result becomes the file itself (same uid, every reference keeps working). Otherwise a new file is added next to each original.')
            ->addOption('recursive', 'r', InputOption::VALUE_NONE, 'Include subfolders')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Queue at most this many files', '500')
            ->addOption('wait', 'w', InputOption::VALUE_NONE, 'Work on the queued conversions now, until they are done')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list what would be converted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->settings->isConfigured()) {
            $output->writeln('<error>Set a converter.studio API key first (extension configuration or CONVERTER_STUDIO_API_KEY).</error>');
            return Command::FAILURE;
        }
        Bootstrap::initializeBackendAuthentication();
        $to = strtolower(trim((string)$input->getOption('to')));
        if ($to === '') {
            $output->writeln('<error>Say which format to convert to with --to (for example --to=jpg).</error>');
            return Command::INVALID;
        }
        if (!$this->formats->isAvailable()) {
            $output->writeln('<error>The list of formats could not be loaded from converter.studio. Try again later.</error>');
            return Command::FAILURE;
        }
        if (!$this->allowed->isAllowed($this->formats->extensionFor($to))) {
            $output->writeln(sprintf('<error>This site does not accept .%s files (allowed file extensions: textfile_ext, mediafile_ext, miscfile_ext).</error>', $this->formats->extensionFor($to)));
            return Command::INVALID;
        }
        $replace = (bool)$input->getOption('replace');
        if ($replace && !$this->formats->isImage($to)) {
            $output->writeln('<error>--replace works for photos only (the target must be an image format).</error>');
            return Command::INVALID;
        }
        $from = array_filter(array_map(trim(...), explode(',', strtolower((string)$input->getOption('from')))));

        try {
            $target = $this->resourceFactory->retrieveFileOrFolderObject((string)$input->getArgument('target'));
        } catch (\Throwable) {
            $target = null;
        }
        if ($target instanceof File) {
            $files = [$target];
        } elseif ($target instanceof Folder) {
            $files = $target->getFiles(0, 0, Folder::FILTER_MODE_USE_OWN_AND_STORAGE_FILTERS, (bool)$input->getOption('recursive'));
        } else {
            $output->writeln('<error>No such file or folder. Use a combined identifier such as 1:/user_upload/.</error>');
            return Command::INVALID;
        }

        $limit = max(1, (int)$input->getOption('limit'));
        $dryRun = (bool)$input->getOption('dry-run');
        $queued = [];
        $skipped = 0;
        foreach ($files as $file) {
            if (count($queued) >= $limit) {
                break;
            }
            $extension = strtolower($file->getExtension());
            if (($from !== [] && !in_array($extension, $from, true)) || !$this->formats->canConvert($file->getName(), $to)) {
                continue;
            }
            if ($replace && (!$this->formats->isImage((string)($this->formats->formatOf($file->getName())['id'] ?? '')) || $file->getSize() > ResultStore::MAX_REPLACE_BYTES)) {
                $skipped++;
                continue;
            }
            if ($this->repository->findOpen($file->getUid(), $to) !== null) {
                $skipped++;
                continue;
            }
            $output->writeln(sprintf('%s %s → %s', $dryRun ? 'Would convert' : 'Queued', $file->getCombinedIdentifier(), $to));
            if ($dryRun) {
                $queued[] = 0;
                continue;
            }
            $job = Job::create(Job::TRIGGER_CLI, $replace ? Rule::REPLACE : Rule::SIBLING, $file->getName(), $to, $this->rules->optionsFor($to), $this->settings->maxCredits());
            $job->fileUid = $file->getUid();
            $queued[] = $this->repository->add($job)->uid;
        }
        $output->writeln(sprintf('%d file(s) %s, %d skipped (already queued, or not a photo for --replace).', count($queued), $dryRun ? 'would be queued' : 'queued', $skipped));

        if ($dryRun || $queued === [] || !$input->getOption('wait')) {
            if (!$dryRun && $queued !== []) {
                $output->writeln('Run converterstudio:work (or the scheduler task) to convert them.');
            }
            return Command::SUCCESS;
        }
        do {
            $summary = $this->runner->work(50.0, $queued);
            $left = count(array_filter($this->repository->findByUids($queued), static fn(Job $job): bool => $job->isActive()));
            $output->writeln(sprintf('%d done, %d failed, %d in progress.', $summary['done'], $summary['failed'], $left));
        } while ($left > 0 && $summary['worked'] > 0);
        foreach ($this->repository->findByUids($queued) as $job) {
            $line = sprintf('#%d %s → %s: %s', $job->uid, $job->fileName, $job->targetFormat, $job->status);
            if ($job->status === Job::FAILED || $job->status === Job::QUOTED) {
                $line .= ' (' . ($job->errorMessage !== '' ? $job->errorMessage : sprintf('costs %d credits, approve it in the Converter Studio module', $job->credits)) . ')';
            }
            $output->writeln($line);
        }
        return Command::SUCCESS;
    }
}
