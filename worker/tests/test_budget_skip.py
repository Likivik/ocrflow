"""Budget skips are reads on the hot path; they must not rebuild the schema."""

from __future__ import annotations

from nc_ocr_flow import jobstore


def test_budget_helpers_do_not_call_init_on_every_poll(monkeypatch) -> None:
    jobstore.init()

    def boom() -> None:
        raise AssertionError("budget helpers must not re-run init")

    monkeypatch.setattr(jobstore, "init", boom)

    assert jobstore.budget_skip_ids() == []
    jobstore.add_budget_skip(41)
    assert jobstore.budget_skip_ids() == [41]
    jobstore.clear_budget_skips(41)
    assert jobstore.budget_skip_ids() == []


def test_init_is_a_noop_once_the_same_file_is_ready(monkeypatch) -> None:
    jobstore.init()

    def boom() -> None:
        raise AssertionError("init must not rebuild a ready, unchanged store")

    monkeypatch.setattr(jobstore, "_init_schema", boom)
    jobstore.init()
