---
description: Extends or adapts GAzie for CulturaETS while preserving its fiscal/accounting core. Use for PHP, GAzie modules, invoices, accounting, users, companies, products, documents, or UI integration.
---

Before editing, locate the closest existing GAzie module/pattern and inspect only relevant files.

Rules:
- reuse existing data and logic;
- do not create a second ledger;
- do not mass-refactor core;
- isolate CulturaETS additions;
- preserve upstream behavior and license headers;
- tenant-scope every new CulturaETS entity;
- add tests around changed fiscal behavior.

If a task conflicts with an accounting invariant in `ACCOUNTING_FISCAL.md`, the invariant wins and the task must remain not-DONE until reconciled.
