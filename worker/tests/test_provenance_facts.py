"""ProvenanceFacts: one object feeds both the PDF stamp and the app payload.

The contract (plan 2026-12-17 provenance-stamp-v05): every field the ledger
carries that belongs in the stamp is a named field here; both serializers
consume this object and nothing else.
"""

from nc_ocr_flow.provenance import LayerOrigin, ProvenanceFacts, build_stamp_token, ocr_layer_origin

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


def test_layer_origin_carries_raw_source_and_mangled_token(tmp_path) -> None:
    """An UNKNOWN foreign layer keeps the raw producer beside the legacy token."""
    import pymupdf

    pdf = tmp_path / "foreign.pdf"
    raw = "Mystery Widget Press " + "Edition " * 11 + "Edition"
    doc = pymupdf.open()
    page = doc.new_page()
    pix = pymupdf.Pixmap(pymupdf.csRGB, pymupdf.IRect(0, 0, 10, 10), False)
    pix.clear_with(200)
    page.insert_image(page.rect, pixmap=pix)
    page.insert_text(
        (72, 72),
        "Invisible OCR text layer long enough to classify as foreign",
        render_mode=3,
    )
    doc.set_metadata({"producer": raw})
    doc.save(str(pdf))
    doc.close()

    origin = ocr_layer_origin(pdf)

    assert isinstance(origin, LayerOrigin)
    assert origin.origin == "suspected_foreign"
    # Raw producer: spaces intact and never truncated.
    assert origin.source == raw
    # Token keeps the legacy hyphenated/truncated form.
    assert origin.token == f"foreign/{raw.replace(' ', '-')[:80]}"
    assert len(origin.source) > 80
    assert " " in origin.source


def test_known_producer_resolves_to_stable_label(tmp_path) -> None:
    """A producer on the known list pins the label — variants collapse to one name."""
    import pymupdf

    doc = pymupdf.open()
    page = doc.new_page()
    pix = pymupdf.Pixmap(pymupdf.csRGB, pymupdf.IRect(0, 0, 10, 10), False)
    pix.clear_with(200)
    page.insert_image(page.rect, pixmap=pix)
    page.insert_text(
        (72, 72),
        "Invisible OCR text layer long enough to classify as foreign",
        render_mode=3,
    )
    # Producer is library noise; the app name rides in Creator.
    doc.set_metadata({"producer": "Haru Free PDF Library", "creator": "Genius Scan+"})
    pdf = tmp_path / "geniusscan.pdf"
    doc.save(str(pdf))
    doc.close()

    origin = ocr_layer_origin(pdf)

    assert isinstance(origin, LayerOrigin)
    assert origin.origin == "suspected_foreign"
    # Known label, stable across "Genius Scan"/"genius scan+"/"geniusscan".
    assert origin.source == "GeniusScan"
    assert origin.token == "foreign/GeniusScan"


def test_known_producers_file_loads_one_entry_per_line() -> None:
    """The list is a plain JSONL file shipped next to the module."""
    from nc_ocr_flow.provenance import KNOWN_PRODUCERS

    assert KNOWN_PRODUCERS, "the list is not empty"
    entries = dict(KNOWN_PRODUCERS)
    assert entries["genius scan"] == "GeniusScan"
    assert all(label and match for match, label in KNOWN_PRODUCERS)
