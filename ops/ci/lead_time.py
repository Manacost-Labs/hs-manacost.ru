"""Measure delivery timestamps from GitHub without assuming a successful deployment."""
import argparse
import json
from datetime import datetime

if __package__:
    from .release_queue import api, request
else:
    from release_queue import api, request

QUERY = """query($number:Int!) {
  repository(owner:"Manacost-Labs",name:"hs-manacost.ru") {
    pullRequest(number:$number) {
      createdAt mergedAt mergeCommit {oid}
      commits(first:1) { nodes {commit {committedDate}} }
      timelineItems(first:1,itemTypes:[ADDED_TO_MERGE_QUEUE_EVENT]) {
        nodes {... on AddedToMergeQueueEvent {createdAt}}
      }
    }
  }
}"""


def durations(events):
    times = {key: datetime.fromisoformat(value) if value else None for key, value in events.items()}
    result = {}
    for first, last in zip(times, list(times)[1:]):
        if times[first] and times[last]:
            seconds = (times[last] - times[first]).total_seconds()
            if seconds < 0:
                raise ValueError(f"{last} predates {first}, check task start or rewritten history")
            result[first + "_" + last] = int(seconds)
    if times["start"] and times["production"]:
        result["total"] = int((times["production"] - times["start"]).total_seconds())
    return result


def production(sha):
    for deploy in reversed(api(f"deployments?environment=production&sha={sha}&per_page=100")):
        if deploy["ref"] == deploy["sha"] == sha and deploy["environment"] == "production":
            for status in reversed(api(f"deployments/{int(deploy['id'])}/statuses?per_page=100")):
                if status["state"] == "success":
                    return status["created_at"]
    return None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("number", type=int)
    parser.add_argument("--started-at", help="Task start, ISO 8601 with timezone")
    args = parser.parse_args()
    response = request("graphql", "-f", "query=" + QUERY, "-F", f"number={args.number}")
    pr = response["data"]["repository"]["pullRequest"]
    queued = pr["timelineItems"]["nodes"]
    events = dict(start=args.started_at, commit=pr["commits"]["nodes"][0]["commit"]["committedDate"],
                  pr=pr["createdAt"], **({"queue": queued[0]["createdAt"]} if queued else {}), merge=pr["mergedAt"],
                  production=production(pr["mergeCommit"]["oid"]) if pr["mergedAt"] else None)
    print(json.dumps(dict(events=events, seconds=durations(events)), indent=2))


if __name__ == "__main__":
    main()
