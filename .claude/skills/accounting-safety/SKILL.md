---
description: Applies accounting invariants and tests. Use whenever changing prima nota, invoices, payments, ledger, VAT, journal, master ledger, balance, closing or accounting reports.
---

Read `ACCOUNTING_FISCAL.md`.

Required:
- Dare = Avere;
- idempotent automatic postings;
- document traceability;
- tenant isolation;
- no silent edits after frozen/closed states;
- preserve numbering;
- tests for affected accounting flow.

Never alter expected tests to legitimize an unbalanced result.
