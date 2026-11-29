"""
CulturaETS local OCR service.

Local inference only (PaddleOCR) — no hosted OCR API, no credentials/token.
Runs inside the private SaaS network (see ARCHITECTURE.md §8, SECURITY_PRIVACY.md).

Endpoints:
  GET  /health                 -> {"status":"ok","engine":"paddleocr", "model_loaded": bool}
  POST /ocr  (multipart 'file' | json {"image_base64": "..."} , optional 'lang')
             -> structured page result:
                {"engine":"paddleocr","pages":[
                    {"page":1,"text":"...","lines":[{"text":"...","confidence":0.97,"bbox":[[x,y],...]}]}
                ]}
"""
import base64
import io
import os

from flask import Flask, jsonify, request

app = Flask(__name__)

# Lazy, cached PaddleOCR engine (local inference). Never a hosted API.
_ENGINE = None
_LANG = os.environ.get("OCR_LANG", "it")


def get_engine():
    global _ENGINE
    if _ENGINE is None:
        from paddleocr import PaddleOCR  # local package; no network credentials
        _ENGINE = PaddleOCR(use_angle_cls=True, lang=_LANG, show_log=False)
    return _ENGINE


@app.get("/health")
def health():
    return jsonify({
        "status": "ok",
        "engine": "paddleocr",
        "model_loaded": _ENGINE is not None,
        "lang": _LANG,
    })


def _read_image_bytes():
    if "file" in request.files:
        return request.files["file"].read()
    data = request.get_json(silent=True) or {}
    if "image_base64" in data:
        return base64.b64decode(data["image_base64"])
    return None


def _run_ocr(image_bytes):
    """Run local OCR on one image, returning a structured page dict."""
    from PIL import Image
    import numpy as np

    image = Image.open(io.BytesIO(image_bytes)).convert("RGB")
    arr = np.array(image)
    raw = get_engine().ocr(arr, cls=True)

    lines = []
    texts = []
    for page in (raw or []):
        for entry in (page or []):
            bbox, (text, conf) = entry[0], entry[1]
            lines.append({"text": text, "confidence": float(conf), "bbox": bbox})
            texts.append(text)
    return {"page": 1, "text": "\n".join(texts), "lines": lines}


@app.post("/ocr")
def ocr():
    image_bytes = _read_image_bytes()
    if not image_bytes:
        return jsonify({"error": "no_image"}), 400
    try:
        page = _run_ocr(image_bytes)
    except Exception as exc:  # local failure, no external dependency
        return jsonify({"error": "ocr_failed", "detail": str(exc)}), 500
    return jsonify({"engine": "paddleocr", "pages": [page]})


if __name__ == "__main__":
    # Bind to the private container network only.
    app.run(host="0.0.0.0", port=int(os.environ.get("OCR_PORT", "8081")))
