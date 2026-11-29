---
description: Implements RUNTS synchronization, lookup by codice fiscale, snapshots and change history from official RUNTS data.
---

Use only the official RUNTS source configured in the project.

V1 is dataset sync, not a fictional API.
Validate file format before replacing current registry.
Import through staging atomically.
Keep source date, URL and checksum.
Index normalized CF.
Preserve the last valid dataset if a new source fails validation.
