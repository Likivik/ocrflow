"""The worker's only channel to Nextcloud: this app's own OCS queue endpoints.

The worker is not an ExApp and holds no Nextcloud credentials for this: it
presents a shared secret over OCS. Everything it needs to know about a job comes
back in the claim response, so the worker can be killed between any two calls
without corrupting anything.

Two details cost an afternoon each if missed, so they are handled here once:

* every call needs ``OCS-APIRequest: true`` — without it OCS answers with the
  web UI's HTML and the JSON parse fails with a message that says nothing;
* OCS wraps payloads in ``<ocs><data>`` (or ``{"ocs": {"data": ...}}``), and an
  HTTP 200 can still carry a failure status. A body is only a success if
  ``ocs.meta.statuscode`` is 200 and ``ocs.data`` is present.
"""

from __future__ import annotations

import json
import logging
import time
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import requests

log = logging.getLogger(__name__)

SECRET_HEADER = "X-OcrFlow-Secret"
WORKER_HEADER = "X-OcrFlow-Worker"
# The claim token, minted by the app at claim time and required by every
# endpoint that acts on a claimed job. A missing or wrong token is a 409
# (`ClaimStale`), not an auth error: the shared secret stays the gate, the
# token scopes what the claim holder may touch.
CLAIM_HEADER = "X-OcrFlow-Claim"
# The registry row id from `register()`; ties a claim to a worker whose
# heartbeat the app can read.
WORKER_ID_HEADER = "X-OcrFlow-Worker-Id"
API_PATH = "/ocs/v2.php/apps/ocrflow/api/v1"


def _fact_params(
    engine: str | None,
    engine_api: str | None = None,
    engine_runtime_name: str | None = None,
    engine_runtime_version: str | None = None,
    engine_model: str | None = None,
) -> dict[str, str]:
    """Query params carrying the provenance facts of a write-back.

    The app settles the produced file with exactly these in the same request
    (verdict at birth). Absent facts are simply omitted.
    """
    params: dict[str, str] = {}
    if engine:
        params["engine"] = engine
    if engine_api:
        params["engine_api"] = engine_api
    if engine_runtime_name:
        params["engine_runtime_name"] = engine_runtime_name
    if engine_runtime_version:
        params["engine_runtime_version"] = engine_runtime_version
    if engine_model:
        params["engine_model"] = engine_model
    return params


class WorkerUnauthorized(RuntimeError):
    """The secret was rejected. Retrying cannot fix this; a human must."""


class QueueProtocolError(RuntimeError):
    """The server answered, but not with something we understand.

    Carries the HTTP status when there was one. The classifier decides retry
    from the status: a 422 ("this file is empty, it will never work") and a
    503 ("try later") both arrive here, and only one of them is work to redo.
    """

    def __init__(
        self,
        message: str,
        status_code: int | None = None,
        app_reason_code: str | None = None,
    ):
        super().__init__(message)
        self.status_code = status_code
        #: The app's own code for this answer, when it named one in the body.
        #: A 422 carrying `error_source_file_zero_bytes` is a fact about the
        #: source, not a malformed request, and the classifier must see it.
        self.app_reason_code = app_reason_code


class FileGone(QueueProtocolError):
    """The app says the file behind this job no longer exists.

    Distinct from a transport failure: retrying cannot help, the job should be
    closed with its reason recorded rather than burning attempts.
    """


class ClaimStale(QueueProtocolError):
    """The app answered 409: this claim reference is no longer ours.

    The claim was requeued or finished elsewhere (our worker died past the
    heartbeat budget, or a second instance took the job). Retrying cannot
    help — the work belongs to whoever holds the claim now — so the caller
    must stop work on this job and NOT report a failure: the report itself
    would be refused with the same 409.
    """


class BookingMismatch(QueueProtocolError):
    """The app refused the page count: this run is already booked for another.

    A 422 is not a transport failure and must not be retried as one: the
    stored row is the truth, and running the engine would spend pages the
    books do not know about.
    """


@dataclass(frozen=True)
class Booking:
    """The app's answer to ``POST /queue/{id}/book``."""

    job_id: int
    pages: int
    already: bool


@dataclass(frozen=True)
class Job:
    """One unit of work, exactly as the app describes it."""

    id: int
    path: str
    file_id: int | None
    etag: str | None
    size: int | None
    attempts: int
    # The engine the app stamped when it queued the job. Optional because an
    # older app build does not send it; None then means "decide as before"
    # (the worker's own env, and fail closed when that is unset too).
    engine: str | None = None
    # The claim token minted by the app at claim time: unforgeable proof this
    # job is ours. Held in memory for the duration of one job only — no
    # persistent state, because the token's whole point is that a restarted
    # worker must NOT be able to keep a claim it cannot finish.
    claim_token: str | None = None
    # The operator's "rescan anyway" bit. Set by the app when a settled row is
    # put back in the queue on purpose: the worker then returns before every
    # skip decision (born-digital, stamped by us, foreign text layer) and OCRs
    # the file regardless. False for every ordinary scan.
    force: bool = False

    @classmethod
    def from_api(cls, data: dict[str, Any]) -> Job:
        # Indexed, not `.get()`: a missing identity field must fail loudly. The
        # first version used `.get('file_id')` and silently returned None when
        # the app emitted `fileId` instead — the queue's uniqueness key, quietly
        # dropped.
        try:
            return cls(
                id=int(data["id"]),
                path=str(data["path"]),
                file_id=None if data["file_id"] is None else int(data["file_id"]),
                etag=None if data["etag"] is None else str(data["etag"]),
                size=None if data.get("size") is None else int(data["size"]),
                attempts=int(data.get("attempts") or 0),
                engine=None if data.get("engine") is None else str(data["engine"]),
                claim_token=None if data.get("claim_token") is None else str(data["claim_token"]),
                force=bool(data.get("force") or False),
            )
        except (KeyError, TypeError, ValueError) as exc:
            raise QueueProtocolError(f"claim returned a job we cannot read: {data!r}") from exc


class BudgetWait:
    """The day's page budget is spent. Sleep and claim again later.

    Not an error and not an empty queue: the work exists, the money does not
    (yet). A worker that treats this as "retry now" burns a request per loop
    tick all day; a worker that treats it as "give up" drops the day's rest.
    """


def _ocs_envelope(raw: bytes) -> dict[str, Any] | None:
    """Return the parsed OCS envelope for ``raw``, or ``None`` for real bytes."""
    try:
        body = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return None
    if isinstance(body, dict) and isinstance(body.get("ocs"), dict):
        return body
    return None


class QueueClient:
    def __init__(
        self,
        base_url: str,
        secret: str,
        worker_name: str = "worker",
        timeout: float = 30.0,
        session: requests.Session | None = None,
    ) -> None:
        if not secret:
            raise ValueError("worker secret is empty: the app would reject every call")
        self.base_url = base_url.rstrip("/")
        self.secret = secret
        self.worker_name = worker_name[:64]
        self.timeout = timeout
        self.session = session or requests.Session()
        # The registry row id from `register()`, sent on every claim so the
        # app can tie a claim to a worker whose heartbeat it can ask for.
        # None until registration succeeds; claims then carry no holder and
        # are recovered by the first reconcile tick.
        self.worker_id: int | None = None

    # -- worker plane ----------------------------------------------------

    def claim(self, skip_ids: list[int] | None = None) -> Job | BudgetWait | None:
        """Ask for one job.

        ``None`` means the queue is empty, not that we failed. ``BudgetWait``
        means the day's page budget is spent: the job was given back and the
        only right move is to sleep and ask again later.

        ``skip_ids`` are jobs this worker cannot afford today. The app leaves
        them queued and considers the next candidate; the list is bounded by
        the app's own claim-candidate window.
        """
        headers = {WORKER_ID_HEADER: str(self.worker_id)} if self.worker_id is not None else None
        data = {"skip_ids": ",".join(str(int(i)) for i in skip_ids)} if skip_ids else None
        response = self._post("queue/next", data=data, extra_headers=headers)
        if response.status_code == 204:
            return None
        payload = self._data(response)
        if isinstance(payload, dict) and payload.get("wait") == "budget":
            return BudgetWait()
        return Job.from_api(payload)

    def book(self, job_id: int, pages: int, claim: str | None = None) -> Booking | BudgetWait:
        """Reserve exactly ``pages`` against the job's run.

        The engine must not start until this succeeds. A 422 is the app saying
        the stored row already has another page count (:class:`BookingMismatch`);
        a 5xx is transport and is retried. Nothing else is accepted.
        """
        try:
            response = self._post_retrying(
                f"queue/{job_id}/book",
                data={"pages": int(pages)},
                claim=claim,
            )
        except ClaimStale as exc:
            # The app uses 409 for both "this claim is stale" and "this run
            # already has a closed spend row". Only the code separates them;
            # treating the second as a stale claim hides a money mismatch.
            if exc.app_reason_code == "error_worker_booking_mismatch":
                raise BookingMismatch(
                    f"job {job_id}: the app refused the booking",
                    status_code=409,
                    app_reason_code=exc.app_reason_code,
                ) from exc
            raise
        if response.status_code == 422:
            raise BookingMismatch(
                f"job {job_id}: the app refused the page count",
                status_code=422,
                app_reason_code=self._reason_code(response),
            )
        if response.status_code == 404 or response.status_code == 405:
            # An older app has no /book route. Running unbooked would spend
            # pages the books never see, so refuse rather than fall back.
            raise QueueProtocolError(
                f"job {job_id}: the app has no /book route; refusing to run unbooked",
                status_code=response.status_code,
            )
        payload = self._data(response)
        if isinstance(payload, dict) and payload.get("wait") == "budget":
            return BudgetWait()
        try:
            booked = int(payload["booked"])
            returned_id = int(payload["id"])
        except (KeyError, TypeError, ValueError) as exc:
            raise QueueProtocolError(
                f"book answered without an id/booked pair: {payload!r}"
            ) from exc
        if returned_id != int(job_id):
            raise QueueProtocolError(f"book answered for job {returned_id}, not {job_id}")
        if booked != int(pages):
            raise BookingMismatch(
                f"job {job_id}: asked to book {pages}, app stored {booked}",
                status_code=422,
                app_reason_code="error_worker_booking_mismatch",
            )
        return Booking(job_id=returned_id, pages=booked, already=bool(payload.get("already")))

    def register(self, version: str | None = None) -> int:
        """Register in the app's worker registry; answer our row id.

        Called once at startup; the id is what `heartbeat()` refreshes and
        what a claim points at. A restart is a new row — by design, since
        the old process is gone.
        """
        data = {"version": version} if version else {}
        response = self._post("worker/register", data=data)
        payload = self._data(response)
        if "id" not in payload:
            raise QueueProtocolError(f"worker registration answered without an id: {payload!r}")
        self.worker_id = int(payload["id"])
        return self.worker_id

    def slots(self) -> int | None:
        """How many slots the app wants, or ``None`` when it cannot say.

        Worker plane, read between jobs. A missing answer is not an error: an
        app older than this build has no such route, and a worker that cannot
        read the number keeps the pool it started with rather than dying.
        """
        try:
            response = self.session.get(
                f"{self.base_url}{API_PATH}/worker/slots",
                headers=self._headers(),
                timeout=self.timeout,
            )
        except requests.RequestException:
            return None
        if response.status_code != 200:
            return None
        try:
            payload = self._data(response)
        except Exception:
            return None
        raw = payload.get("slots")
        if raw is None:
            return None
        try:
            slots = int(raw)
        except (TypeError, ValueError):
            return None
        return slots if slots >= 1 else None

    def heartbeat(self) -> bool:
        """One beat: `last_seen_at` = now on our registry row.

        Returns False when the row is gone (pruned while we were down): the
        caller must register again. The heartbeat is the evidence the app's
        stale-claim recovery reads — a live worker never has a claim taken
        from under it, however long the job runs.
        """
        if self.worker_id is None:
            raise QueueProtocolError("heartbeat before register: no worker id")
        response = self._post(
            "worker/heartbeat",
            extra_headers={WORKER_ID_HEADER: str(self.worker_id)},
        )
        if response.status_code == 404:
            return False
        self._data(response)
        return True

    def result(self, job_id: int, claim: str | None = None, **fields: Any) -> None:
        """Report success. Only the keys the app documents are sent.

        ``claim`` is the token from the job's claim; the app refuses the
        result (409, :class:`ClaimStale`) without it — it is how "this job
        is mine" is proved.

        ``stage_events`` is the JSON list of per-stage events, as a string:
        the payload is a flat form body, and the app decodes it. It is
        dropped when it is ``None`` -- a worker that ran no stage says
        nothing rather than claiming an empty run.
        """
        payload = {k: v for k, v in fields.items() if v is not None}
        self._post_settling(f"queue/{job_id}/result", data=payload, claim=claim)

    def failure(
        self,
        job_id: int,
        error: str,
        reason: str | None = None,
        reason_code: str | None = None,
        retryable: bool | None = None,
        stage_events: str | None = None,
        claim: str | None = None,
    ) -> None:
        # ``reason_code`` is the app's vocabulary, not ours to invent: the app
        # records anything it does not know as ``unknown`` and decides retry
        # itself. ``retryable`` is a hint and is never obeyed.
        payload: dict[str, str] = {"error": error[:500], "reason": reason or ""}
        if reason_code is not None:
            payload["reason_code"] = reason_code
        if retryable is not None:
            payload["retryable"] = "1" if retryable else "0"
        if stage_events:
            # A JSON string, because this payload is typed as strings: the
            # stage events travel as one opaque blob the app decodes.
            payload["stage_events"] = stage_events
        self._post_settling(f"queue/{job_id}/failure", data=payload, claim=claim)

    def renew(self, job_id: int, claim: str | None = None) -> bool:
        """Extend the lease on a job we still hold.

        ``False`` means the claim is gone: recovery requeued it, or another
        worker settled it. The correct answer is to stop — a result reported
        under a dead claim is refused anyway.
        """
        try:
            response = self._post(f"queue/{job_id}/renew", claim=claim)
        except ClaimStale:
            return False
        return response.status_code == 200

    def release(
        self,
        job_id: int,
        claim: str | None = None,
        without_attempt: bool = False,
    ) -> bool:
        """Give the claim back without a verdict, when reporting failed.

        ``without_attempt`` is for a run the app refused for budget: no money
        left the box and the attempt must not be burned. The app refuses the
        flag when this run still holds a booking.
        """
        data = {"without_attempt": "1"} if without_attempt else None
        try:
            response = self._post(f"queue/{job_id}/release", data=data, claim=claim)
        except ClaimStale:
            return False
        return response.status_code == 200

    def _post_retrying(
        self,
        path: str,
        data: dict[str, Any] | None = None,
        claim: str | None = None,
    ) -> requests.Response:
        """POST a non-outcome request, retrying only transport answers.

        Used by ``/book``: a 5xx or a dropped connection says nothing about
        the run, and a retry is safe because the app's booking is idempotent
        for one ``(job, attempt)``. A 409 is the claim and must propagate.
        """
        delays = (0, 1, 4, 16)
        last: Exception | None = None
        for attempt, delay in enumerate(delays):
            if delay:
                time.sleep(delay)
            try:
                return self._post(path, data=data, claim=claim)
            except ClaimStale:
                raise
            except (QueueProtocolError, requests.RequestException) as exc:
                last = exc
                status = getattr(exc, "status_code", None)
                if status is not None and status < 500:
                    raise
                log.warning(
                    "book %s: attempt %d/%d failed: %s",
                    path,
                    attempt + 1,
                    len(delays),
                    exc,
                )
        raise QueueProtocolError(f"could not book {path} after {len(delays)} attempts: {last}")

    @staticmethod
    def _reason_code(response: requests.Response) -> str | None:
        try:
            body = response.json()
        except Exception:
            return None
        data = ((body.get("ocs") or {}).get("data") or {}) if isinstance(body, dict) else {}
        code = data.get("reason_code") if isinstance(data, dict) else None
        return str(code) if code else None

    def _post_settling(
        self,
        path: str,
        data: dict[str, Any] | None = None,
        claim: str | None = None,
    ) -> None:
        """POST an outcome, retrying the answers that are not about the outcome.

        A 5xx or a dropped connection says nothing about the job: the app was
        restarting, or the answer was lost on the way back. One attempt — what
        this used to do — turns that into a claim nobody ever reported, and on
        a real instance three rows sat claimed for eleven hours because of it.
        A 409 is the opposite: the claim is gone, so retrying is wrong and the
        caller must stop.
        """
        delays = (0, 1, 4, 16)
        last: Exception | None = None
        for attempt, delay in enumerate(delays):
            if delay:
                time.sleep(delay)
            try:
                self._post(path, data=data, claim=claim)
                return
            except ClaimStale:
                # Not a transport failure: the claim is gone. Retrying would
                # only repeat the refusal, and the caller must stop working.
                raise
            except (QueueProtocolError, requests.RequestException) as exc:
                last = exc
                log.warning(
                    "settle %s: attempt %d/%d failed: %s",
                    path,
                    attempt + 1,
                    len(delays),
                    exc,
                )
        raise QueueProtocolError(f"could not report {path} after {len(delays)} attempts: {last}")

    def fetch_file(self, job_id: int, dest: Path, claim: str | None = None) -> Path:
        """Download a job's bytes into ``dest``.

        This is what replaces the WebDAV download. The app opens the file as its
        owner and streams it back over this same shared-secret channel, so the
        worker needs no Nextcloud identity at all — and a container cannot read
        anything the queue did not hand it.

        ``claim`` is the job's claim token: since the token gate, the app
        answers 409 (:class:`ClaimStale`) to a secret holder that does not
        hold *this* job — reading any job's bytes by id is over.

        A 404 here is a real answer, not a transport error: the file was moved or
        deleted after it was queued, and the caller should close the job.
        """
        response = self.session.get(
            f"{self.base_url}{API_PATH}/queue/{job_id}/file",
            headers=self._headers(claim),
            timeout=self.timeout,
            stream=True,
        )
        if response.status_code in (401, 403):
            raise WorkerUnauthorized(
                f"the app rejected the worker secret ({response.status_code}) on the file endpoint"
            )
        if response.status_code == 404:
            raise FileGone(f"job {job_id}: the app reports the file no longer exists")
        if response.status_code == 422:
            # The app answers 422 with a JSON body naming the reason. Reading
            # that body as file bytes is what produced "the app streamed an
            # empty file" for a file that was simply 0 bytes on disk.
            code = ""
            try:
                ocs = response.json()
                code = str((ocs.get("ocs") or {}).get("data", {}).get("reason_code", ""))
            except Exception:
                pass
            raise QueueProtocolError(
                f"job {job_id}: the app refused the source" + (f" ({code})" if code else ""),
                status_code=422,
                app_reason_code=code or None,
            )
        if response.status_code == 409:
            raise ClaimStale(
                f"job {job_id}: the app refused the claim reference on the file endpoint",
                status_code=409,
            )
        if 400 <= response.status_code < 500:
            raise QueueProtocolError(
                f"job {job_id}: the app answered {response.status_code}",
                status_code=response.status_code,
            )
        if response.status_code >= 500:
            raise QueueProtocolError(
                f"server error {response.status_code} fetching job {job_id}",
                status_code=response.status_code,
            )
        if response.status_code != 200:
            raise QueueProtocolError(
                f"unexpected {response.status_code} fetching job {job_id}",
                status_code=response.status_code,
            )

        dest.parent.mkdir(parents=True, exist_ok=True)
        written = 0
        json_probe = bytearray()
        probing_json = True
        try:
            with open(dest, "wb") as handle:
                for chunk in response.iter_content(chunk_size=256 * 1024):
                    if not chunk:
                        continue
                    if probing_json:
                        if not json_probe:
                            probing_json = chunk.lstrip().startswith(b"{")
                        if probing_json:
                            json_probe.extend(chunk)
                            if len(json_probe) > 1024 * 1024:
                                # Not a small OCS envelope; treat it as bytes.
                                probing_json = False
                                handle.write(json_probe)
                                written += len(json_probe)
                                json_probe.clear()
                            continue
                    handle.write(chunk)
                    written += len(chunk)
                if probing_json and json_probe:
                    envelope = _ocs_envelope(bytes(json_probe))
                    if envelope is not None:
                        data = envelope["ocs"].get("data")
                        data = data if isinstance(data, dict) else {}
                        if data.get("already_settled"):
                            raise ClaimStale(
                                f"job {job_id}: the app answered 200 already_settled "
                                "on the file endpoint",
                                status_code=409,
                                app_reason_code="error_worker_job_reference_stale",
                            )
                        raise QueueProtocolError(
                            f"job {job_id}: the app returned an OCS JSON envelope "
                            "instead of file bytes",
                            status_code=200,
                        )
                    handle.write(json_probe)
                    written += len(json_probe)
        except (ClaimStale, QueueProtocolError):
            dest.unlink(missing_ok=True)
            raise
        if written == 0:
            # An empty body would be OCR'd as an empty document and reported as
            # success — worse than an error, because the file would be skipped
            # forever. Refuse it here.
            dest.unlink(missing_ok=True)
            raise QueueProtocolError(f"job {job_id}: the app streamed an empty file")
        return dest

    def put_file(
        self,
        job_id: int,
        source: Path,
        claim: str | None = None,
        engine: str | None = None,
        engine_api: str | None = None,
        engine_runtime_name: str | None = None,
        engine_runtime_version: str | None = None,
        engine_model: str | None = None,
        input_sha256: str | None = None,
        produced_at: str | None = None,
    ) -> dict[str, Any]:
        """Send the processed file back; the app stores it as the owner.

        The counterpart to :meth:`fetch_file`, and the reason the worker can hold
        no filesystem credentials at all — it never writes to Nextcloud direct.

        ``engine`` and the four runtime facts are what the app settles the
        produced file with in the same request; absent facts are omitted.

        ``input_sha256``/``produced_at`` are the stamp's identity facts: the
        ledger mirrors them so stamp and db cannot drift (the 001019
        lesson, applied to the fields the stamp gained at 0.5).
        """
        if not source.is_file():
            raise QueueProtocolError(f"result file {source} does not exist")
        params = _fact_params(
            engine,
            engine_api,
            engine_runtime_name,
            engine_runtime_version,
            engine_model,
        )
        if input_sha256:
            params["input_sha256"] = input_sha256
        if produced_at:
            params["produced_at"] = produced_at

        with open(source, "rb") as handle:
            response = self.session.put(
                f"{self.base_url}{API_PATH}/queue/{job_id}/file",
                params=params,
                data=handle,
                headers={**self._headers(claim), "Content-Type": "application/pdf"},
                timeout=self.timeout,
            )
        if response.status_code in (401, 403):
            raise WorkerUnauthorized(
                f"the app rejected the worker secret ({response.status_code}) storing job {job_id}"
            )
        if response.status_code == 404:
            raise FileGone(f"job {job_id}: the target file no longer exists")
        if response.status_code == 409:
            raise ClaimStale(
                f"job {job_id}: the app refused the claim reference while storing",
                status_code=409,
            )
        if response.status_code >= 500:
            raise QueueProtocolError(
                f"server error {response.status_code} storing job {job_id}",
                status_code=response.status_code,
                app_reason_code=self._reason_code(response),
            )
        return self._data(response)

    def result_file(
        self,
        job_id: int,
        source: Path,
        name: str | None = None,
        claim: str | None = None,
        engine: str | None = None,
        engine_api: str | None = None,
        engine_runtime_name: str | None = None,
        engine_runtime_version: str | None = None,
        engine_model: str | None = None,
        source_converted: str | None = None,
        source_path: str | None = None,
    ) -> dict[str, Any]:
        """Create a NEW file beside the job's file and return where it landed.

        The worker sends a *name* and bytes; the app chooses the directory from
        the job and applies its own collision rule. That asymmetry is deliberate:
        a caller holding only a shared secret must not be able to name a path.

        ``engine`` and the four runtime facts are what the app settles the
        produced file with in the same request. ``source_converted``/
        ``source_path`` move the image→PDF trash intent onto this request too:
        the app trashes the source right after it has written the produced
        file, under its write-time guard — not in the later ``result`` call.
        """
        if not source.is_file():
            raise QueueProtocolError(f"result file {source} does not exist")
        params = {} if name is None else {"name": name}
        params.update(
            _fact_params(
                engine,
                engine_api,
                engine_runtime_name,
                engine_runtime_version,
                engine_model,
            )
        )
        if source_converted:
            params["source_converted"] = source_converted
            if source_path:
                params["source_path"] = source_path
        with open(source, "rb") as handle:
            response = self.session.post(
                f"{self.base_url}{API_PATH}/queue/{job_id}/result-file",
                params=params,
                data=handle,
                headers={**self._headers(claim), "Content-Type": "application/pdf"},
                timeout=self.timeout,
            )
        if response.status_code in (401, 403):
            raise WorkerUnauthorized(
                f"the app rejected the worker secret ({response.status_code}) on job {job_id}"
            )
        if response.status_code == 404:
            raise FileGone(f"job {job_id}: the target folder no longer exists")
        if response.status_code == 409:
            raise ClaimStale(
                f"job {job_id}: the app refused the claim reference on result-file",
                status_code=409,
            )
        if response.status_code >= 500:
            raise QueueProtocolError(
                f"server error {response.status_code} storing job {job_id}",
                status_code=response.status_code,
                app_reason_code=self._reason_code(response),
            )
        return self._data(response)

    def _headers(self, claim: str | None = None) -> dict[str, str]:
        headers = {
            "OCS-APIRequest": "true",
            "Accept": "application/json",
            SECRET_HEADER: self.secret,
            WORKER_HEADER: self.worker_name,
        }
        if claim is not None:
            headers[CLAIM_HEADER] = claim
        return headers

    # -- plumbing --------------------------------------------------------

    def _post(
        self,
        path: str,
        data: dict[str, Any] | None = None,
        claim: str | None = None,
        extra_headers: dict[str, str] | None = None,
    ) -> requests.Response:
        headers = self._headers(claim)
        if extra_headers:
            headers.update(extra_headers)
        response = self.session.post(
            f"{self.base_url}{API_PATH}/{path}",
            data=data or {},
            headers=headers,
            timeout=self.timeout,
        )
        if response.status_code in (401, 403):
            raise WorkerUnauthorized(
                f"the app rejected the worker secret ({response.status_code}); "
                "rotate with `occ ocrflow:worker:secret` and update the worker, "
                "then reload php-fpm"
            )
        if response.status_code == 409:
            # The app names the code in the body; echo it so the log says why.
            body = ""
            try:
                ocs = response.json()
                body = str((ocs.get("ocs") or {}).get("data", {}).get("reason_code", ""))
            except Exception:
                pass
            raise ClaimStale(
                f"the app refused this claim reference on {path}" + (f" ({body})" if body else ""),
                status_code=409,
                app_reason_code=body or None,
            )
        if response.status_code >= 500:
            raise QueueProtocolError(
                f"server error {response.status_code} on {path}", status_code=response.status_code
            )
        return response

    @staticmethod
    def _data(response: requests.Response) -> dict[str, Any]:
        try:
            body = response.json()
        except json.JSONDecodeError as exc:
            raise QueueProtocolError(
                f"{response.request.method} {response.request.path_url} returned "
                f"{response.status_code} without JSON — is OCS-APIRequest being sent?"
            ) from exc

        ocs = body.get("ocs") if isinstance(body, dict) else None
        if not isinstance(ocs, dict):
            raise QueueProtocolError(f"not an OCS envelope: {str(body)[:200]}")
        meta = ocs.get("meta") or {}
        status = int(meta.get("statuscode") or response.status_code)
        if status != 200:
            raise QueueProtocolError(
                f"OCS refused {response.request.path_url}: {status} {meta.get('message')!r}"
            )
        data = ocs.get("data")
        if not isinstance(data, dict):
            raise QueueProtocolError(f"OCS envelope without data: {str(body)[:200]}")
        return data
