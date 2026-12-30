"""Plan the integration matrix and verify merge queue or PR coverage on main."""

import fnmatch
import json
import os
import re
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
QUALITY_WORKFLOW_ID = 343715176  # Manacost-Labs/hs-manacost.ru, .github/workflows/quality.yml
CORE = ("behaviour",)
# Keep long suites in the first wave. A successful matrix job alone doesn't
# prove its conditional test step ran. Match the names in quality.yml.
SUITE_STEPS = {
    "arena-card-tiers-perf": "Measure arena-card-tiers frame budgets on an independent fixture",
    "card-library": "Check card library modes, filters, card pages, SEO head and port audit",
    "card-library-2": "Check card library modes, filters, card pages, SEO head and port audit",
    "arena-legendaries": "Check Arena legendary groups page, filters and card preview",
    "expansions": "Check Hearthstone expansions page, cards, hover and widths",
    "archetypes": "Check archetype statistics lists, detail pages, filters and sorting",
    "frontend-perf": "Measure mobile frontend and layout",
    "visual-2": "Run isolated WordPress visual regression tests",
    "reader-shell": "Check reader shell with Newspaper and synthetic identity",
    "bg-games": "Check Battlegrounds games feed, game page and minion layers",
    "shortcodes-gallery": "Check the shortcode gallery, every live preview and that it writes nothing",
    "shortcodes-gallery-2": "Check the shortcode gallery, every live preview and that it writes nothing",
    "bg-video": "Check Battlegrounds videos page, covers and click-to-play player",
    "card-library-perf": "Measure card-library frame budgets on an independent fixture",
    "api-gallery": "Check native API galleries and reader ratings with full TagDiv",
    "article-images": "Check the image panel, saved pictures and phone layouts",
    "behaviour": "Run isolated WordPress behaviour tests",
    "card-changes": "Check card changes shortcodes, editor dialog and lightbox",
    "visual-1": "Run isolated WordPress visual regression tests",
    "admin-perf": "Measure admin screens and SQL",
    "arena-card-tiers": "Check Arena card tier list pages, filters, sorting and card preview",
    "site-header": "Check the new site header (option on and off) on desktop and phone",
    "editor-toolbar": "Check the editor toolbar and timewarp card tools",
    "hs-roles": "Check the roles screen, the «Автор» workspace and the hidden deck pool",
    "editor-media": "Check editor saves and media uploads",
    "matchups": "Check matchup snapshots, filters, mobile layout and frame budgets",
    "bg-heroes": "Check Battlegrounds heroes tier list, hero window, filters and table",
    "fun-decks": "Check the fun decks catalogue",
    "streamers": "Check the streamer decks catalogue",
    "cosmetics": "Check the cosmetics catalogue",
    "leaderboards": "Check the leaderboards catalogue",
    "new-home": "Check the new home page and the menu switch between home pages",
    "assemble": "Check Assemble and its expansion banner",
    "article-cards": "Check article picker, permissions and editor round-trip",
    "meta": "Meta table and filter performance",
    "arena-class-tiers": "Check Arena class tier list, charts, trend and table",
    "ad-slots": "Check advertising slots and partner visibility",
    "bg-strategies": "Check Battlegrounds strategy pages and embeds",
    "image-frame": "Check the article image frame on uploads and a published article",
    "hearthpulse-users": "Check the read-only HearthPulse users screen, its filters and the editor refusal",
    "bg-timewarp": "Check Battlegrounds timewarp tier list, filters and table",
    "nav-menu": "Check header menu picture tiles, keyboard, tablet and mobile sheet",
    "page-promos": "Check section promo blocks in the editor, the saved article and the published page",
}
# Frame budgets depend on the runner's speed. They never gate a release: only
# the nightly and manual runs measure them. See HS_TIME_BUDGETS in quality.yml.
NIGHTLY = ("arena-card-tiers-perf", "card-library-perf")
SUITES = tuple(s for s in SUITE_STEPS if s not in NIGHTLY)
FULL = SUITES, False, False
# The longest suites: two machines share the browser parts of each. See LIBRARY_SHARD and GALLERY_SHARD in their
# scripts under ops/integration.
LIBRARY = ("card-library", "card-library-2")
GALLERY = ("shortcodes-gallery", "shortcodes-gallery-2")
# Light suites that share a runner: runner -> companions. Every suite still owns a
# fresh stand (ops/ci/lanes.sh). The long ones stay alone, so a group never sets the
# length of a run. Editor media and matchups lost races beside other browsers.
GROUPS = {
    "site-header": ("assemble", "page-promos", "meta"),
    "article-images": ("image-frame", "hs-roles"),
    "bg-games": ("bg-strategies", "hearthpulse-users"),
    "bg-heroes": ("bg-timewarp",),
    "arena-legendaries": ("arena-class-tiers", "nav-menu"),
    "expansions": ("ad-slots",),
    "card-changes": ("article-cards",),
    "arena-card-tiers": ("bg-video",),
}


def wide(suites):
    # Small changes may leave the slow card library to the nightly run.
    return set(SUITES) - set(suites) <= set(LIBRARY)


def batches(suites):
    # Nightly and manual runs judge time: nothing may run beside their suites.
    # Small PRs start few suites, so each of them gets a runner of its own.
    if not wide(suites) or set(NIGHTLY) & set(suites):
        return {s: (s,) for s in suites}
    companions = {s for group in GROUPS.values() for s in group}
    return {s: (s, *GROUPS.get(s, ())) for s in suites if s not in companions}


# Admin screens, or pages and widgets that return early on library pages.
UNRELATED_OWNERS = {
    "admin-navigation", "advertising-rates", "archive-guide-layout", "editor-ai-tools", "editor-article-cards",
    "editor-card-changes", "homepage-editorial-visibility", "homepage-newspaper-thumbnail-fallback",
    "public-about-page", "public-article-cover-loading", "public-feedback", "wp-admin-media",
}

# Only isolated owners qualify. The impact map also contains shared owners and
# broad fallback rules, which are deliberately not a source of exclusions.
# Include consumers of shared PHP classes, fixtures and static artwork.
ARENA = ("arena-legendaries", "arena-class-tiers", "arena-card-tiers")
PATCH_CARDS = re.compile(r"wordpress/mu-plugins/hs-expansions/patches/[0-9]+(?:\.[0-9]+){1,3}\.json")
PATCH_VIEWER = {"wordpress/mu-plugins/hs-expansions/patches.css",
                "wordpress/mu-plugins/hs-expansions/patches.js"}
PATCH_SUITES = tuple(s for s in SUITES if s in {*CORE, "expansions", "visual-1", "visual-2"})
ARCHIVE = "wordpress/mu-plugins/hs-manacost-seo-audit/class-archives.php"
ARCHIVE_FILES = {ARCHIVE, "tests/fixtures/seo-recovery.php"}
ARCHIVE_SUITES = tuple(s for s in SUITES if s in {*CORE, "ad-slots", "visual-1", "visual-2"})
TILE_STYLE = "wordpress/mu-plugins/hs-card-tile/tile.css"
TILE_PAGES = ("archetypes", "arena-card-tiers", "arena-legendaries", "card-library")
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
    "public-fun-decks": ("fun-decks", "site-header"),
    "public-streamers": ("streamers", "site-header"),
    "public-cosmetics": ("cosmetics", "site-header"),
    "public-leaderboards": ("leaderboards", "site-header"),
    "public-new-home": ("new-home", "site-header"),
    # The column of articles shows the articles, deck and heroes of the new home page and shares its stand.
    "public-sidebar": ("new-home",),
    # The same stand has the article templates of the theme.
    "public-article-cover-hero": ("new-home",),
    # Its strip stands under the header and is checked on the same stand.
    "public-site-trailer": ("site-header",),
    "public-assemble": ("assemble", "archetypes", "card-library", "site-header"),
    "hearthpulse-users-admin": ("hearthpulse-users", "hs-roles"),
    "editor-article-images": ("article-images", "image-frame", "shortcodes-gallery"),
    "article-image-frame": ("article-images", "image-frame", "shortcodes-gallery"),
}


# Repository tests read these guides as input. They need the normal check
# even when bundled with an otherwise isolated page change.
TESTED_GUIDES = {
    "docs/admin-ui-pattern-library.md",
    "docs/operations/availability-monitoring.md",
    "docs/operations/stability-phase2.md",
    "docs/operations/wordfence-503-attribution.md",
    "docs/runbooks/roles.md",
    "docs/runbooks/tag-pages-seo.md",
}


def documentation(path):
    return path == "README.md" or (
        path.startswith("docs/") and path.endswith(".md")
        and path not in TESTED_GUIDES and "uploads" not in Path(path).parts
    )


def guide(path):
    """Instructions for people and agents. The check job reads some of them, the site none."""
    return path in {"AGENTS.md", "CLAUDE.md", "README.md", "config/ai-skills.json",
                    ".claude/settings.json", ".codex/config.toml"} or (
        path.startswith(("docs/", ".agents/skills/", ".claude/skills/")) and path.endswith(".md"))


def docs_only(paths):
    return bool(paths) and all(map(documentation, paths))


# Scripts and settings of the servers, and services outside WordPress. The check job runs their
# tests. tests/test_quality_plan.py fails as soon as a suite or a browser test names one of them.
# It finds only a path that is written out in full, such as ops/media/.
OUTSIDE_THE_STAND = (
    "config/site-host.json", "config/wordpress-contracts.json",
    "ops/ai-skills/", "ops/articles-mcp/", "ops/backup/", "ops/card-render/", "ops/koloda-migration/", "ops/media/",
    "ops/monitoring/", "ops/nginx/", "ops/patch-news/", "ops/reader/", "ops/s3-offload/", "ops/seo/",
    "ops/site-audit/", "ops/systemd/", "ops/traffic/", "ops/web-v2/",
    "services/articles-mcp/", "services/web-v2/",
)


def inert(path):
    # Files under nginx are validated again on the server that applies them.
    return path.startswith(OUTSIDE_THE_STAND) or bool(re.fullmatch(r"tests/test_\w+\.py", path))


def unrelated(paths, base, end="HEAD"):
    """Tell whether a small change cannot affect the card library."""
    rules = [r for r in json.loads((ROOT / "config/change-impact-map.json").read_text())["rules"]
             if r["owner"] in UNRELATED_OWNERS]
    for path in paths:
        if inert(path) or documentation(path):
            continue
        if not (path.startswith(("tests/", "wordpress/mu-plugins/")) and any(
                fnmatch.fnmatchcase(path, p) for r in rules for p in r["patterns"])):
            return False
    rows = git("diff", "--numstat", "--no-renames", "-z", base, end, "--").rstrip("\0").split("\0")
    counts = [row.split("\t", 2) for row in rows]
    if [row[2] for row in counts] != list(paths) or len(paths) > 10:
        return False
    return (not any("-" in row[:2] for row in counts)
            and sum(int(n) for row in counts for n in row[:2]) <= 200)


def select(paths, base=None, end="HEAD"):
    suites = owned(paths, base, end)
    if suites == SUITES and base and paths and unrelated(paths, base, end):
        return tuple(s for s in SUITES if s not in LIBRARY)
    return suites


def owned(paths, base=None, end="HEAD"):
    # The archive and [hs_patch] embeds both run in the expansions browser.
    # The library reads its own wiki data. Shared renderers and imports still
    # use the broader owner map, even in a mixed change.
    if base and paths:
        changed = set(paths)
        viewer = bool(changed & PATCH_VIEWER) and changed <= PATCH_VIEWER | {"tests/expansions/browser.mjs"}
        snapshot = len(paths) == 1 and PATCH_CARDS.fullmatch(paths[0])
        if (viewer or snapshot) and isolated_assets(base, paths, PATCH_SUITES, end):
            return PATCH_SUITES
    if ARCHIVE in paths:
        if base and isolated_assets(base, paths, ARCHIVE_SUITES):
            return ARCHIVE_SUITES
        return SUITES
    if docs_only(paths):
        return ()
    rules = json.loads((ROOT / "config/change-impact-map.json").read_text())["rules"]
    selected = set(CORE)
    for path in paths:
        if guide(path) or inert(path):
            continue
        # Reader CI runs this script. Nothing else in the fixtures does.
        if path == "ops/smoke-check.sh":
            selected.add("reader-shell")
            continue
        # The mobile layout suite seeds its pages from these files.
        if path == "tests/card-library/support.mjs" or not path.endswith(".mjs") and path.startswith((
                "tests/card-library/", "tests/fixtures/card-library/", "tests/fixtures/bg-timewarp/")):
            selected.update(("card-library", "frontend-perf"))
        # Only the stylesheet has a closed set of consumers. Keep PHP shared.
        if path == TILE_STYLE:
            selected.update(ARENA + STATISTICS + ("card-library", "expansions", "visual-1", "visual-2"))
            continue
        if (not path.startswith(("tests/", "wordpress/mu-plugins/"))
                or path.startswith("wordpress/mu-plugins/hs-card-tile")
                or path == "tests/bg-games/head-plugin.php"):
            return SUITES
        matches = [r for r in rules if r["owner"] in OWNERS and r.get("classified")
                   and any(fnmatch.fnmatchcase(path, p) for p in r["patterns"])]
        if not matches:
            return SUITES
        if PATCH_CARDS.fullmatch(path) or (path.startswith("wordpress/") and path.endswith((".css", ".js", ".php"))):
            selected.update(("visual-1", "visual-2"))
        for rule in matches:
            selected.update(OWNERS[rule["owner"]])
            if rule["owner"] in ("editor-article-images", "article-image-frame"):
                selected.add("editor-media")
            if rule["owner"] == "hearthpulse-users-admin":
                selected.add("admin-perf")
    for halves in (LIBRARY, GALLERY):
        if halves[0] in selected:
            selected.update(halves)
    return tuple(s for s in SUITES if s in selected) if paths else SUITES


def git(*args):
    return subprocess.check_output(["git", *args], cwd=ROOT, timeout=30).decode(errors="surrogateescape")


def parent_commits(rev="HEAD"):
    # git show also looks for renames in a merge. For that it downloads the old versions of the files.
    return git("log", "-1", "--format=%P", rev).split()


def parents(rev="HEAD"):
    fields = parent_commits(rev)
    if len(fields) != 2:
        return None, None, False
    base, head = fields
    return base, head, git("rev-parse", rev + "^{tree}") == git("rev-parse", head + "^{tree}")


def changes(base):
    paths = git("diff", "--name-only", "--no-renames", "-z", base, "HEAD", "--")
    return paths.rstrip("\0").split("\0") if paths else []


def api(endpoint):
    return json.loads(subprocess.check_output(["gh", "api", endpoint], timeout=12))


def successful(item):
    return item["status"] == "completed" and item["conclusion"] == "success"


def jobs_passed(run, results, base, suites, compact, failed=()):
    pr = run["event"] == "pull_request"
    plan_steps = {"Select suites and check prior coverage"}
    required = {
        f"plan ({base if pr else run['head_sha']})": plan_steps,
        "quality-ready": {"Require every selected check to succeed"},
    }
    skipped = {"mutation", "npm-advisories", "reader-package" if pr else "reader-pr"}
    if pr:
        plan_steps.add("Confirm exact PR tree for main")
    if compact:
        plan_steps.update(("Confirm verified PR coverage", "Recheck release controls"))
    elif not pr and suites != SUITES:
        plan_steps.add("Check combined changes")
    if not pr or suites:
        required["code-quality"] = {"Audit locked PHP dependencies"}
        required["reader-pr" if pr else "reader-package"] = {"Test and package the locked Reader dependencies"}
    else:
        skipped.update(("code-quality", "reader-pr"))
    if suites:
        if not compact:
            required["check"] = {"Check repository"}
            required["code-quality"].update(("Check first-party WordPress code quality",
                                             "Build WordPress change impact report"))
        else:
            skipped.add("check")
        for runner, batch in batches(suites).items():
            steps = {SUITE_STEPS[s] for s in batch}
            if len(batch) > 1:
                steps.add("Start WordPress stands side by side")
            required[f"wordpress-integration ({runner})"] = steps
        if "reader-shell" in suites:
            required["wordpress-integration (reader-shell)"].update((
                "Start the analytics check", "Check analytics with intercepted pageviews in Chromium"))
    else:
        skipped.update(("check", "wordpress-integration (${{ matrix.suite }})"))
    jobs = results["jobs"]
    if not (isinstance(jobs, list) and type(results["total_count"]) is int
            and results["total_count"] == len(jobs) == len(required) + len(skipped)
            and len({j["id"] for j in jobs}) == len(jobs)
            and {j["name"] for j in jobs} == required.keys() | skipped):
        return False
    for job in jobs:
        if not (type(job["id"]) is int and job["id"] > 0
                and type(job["run_id"]) is int and job["run_id"] == run["id"]
                and type(job["run_attempt"]) is int and job["run_attempt"] == run["run_attempt"]
                and job["workflow_name"] == run["name"] and job["head_sha"] == run["head_sha"]
                and job["head_branch"] == run["head_branch"]):
            return False
        if job["name"] in skipped:
            if job["status"] != "completed" or job["conclusion"] != "skipped":
                return False
            continue
        if job["name"] in failed:
            if job["status"] != "completed" or job["conclusion"] != "failure":
                return False
            continue
        if not successful(job):
            return False
        for name in required[job["name"]]:
            matches = [step for step in job["steps"] if step["name"] == name]
            if len(matches) != 1 or not successful(matches[0]):
                return False
    return True


def failed_batches(run, original, base, suites):
    """Only a failed integration and its dependent gate qualify for a targeted rerun."""
    failed = {j["name"] for j in original["jobs"] if j["conclusion"] == "failure"}
    groups = {f"wordpress-integration ({runner})": batch for runner, batch in batches(suites).items()}
    if not (failed & groups.keys() and failed - groups.keys() == {"quality-ready"}
            and jobs_passed(dict(run, run_attempt=1), original, base, suites, False, failed)):
        return False
    return tuple(s for name, batch in groups.items() if name in failed for s in batch)


def coverage(repo, base, sha, event="merge_group", suites=SUITES, head=None, paths=None, *,
             allow_retry=False, combined_head=None):
    """Return suites to repeat, False for invalid evidence, None only for a missing run."""
    root = f"repos/{repo}/actions"
    listing = api(f"{root}/workflows/quality.yml/runs?event={event}&head_sha={sha}&per_page=1")
    count, runs = listing["total_count"], listing["workflow_runs"]
    if type(count) is not int or not isinstance(runs, list) or count != len(runs):
        return False
    if count == 0:
        return None
    if count != 1 or not all(re.fullmatch("[0-9a-f]{40}", value) for value in (base, sha)):
        return False
    run = runs[0]
    if not (type(run["id"]) is int and run["id"] > 0 and run["event"] == event
            and run["name"] == "Quality" and run["path"] == ".github/workflows/quality.yml"
            and type(run["workflow_id"]) is int and run["workflow_id"] == QUALITY_WORKFLOW_ID
            and run["repository"]["full_name"] == repo
            and run["head_repository"]["full_name"] == repo and run["head_sha"] == sha
            and (event == "pull_request" or re.fullmatch(
                rf"gh-readonly-queue/main/pr-[1-9][0-9]*-{base}", run["head_branch"]))
            and type(run["run_attempt"]) is int and successful(run)
            and (run["run_attempt"] == 1 or (allow_retry and event == "pull_request" and run["run_attempt"] == 2))):
        return False
    now = datetime.now(timezone.utc)
    if not (now - timedelta(days=1) <= datetime.fromisoformat(run["created_at"])
            <= datetime.fromisoformat(run["updated_at"]) <= now):
        return False
    # Pin the jobs to this attempt and re-read the current run after fetching
    # them. Never combine successful jobs across partial reruns.
    endpoint = f"{root}/runs/{run['id']}"
    attempt = run["run_attempt"]
    results = api(f"{endpoint}/attempts/{attempt}/jobs?per_page=100")
    markers = {step["name"] for job in results["jobs"]
               if event == "merge_group" and job["name"] == f"plan ({sha})"
               for step in job["steps"] if successful(step)}
    compact = "Confirm verified PR coverage" in markers
    if compact:
        # Reconstruct the expected queue matrix independently on main.
        if not head or "Check combined changes" in markers:
            return False
        suites = pr_rechecks(repo, base, head, paths, sha)
        if suites is False:
            return False
    elif "Check combined changes" in markers:
        if not combined_head:
            return False
        suites = combined_suites(repo, base, combined_head)
        if suites is False:
            return False
    if not jobs_passed(run, results, base, suites, compact):
        return False
    repeat = ()
    if attempt == 2:
        # The current attempt must prove *all* steps on its own. The first
        # attempt can only add work, never supply a missing successful step.
        original = api(f"{endpoint}/attempts/1/jobs?per_page=100")
        repeat = failed_batches(run, original, base, suites)
    latest = api(endpoint)
    if not all(type(latest[key]) is type(run[key]) and latest[key] == run[key] for key in (
        "id", "run_attempt", "event", "name", "path", "workflow_id", "head_sha", "head_branch",
        "status", "conclusion", "created_at", "updated_at", "repository", "head_repository",
    )):
        return False
    return repeat


def reusable(repo, base, head, suites=SUITES):
    return coverage(repo, base, head, "pull_request", suites) == ()


# Public assets enqueued by the page controllers. Do not infer this from
# the folder name: several MU modules also register editor and admin scripts.
PAGE_ASSETS = {
    "archetypes": {"archetypes.css", "archetypes.js"},
    "arena-card-tiers": {"card-tiers.css", "card-tiers.js"},
    "arena-class-tiers": {"tiers.css", "tiers.js"},
    "arena-legendaries": {"legendaries.css", "legendaries.js"},
    "assemble": {"assemble.css", "assemble.js"},
    "bg-heroes": {"heroes.css", "heroes.js"},
    "bg-timewarp": {"timewarp.css", "timewarp.js"},
    "bg-video": {"video.css", "video.js"},
    "card-library": {"library.css", "library.js", "versions.js"},
    "expansions": {"expansions.css", "patches.css", "patches.js"},
    "matchups": {"matchups.css", "matchups.js"},
    "meta": {"meta.css"},
}
PAGE_PATHS = {page: {f"wordpress/mu-plugins/hs-{page}/{name}" for name in files}
              for page, files in PAGE_ASSETS.items()}
# One part of a page's browser test. Its measurements run only at night, and
# the other two names are read outside the page.
PAGE_TEST = re.compile(r"tests/([a-z-]+)/(?!(?:perf|support|frame-metrics)\.mjs)[a-z-]+\.mjs")


def one_card_rename(base, path):
    # Compare raw Git blobs, not parsed values (which may hide duplicate keys).
    # All bytes outside one plain name must match, including IDs and artwork.
    name = re.compile(r'"name":"([^"\\<>&\x00-\x1f]{1,120})"')
    before, after = (git("show", f"{rev}:{path}") for rev in (base, "HEAD"))
    old, new = name.split(before), name.split(after)
    # Even positions are unchanged context, odd positions are the names.
    return (old[::2] == new[::2] and
            sum(a != b for a, b in zip(old[1::2], new[1::2])) == 1)


def archive_exception(base):
    # Only insert or remove one early return at the start of this private
    # predicate. No PHP closing tags in comments, no other changed bytes.
    signature = "\tprivate static function has_notice( WP_Post $post ): bool {\n"
    guard = re.compile(r"(?:\t\t// [^?\r\n]+\n)?\t\tif \( [1-9][0-9]{0,9} === \$post->ID \) \{\n"
                       r"\t\t\treturn false;\n\t\t\}\n")
    before, after = (git("show", f"{rev}:{ARCHIVE}") for rev in (base, "HEAD"))
    short, long = sorted((before, after), key=len)
    start, found, body = long.partition(signature)
    return bool(found and guard.match(body) and short == start + signature + guard.sub("", body, count=1))


def regular_changes(base, end, *, allow_docs=False):
    raw = git("diff", "--raw", "--no-renames", "--ignore-submodules=none", "-z", base, end, "--").split("\0")
    paths = raw[1::2]
    if not paths or raw[-1] or len(raw) % 2 == 0:
        return []
    for row, path in zip(raw[:-1:2], paths):
        if allow_docs and documentation(path) and row.startswith(":000000 100644 ") and row.endswith(" A"):
            continue
        if not (row.startswith(":100644 100644 ") and row.endswith(" M")):
            return []
    return paths


def isolated_assets(base, paths, suites, end="HEAD"):
    code = [path for path in paths if not documentation(path)]
    if not code or (ARCHIVE in code and not set(code) <= ARCHIVE_FILES):
        return False
    # Validate the entire raw diff before ignoring a companion guide.
    if regular_changes(base, end, allow_docs=True) != list(paths):
        return False
    paths = code
    if len(paths) == 1 and PATCH_CARDS.fullmatch(paths[0]):
        return "expansions" in suites and one_card_rename(base, paths[0])

    # A companion test must belong to the changed page and run in this PR.
    # Treat the shared stylesheet separately and require all four consumers.
    changed = set(paths)
    if ARCHIVE in changed:
        return suites == ARCHIVE_SUITES and archive_exception(base)
    if TILE_STYLE in changed:
        owners = TILE_PAGES
        assets = {TILE_STYLE}
    else:
        owners = [page for page, files in PAGE_PATHS.items() if files & changed]
        if len(owners) != 1:
            return False
        assets = PAGE_PATHS[owners[0]].copy()
    for page in owners:
        if page not in suites:
            return False
        assets.add(f"tests/test_{page.replace('-', '_')}.py")
    parts = {path for path in changed if (part := PAGE_TEST.fullmatch(path)) and part[1] in owners}
    return changed <= assets | parts


def ships_no_page_code(paths):
    return all(path == "ops/smoke-check.sh" or path.startswith("tests/") or inert(path) or guide(path)
               for path in paths)


def pr_rechecks(repo, base, head, paths, end="HEAD"):
    if not paths:
        return False
    suites = select(paths, base, end)
    if (suites and not wide(suites) and not ships_no_page_code(paths)
            and not isolated_assets(base, paths, suites, end)):
        return False
    repeat = coverage(repo, base, head, "pull_request", suites, allow_retry=True)
    return repeat if isinstance(repeat, tuple) else False


def page_suites(paths, base, end):
    # Exclude even companion tests and shared assets on this path.
    changed = set(paths)
    for page, files in PAGE_PATHS.items():
        if changed and changed <= files:
            suites = select(paths, base, end)
            return suites if page in suites and suites != SUITES else False
    return False


def combined_suites(repo, base, head):
    # Exactly one intervening merge, with a tree identical to its PR. The
    # current PR must branch directly from the old main. Depth three suffices.
    old, prior, exact = parents(base)
    if not exact or parent_commits(head) != [old]:
        return False
    suites = page_suites(regular_changes(old, head), old, head)
    prior_paths = regular_changes(old, base, allow_docs=True)
    prior_suites = () if docs_only(prior_paths) else page_suites(prior_paths, old, base)
    if not suites or prior_suites is False:
        return False
    if (set(suites) & set(prior_suites)) - {*CORE, "visual-1", "visual-2"}:
        return False
    # Rebuild the clean merge offline. Reject conflicts, extra edits or
    # dropped changes even when all reported paths look independent.
    if git("merge-tree", "--write-tree", base, head) != git("rev-parse", "HEAD^{tree}"):
        return False
    # Never follow a chain of combined groups. Only the outer main lookup
    # supplies combined_head. A compact predecessor also needs its own PR.
    if (not reusable(repo, old, head, suites)
            or coverage(repo, old, base, head=prior, paths=prior_paths) != ()):
        return False
    return tuple(s for s in SUITES if s in suites or s in prior_suites)


def squash_head(repo, sha, before):
    # Squash merges have no second parent. Only accept GitHub's merged PR
    # association and verify Git tree equality independently of its title.
    if parent_commits() != [before]:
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
    if event == "pull_request" and base and base != env["PR_BASE"] and head == env["PR_HEAD"]:
        # The event may still name an older base. GitHub tests a merge with the
        # current one. Such a run names the wrong base, so main never reuses it.
        return plan({**env, "PR_BASE": base})[0], False, False
    if event == "pull_request" and base and base == env["PR_BASE"] and head == env["PR_HEAD"]:
        suites = select(changes(base), base)
        if suites != SUITES:
            # A sparse checkout has no old versions of the changed files. Fetch them all
            # here, where a failure means a full run. The checks below then stay offline.
            git("diff", "--numstat", "--no-renames", base, "HEAD", "--")
        return suites, same_tree, False
    if event == "merge_group":
        if (base and env.get("GITHUB_RUN_ATTEMPT") == "1"
                and env.get("GROUP_TARGET") == "refs/heads/main" and env.get("GROUP_BASE") == base
                and re.fullmatch(rf"refs/heads/gh-readonly-queue/main/pr-[1-9][0-9]*-{base}", env["GITHUB_REF"])):
            if not same_tree:
                suites = combined_suites(env["GITHUB_REPOSITORY"], base, head)
                return (suites, False, False) if suites else FULL
            repeat = pr_rechecks(env["GITHUB_REPOSITORY"], base, head, changes(base))
            if repeat is not False:
                return repeat, False, True
        return FULL
    if (event != "push" or env["GITHUB_REF"] != "refs/heads/main" or env.get("GITHUB_RUN_ATTEMPT") != "1"
            or not env.get("GITHUB_SHA") or not env.get("BEFORE")):
        return FULL
    repo, sha, before = env["GITHUB_REPOSITORY"], env["GITHUB_SHA"], env["BEFORE"]
    if base and base != before:
        return FULL
    paths = changes(before)
    if base:
        # A merge queue tests the actual merge commit, even if its second
        # parent's tree differs. A PR run can only prove the latter tree.
        queued = coverage(repo, base, sha, head=head if same_tree else None, paths=paths,
                          combined_head=None if same_tree else head)
        if queued is not None:
            return ((), False, True) if queued == () else FULL
    # CI changes need a verified queue run for the *actual* push SHA.
    # No direct PR or squash fallback, even if a PR has complete coverage.
    if any(p.startswith((".github/", "ops/ci/")) for p in paths):
        return FULL
    if base:
        if not same_tree:
            return FULL
        # Without a queue run accept the PR run on the terms the queue used.
        repeat = pr_rechecks(repo, before, head, paths)
        if repeat is not False:
            return repeat, False, True
    else:
        head = squash_head(repo, sha, before)
        if not head:
            return FULL
    covered = select(paths, before)
    if covered and reusable(repo, before, head, covered):
        return tuple(s for s in SUITES if s not in covered), False, True
    return FULL


def safe_plan(env):
    if env.get("GITHUB_EVENT_NAME") in ("schedule", "workflow_dispatch"):
        return tuple(SUITE_STEPS), False, False
    try:
        if git("rev-parse", "HEAD").strip() != env["GITHUB_SHA"]:
            return FULL
        return plan(env)
    except (OSError, ValueError, TypeError, KeyError, RecursionError, subprocess.SubprocessError) as error:
        print(f"::warning::Incomplete Quality evidence ({type(error).__name__}), running all checks.")
        return FULL


if __name__ == "__main__":
    suites, exact, reuse = safe_plan(os.environ)
    docs = os.environ["GITHUB_EVENT_NAME"] == "pull_request" and not suites and not reuse
    combined = os.environ["GITHUB_EVENT_NAME"] == "merge_group" and not reuse and suites != SUITES
    if docs:
        git("diff", "--check", parents()[0], "HEAD", "--")
    focused = (exact and suites and suites != SUITES
               and isolated_assets(os.environ["PR_BASE"], changes(os.environ["PR_BASE"]), suites))
    print(f"Reuse verified Quality jobs: {reuse}. Matrix: {', '.join(suites)}")
    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        # Keep a valid, non-empty matrix even when the job is skipped.
        print(f"focused={json.dumps(bool(focused))}", file=output)
        print(f"combined={json.dumps(combined)}", file=output)
        print(f"docs={json.dumps(docs)}", file=output)
        print(f"integration={json.dumps(bool(suites))}", file=output)
        runners = batches(suites)
        groups = {runner: batch for runner, batch in runners.items() if len(batch) > 1}
        print(f"suites={json.dumps(list(runners) or ['behaviour'])}", file=output)
        print(f"groups={json.dumps(groups)}", file=output)
        print(f"exact={json.dumps(exact)}", file=output)
        print(f"reuse={json.dumps(reuse)}", file=output)
