#!/usr/bin/env python3
"""Print the pull request run that already tested exactly these files, or nothing.

Usage: tested-tree.py TREE

A pull request run that passed every check leaves an artifact named after the Git tree it
tested (the pull request merged into its base). A push to main whose tree is the same has
nothing new to test. Whenever that cannot be shown, nothing is printed and the full run
happens: no artifact, an expired one, another repository or workflow, a run that did not
succeed, or an API that does not answer.
"""
import json
import os
import re
import sys
import urllib.request

WORKFLOW = ".github/workflows/foundation.yml"


def fetch(path):
    request = urllib.request.Request(
        f"{os.environ.get('GITHUB_API_URL', 'https://api.github.com')}/repos/{os.environ['GITHUB_REPOSITORY']}/{path}",
        headers={"Authorization": f"Bearer {os.environ['GH_TOKEN']}", "Accept": "application/vnd.github+json"},
    )
    with urllib.request.urlopen(request, timeout=20) as response:
        return json.load(response)


def tested_run(tree, repository, get=fetch):
    if not re.fullmatch(r"[0-9a-f]{40}", tree):
        return None
    for artifact in get(f"actions/artifacts?name=tested-tree-{tree}&per_page=100")["artifacts"]:
        if artifact["name"] != f"tested-tree-{tree}" or artifact["expired"]:
            continue
        run = get(f"actions/runs/{int(artifact['workflow_run']['id'])}")
        if (run["event"] == "pull_request" and run["status"] == "completed" and run["conclusion"] == "success"
                and run["path"].split("@")[0] == WORKFLOW
                and run["repository"]["full_name"] == repository
                and (run["head_repository"] or {}).get("full_name") == repository):
            return run["id"]
    return None


if __name__ == "__main__":
    try:
        found = tested_run(sys.argv[1], os.environ["GITHUB_REPOSITORY"])
    except Exception as error:  # Any doubt means: test again.
        print(f"Could not look for an earlier run: {type(error).__name__}", file=sys.stderr)
        found = None
    if found:
        print(found)
