---
description: Saves or restores minimal development state across context compaction, quota interruption or a new Claude Code session.
---

Checkpoint only if needed.

Before interruption:
- keep current task IN_PROGRESS;
- append concise line(s) to `STATE/SESSION_LOG.md`;
- record failing test/error and next concrete command;
- do not create a new plan.

On resume:
- read current state;
- inspect working tree;
- run the relevant test;
- continue current task.
