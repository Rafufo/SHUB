---
description: Runs the minimum sufficient test gate and decides whether a task can be marked done.
---

Read `TEST_MATRIX.md` and task `tests`.

Use `STATE/COMMANDS.json`; discover commands once if missing.

Run narrow tests first, then required task gate.
Fix code, not tests, unless a test is demonstrably wrong relative to frozen specification.
Never mark DONE while relevant tests fail.
