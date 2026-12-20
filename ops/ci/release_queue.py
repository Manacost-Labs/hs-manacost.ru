"""One-shot operator approvals for the protected GitHub queue. No checkout or payload execution."""
import argparse
import fcntl
import json
import os
import re
import subprocess
import time
from pathlib import Path

REPO = "Manacost-Labs/hs-manacost.ru"
ROOT = Path("/var/lib/hs-manacost-queue")
QUERY = """query($number:Int!) {
  repository(owner:"Manacost-Labs",name:"hs-manacost.ru") {
    pullRequest(number:$number) {
      id number state isDraft isCrossRepository baseRefName headRefName headRefOid
      headRepository { nameWithOwner } mergeQueueEntry { id } mergeStateStatus reviewDecision
      labels(first:50) { nodes { name } }
      reviewThreads(first:100) { nodes { isResolved } pageInfo { hasNextPage } }
      commits(last:1) { nodes { commit { statusCheckRollup { state } } } }
    }
  }
}"""


def request(*args):
    result = subprocess.check_output(["/usr/bin/gh", "api", *args], timeout=20)
    response = json.loads(result)
    if isinstance(response, dict) and response.get("errors"):
        raise RuntimeError("GraphQL request failed")
    return response


def api(path):
    return request(f"repos/{REPO}/{path}")


def read_pr(number):
    return request("graphql", "-f", "query=" + QUERY, "-F", f"number={number}")["data"]["repository"]["pullRequest"]


def enqueue(node, sha):
    mutation = """mutation($id:ID!, $sha:GitObjectID!) {
      enqueuePullRequest(input:{pullRequestId:$id,expectedHeadOid:$sha}) { mergeQueueEntry { id } }
    }"""
    data = request("graphql", "-f", "query=" + mutation, "-f", "id=" + node, "-f", "sha=" + sha)
    if not data["data"]["enqueuePullRequest"]["mergeQueueEntry"]["id"]:
        raise RuntimeError("Queue entry missing")


def matches(pr, number, sha):
    return (pr["number"] == number and pr["state"] == "OPEN" and pr["isDraft"] is False
            and pr["isCrossRepository"] is False and pr["headRepository"]["nameWithOwner"] == REPO
            and pr["baseRefName"] == "main" and pr["headRefName"] != "main"
            and pr["headRefOid"] == sha and pr["mergeQueueEntry"] is None)


def eligible(pr, number, sha):
    return (matches(pr, number, sha)
            and any(label["name"] == "ready-for-production" for label in pr["labels"]["nodes"]))


def green(pr):
    threads = pr["reviewThreads"]
    return (pr["mergeStateStatus"] == "CLEAN" and pr["reviewDecision"] in (None, "APPROVED")
            and threads["pageInfo"]["hasNextPage"] is False
            and all(thread["isResolved"] is True for thread in threads["nodes"])
            and (pr["commits"]["nodes"][0]["commit"]["statusCheckRollup"] or {}).get("state") == "SUCCESS")


def quality(pr):
    sha = pr["headRefOid"]
    runs = api(f"actions/workflows/quality.yml/runs?event=pull_request&head_sha={sha}&per_page=1")
    if len(runs["workflow_runs"]) != 1:
        return False
    run = runs["workflow_runs"][0]
    if not (run["workflow_id"] == 343715176 and run["event"] == "pull_request"
            and run["head_sha"] == sha and run["head_branch"] == pr["headRefName"]
            and run["head_repository"]["full_name"] == REPO and run["path"] == ".github/workflows/quality.yml"
            and run["status"] == "completed" and run["conclusion"] == "success"
            and len(run["pull_requests"]) == 1 and run["pull_requests"][0]["number"] == pr["number"]
            and run["pull_requests"][0]["base"]["ref"] == "main"):
        return False
    endpoint = f"actions/runs/{int(run['id'])}"
    result = api(endpoint + "/jobs?filter=latest&per_page=100")
    gate = [job for job in result["jobs"] if job["name"] == "quality-ready"]
    if result["total_count"] != len(result["jobs"]) or len(gate) != 1:
        return False
    job = gate[0]
    if not (job["run_id"] == run["id"] and job["head_sha"] == sha and job["run_attempt"] == run["run_attempt"]
            and job["status"] == "completed" and job["conclusion"] == "success"):
        return False
    latest = api(endpoint)
    return all(run[key] == latest[key] for key in ("id", "run_attempt", "head_sha", "status", "conclusion"))


def save(number, sha, priority):
    path = ROOT / f"{number}.json"
    ticket = dict(number=number, sha=sha, priority=priority, created=time.time())
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(ticket))
    tmp.replace(path)
    return path


def paused():
    data = api("actions/variables?per_page=100")
    return data["total_count"] != len(data["variables"]) or any(
        item["name"] == "MANACOST_AUTO_PROMOTE" and item["value"] == "false" for item in data["variables"])


def drain():
    tickets = [json.loads(p.read_text()) for p in ROOT.glob("*.json")]
    if not tickets or paused():
        return
    sent = 0
    for ticket in sorted(tickets, key=lambda x: (x["priority"], x["created"])):
        number, sha = int(ticket["number"]), ticket["sha"]
        path = ROOT / f"{number}.json"
        if not 0 <= time.time() - ticket["created"] < 86400:
            path.unlink()
            continue
        pr = read_pr(number)
        if not eligible(pr, number, sha):
            path.unlink()
            continue
        if not green(pr) or not quality(pr):
            continue
        current = read_pr(number)
        if not eligible(current, number, sha):
            path.unlink()
            continue
        if not green(current) or paused():
            continue
        # Treat ambiguous transport failures as consumed. Never blindly replay a release.
        path.unlink()
        if not 0 <= time.time() - ticket["created"] < 86400:
            continue
        enqueue(current["id"], sha)
        print(f"Queued #{number} at {sha} after {time.time() - ticket['created']:.1f}s")
        sent += 1
        if sent == 5:
            break


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="action", required=True)
    commands.add_parser("drain")
    for action in ("approve", "revoke", "update"):
        sub = commands.add_parser(action)
        sub.add_argument("number", type=int)
        if action != "revoke":
            sub.add_argument("sha")
        if action == "approve":
            sub.add_argument("--priority", choices=("P0", "P1", "P2", "P3"), default="P2")
            sub.add_argument("--reviewed", required=True, action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    with (ROOT / "lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.action == "drain":
            return drain()
        path = ROOT / f"{args.number}.json"
        if args.action == "revoke":
            path.unlink(missing_ok=True)
            return
        if not re.fullmatch("[a-f0-9]{40}", args.sha):
            parser.error("Supply the full reviewed commit SHA")
        pr = read_pr(args.number)
        if args.action == "update" and matches(pr, args.number, args.sha) and pr["mergeStateStatus"] == "BEHIND":
            path.unlink(missing_ok=True)
            mutation = """mutation($id:ID!, $sha:GitObjectID!) {
              updatePullRequestBranch(input:{pullRequestId:$id,expectedHeadOid:$sha,updateMethod:MERGE}) {
                pullRequest { headRefOid }
              }
            }"""
            request("graphql", "-f", "query=" + mutation, "-f", "id=" + pr["id"], "-f", "sha=" + args.sha)
            print("Branch updated. Review the new head before approving.")
        elif args.action == "approve" and eligible(pr, args.number, args.sha):
            save(args.number, args.sha, args.priority)
            drain()
            if path.exists():
                print("Awaiting green checks or operator action")
        else:
            parser.error("PR, label, base, head or merge state does not match")


if __name__ == "__main__":
    main()
