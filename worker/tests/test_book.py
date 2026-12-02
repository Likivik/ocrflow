"""The worker books the exact page count before the engine may run."""

from __future__ import annotations

import json

import requests

from nc_ocr_flow.queue_client import (
    Booking,
    BookingMismatch,
    ClaimStale,
    QueueClient,
)

BASE = "https://cloud.example"


class FakeResponse:
    def __init__(self, status_code: int, body: object = None) -> None:
        self.status_code = status_code
        self._body = body
        self.text = json.dumps(body)
        self.request = requests.Request("POST", f"{BASE}/ocs").prepare()

    def json(self) -> object:
        return self._body


class FakeSession:
    def __init__(self, *responses: FakeResponse) -> None:
        self._responses = list(responses)
        self.calls: list[dict[str, object]] = []

    def post(self, url: str, **kwargs: object) -> FakeResponse:
        self.calls.append({"url": url, **kwargs})
        return self._responses.pop(0)


def client(session: FakeSession) -> QueueClient:
    return QueueClient(BASE, "s3cret", worker_name="w", session=session)


def ocs(data: dict, status: int = 200) -> dict:
    return {"ocs": {"meta": {"statuscode": status}, "data": data}}


def test_book_returns_the_stored_page_count() -> None:
    session = FakeSession(FakeResponse(200, ocs({"id": 7, "booked": 8, "already": False})))

    booking = client(session).book(7, 8, claim="tok")

    assert booking == Booking(job_id=7, pages=8, already=False)
    assert session.calls[0]["data"] == {"pages": 8}
    assert session.calls[0]["headers"]["X-OcrFlow-Claim"] == "tok"


def test_a_422_is_a_booking_mismatch_not_a_protocol_error() -> None:
    session = FakeSession(
        FakeResponse(
            422,
            ocs(
                {
                    "message": "already booked for 8",
                    "reason_code": "error_worker_booking_mismatch",
                },
                422,
            ),
        )
    )

    try:
        client(session).book(7, 9, claim="tok")
    except BookingMismatch as exc:
        assert exc.status_code == 422
    else:
        raise AssertionError("a 422 must raise BookingMismatch")


def test_a_409_with_the_mismatch_code_is_a_booking_mismatch() -> None:
    session = FakeSession(
        FakeResponse(
            409,
            ocs(
                {
                    "message": "this run already has a closed spend row",
                    "reason_code": "error_worker_booking_mismatch",
                },
                409,
            ),
        )
    )

    try:
        client(session).book(7, 8, claim="tok")
    except BookingMismatch as exc:
        assert exc.status_code == 409
        assert exc.app_reason_code == "error_worker_booking_mismatch"
    else:
        raise AssertionError("a 409 naming a booking mismatch must not look like ClaimStale")


def test_a_bare_409_is_still_a_stale_claim() -> None:
    session = FakeSession(FakeResponse(409, ocs({"message": "stale"}, 409)))

    try:
        client(session).book(7, 8, claim="tok")
    except ClaimStale:
        pass
    else:
        raise AssertionError("a 409 without the mismatch code is a stale claim")


def test_a_500_then_200_is_retried() -> None:
    session = FakeSession(
        FakeResponse(500, None),
        FakeResponse(200, ocs({"id": 7, "booked": 8, "already": False})),
    )

    booking = client(session).book(7, 8, claim="tok")

    assert booking.pages == 8
    assert len(session.calls) == 2


def test_release_without_attempt_sends_the_flag() -> None:
    session = FakeSession(FakeResponse(200, ocs({"id": 7, "released": True})))

    assert client(session).release(7, claim="tok", without_attempt=True) is True
    assert session.calls[0]["data"] == {"without_attempt": "1"}
