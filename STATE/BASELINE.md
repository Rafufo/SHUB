# Baseline (P002) — 2026-09-09

Reference commit: GAzie 9.13 pinned (see `vendor/GAZIE_PIN.json`), no CulturaETS business code yet.

## Automated test suites
- **GAzie upstream:** ships **no automated test suite** (no phpunit/tests, no CI config in the 9.13 release).
  Therefore there are **no pre-existing (upstream) test failures** to track. There is no baseline test
  count to preserve for GAzie beyond "the app boots and serves".
- **CulturaETS:** no unit/integration/frontend suites exist yet (see `STATE/COMMANDS.json`, all null except lint).

## Baseline commands run
| Command | Scope | Result |
|---|---|---|
| `bash scripts/lint_php.sh` | CulturaETS-authored PHP only | **PASS** (1 file, exit 0) |
| `bash scripts/dev_smoke.sh` | bootstrap: DB + GAzie boots | **PASS** (gazie schema 106 tables / 85 VAT rows, app HTTP 302) |

## Failure attribution rule (for later tasks)
- A test/lint/smoke failure on the **upstream GAzie tree** that is unrelated to a CulturaETS change is a
  **pre-existing/upstream** issue: record it here, do NOT hide it, do NOT mark the task done on account of it.
- A failure in **CulturaETS-authored code** or in an area a task changed is a **new** failure and MUST be
  fixed before the task is DONE (per CLAUDE.md and TEST_MATRIX gate).
- When phpunit/phpstan/frontend tooling is introduced by a later task, re-run and append the new baseline here.

## Current baseline status: GREEN (no known failures, upstream or new).
