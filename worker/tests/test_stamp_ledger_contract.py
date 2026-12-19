"""The stamp↔ledger contract: one facts object, two consumers, no drift.

Stamp a real PDF from ProvenanceFacts, read the stamp back through the
production read paths, and assert every field equals the facts — the same
object the app payload serializes. This test is the guarantee that the
stamp and the ledger cannot drift apart again (the 001019 split never
reached the v0.4 stamp; this test exists so that never happens twice).
"""

import pymupdf

from nc_ocr_flow.provenance import ProvenanceFacts, parse_stamp_token
from nc_ocr_flow.stamp import build_xmp_packet, write_stamp
from nc_ocr_flow.webhook_server import _parse_xmp_stamp

FACTS = ProvenanceFacts(
    stamp_version="0.5",
    engine="google",
    engine_runtime_name="cloud.vision_v1",
    engine_runtime_version="3.15.0",
    engine_api="google.cloud.vision_v1",
    engine_model="",
    input_sha256="ab" * 32,
    produced_at="2026-12-17T02:10:00+03:00",
    langs="rus+eng",
    tesseract_pages="1-2",
    vlm_pages="2",
    vlm_failed="",
    l2="p2:printed:0.91",
    handwriting="",
)


def _pdf(tmp_path):
    doc = pymupdf.open()
    doc.new_page()
    doc.new_page()
    path = tmp_path / "scan.pdf"
    doc.save(str(path))
    doc.close()
    return path


def _stamp(tmp_path):
    path = _pdf(tmp_path)
    write_stamp(path, FACTS)
    return path


def test_every_fact_survives_the_pdf_round_trip(tmp_path) -> None:
    path = _stamp(tmp_path)
    doc = pymupdf.open(str(path))
    try:
        xml_xref = doc.xref_xml_metadata()
        assert xml_xref, "no XMP packet in the stamped PDF"
        stream = doc.xref_stream(xml_xref) or b""
    finally:
        doc.close()
    read_back = _parse_xmp_stamp(stream)
    assert read_back == FACTS.to_xmp_attrs(), "the stamp lost or reshaped a fact"


def test_the_identity_token_survives_and_names_the_engine(tmp_path) -> None:
    path = _stamp(tmp_path)
    doc = pymupdf.open(str(path))
    try:
        kw = (doc.metadata or {}).get("keywords") or ""
    finally:
        doc.close()
    token = parse_stamp_token(kw)
    assert token is not None
    assert token.engine == FACTS.engine
    assert token.stamp_version == FACTS.stamp_version


def test_both_serializers_emit_the_same_field_set() -> None:
    payload = FACTS.to_payload()
    packet = build_xmp_packet(FACTS)
    for name in (
        "engine",
        "engine_runtime_name",
        "engine_runtime_version",
        "engine_api",
        "engine_model",
        "input_sha256",
        "produced_at",
    ):
        assert f'ocrflow:{name}="{payload[name]}"' in packet, name


def test_the_ledger_payload_carries_the_stamp_identity_facts() -> None:
    # The app stores these verbatim on the ledger row (migration 001023:
    # stamp_input_sha256, stamp_produced_at). If the payload ever drops or
    # reshapes one, the stamp and the db drift — this test is the tripwire.
    payload = FACTS.to_payload()
    assert payload["input_sha256"] == FACTS.input_sha256
    assert payload["produced_at"] == FACTS.produced_at
    read_back = _parse_xmp_stamp(build_xmp_packet(FACTS))
    assert read_back["input_sha256"] == payload["input_sha256"]
    assert read_back["produced_at"] == payload["produced_at"]


def test_a_resave_that_keeps_xmp_still_reads_as_stamped(tmp_path) -> None:
    # WebDAV PUTs rewrite the standard metadata fields; the custom XMP
    # namespace must survive them. Simulate: read the packet, rewrite the
    # standard fields, put the packet back.
    path = _stamp(tmp_path)
    doc = pymupdf.open(str(path))
    xml = doc.get_xml_metadata()
    meta = dict(doc.metadata or {})
    meta["producer"] = "pikepdf 9.0.0"
    meta["keywords"] = ""
    doc.set_metadata(meta)
    doc.set_xml_metadata(xml)
    doc.saveIncr()
    doc.close()

    doc = pymupdf.open(str(path))
    try:
        xml_xref = doc.xref_xml_metadata()
        stream = doc.xref_stream(xml_xref) or b""
    finally:
        doc.close()
    assert _parse_xmp_stamp(stream).get("stamp") == FACTS.stamp_version
