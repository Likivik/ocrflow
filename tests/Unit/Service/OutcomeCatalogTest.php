<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Service;

use OCA\OcrFlow\Service\OutcomeCatalog;
use PHPUnit\Framework\TestCase;

/**
 * [unit] The one vocabulary: 38 codes, one sentence each, one label each.
 *
 * A row label is not a sentence. The panel prints these in a column next to a
 * count. The long text explains the code and belongs in a tooltip; the short
 * form is what a person reads while scanning six blocks on a phone. It
 * therefore has to be a label: capitalised, no full stop, no parentheses —
 * parentheses in that column mean "count", and a label that borrows them reads
 * as a number.
 *
 * Carries every assertion the old `VocabCopyTest` held against `RetryPolicy`.
 */
class OutcomeCatalogTest extends TestCase
{
	public function testEveryCodeHasAShortFormThatIsARowLabel(): void
	{
		$codes = OutcomeCatalog::codes();
		$this->assertCount(39, $codes, 'the vocabulary is the list this test promises over');

		foreach ($codes as $code) {
			$entry = OutcomeCatalog::entry($code);
			$this->assertIsArray($entry, "$code must resolve to an entry");

			$short = $entry['short'] ?? null;
			$this->assertIsString($short, "$code has no short form");
			$this->assertNotSame('', $short, "$code has an empty short form");
			$this->assertStringEndsNotWith('.', $short, "$code is a sentence, not a row");
			$this->assertSame(
				mb_strtoupper(mb_substr($short, 0, 1)),
				mb_substr($short, 0, 1),
				"$code must start with a capital",
			);
			$this->assertStringNotContainsString(
				'(',
				$short,
				"$code uses parentheses, which mean a count in this column",
			);
		}
	}

	public function testTheShortFormDoesNotReplaceTheSentence(): void
	{
		$entry = OutcomeCatalog::entry('error_file_broken');

		$this->assertSame('Damaged file', $entry['short']);
		$this->assertSame('This file is damaged and cannot be read.', $entry['text'], 'the tooltip text is untouched');
	}

	public function testAnUnknownCodeFallsBackToTheUnknownCodeEntry(): void
	{
		// `canonical()` maps anything it does not recognise onto
		// `error_worker_sent_unknown_code`, so a code from a newer worker still
		// renders a row instead of vanishing or fataling. Only a null code
		// yields null.
		$this->assertSame('Unknown worker code', OutcomeCatalog::entry('no_such_code')['short']);
		$this->assertNull(OutcomeCatalog::entry(null));
	}

	public function testForCarriesTheWordsAndTheBlock(): void
	{
		$row = OutcomeCatalog::for('error_file_broken');

		$this->assertSame('error_file_broken', $row['code']);
		$this->assertSame('needs_fix', $row['verdict']);
		$this->assertSame('Damaged file', $row['label']);
		$this->assertSame('This file is damaged and cannot be read.', $row['sentence']);
		$this->assertSame('error', $row['block']);
	}

	public function testAFileWithNoCodeIsReadNotError(): void
	{
		// No code means a `done` row: the file was read. Claiming "not
		// processed" for it would be a lie in the one place that must not lie.
		$this->assertSame('read', OutcomeCatalog::for(null)['block']);
	}

	public function testAProducedFileIsItsOwnVerdict(): void
	{
		$row = OutcomeCatalog::for('skip_produced_by_ocrflow');

		$this->assertSame('nothing_to_do', $row['verdict']);
		$this->assertSame('produced', $row['block']);
		$this->assertSame('Produced by OcrFlow', $row['label']);
		$this->assertSame('OcrFlow wrote this PDF from another file; it needs no OCR.', $row['sentence']);
	}

	public function testProvenanceLabelsEveryRecordedFact(): void
	{
		$this->assertSame(
			'Google · google.cloud.vision_v1 · google-cloud-vision 3.16.0',
			OutcomeCatalog::provenance('google', 'google.cloud.vision_v1', 'google-cloud-vision', '3.16.0', null),
		);
		$this->assertSame(
			'Google · google.cloud.vision_v1 · google-cloud-vision',
			OutcomeCatalog::provenance('google', 'google.cloud.vision_v1', 'google-cloud-vision', null, null),
			'an unrecorded version is omitted, not labelled',
		);
		$this->assertSame(
			'Tesseract · tesseract 5.3.4',
			OutcomeCatalog::provenance('tesseract', null, 'tesseract', '5.3.4', null),
		);
		$this->assertSame(
			'MiniMax · minimax-chat-completions · MiniMax-M3',
			OutcomeCatalog::provenance('minimax', 'minimax-chat-completions', null, null, 'MiniMax-M3'),
		);
		$this->assertSame('Google', OutcomeCatalog::provenance('google', null, null, null, null));
		$this->assertSame('Engine not recorded · 1.0', OutcomeCatalog::provenance(null, null, null, '1.0', null));
		$this->assertSame('Engine not recorded', OutcomeCatalog::provenance(null, null, null, null, null));
	}

	public function testProvenanceKeySeparatesEveryFact(): void
	{
		$full = OutcomeCatalog::provenanceKey('google', 'google.cloud.vision_v1', 'google-cloud-vision', '3.16.0', null);
		$one = OutcomeCatalog::provenanceKey('google', null, null, null, null);

		$this->assertSame("google\x1fgoogle.cloud.vision_v1\x1fgoogle-cloud-vision\x1f3.16.0\x1f", $full);
		$this->assertNotSame($full, $one);
		$this->assertNotSame(
			OutcomeCatalog::provenanceKey('minimax', null, null, null, 'MiniMax-M3'),
			OutcomeCatalog::provenanceKey('minimax', null, null, null, 'MiniMax-M2'),
			'the model is part of the identity',
		);
	}

	public function testTheReaderNameIsTheSameEverywhere(): void
	{
		$this->assertSame('MiniMax', OutcomeCatalog::reader('minimax'));
		$this->assertSame('Tesseract', OutcomeCatalog::reader('tesseract'));
		$this->assertSame('Engine not recorded', OutcomeCatalog::reader(null));
	}

	public function testThePanelReaderNameNamesTheProductAndTheModel(): void
	{
		$this->assertSame('Google Cloud Vision', OutcomeCatalog::readerName('google', null));
		$this->assertSame('MiniMax M3', OutcomeCatalog::readerName('minimax', 'MiniMax-M3'));
		$this->assertSame('MiniMax', OutcomeCatalog::readerName('minimax', null));
		$this->assertSame('Tesseract', OutcomeCatalog::readerName('tesseract', null));
		$this->assertSame('Engine not recorded', OutcomeCatalog::readerName(null, null));
	}
}
