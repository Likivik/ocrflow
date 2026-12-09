<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Command;

use OCA\OcrFlow\Service\ProducedBackfill;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dry run by default, because the dangerous part is not the UPDATE — it is
 * believing the predicate picked the rows you think it picked.
 */
class BackfillProduced extends Command
{
	public function __construct(private ProducedBackfill $backfill)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('ocrflow:backfill:produced')
			->setDescription('Relabel historical image-to-PDF outputs as produced')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'report the counts and write nothing (default)')
			->addOption('execute', null, InputOption::VALUE_NONE, 'relabel the live candidates')
			->addOption('force', null, InputOption::VALUE_NONE, 'write even when the counts differ from 595 / 592');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$counts = $this->backfill->count();
		$matched = $counts['matched'];
		$live = $counts['live'];
		$dead = $counts['dead'];

		$output->writeln(sprintf(
			'produced backfill: %d candidates, %d live, %d dead',
			$matched,
			$live,
			$dead,
		));

		if ($live === 0) {
			$output->writeln('produced backfill: nothing to do');
			return Command::SUCCESS;
		}

		$force = (bool) $input->getOption('force');
		if (!$force && ($matched !== ProducedBackfill::MATCHED || $live !== ProducedBackfill::LIVE)) {
			$output->writeln(
				'produced backfill: refusing to write — counts differ from 595 / 592; use --force only after inspecting them',
			);
			return 2;
		}

		$execute = (bool) $input->getOption('execute') && !$input->getOption('dry-run');
		if (!$execute) {
			$output->writeln('produced backfill: dry run, nothing written');
			return Command::SUCCESS;
		}

		$written = $this->backfill->execute();
		$output->writeln(sprintf(
			'produced backfill: %d rows relabelled; %d dead skipped',
			$written,
			$dead,
		));

		return Command::SUCCESS;
	}
}
