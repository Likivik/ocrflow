"""The worker's page counter: one number, or a typed refusal."""

from __future__ import annotations

import fitz
import pytest

from nc_ocr_flow.pagecount import PageCountError, count_pages


def _pdf(path, pages: int) -> None:
    doc = fitz.open()
    for number in range(pages):
        page = doc.new_page()
        page.insert_text((72, 72), f"page {number + 1}")
    doc.save(path)
    doc.close()


def test_pdf_page_count_is_read_from_the_page_tree(tmp_path) -> None:
    path = tmp_path / "three.pdf"
    _pdf(path, 3)

    assert count_pages(path) == 3


def test_multipage_tiff_counts_every_page(tmp_path) -> None:
    path = tmp_path / "multi.tiff"
    doc = fitz.open()
    for number in range(4):
        page = doc.new_page()
        page.insert_text((72, 72), f"page {number + 1}")
    doc.save(path)
    doc.close()

    assert count_pages(path) == 4


def test_a_file_that_cannot_be_opened_raises_page_count_error(tmp_path) -> None:
    path = tmp_path / "broken.pdf"
    path.write_bytes(b"not a pdf")

    with pytest.raises(PageCountError):
        count_pages(path)
