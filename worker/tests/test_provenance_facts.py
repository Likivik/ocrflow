"""ProvenanceFacts: one object feeds both the PDF stamp and the app payload.

The contract (plan 2026-12-17 provenance-stamp-v05): every field the ledger
carries that belongs in the stamp is a named field here; both serializers
consume this object and nothing else.
"""

from nc_ocr_flow.provenance import ProvenanceFacts, build_stamp_token

FACTS = ProvenanceFacts(
    stamp_version="0.5",
    engine="google",
    engine_runtime_name="cloud.vision_v1",
    engine_runtime_version="3.15.0",
    engine_api="v1",
    engine_model="",
    input_sha256="ab" * 32,
    produced_at="2026-12-17T01:50:00+03:00",
    langs="rus+eng",
    tesseract_pages="",
    vlm_pages="",
    vlm_failed="",
    l2="",
    handwriting="",
)


def test_the_token_is_identity_only() -> None:
    assert build_stamp_token(FACTS) == "ocrflow/0.5/google"


def test_every_contract_field_is_present() -> None:
    attrs = FACTS.to_xmp_attrs()
    for name in (
        "stamp",
        "engine",
        "engine_runtime_name",
        "engine_runtime_version",
        "engine_api",
        "engine_model",
        "input_sha256",
        "produced_at",
        "langs",
        "tesseract_pages",
        "vlm_pages",
        "vlm_failed",
        "l2",
        "handwriting",
    ):
        assert name in attrs, name


def test_empty_optionals_are_empty_not_none() -> None:
    attrs = FACTS.to_xmp_attrs()
    assert attrs["engine_model"] == ""
    assert attrs["vlm_failed"] == ""


def test_page_ranges_pass_through_compact() -> None:
    facts = ProvenanceFacts(
        stamp_version="0.5",
        engine="tesseract",
        engine_runtime_name="cli",
        engine_runtime_version="5.3.0",
        engine_api="",
        engine_model="",
        input_sha256="cd" * 32,
        produced_at="2026-12-17T01:50:00+03:00",
        langs="rus+eng",
        tesseract_pages="1-2,5",
        vlm_pages="",
        vlm_failed="",
        l2="p5:combination:0.85,esc",
        handwriting="",
    )
    attrs = facts.to_xmp_attrs()
    assert attrs["tesseract_pages"] == "1-2,5"
    assert attrs["l2"] == "p5:combination:0.85,esc"


def test_ranges_are_capped() -> None:
    facts = ProvenanceFacts(
        stamp_version="0.5",
        engine="tesseract",
        engine_runtime_name="cli",
        engine_runtime_version="5.3.0",
        engine_api="",
        engine_model="",
        input_sha256="cd" * 32,
        produced_at="2026-12-17T01:50:00+03:00",
        langs="rus+eng",
        tesseract_pages=", ".join(f"p{i + 1}" for i in range(400)),
        vlm_pages="",
        vlm_failed="",
        l2="",
        handwriting="",
    )
    assert facts.to_xmp_attrs()["tesseract_pages"].endswith("truncated")


def test_the_app_payload_carries_the_same_fields() -> None:
    payload = FACTS.to_payload()
    assert payload["engine"] == "google"
    assert payload["engine_runtime_name"] == "cloud.vision_v1"
    assert payload["engine_runtime_version"] == "3.15.0"
    assert payload["engine_api"] == "v1"
    assert payload["engine_model"] == ""
    assert "input_sha256" in payload and "produced_at" in payload
