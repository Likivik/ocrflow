# Dealing with external OCRs

Decision record + goal for accepting externally-OCRed PDFs. Discussion from
2026-12-17; the parked research version lives in
[ocrflow#218](https://github.com/Likivik/ocrflow/issues/218).

## Context

GeniusScan writes its own OCR layer under the page image; OcrFlow classifies
such files as `skip_ocred_by_suspected_foreign` and parks them in **To
decide**. ~71 real files from `/Inbox/GeniusScan/`, identical age — one
upload batch. GeniusScan's layer quality is not trusted by the owner, but no
action taken yet.

## Decided: accept button (the cheap option)

**Goal.** A user looking at an externally-OCRed file in To decide can mark it
"external OCR, accepted by user" — one click per file, or select-all-shown
bulk. The file then counts in **Processed**, as an outcome facet row next to
"born digital" ("External OCR, accepted").

- Acceptance = **stamp the PDF** with a provenance token of the form
  `ocrflow/<ver>/external-accepted/...` — incremental update, so it survives
  renames and signature-field edits. A full re-save by another tool strips
  the stamp, and the file correctly re-enters triage.
- Plus the DB tracking already in place: ledger row → **settled** with reason
  `external_accepted_by_user`, revivable by rescan like other terminal rows.
- Bulk = select-all-shown only. Producer-group acceptance belongs to #218.
- The existing user-facing options stay: Retry (force re-OCR, per file or per
  shown page), Delete (file to trash), or leave alone — no "accept the
  existing layer" existed before this.

## Parked: quality triage (the hard option)

#218 — probe who produced the layer, how good the text is, how good the block
placement is, then let the user accept per producer group. Research
questions, not tickets; may not be worth it.

## Open threads

- No "retry all N" one-click in the UI: bulk is bounded by shown rows (paging).
- Judging foreign layer quality has no mechanism today: confidence TSV runs
  only on our own pipeline output; no geometry/block-placement check exists.
- Trilium is no longer used for repo notes — records live here.
- Provenance stamp v0.5 (plan `.hermes/plans/2026-12-17_013234-provenance-stamp-v05.md`):
  stamp and ledger now share one `ProvenanceFacts` object; the stamp's
  durable XMP carries the ledger's field names; the legacy `nc-ocr-flow`
  keyword, the old namespace, and the Subject free-text line are gone.
  The external-acceptance stamp inherits this schema for free.
