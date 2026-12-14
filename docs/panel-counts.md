# Panel counts: one number, one meaning

**Status:** describes the panel after the 2026-12-10 count fix.

The mobile panel answers one question per row: **what happened to this file?**
Every number comes from the per-file ledger (`ocrflow_files`), filtered to the
caller's **live** files. Trash, deleted nodes, zero-byte files and unsupported
extensions are not part of any user-facing count.

## Scope: live files only

Live means the file is under the caller's `/files/` tree, is a processable type,
and is larger than zero bytes. The same scope is used by every count and by the
worklist, so a raw SQL total over the whole ledger is a diagnostic number, never
a target the panel must match.

## The counters

| id | label | what it counts | formula |
|---|---|---|---|
| `not_processed` | Not processed yet | live files with no job and no ledger row | disk total − settled − live queue |
| `queue` | In the queue | live files a worker has queued or claimed | `queued` + `claimed`, disjoint |
| `read` | PDF, OCRed by OcrFlow | OCR ran and produced text | `skip_ocred_by_ocrflow` + blank `done` |
| `no_text` | OCR found no text | OCR ran and found no text | `skip_ocred_by_ocrflow_found_nothing` |
| `produced` | Image-to-PDF, OCRed by OcrFlow | PDFs written from images, then read | `skip_produced_by_ocrflow` |
| `born_digital` | PDF, born digital | PDF already had a text layer | `skip_text_native` |
| `image` | Classified as image | the classifier says this is a photo | `skip_classifier_says_photo` |
| `error` | Can't read | the latest outcome is an error | every `error_*` code |

`read` means **OCR produced text**. `no_text` means **OCR ran and found none**.
They are separate blocks because they answer different questions. `produced`
means the PDF is ours and was read afterwards; the latest job is a skip because
the bytes did not change.

## Invariants

For one live snapshot:

```
sum(block counts) == total_live
attention == error block count
not_processed == never_processed + queue
attention + not_processed + processed == total_live
sum(views.how) == total_live
sum(views.source) == total_live
```

The worklist is the **actionable** job set: `needs_fix` plus `wait`, scoped to
the caller's `/uid/files/`. A `drop` row (for example a result for a job that no
longer exists) is not a live file the owner can act on; it is excluded from both
the live panel and the scoped worklist. No second attention query is added to the
panel.

## Audit

`occ ocrflow:ledger:check` compares each ledger row with the latest settled job.
A produced PDF is the one intended relabel: ledger `skip_produced_by_ocrflow`,
latest job `skip_ocred_by_ocrflow`. It prints `drift=N` and
`produced_relabel=M`; only `drift > 0` exits non-zero.

`occ ocrflow:ledger:repair` is the write path. It is a dry run by default and
only clears a ledger error when the ledger is `done`, its reason starts with
`error_`, and the latest job is `done` with text at the same settlement time.
