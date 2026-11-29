---
description: Executes the next CulturaETS task from TASK_QUEUE.json. Use whenever implementing the project, continuing work, or after completing a task.
---

Run `python3 scripts/taskctl.py next`.

Read only the task's `refs` plus directly relevant source files.

Do not plan or propose alternatives. Start the task, implement it, run its test gate, fix failures, mark it done, then repeat.

Never mark a task done with failing tests.
