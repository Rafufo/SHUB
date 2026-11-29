# CulturaETS OCR service

Local OCR microservice using **PaddleOCR local inference**. No hosted OCR API, no tokens.
Runs on the private SaaS network (see ARCHITECTURE.md §8).

- `GET /health` — liveness + engine info.
- `POST /ocr` — multipart `file` or JSON `{"image_base64": "..."}` → structured page result
  `{"engine":"paddleocr","pages":[{"page":1,"text":"...","lines":[{"text","confidence","bbox"}]}]}`.

Run (container): `docker build -t culturets-ocr . && docker run -p 8081:8081 culturets-ocr`.
The CulturaETS app talks to it via `CtOcrProvider` (env `OCR_SERVICE_URL`, default private host).
