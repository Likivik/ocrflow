"""The one page counter: the PDF the engine will read, or a typed refusal.

Counting is not an optimisation. A run's spend is booked before the engine
starts, and the whole document is the unit of work: a guessed count either
overbooks the day or lets a run spend past the cap. So the counter reads the
page tree of the file the engine is about to receive and refuses a file it
cannot open, rather than returning a plausible one.
"""

from __future__ import annotations

from pathlib import Path

import fitz


class PageCountError(RuntimeError):
    """This file's page count cannot be read; the engine must not run."""


def count_pages(path: Path | str) -> int:
    """Return the number of pages in ``path``.

    Raises :class:`PageCountError` for a file the PDF engine cannot open, or a
    document with no pages. Both are facts about the source that no retry can
    change, and both must reach the app as a non-retryable failure.
    """
    try:
        with fitz.open(str(path)) as document:
            pages = int(document.page_count)
    except Exception as exc:
        raise PageCountError(f"cannot read page tree: {path}") from exc

    if pages < 1:
        raise PageCountError(f"document has no pages: {path}")
    return pages
