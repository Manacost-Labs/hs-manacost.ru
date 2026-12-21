"""Local edit loop only. Never used as evidence for deployment or PR reuse."""
import re
import subprocess
import sys
from pathlib import Path


def checks(paths):
    modules = set()
    for path in paths:
        if path == "README.md" or path.startswith("docs/") and path.endswith(".md"):
            continue
        if path == "ops/ci/quick-check.py":
            modules.add("tests.test_ci_flow")
        elif path in ("ops/ci/quality_plan.py", ".github/workflows/quality.yml"):
            modules.update(("tests.test_quality_plan", "tests.test_release_pipeline_speed"))
        elif path == "ops/ci/release_queue.py":
            modules.add("tests.test_release_queue")
        elif asset := re.fullmatch(r"wordpress/mu-plugins/hs-([a-z-]+)/[a-z0-9.-]+\.(?:css|js)", path):
            module = asset[1].replace("-", "_")
            if not Path(f"tests/test_{module}.py").is_file() or not Path(path).is_file():
                return None
            modules.update("tests." + f.stem for f in Path("tests").glob(f"test_{module}*.py"))
        elif re.fullmatch(r"tests/test_\w+\.py", path) and Path(path).is_file():
            modules.add("tests." + Path(path).stem)
        else:
            return None
    return sorted(modules)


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
        for path in changed:
            if path.endswith(".js"):
                subprocess.run(["node", "--check", path], check=True)
        subprocess.run([sys.executable, "-B", "-m", "unittest", *modules], check=True)
    else:
        print("Documentation diff checked. Run make check before push.")


if __name__ == "__main__":
    main()
