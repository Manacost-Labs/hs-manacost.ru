"""Plan the integration matrix and verify prior PR coverage for a main merge."""

import fnmatch
import json
import os
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CORE = ("behaviour", "visual-1", "visual-2", "reader-shell")
# Start long suites in the first matrix wave (Quality run 50665075931).
SUITES = ("arena-card-tiers", "card-library") + CORE + (
    "matchups", "shortcodes-gallery", "api-gallery", "archetypes", "card-changes",
    "editor-toolbar", "expansions", "arena-class-tiers", "bg-video", "ad-slots",
    "article-cards", "arena-legendaries", "bg-strategies", "bg-heroes", "image-frame",
    "bg-games", "hearthpulse-users", "bg-timewarp", "hs-roles", "site-header", "meta",
    "article-images", "assemble", "nav-menu", "page-promos",
)
# Only isolated owners qualify. The impact map also contains shared owners and
# broad fallback rules, which are deliberately not a source of exclusions.
# Include consumers of shared PHP classes, fixtures and static artwork.
ARENA = ("arena-legendaries", "arena-class-tiers", "arena-card-tiers")
STATISTICS = ("archetypes", "meta", "matchups", "site-header")
OWNERS = {
    "public-bg-games-feed": ("bg-games", "bg-heroes", "bg-video", "bg-strategies", "ad-slots"),
    "public-bg-video-page": ("bg-video",),
    "public-bg-timewarp-tierlist": ("bg-timewarp", "bg-games", "bg-strategies", "editor-toolbar"),
    "public-bg-heroes-tierlist": ("bg-heroes", "bg-games", "card-library"),
    # HS_Card_Tile uses the library's art resolver for the arena.
    "public-card-library": ("card-library", "expansions", "site-header", "arena-legendaries"),
    "public-archetype-statistics": STATISTICS + ("card-library",),
    "public-meta-statistics": STATISTICS,
    "public-matchup-matrix": STATISTICS,
    "public-arena-legendaries-page": ARENA + ("card-library",),
    "public-arena-class-tiers-page": ARENA + ("page-promos",),
    "public-arena-card-tiers-page": ARENA + ("card-library", "site-header"),
    "public-expansions-page": ("expansions", "card-library", "assemble"),
    "public-assemble": ("assemble", "archetypes", "card-library", "site-header"),
    "hearthpulse-users-admin": ("hearthpulse-users", "hs-roles"),
    "editor-article-images": ("article-images", "image-frame", "shortcodes-gallery"),
    "article-image-frame": ("article-images", "image-frame", "shortcodes-gallery"),
}


def select(paths):
    rules = json.loads((ROOT / "config/change-impact-map.json").read_text())["rules"]
    selected = set(CORE)
    for path in paths:
        if (path in {"AGENTS.md", "CLAUDE.md", "README.md", "config/ai-skills.json"}
                or path.startswith(("docs/", ".agents/skills/", ".codex/skills/", ".claude/skills/"))
                and path.endswith(".md")):
            continue
        if (not path.startswith(("tests/", "wordpress/mu-plugins/"))
                or path.startswith("wordpress/mu-plugins/hs-card-tile")
                or path == "tests/bg-games/head-plugin.php"):
            return SUITES
        matches = [r for r in rules if r["owner"] in OWNERS and r.get("classified")
                   and any(fnmatch.fnmatchcase(path, p) for p in r["patterns"])]
        if not matches:
            return SUITES
        for rule in matches:
            selected.update(OWNERS[rule["owner"]])
    return tuple(s for s in SUITES if s in selected) if paths else SUITES


def git(*args):
    return subprocess.check_output(["git", *args], cwd=ROOT, timeout=30).decode(errors="surrogateescape")


def parents():
    fields = git("show", "-s", "--format=%P", "HEAD").split()
    if len(fields) != 2:
        return None, None, False
    base, head = fields
    return base, head, git("rev-parse", "HEAD^{tree}") == git("rev-parse", "HEAD^2^{tree}")


def changes(base):
    paths = git("diff", "--name-only", "--no-renames", "-z", base, "HEAD", "--")
    return paths.rstrip("\0").split("\0") if paths else []


def api(endpoint):
    return json.loads(subprocess.check_output(["gh", "api", endpoint], timeout=12))


def reusable(repo, base, head, suites=SUITES):
    # The PR event SHA is a synthetic merge. A green run for head_sha alone
    # does not identify either the base or the tree the runner checked out.
    runs = api(f"repos/{repo}/actions/workflows/quality.yml/runs?event=pull_request&head_sha={head}&per_page=1")
    if not runs["workflow_runs"]:
        return False
    run = runs["workflow_runs"][0]
    if not (run["event"] == "pull_request" and run["path"] == ".github/workflows/quality.yml"
            and run["head_repository"]["full_name"] == repo and run["head_sha"] == head
            and run["status"] == "completed" and run["conclusion"] == "success"):
        return False
    jobs = api(f"repos/{repo}/actions/runs/{int(run['id'])}/jobs?filter=latest&per_page=100")["jobs"]
    passed = {job["name"]: job for job in jobs if job["conclusion"] == "success"}
    expected = {"check", "code-quality", "reader-package", "quality-ready",
                *(f"wordpress-integration ({s})" for s in suites)}
    proof = passed.get(f"plan ({base})", {})
    return expected <= passed.keys() and any(
        step["name"] == "Confirm exact PR tree" and step["conclusion"] == "success"
        for step in proof.get("steps", [])
    )


def squash_head(repo, sha, before):
    # Squash merges have no second parent. Only accept GitHub's merged PR
    # association and verify Git tree equality independently of its title.
    if git("show", "-s", "--format=%P", "HEAD").split() != [before]:
        return None
    pulls = api(f"repos/{repo}/commits/{sha}/pulls")
    matches = [p for p in pulls if p["merged_at"] and p["merge_commit_sha"] == sha
               and p["base"]["ref"] == "main" and p["base"]["repo"]["full_name"] == repo
               and p["head"]["repo"] and p["head"]["repo"]["full_name"] == repo]
    if len(matches) != 1:
        return None
    head = matches[0]["head"]["sha"]
    tree = api(f"repos/{repo}/git/commits/{head}")["tree"]["sha"]
    return head if git("rev-parse", "HEAD^{tree}").strip() == tree else None


def plan(env):
    event = env["GITHUB_EVENT_NAME"]
    base, head, same_tree = parents()
    if event == "pull_request" and base and base == env["PR_BASE"] and head == env["PR_HEAD"]:
        return select(changes(base)), same_tree, False
    if (event == "push" and env["GITHUB_REF"] == "refs/heads/main" and not base
            and env.get("GITHUB_SHA") and env.get("BEFORE")):
        head = squash_head(env["GITHUB_REPOSITORY"], env["GITHUB_SHA"], env["BEFORE"])
        if head:
            base, same_tree = env["BEFORE"], True
    if (event == "push" and env["GITHUB_REF"] == "refs/heads/main" and same_tree
            and env["BEFORE"] == base):
        paths = changes(base)
        if not any(p.startswith((".github/", "ops/ci/")) for p in paths):
            # Recompute the expected subset from the exact same base and tree.
            # A missing check invalidates the entire proof, even for narrow PRs.
            covered = select(paths)
            if reusable(env["GITHUB_REPOSITORY"], base, head, covered):
                return tuple(s for s in SUITES if s not in covered), False, True
    return SUITES, False, False


def safe_plan(env):
    try:
        if git("rev-parse", "HEAD").strip() != env["GITHUB_SHA"]:
            return SUITES, False, False
        return plan(env)
    except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as error:
        print(f"::warning::Incomplete Quality evidence ({type(error).__name__}), running all checks.")
        return SUITES, False, False


if __name__ == "__main__":
    suites, exact, reuse = safe_plan(os.environ)
    print(f"Reuse verified PR jobs: {reuse}. Matrix: {', '.join(suites)}")
    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        # Keep a valid, non-empty matrix even when the job is skipped.
        print(f"integration={json.dumps(bool(suites))}", file=output)
        print(f"suites={json.dumps(suites or SUITES)}", file=output)
        print(f"exact={json.dumps(exact)}", file=output)
        print(f"reuse={json.dumps(reuse)}", file=output)
