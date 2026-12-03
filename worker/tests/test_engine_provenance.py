"""The five provenance facts, one meaning each.

Catches the old overload: a Google SDK version, a Tesseract CLI line, and a
MiniMax model name all landing in the same column.
"""

from nc_ocr_flow import webhook_server as ws


def test_google_names_the_api_and_sdk(monkeypatch):
    monkeypatch.setattr(
        ws,
        "_engine_api_version",
        lambda engine: ("google.cloud.vision_v1", "3.16.0"),
    )

    facts = ws._engine_provenance("google")

    assert facts == {
        "engine": "google",
        "engine_api": "google.cloud.vision_v1",
        "engine_runtime_name": "google-cloud-vision",
        "engine_runtime_version": "3.16.0",
        "engine_model": None,
    }


def test_tesseract_stores_the_bare_binary_version(monkeypatch):
    monkeypatch.setattr(
        ws,
        "_engine_api_version",
        lambda engine: ("ocrmypdf 16.0.0", "tesseract 5.5.4"),
    )

    facts = ws._engine_provenance("tesseract")

    assert facts["engine_api"] is None
    assert facts["engine_runtime_name"] == "tesseract"
    assert facts["engine_runtime_version"] == "5.5.4"
    assert facts["engine_model"] is None


def test_minimax_puts_the_model_in_the_model_field():
    facts = ws._engine_provenance("minimax")

    assert facts["engine_api"] == "minimax-chat-completions"
    assert facts["engine_runtime_name"] is None
    assert facts["engine_runtime_version"] is None
    assert facts["engine_model"] == "MiniMax-M3"


def test_minimax_puts_the_configured_model_in_the_model_field(monkeypatch):
    monkeypatch.setattr(ws, "MINIMAX_MODEL", "MiniMax-M2")

    facts = ws._engine_provenance("minimax")

    assert facts["engine_model"] == "MiniMax-M2"


def test_a_missing_runtime_version_is_null_not_unknown(monkeypatch):
    monkeypatch.setattr(
        ws,
        "_engine_api_version",
        lambda engine: ("google.cloud.vision_v1", "unknown"),
    )

    facts = ws._engine_provenance("google")

    assert facts["engine_runtime_version"] is None
    assert facts["engine_model"] is None


def test_engine_facts_keep_the_one_release_alias(monkeypatch):
    class _Result:
        engine_used = "google"

    monkeypatch.setattr(
        ws,
        "_engine_api_version",
        lambda engine: ("google.cloud.vision_v1", "3.16.0"),
    )

    facts = ws._engine_facts(_Result())

    assert facts["engine_runtime_version"] == "3.16.0"
    assert facts["engine_api"] == "google.cloud.vision_v1"
    assert facts["engine_runtime_name"] == "google-cloud-vision"
    assert facts["engine_model"] is None
    assert "engine_version" not in facts


def test_engine_facts_have_no_old_wire_alias_for_minimax():
    class _Result:
        engine_used = "minimax"

    facts = ws._engine_facts(_Result())

    assert facts["engine_model"] == "MiniMax-M3"
    assert facts["engine_runtime_version"] is None
    assert "engine_version" not in facts
