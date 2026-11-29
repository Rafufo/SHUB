#!/usr/bin/env python3
import argparse, json, sys
from pathlib import Path
from datetime import datetime, timezone

ROOT = Path(__file__).resolve().parents[1]
QUEUE = ROOT / "TASK_QUEUE.json"
STATE = ROOT / "STATE" / "WORK_STATE.json"
LOG = ROOT / "STATE" / "SESSION_LOG.md"

def load(path):
    return json.loads(path.read_text(encoding="utf-8"))

def save(path, data):
    data["updated_at"] = datetime.now(timezone.utc).isoformat()
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")

def tasks_by_id(tasks):
    return {t["id"]: t for t in tasks}

def is_done(state, tid):
    return tid in state.get("completed", [])

def next_task(tasks, state):
    for t in tasks:
        if is_done(state, t["id"]):
            continue
        if all(is_done(state, d) for d in t.get("depends_on", [])):
            return t
    return None

def cmd_next(args):
    tasks = load(QUEUE)["tasks"]
    state = load(STATE)
    t = next_task(tasks, state)
    if not t:
        print("ALL_DONE")
        return 0
    out = dict(t)
    out["runtime_status"] = "IN_PROGRESS" if state.get("current_task") == t["id"] else "PENDING"
    print(json.dumps(out, indent=2, ensure_ascii=False))
    return 0

def cmd_start(args):
    queue = load(QUEUE)["tasks"]
    byid = tasks_by_id(queue)
    if args.id not in byid:
        print("Unknown task", file=sys.stderr); return 2
    state = load(STATE)
    t = byid[args.id]
    missing = [d for d in t.get("depends_on", []) if not is_done(state, d)]
    if missing:
        print("Dependencies not done: " + ", ".join(missing), file=sys.stderr); return 2
    if is_done(state, args.id):
        print("Already done", file=sys.stderr); return 2
    current = state.get("current_task")
    if current and current != args.id:
        print(f"Another task is in progress: {current}", file=sys.stderr); return 2
    state["current_task"] = args.id
    state.setdefault("started", {})[args.id] = datetime.now(timezone.utc).isoformat()
    save(STATE, state)
    print(f"STARTED {args.id}")
    return 0

def cmd_done(args):
    state = load(STATE)
    if state.get("current_task") != args.id:
        print(f"{args.id} is not current task", file=sys.stderr); return 2
    if args.id not in state["completed"]:
        state["completed"].append(args.id)
    state["current_task"] = None
    state.setdefault("notes", {})[args.id] = args.note or ""
    save(STATE, state)
    with LOG.open("a", encoding="utf-8") as f:
        f.write(f"\n- {datetime.now(timezone.utc).isoformat()} DONE {args.id}: {args.note or ''}\n")
    print(f"DONE {args.id}")
    return 0

def cmd_fail(args):
    state = load(STATE)
    state.setdefault("failed", {})[args.id] = args.message
    save(STATE, state)
    with LOG.open("a", encoding="utf-8") as f:
        f.write(f"\n- {datetime.now(timezone.utc).isoformat()} BLOCKED {args.id}: {args.message}\n")
    print(f"RECORDED {args.id}")
    return 0

def cmd_status(args):
    q = load(QUEUE)["tasks"]; s = load(STATE)
    print(json.dumps({
        "total": len(q),
        "completed": len(s.get("completed", [])),
        "current": s.get("current_task"),
        "remaining": len(q) - len(s.get("completed", [])),
        "failed": s.get("failed", {})
    }, indent=2, ensure_ascii=False))
    return 0

p = argparse.ArgumentParser()
sp = p.add_subparsers(dest="cmd", required=True)
x = sp.add_parser("next"); x.set_defaults(fn=cmd_next)
x = sp.add_parser("start"); x.add_argument("id"); x.set_defaults(fn=cmd_start)
x = sp.add_parser("done"); x.add_argument("id"); x.add_argument("--note", default=""); x.set_defaults(fn=cmd_done)
x = sp.add_parser("fail"); x.add_argument("id"); x.add_argument("message"); x.set_defaults(fn=cmd_fail)
x = sp.add_parser("status"); x.set_defaults(fn=cmd_status)
a = p.parse_args()
raise SystemExit(a.fn(a))
