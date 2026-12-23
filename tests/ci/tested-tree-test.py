#!/usr/bin/env python3
"""tested-tree.py skips the full run only for a proven earlier run."""
import importlib.util
import pathlib
import sys

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("tested_tree", pathlib.Path(__file__).with_name("tested-tree.py"))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

TREE = "a" * 40
GOOD = {"id": 7, "event": "pull_request", "status": "completed", "conclusion": "success",
        "path": ".github/workflows/foundation.yml", "repository": {"full_name": "o/r"},
        "head_repository": {"full_name": "o/r"}}


def look(artifact=None, run=None, tree=TREE):
    entry = {"name": f"tested-tree-{TREE}", "expired": False, "workflow_run": {"id": 7}, **(artifact or {})}
    return module.tested_run(tree, "o/r", lambda path: {"artifacts": [entry]} if "artifacts" in path else {**GOOD, **(run or {})})


assert look() == 7
assert look(run={"path": ".github/workflows/foundation.yml@refs/pull/1/merge"}) == 7
assert look(tree="b" * 40) is None
assert look(tree="x&name=y") is None
assert look(artifact={"expired": True}) is None
assert look(artifact={"name": "publileaf-tested-build"}) is None
for wrong in ({"event": "push"}, {"status": "in_progress"}, {"conclusion": "failure"}, {"conclusion": "cancelled"},
              {"path": ".github/workflows/other.yml"}, {"repository": {"full_name": "o/x"}},
              {"head_repository": {"full_name": "fork/r"}}, {"head_repository": None}):
    assert look(run=wrong) is None, wrong
print("PASS tested-tree: only a successful pull request run of the same files counts")
