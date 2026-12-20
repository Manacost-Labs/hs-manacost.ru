"""Local edit loop only. Never used as evidence for deployment or PR reuse."""
import re
import subprocess
import sys
from pathlib import Path


def checks(paths):
    if not paths:
        return None
    modules = set()
    for path in paths:
        if path == "README.md" or path.startswith("docs/") and path.endswith(".md"):
            continue
        if path in ("ops/ci/quality_plan.py", ".github/workflows/quality.yml"):
            modules.update(("tests.test_quality_plan", "tests.test_release_pipeline_speed"))
        elif path == "ops/ci/release_queue.py":
            modules.add("tests.test_release_queue")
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
    modules = checks([p for group in paths for p in group.split("\0") if p])
    if modules is None:
        subprocess.run(["make", "check"], check=True)
    elif modules:
        subprocess.run([sys.executable, "-B", "-m", "unittest", *modules], check=True)
    else:
        print("Documentation diff checked. Run make check before push.")


if __name__ == "__main__":
    main()
