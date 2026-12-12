<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Command;

use OCA\OcrFlow\Service\RetryPolicy;
use OCA\OcrFlow\Storage\Ledger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prove the per-file ledger still says what the job rows say.
 *
 * The report reads the ledger, because a job row is a run and the ledger is the
 * file. That only holds while every settle path writes the ledger — and the way
 * to know one does not is to compare them.
 *
 *   occ ocrflow:ledger:check            # the first 500 disagreements
 *   occ ocrflow:ledger:check --limit 50
 *
 * Read-only: it prints disagreements and exits non-zero. It never repairs
 * anything, because a repair that guesses is how a ledger stops being evidence.
 */
class LedgerCheck extends Command
{
	public function __construct(
		private Ledger $ledger,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('ocrflow:ledger:check')
			->setDescription('Report files whose ledger row disagrees with their last settled job row')
			->addOption('limit', null, InputOption::VALUE_REQUIRED, 'how many disagreements to print', '500');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$limit = max(1, (int) $input->getOption('limit'));
		$report = $this->ledger->ledgerDrift($limit);
		$total = (int) $report['total'];
		$producedRelabel = (int) ($report['produced_relabel'] ?? 0);
		$drift = $report['rows'];

		// The attention header and the error card are one number only when
		// every error code the ledger holds is worklist-visible: needs_fix and
		// wait are actionable, redo lives in the worklist beside them. Any
		// other verdict is counted in the card and absent from the list the
		// header promises — two attention numbers, no explanation.
		$mismatch = [];
		$policy = new RetryPolicy();
		foreach ($this->ledger->errorCodesInLedger() as $code => $count) {
			$verdict = $policy->verdict((string) $code);
			if ($verdict !== RetryPolicy::VERDICT_NEEDS_FIX
				&& $verdict !== RetryPolicy::VERDICT_WAIT
				&& $verdict !== RetryPolicy::VERDICT_REDO) {
				$mismatch[] = ['code' => (string) $code, 'count' => (int) $count, 'verdict' => $verdict ?? '(unknown)'];
			}
		}

		if ($total === 0 && $mismatch === []) {
			$output->writeln(sprintf(
				'<info>ocrflow: drift=0; produced_relabel=%d. The ledger agrees with the job rows.</info>',
				$producedRelabel,
			));
			return Command::SUCCESS;
		}

		if ($total === 0) {
			$output->writeln(sprintf(
				'<info>ocrflow: drift=0; produced_relabel=%d.</info>',
				$producedRelabel,
			));
		} else {
			$output->writeln(sprintf(
				'<comment>drift=%d; produced_relabel=%d. %d file(s) where the ledger and the last settled job row disagree'
				. ($total > count($drift) ? ' (showing ' . count($drift) . ')' : '') . ':</comment>',
				$total,
				$producedRelabel,
				$total,
			));
			foreach ($drift as $row) {
				$output->writeln(sprintf(
					'  file %d: ledger %s (%s) · job %s (%s)',
					$row['file_id'],
					$row['ledger_status'],
					$row['ledger_reason'] ?? '-',
					$row['job_status'],
					$row['job_reason'] ?? '-',
				));
			}
		}

		if ($mismatch !== []) {
			foreach ($mismatch as $m) {
				$output->writeln(sprintf(
					'<comment>attention mismatch: %s (%d file(s)) has verdict %s — counted in the error block, absent from the worklist.</comment>',
					$m['code'],
					$m['count'],
					$m['verdict'],
				));
			}
		}

		$output->writeln('Nothing was changed. A disagreement means a settle path forgot the ledger.');

		return Command::FAILURE;
	}
}
