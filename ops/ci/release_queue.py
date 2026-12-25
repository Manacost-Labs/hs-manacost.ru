"""Merge approved pull requests one at a time, each on top of the released main. No checkout or payload execution."""
import argparse
import fcntl
import hashlib
import json
import os
import re
import subprocess
import tempfile
import time
from datetime import datetime
from pathlib import Path

REPO = "Manacost-Labs/hs-manacost.ru"
ROOT = Path("/var/lib/hs-manacost-queue")
QUALITY = 343715176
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


def merge(number, sha):
    # GitHub compares the head and, by the strict ruleset, the base in the same operation.
    result = request("-X", "PUT", f"repos/{REPO}/pulls/{number}/merge", "-f", "sha=" + sha, "-f", "merge_method=merge")
    if result.get("merged") is not True:
        raise RuntimeError("Merge not confirmed")
    return result["sha"]


def timestamp(value):
    return datetime.fromisoformat(value).timestamp()


def deployed(sha):
    """Return whether the newest recorded release is a successful one of this SHA, and when it was recorded."""
    records = api("deployments?environment=production&per_page=100")
    # The job environment adds records of its own, which carry a branch name.
    latest = next((record for record in records if record["ref"] == record["sha"]), None)
    if latest is None:
        return False, 0
    statuses = api(f"deployments/{int(latest['id'])}/statuses?per_page=100")
    return (latest["sha"] == sha and any(status["state"] == "success" for status in statuses),
            timestamp(latest["created_at"]))


def settled_main():
    """Return the SHA of main and the time of its failed release, or None while checks or a release run.

    A rollback also counts as a failed release of main.
    """
    commit = api("commits/main")
    sha, now = commit["sha"], time.time()
    runs = api(f"actions/workflows/quality.yml/runs?event=push&branch=main&head_sha={sha}&per_page=1")["workflow_runs"]
    if runs:
        run = runs[0]
        if not (run["workflow_id"] == QUALITY and run["event"] == "push" and run["head_branch"] == "main"
                and run["head_sha"] == sha and run["status"] == "completed"):
            return None
        finished, passed = timestamp(run["updated_at"]), run["conclusion"] == "success"
        # The completion event needs a moment to create the promotion run. quality-retry.yml
        # repeats a failure twice, but an hour without a new attempt means it will not.
        # An approval given during this wait doesn't know the outcome either.
        finished += 3600 if run["conclusion"] == "failure" and run["run_attempt"] < 3 else 120
    else:
        # No checks an hour after the push, for example because of a lost event.
        finished, passed = timestamp(commit["commit"]["committer"]["date"]) + 3600, False
    promotions = api("actions/workflows/promote-production.yml/runs?per_page=30")["workflow_runs"]
    if any(promotion["status"] != "completed" for promotion in promotions):
        return None
    # Manual runs carry the tip of main too, whatever revision they deploy.
    ended = [timestamp(item["updated_at"]) for item in promotions
             if item["head_sha"] == sha and item["conclusion"] != "skipped"]
    current, recorded = deployed(sha)
    # The promotion that followed these checks may end before the wait for it does.
    if passed and current and (now >= finished or max(ended, default=0) > timestamp(run["updated_at"])):
        return sha, 0
    if now < finished:
        return None
    return sha, max(finished, recorded, *ended)


def behind(main, sha):
    result = api(f"compare/{main}...{sha}?per_page=1")
    return result["behind_by"] != 0 or result["merge_base_commit"]["sha"] != main


def changes(main, sha):
    """Return a digest of what the branch changes since it left main.

    Line positions and blob names of text move together with main, so they don't count. The text around a change does.
    """
    digest, index = hashlib.sha256(), b""
    # A vendor update makes a diff of tens of megabytes. Keep it out of memory.
    with tempfile.TemporaryFile() as diff:
        subprocess.run(["/usr/bin/gh", "api", f"repos/{REPO}/compare/{main}...{sha}",
                        "-H", "Accept: application/vnd.github.diff"], stdout=diff, timeout=60, check=True)
        diff.seek(0)
        for line in diff:
            # Lines of a file start with a space, a sign or a backslash and never look like a header.
            if index and not line.startswith(b"--- "):
                # No text follows, so only the blob names tell what a binary file became.
                digest.update(index)
            index = line if line.startswith(b"index ") else b""
            if not index:
                digest.update(re.sub(rb"^@@ -\d+(,\d+)? \+\d+(,\d+)? @@", rb"@@ -\1 +\2 @@", line))
        digest.update(index)
    return digest.digest()


def matches(pr, number, sha):
    return (pr["number"] == number and pr["state"] == "OPEN" and pr["isDraft"] is False
            and pr["isCrossRepository"] is False and pr["headRepository"]["nameWithOwner"] == REPO
            and pr["baseRefName"] == "main" and pr["headRefName"] != "main"
            and pr["headRefOid"] == sha and pr["mergeQueueEntry"] is None)


def eligible(pr, number, sha):
    return (matches(pr, number, sha)
            and any(label["name"] == "ready-for-production" for label in pr["labels"]["nodes"]))


def undisputed(pr):
    threads = pr["reviewThreads"]
    return (pr["reviewDecision"] in (None, "APPROVED") and threads["pageInfo"]["hasNextPage"] is False
            and all(thread["isResolved"] is True for thread in threads["nodes"]))


def checks(pr):
    return (pr["commits"]["nodes"][0]["commit"]["statusCheckRollup"] or {}).get("state")


def green(pr):
    return pr["mergeStateStatus"] == "CLEAN" and undisputed(pr) and checks(pr) == "SUCCESS"


def quality(pr, main):
    sha = pr["headRefOid"]
    runs = api(f"actions/workflows/quality.yml/runs?event=pull_request&head_sha={sha}&per_page=1")
    if len(runs["workflow_runs"]) != 1:
        return False
    run = runs["workflow_runs"][0]
    if not (run["workflow_id"] == QUALITY and run["event"] == "pull_request"
            and run["head_sha"] == sha and run["head_branch"] == pr["headRefName"]
            and run["head_repository"]["full_name"] == REPO and run["path"] == ".github/workflows/quality.yml"
            and run["status"] == "completed" and run["conclusion"] == "success"
            and len(run["pull_requests"]) == 1 and run["pull_requests"][0]["number"] == pr["number"]
            and run["pull_requests"][0]["base"]["ref"] == "main"):
        return False
    endpoint = f"actions/runs/{int(run['id'])}"
    result = api(endpoint + "/jobs?filter=latest&per_page=100")
    gate = [job for job in result["jobs"] if job["name"] == "quality-ready"]
    # The planning job is named after the base which these checks were merged with.
    plan = [job for job in result["jobs"] if job["name"] == f"plan ({main})"]
    if result["total_count"] != len(result["jobs"]) or len(gate) != 1 or len(plan) != 1:
        return False
    if not (plan[0]["run_id"] == run["id"] and plan[0]["head_sha"] == sha
            and plan[0]["status"] == "completed" and plan[0]["conclusion"] == "success"):
        return False
    job = gate[0]
    if not (job["run_id"] == run["id"] and job["head_sha"] == sha and job["run_attempt"] == run["run_attempt"]
            and job["status"] == "completed" and job["conclusion"] == "success"):
        return False
    latest = api(endpoint)
    return all(run[key] == latest[key] for key in ("id", "run_attempt", "head_sha", "status", "conclusion"))


def save(number, sha, priority, created=None, **notes):
    path = ROOT / f"{number}.json"
    ticket = dict(number=number, sha=sha, priority=priority, created=created or time.time(), **notes)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(ticket))
    tmp.replace(path)
    return path


def drop(number, reason):
    (ROOT / f"{number}.json").unlink()
    print(f"#{number} lost its approval: {reason}")


def tickets():
    """Return the valid approvals in the order of their turn."""
    valid = []
    for ticket in [json.loads(path.read_text()) for path in ROOT.glob("*.json")]:
        if 0 <= time.time() - ticket["created"] < 86400:
            valid.append(ticket)
        else:
            drop(ticket["number"], "it is older than a day.")
    return sorted(valid, key=lambda ticket: (ticket["priority"], ticket["created"]))


def approved(ticket):
    """Return the PR if the approval still covers its head."""
    number, sha = ticket["number"], ticket["sha"]
    pr = read_pr(number)
    if eligible(pr, number, sha):
        return pr
    # GitHub shows the head from our own update with a delay.
    if "previous" not in ticket or not eligible(pr, number, ticket["previous"]):
        drop(number, "the head, the label or the PR itself has changed. Check, review and approve it again.")
    return None


def paused():
    data = api("actions/variables?per_page=100")
    return data["total_count"] != len(data["variables"]) or any(
        item["name"] == "MANACOST_AUTO_PROMOTE" and item["value"] == "false" for item in data["variables"])


def drain():
    if not tickets() or paused():
        return
    state = settled_main()
    if state is None:
        print("Main or a release is still in progress. Approved PRs wait.")
        return update_next(0)
    main, failed = state
    for ticket in tickets():
        # Remember the first failure which an approval did not know about, unless that main ships after all.
        if ticket["created"] <= failed:
            save(**{"failed": main, **ticket})
        elif ticket.get("failed") == main:
            save(**{key: value for key, value in ticket.items() if key != "failed"})
    update_next(failed, merge_next(main, failed))


def merge_next(main, failed):
    """Merge the first ready PR and return the new main."""
    for ticket in tickets():
        number, sha = ticket["number"], ticket["sha"]
        # After a failed release only a PR approved in the light of it may follow.
        if ticket["created"] <= failed:
            print(f"Main failed or was rolled back. Inspect production, then approve #{number} again.")
            continue
        pr = approved(ticket)
        if not pr or behind(main, sha) or not green(pr) or not quality(pr, main):
            continue
        pr = approved(ticket)
        if not pr or not green(pr):
            continue
        if paused() or settled_main() != (main, failed):
            return None
        # Treat ambiguous transport failures as consumed. Never blindly replay a release.
        (ROOT / f"{number}.json").unlink()
        if not 0 <= time.time() - ticket["created"] < 86400:
            continue
        merged = merge(number, sha)
        print(f"Merged #{number} at {sha} as {merged} after {time.time() - ticket['created']:.1f}s")
        # The next PR needs this one in its base and in production.
        return merged
    return None


def update_next(failed, main=None):
    """Put the next approved PR on top of main, so that its checks run during the current release."""
    main = main or api("commits/main")["sha"]
    for ticket in tickets():
        number, sha = ticket["number"], ticket["sha"]
        if ticket["created"] <= failed:
            continue
        if ticket.get("failed", main) != main:
            drop(number, "main failed after it and was repaired since. Approve the PR again.")
            continue
        pr = approved(ticket)
        if not pr and (ROOT / f"{number}.json").exists():
            # GitHub is about to show the head from our own update.
            return
        # A PR which its author has to repair first doesn't hold the others.
        if not pr or not undisputed(pr) or checks(pr) in ("FAILURE", "ERROR"):
            continue
        if behind(main, sha):
            if paused() or update(pr, main):
                return
        elif checks(pr) == "SUCCESS" and pr["mergeStateStatus"] != "UNKNOWN" and not (green(pr) and quality(pr, main)):
            print(f"#{number} is green, but GitHub or its checks don't confirm it for this main. Run them again.")
        else:
            # This one goes first. Its merge would outdate the others again.
            return


def update(pr, main):
    """Merge main into the branch. An approval follows only when the PR still changes exactly the same."""
    number, sha = pr["number"], pr["headRefOid"]
    path = ROOT / f"{number}.json"
    ticket = json.loads(path.read_text()) if path.exists() else {}
    reviewed = changes(main, sha)
    try:
        # Unlike the update button, this merges the given main and returns the exact commit.
        merged = request("-X", "POST", f"repos/{REPO}/merges", "-f", "base=" + pr["headRefName"], "-f", "head=" + main)
    except subprocess.CalledProcessError as error:
        if not re.search(rb'"status":\s*"409"', error.output or b""):
            raise
        path.unlink(missing_ok=True)
        print(f"#{number} conflicts with main. Resolve it, then check, review and approve the new head.")
        return False
    head = merged["sha"]
    path.unlink(missing_ok=True)
    print(f"#{number} is now {head}. An approval of {sha} no longer counts.")
    if [parent["sha"] for parent in merged["parents"]] != [sha, main] or changes(main, head) != reviewed:
        print("Its changes differ from the reviewed ones. Check, review and approve the new head.")
        return False
    print("Its changes are the same. The review stands, the checks run again.")
    if ticket.get("sha") == sha and ticket.get("failed", main) == main:
        save(number, head, ticket["priority"], ticket["created"], previous=sha)
        print("The approval moved to the new head.")
    return True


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
            sub.add_argument("--main-inspected", action="store_true",
                             help="production was checked after the failed release or rollback of main")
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
        if args.action == "update" and matches(pr, args.number, args.sha):
            main = api("commits/main")["sha"]
            if not behind(main, args.sha):
                parser.error("PR already contains main")
            if not update(pr, main):
                raise SystemExit(1)
        elif args.action == "approve" and eligible(pr, args.number, args.sha):
            if pr["mergeStateStatus"] == "DIRTY":
                parser.error("PR conflicts with main. Resolve it, then check and review the new head")
            state = settled_main()
            if state and state[1] and not args.main_inspected:
                parser.error("Main failed or was rolled back, and the next merge ships it again. "
                             "Inspect production, then approve the repair with --main-inspected")
            save(args.number, args.sha, args.priority)
            drain()
            if path.exists():
                print("Awaiting green checks, the current release or operator action")
        else:
            parser.error("PR, label, base, head or merge state does not match")


if __name__ == "__main__":
    main()
