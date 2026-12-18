"""The v0.5 stamp write path: ProvenanceFacts in, durable stamp out.

The stamp writer consumes ProvenanceFacts and nothing else: Keywords is an
identity token, XMP carries every fact, the Subject free-text line and the
legacy keyword are gone.
"""

import pymupdf

from nc_ocr_flow.provenance import ProvenanceFacts, parse_stamp_token
from nc_ocr_flow.stamp import build_xmp_packet, write_stamp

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
    tesseract_pages="1-2",
    vlm_pages="",
    vlm_failed="",
    l2="",
    handwriting="",
)


def _pdf(tmp_path):
    doc = pymupdf.open()
    doc.new_page()
    path = tmp_path / "scan.pdf"
    doc.save(path)
    doc.close()
    return path


def test_keywords_is_identity_token_only(tmp_path) -> None:
    path = _pdf(tmp_path)
    write_stamp(path, FACTS)
    doc = pymupdf.open(str(path))
    kw = doc.metadata.get("keywords") or ""
    doc.close()
    token = parse_stamp_token(kw)
    assert token is not None
    assert token.engine == "google"
    assert token.stamp_version == "0.5"
    assert "nc-ocr-flow" not in kw


def test_xmp_carries_every_fact_under_the_new_namespace(tmp_path) -> None:
    path = _pdf(tmp_path)
    write_stamp(path, FACTS)
    doc = pymupdf.open(str(path))
    xml = doc.get_xml_metadata()
    doc.close()
    assert "ocrflow/provenance/1.0" in xml
    for fragment in (
        'ocrflow:stamp="0.5"',
        'ocrflow:engine="google"',
        'ocrflow:engine_runtime_name="cloud.vision_v1"',
        'ocrflow:engine_runtime_version="3.15.0"',
        'ocrflow:engine_api="v1"',
        'ocrflow:input_sha256="' + "ab" * 32 + '"',
        'ocrflow:produced_at="2026-12-17T01:50:00+03:00"',
    ):
        assert fragment in xml, fragment


def test_the_packet_builder_is_facts_only() -> None:
    xml = build_xmp_packet(FACTS)
    assert "nc-ocr-flow" not in xml
    assert 'ocrflow:handwriting=""' in xml


def test_subject_line_is_gone(tmp_path) -> None:
    path = _pdf(tmp_path)
    write_stamp(path, FACTS)
    doc = pymupdf.open(str(path))
    subject = doc.metadata.get("subject") or ""
    doc.close()
    assert "stamp_version=" not in subject
    assert "input_sha256=" not in subject
