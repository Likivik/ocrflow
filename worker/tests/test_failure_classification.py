"""The classifier must never turn a terminal answer into retryable work."""

import pytest

from nc_ocr_flow.queue_client import FileGone, QueueProtocolError, WorkerUnauthorized
from nc_ocr_flow.runner import classify_failure
from nc_ocr_flow.stage_events import reason_code_for


@pytest.mark.parametrize(
    "status,expected",
    [
        (422, "app_4xx"),  # empty source: will never work
        (404, "app_4xx"),  # file gone
        (401, "credentials_missing"),
        (403, "credentials_missing"),
        (400, "app_4xx"),
        (429, "app_4xx"),
        (500, "app_5xx"),
        (503, "app_5xx"),
    ],
)
def test_status_outranks_text(status, expected):
    exc = QueueProtocolError(f"unexpected {status} fetching job 7", status_code=status)
    assert classify_failure(exc) == expected


def test_422_is_never_retryable():
    assert classify_failure(QueueProtocolError("unexpected 422", status_code=422)) != "app_5xx"


def test_no_status_stays_bounded_retryable():
    assert classify_failure(QueueProtocolError("claim returned a job we cannot read")) == "app_5xx"


def test_empty_stream_text_still_wins_without_status():
    exc = QueueProtocolError("job 7: the app streamed an empty file")
    assert classify_failure(exc) == "empty_stream"


def test_file_gone_is_not_a_transport_retry():
    """A file that is gone is not retried — and no longer borrows `app_4xx`.

    It read as `error_worker_request_malformed` ("the app refused the request
    as malformed") for a file the owner had deleted. The intent of this test
    never changed: no retry. It now says so with its own word.
    """
    assert classify_failure(FileGone("job 7: no longer exists")) == "file_gone"


def test_app_result_write_code_wins_over_5xx():
    """A labelled result-write failure is permanent, not an app 5xx retry.

    The app answers 500 because the write is a server-side refusal; without
    the label the worker treats that as a transient app failure and retries
    the same bytes forever. The app's code is the precision.
    """
    exc = QueueProtocolError(
        "server error 500 storing job 7",
        status_code=500,
        app_reason_code="error_result_write_failed",
    )
    assert classify_failure(exc) == "error_result_write_failed"
    assert reason_code_for(classify_failure(exc)) == "error_result_write_failed"


def test_worker_secret_rejection_is_not_an_engine_credential_failure():
    """A rejected app secret is a deployment error, not an OCR-engine key.

    WorkerUnauthorized carries no HTTP status; without this branch it fell
    through to the text rules and lost the fact that the app said no.
    """
    exc = WorkerUnauthorized("the app rejected the worker secret")
    assert classify_failure(exc) == "error_worker_secret_rejected"
    assert reason_code_for(classify_failure(exc)) == "error_worker_secret_rejected"
