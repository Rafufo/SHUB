---
description: Implements local document intelligence with PDF text extraction, local PaddleOCR and Ollama structured outputs. Use for document upload, OCR, AI extraction, facts, visure, statutes or other organization documents.
---

Read `AI_OCR_RUNTS.md`.

Never call cloud AI.

Order:
1. text-layer detection/extraction;
2. OCR only when necessary;
3. Ollama with JSON Schema;
4. deterministic validation;
5. human review for legal/fiscal facts;
6. versioned save.

The LLM never writes directly to DB and never invents absent fields.
