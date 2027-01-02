"""fetch_file: the endpoint that replaces the WebDAV download.

The worker holds no Nextcloud identity, so these cases are the whole transport
contract: the app either streams the bytes, or says the file is gone, or rejects
the secret. Anything else is a protocol failure and must not be silently turned
into an empty document.
"""

from __future__ import annotations

import json
from pathlib import Path

import pytest

from nc_ocr_flow.queue_client import (
    ClaimStale,
    FileGone,
    QueueClient,
    QueueProtocolError,
    WorkerUnauthorized,
)


class FakeResponse:
    def __init__(self, status_code: int, chunks: list[bytes] | None = None) -> None:
        self.status_code = status_code
        self._chunks = chunks or []

    def iter_content(self, chunk_size: int = 0):
        yield from self._chunks


class FakeResult:
    """A response that carries an OCS envelope, like the real PUT does."""

    def __init__(self, status_code: int, body: dict | None = None) -> None:
        self.status_code = status_code
        self._body = body or {}

    def json(self):
        return self._body


class FakeSession:
    def __init__(self, response) -> None:
        self._response = response
        self.calls: list[tuple[str, dict]] = []

    def get(self, url: str, **kwargs):
        self.calls.append((url, kwargs))
        return self._response

    def post(self, url: str, **kwargs):
        self.post_body = kwargs["data"].read()
        self.calls.append((url, kwargs))
        return self._response

    def put(self, url: str, **kwargs):
        # The client closes the file handle once the call returns, so snapshot the
        # body here — that is also what a real transport does with it.
        self.put_body = kwargs["data"].read()
        self.calls.append((url, kwargs))
        return self._response


def _client(session: FakeSession) -> QueueClient:
    return QueueClient(base_url="http://nc", secret="s3cret", worker_name="w1", session=session)


def test_streams_bytes_to_the_destination(tmp_path: Path) -> None:
    session = FakeSession(FakeResponse(200, [b"%PDF-1.7\n", b"rest of the file"]))
    dest = tmp_path / "sub" / "job-7.pdf"

    returned = _client(session).fetch_file(7, dest)

    assert returned == dest
    assert dest.read_bytes() == b"%PDF-1.7\nrest of the file"


def test_sends_the_secret_and_ocs_header(tmp_path: Path) -> None:
    session = FakeSession(FakeResponse(200, [b"x"]))

    _client(session).fetch_file(1, tmp_path / "f.pdf")

    url, kwargs = session.calls[0]
    assert url == "http://nc/ocs/v2.php/apps/ocrflow/api/v1/queue/1/file"
    headers = {k.lower(): v for k, v in kwargs["headers"].items()}
    assert headers["x-ocrflow-secret"] == "s3cret"
    assert headers["x-ocrflow-worker"] == "w1"
    assert headers["ocs-apirequest"] == "true"
    assert kwargs["stream"] is True


def test_missing_file_is_its_own_error(tmp_path: Path) -> None:
    # 404 means "moved or deleted since it was queued": retrying cannot help, so
    # it must be distinguishable from a broken server.
    with pytest.raises(FileGone):
        _client(FakeSession(FakeResponse(404))).fetch_file(3, tmp_path / "f.pdf")


def test_rejected_secret_is_not_a_retry(tmp_path: Path) -> None:
    with pytest.raises(WorkerUnauthorized):
        _client(FakeSession(FakeResponse(401))).fetch_file(3, tmp_path / "f.pdf")


@pytest.mark.parametrize("status", [500, 502, 418])
def test_unexpected_status_is_a_protocol_error(tmp_path: Path, status: int) -> None:
    with pytest.raises(QueueProtocolError):
        _client(FakeSession(FakeResponse(status))).fetch_file(3, tmp_path / "f.pdf")


def test_empty_body_is_refused_and_leaves_nothing_behind(tmp_path: Path) -> None:
    dest = tmp_path / "f.pdf"

    with pytest.raises(QueueProtocolError):
        _client(FakeSession(FakeResponse(200, []))).fetch_file(3, dest)

    assert not dest.exists()


def test_a_409_on_fetch_is_claim_stale_and_writes_nothing(tmp_path: Path) -> None:
    dest = tmp_path / "f.pdf"

    with pytest.raises(ClaimStale):
        _client(FakeSession(FakeResponse(409))).fetch_file(7, dest, claim="tok")

    assert not dest.exists()


def test_a_200_already_settled_envelope_is_not_written_as_file_bytes(tmp_path: Path) -> None:
    body = {
        "ocs": {
            "meta": {"statuscode": 200, "message": "OK"},
            "data": {"id": 7, "status": "done", "applied": False, "already_settled": True},
        }
    }
    raw = json.dumps(body).encode()
    dest = tmp_path / "job-7.pdf"

    with pytest.raises(ClaimStale):
        _client(FakeSession(FakeResponse(200, [raw]))).fetch_file(7, dest, claim="tok")

    assert not dest.exists(), "the JSON envelope must never land in the destination"


def test_a_200_ocs_envelope_is_refused_not_ocrd(tmp_path: Path) -> None:
    body = {"ocs": {"meta": {"statuscode": 200}, "data": {"id": 7}}}
    raw = json.dumps(body).encode()
    dest = tmp_path / "job-7.pdf"

    with pytest.raises(QueueProtocolError):
        _client(FakeSession(FakeResponse(200, [raw]))).fetch_file(7, dest, claim="tok")

    assert not dest.exists()


# --- put_file: the write side of the same channel ---------------------------


def _envelope(data: dict) -> dict:
    return {"ocs": {"meta": {"statuscode": 200, "message": "OK"}, "data": data}}


def test_put_file_streams_the_result(tmp_path: Path) -> None:
    result = tmp_path / "out.pdf"
    result.write_bytes(b"%PDF-1.7 processed")
    session = FakeSession(FakeResult(200, _envelope({"id": 5, "size": 19})))

    payload = _client(session).put_file(5, result)

    assert payload["id"] == 5
    url, kwargs = session.calls[0]
    assert url.endswith("/queue/5/file")
    assert kwargs["headers"]["Content-Type"] == "application/pdf"
    assert session.put_body == b"%PDF-1.7 processed"


def test_put_file_missing_local_result(tmp_path: Path) -> None:
    with pytest.raises(QueueProtocolError):
        _client(FakeSession(FakeResult(200, _envelope({})))).put_file(5, tmp_path / "nope.pdf")


def test_put_file_rejected_secret(tmp_path: Path) -> None:
    result = tmp_path / "out.pdf"
    result.write_bytes(b"x")

    with pytest.raises(WorkerUnauthorized):
        _client(FakeSession(FakeResult(401))).put_file(5, result)


def test_put_file_target_gone(tmp_path: Path) -> None:
    result = tmp_path / "out.pdf"
    result.write_bytes(b"x")

    with pytest.raises(FileGone):
        _client(FakeSession(FakeResult(404))).put_file(5, result)


# --- result_file: a NEW file beside the job's file --------------------------


def test_result_file_sends_a_name_never_a_path(tmp_path: Path) -> None:
    result = tmp_path / "scan.pdf"
    result.write_bytes(b"%PDF new")
    session = FakeSession(FakeResult(200, _envelope({"name": "scan (1).pdf"})))

    payload = _client(session).result_file(4, result, name="scan.pdf")

    assert payload["name"] == "scan (1).pdf"
    url, kwargs = session.calls[0]
    assert url.endswith("/queue/4/result-file")
    assert kwargs["params"] == {"name": "scan.pdf"}
    assert session.post_body == b"%PDF new"


def test_result_file_omits_the_name_when_not_given(tmp_path: Path) -> None:
    # No name means "the app decides", which is the safest default: the worker
    # has no path knowledge and should not imply any.
    result = tmp_path / "scan.pdf"
    result.write_bytes(b"x")
    session = FakeSession(FakeResult(200, _envelope({"name": "scan.pdf"})))

    _client(session).result_file(4, result)

    assert session.calls[0][1]["params"] == {}


def test_result_file_rejected_secret(tmp_path: Path) -> None:
    result = tmp_path / "scan.pdf"
    result.write_bytes(b"x")

    with pytest.raises(WorkerUnauthorized):
        _client(FakeSession(FakeResult(401))).result_file(4, result)


def test_result_file_folder_gone(tmp_path: Path) -> None:
    result = tmp_path / "scan.pdf"
    result.write_bytes(b"x")

    with pytest.raises(FileGone):
        _client(FakeSession(FakeResult(404))).result_file(4, result)


def test_put_file_keeps_the_apps_result_write_code(tmp_path: Path) -> None:
    result = tmp_path / "out.pdf"
    result.write_bytes(b"x")
    body = _envelope(
        {
            "message": "the result could not be saved",
            "reason_code": "error_result_write_failed",
        }
    )

    with pytest.raises(QueueProtocolError) as caught:
        _client(FakeSession(FakeResult(500, body))).put_file(5, result)

    assert caught.value.status_code == 500
    assert caught.value.app_reason_code == "error_result_write_failed"


def test_result_file_keeps_the_apps_result_write_code(tmp_path: Path) -> None:
    result = tmp_path / "scan.pdf"
    result.write_bytes(b"x")
    body = _envelope(
        {
            "message": "the result could not be saved",
            "reason_code": "error_result_write_failed",
        }
    )

    with pytest.raises(QueueProtocolError) as caught:
        _client(FakeSession(FakeResult(500, body))).result_file(4, result)

    assert caught.value.status_code == 500
    assert caught.value.app_reason_code == "error_result_write_failed"
