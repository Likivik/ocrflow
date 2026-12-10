<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Command;

use OCA\OcrFlow\Storage\Ledger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Clear a ledger error that a later successful job already disproved.
 *
 * This is separate from `ledger:check` on purpose: the audit stays read-only.
 * A dry run prints every candidate and writes nothing; `--apply` clears only
 * the exact row it printed, guarded by file id, status and old reason.
 *
 *   occ ocrflow:ledger:repair
 *   occ ocrflow:ledger:repair --file 19312 --apply
 */
class LedgerRepair extends Command
{
	public function __construct(
		private Ledger $ledger,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('ocrflow:ledger:repair')
			->setDescription('Clear a ledger error when the latest job is done with text')
			->addOption('file', null, InputOption::VALUE_REQUIRED, 'repair only this file id')
			->addOption('apply', null, InputOption::VALUE_NONE, 'write the repair (default: dry run)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$rawFile = $input->getOption('file');
		$fileId = $rawFile === null ? null : max(1, (int) $rawFile);
		$apply = (bool) $input->getOption('apply');
		$rows = $this->ledger->staleErrorCandidates($fileId);

		if ($rows === []) {
			$output->writeln('<info>ocrflow: no stale error found.</info>');
			return Command::SUCCESS;
		}

		foreach ($rows as $row) {
			$output->writeln(sprintf(
				'  file %d: ledger %s · job %d done, chars=%d · %s',
				$row['file_id'],
				$row['ledger_reason'],
				$row['job_id'],
				$row['chars'],
				$row['path'],
			));
		}

		if (!$apply) {
			$output->writeln(sprintf(
				'<comment>dry run: %d row(s); nothing was changed. Re-run with --apply to clear them.</comment>',
				count($rows),
			));
			return Command::SUCCESS;
		}

		$cleared = 0;
		foreach ($rows as $row) {
			$cleared += $this->ledger->clearStaleError($row['file_id'], $row['ledger_reason']);
		}
		$output->writeln(sprintf(
			'<info>cleared %d row(s); %d were changed by someone else and left alone.</info>',
			$cleared,
			count($rows) - $cleared,
		));

		return Command::SUCCESS;
	}
}
