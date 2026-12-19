"""The v0.5 stamp writer: ProvenanceFacts in, durable stamp out.

One writer for the whole stamp. The Keywords token is identity only
(`ocrflow/<stamp-version>/<engine>`); every provenance fact lives in the
durable XMP packet under the ocrflow provenance namespace — the layer
Nextcloud's storage rewrites never touch, chosen after the Producer-only
stamp silently no-opped in production (two files re-OCR'd 17+ times in a
day). The Subject free-text line is gone: its facts moved into XMP, its
one reader with them.
"""

from __future__ import annotations

from contextlib import suppress
from pathlib import Path
from xml.sax.saxutils import escape

from .pdfio import write_in_place
from .provenance import ProvenanceFacts, build_stamp_token

#: The durable-stamp namespace. New home — the old ``nc-ocr-flow`` URI is
#: gone with the alpha's no-compat rule; the read path accepts this and
#: nothing else.
STAMP_XMP_NS = "http://likivik.com/ocrflow/provenance/1.0/"

#: The XMP prefix, matching the namespace.
XMP_PREFIX = "ocrflow"


def build_xmp_packet(facts: ProvenanceFacts) -> str:
    """The XMP packet for ``facts`` — one attribute per contract field.

    Public so tests can construct the packet without a real PDF; the read
    path accepts anything ElementTree can parse, so tests may hand-build
    a minimal ``<rdf:Description>`` instead.
    """
    attrs = " ".join(
        f'{XMP_PREFIX}:{name}="{escape(value)}"' for name, value in facts.to_xmp_attrs().items()
    )
    return (
        '<?xml version="1.0" encoding="UTF-8"?>\n'
        '<x:xmpmeta xmlns:x="adobe:ns:meta/">\n'
        '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">\n'
        f'<rdf:Description xmlns:{XMP_PREFIX}="{STAMP_XMP_NS}" rdf:about="" {attrs}/>\n'
        "</rdf:RDF>\n"
        "</x:xmpmeta>\n"
    )


def write_stamp(pdf_path: Path, facts: ProvenanceFacts) -> None:
    """Stamp ``pdf_path`` in place from ``facts``: Keywords + XMP, saved.

    The Subject free-text line is not written — its facts are in XMP now.
    """
    import pymupdf

    doc = pymupdf.open(str(pdf_path))
    meta = dict(doc.metadata or {})
    meta["keywords"] = ", ".join(
        [
            "ocr",
            build_stamp_token(facts),
        ]
    )
    meta["subject"] = ""
    doc.set_metadata(meta)
    doc.set_xml_metadata(build_xmp_packet(facts))
    write_in_place(doc, pdf_path, garbage=0)
    doc.close()


def parse_xmp_stamp(stream_bytes: bytes | str) -> dict[str, str]:
    """Extract our stamp properties from an XMP packet.

    Returns ``{name: value}`` for every ``<prefix>:*`` attribute on the top
    ``rdf:Description``; empty dict for unparseable or foreign packets —
    never raises. The packet is attacker-controlled (it lives inside a PDF
    anyone can upload), so the parser is hardened: defusedxml when
    available, stdlib ElementTree with external entities disabled otherwise.
    """
    import logging
    import xml.etree.ElementTree as ET

    if isinstance(stream_bytes, bytes):
        try:
            text = stream_bytes.decode("utf-8", errors="replace")
        except Exception:
            return {}
    else:
        text = stream_bytes
    if not text:
        return {}
    try:
        try:
            import defusedxml.ElementTree as _defused

            root = _defused.fromstring(text)
        except ImportError:
            parser = ET.XMLParser()
            with suppress(Exception):
                parser.parser.SetParamEntityParsing(0)  # type: ignore[attr-defined]
            root = ET.fromstring(text, parser=parser)
    except ET.ParseError as exc:
        logging.getLogger(__name__).debug("XMP parse failed: %s", exc)
        return {}
    out: dict[str, str] = {}
    marker = f"{{{STAMP_XMP_NS}}}"
    for desc in root.iter():
        tag = desc.tag
        if not (tag == "Description" or tag.endswith("}Description")):
            continue
        for k, v in desc.attrib.items():
            if k.startswith(marker):
                out[k[len(marker) :]] = v
    return out
