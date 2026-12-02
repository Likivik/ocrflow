"""A queued run must be booked before the engine is allowed to spend."""

from __future__ import annotations

from pathlib import Path

import fitz
import pytest

from nc_ocr_flow import webhook_server
from nc_ocr_flow.pagecount import PageCountError


def _pdf(path: Path, pages: int) -> None:
    doc = fitz.open()
    for number in range(pages):
        page = doc.new_page()
        page.insert_text((72, 72), f"page {number + 1}")
    doc.save(path)
    doc.close()


def test_process_file_books_the_counted_pdf_before_the_engine(tmp_path, monkeypatch) -> None:
    calls: list[tuple[str, int]] = []

    def download(_nc_path: str, dest: Path, _job_id: int | None, claim: str | None = None) -> None:
        _pdf(Path(dest), 3)

    def book(path: Path) -> None:
        calls.append(("book", 0))
        assert Path(path).exists()

    def process_pdf(path: Path, engine: str | None = None):
        calls.append(("engine", 0))
        raise RuntimeError("stop here: booking order is the assertion")

    monkeypatch.setattr(webhook_server, "_transport_download", download)
    monkeypatch.setattr(webhook_server, "_needs_ocr_decision", lambda *a, **k: (True, None, None))
    monkeypatch.setattr(webhook_server, "process_pdf", process_pdf)

    with pytest.raises(RuntimeError, match="booking order"):
        webhook_server._process_file(
            "/u/files/three.pdf",
            1,
            job_id=7,
            claim_token="tok",
            book=book,
        )

    assert calls == [("book", 0), ("engine", 0)]


def test_process_file_refuses_a_queued_run_without_book(tmp_path, monkeypatch) -> None:
    def download(_nc_path: str, dest: Path, _job_id: int | None, claim: str | None = None) -> None:
        _pdf(Path(dest), 1)

    monkeypatch.setattr(webhook_server, "_transport_download", download)
    monkeypatch.setattr(webhook_server, "_needs_ocr_decision", lambda *a, **k: (True, None, None))

    with pytest.raises(RuntimeError, match="no booking callback"):
        webhook_server._process_file("/u/files/one.pdf", 1, job_id=7, claim_token="tok")


def test_an_unreadable_pdf_is_a_page_count_error_not_a_zero(tmp_path) -> None:
    path = tmp_path / "broken.pdf"
    path.write_bytes(b"%PDF-1.7\n" + b"\x00" * 64)

    with pytest.raises(PageCountError):
        from nc_ocr_flow.pagecount import count_pages

        count_pages(path)
