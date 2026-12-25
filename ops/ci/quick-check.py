"""Select related tests during editing and revalidate isolated preflight changes."""
import os
import re
import subprocess
import sys
from pathlib import Path

if __name__ == "__main__":
    import quality_plan as plan
else:
    from ops.ci import quality_plan as plan


def checks(paths):
    modules = set()
    for path in paths:
        if plan.documentation(path):
            continue
        # Cross-page contracts, the live-host guard and the search for silent
        # waits live outside page modules.
        if path.startswith("tests/"):
            modules.update(("tests.test_browser_stability", "tests.test_fixture_browser"))
        if path.endswith(".css"):
            modules.update(("tests.test_css_charset", "tests.test_tool_ui"))
        if path.endswith(".js"):
            modules.add("tests.test_soft_nav")
        if path == "ops/ci/quick-check.py":
            modules.add("tests.test_ci_flow")
        elif path in ("ops/ci/quality_plan.py", ".github/workflows/quality.yml"):
            modules.update(("tests.test_quality_plan", "tests.test_release_pipeline_speed", "tests.test_ci_lanes"))
        elif path == "ops/ci/lanes.sh":
            modules.add("tests.test_ci_lanes")
        elif path == "ops/ci/release_queue.py":
            modules.add("tests.test_release_queue")
        elif path in plan.ARCHIVE_FILES:
            modules.update(("tests.test_seo_audit_fixes", "tests.test_seo_article"))
        elif plan.PATCH_CARDS.fullmatch(path) and Path(path).is_file():
            modules.update(("tests.test_expansions", "tests.test_category_archive"))
            # These regressions read fixed snapshots, not the entire archive.
            if path.endswith("/36.6.json"):
                modules.add("tests.test_patch_card_text")
            if path.endswith("/37.2.2.json"):
                modules.add("tests.test_patch_news.PageCandidate")
        elif path == plan.TILE_STYLE and Path(path).is_file():
            modules.update("tests.test_" + page.replace("-", "_") for page in plan.TILE_PAGES)
        elif asset := (re.fullmatch(r"(?:wordpress/mu-plugins/hs-|tests/)([a-z-]+)/[a-z0-9.-]+\.(?:css|js)", path)
                       or plan.PAGE_TEST.fullmatch(path)):
            module = asset[1].replace("-", "_")
            if not Path(f"tests/test_{module}.py").is_file() or not Path(path).is_file():
                return None
            if path.endswith(".mjs"):
                modules.add("tests.test_suite_parts")
            modules.update("tests." + f.stem for f in Path("tests").glob(f"test_{module}*.py"))
        elif re.fullmatch(r"tests/test_\w+\.py", path) and Path(path).is_file():
            modules.add("tests." + Path(path).stem)
        else:
            return None
    return sorted(modules)


def run_checks(changed, modules):
    for path in changed:
        if path.endswith((".js", ".mjs")):
            subprocess.run(["node", "--check", path], check=True)
        elif path.endswith(".php"):
            subprocess.run(["php", "-l", path], check=True)
    subprocess.run([sys.executable, "-B", "-m", "unittest", *modules], check=True)


def preflight(hosted):
    # 77 tells the local scheduler to take the full slot. On hosted jobs
    # unexpected drift is an error, never a successful empty check.
    head = plan.git("rev-parse", "HEAD").strip()
    if hosted:
        base = os.environ["PR_BASE"]
        if (os.environ["GITHUB_EVENT_NAME"] != "pull_request" or os.environ["GITHUB_SHA"] != head
                or plan.parents() != (base, os.environ["PR_HEAD"], True)):
            return 1
    else:
        if os.environ.get("CI") or os.environ.get("GITHUB_ACTIONS"):
            return 77
        try:
            base = plan.git("rev-parse", "--verify", "origin/main^{commit}").strip()
        except subprocess.CalledProcessError:
            return 77
        if plan.git("merge-base", head, base).strip() != base:
            return 77
    changed = plan.changes(base)
    suites = plan.select(changed, base)
    if not hosted and plan.docs_only(changed):
        if plan.regular_changes(base, head, allow_docs=True) != changed:
            return 77
        modules = []
    elif suites and suites != plan.SUITES and plan.isolated_assets(base, changed, suites):
        modules = checks(changed)
        if not modules:
            return 77
    else:
        return 77
    if plan.git("status", "--porcelain", "--untracked-files=normal"):
        return 77
    plan.git("diff", "--check", base, head, "--")
    if modules:
        run_checks(changed, modules)
        subprocess.run(["make", "contract-check"], check=True)
    if head != plan.git("rev-parse", "HEAD").strip() or plan.git("status", "--porcelain"):
        return 1
    print(f"Focused checks passed for {head} ({len(modules)} modules).")
    return 0


def main():
    def git(*args):
        return subprocess.check_output(["git", *args]).decode(errors="surrogateescape").rstrip("\0")

    base = git("merge-base", "origin/main", "HEAD").strip()
    git("diff", "--check", base, "--")
    paths = [git("diff", "--name-only", "--no-renames", "-z", base, "--"),
             git("ls-files", "--others", "--exclude-standard", "-z")]
    changed = [p for group in paths for p in group.split("\0") if p]
    if not changed:
        print("No changes since the merge base with origin/main. No tests run.")
        return
    modules = checks(changed)
    if modules is None:
        sys.exit("Quick checks do not cover all changed paths. Run a focused test now and make check before push.")
    if modules:
        run_checks(changed, modules)
    else:
        print("Documentation diff checked. Run make check before push.")


if __name__ == "__main__":
    if sys.argv[1:] in (["--preflight"], ["--pr"]):
        sys.exit(preflight(sys.argv[1] == "--pr"))
    if sys.argv[1:]:
        sys.exit("Unexpected quick-check arguments")
    main()
