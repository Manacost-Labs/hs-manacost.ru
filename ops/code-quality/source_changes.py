"""Read the same project files for both sides of a quality comparison."""
from __future__ import annotations

import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "contracts"))
from wordpress_sources import ROOT, is_source, source_roots


def _names(*args: str) -> set[str]:
    return set(subprocess.check_output(["git", *args], cwd=ROOT, text=True).split("\0")) - {""}


class Sources:
    def __init__(self, base: str, roots: list[Path], suffixes: tuple[str, ...]):
        self.base = base
        self.roots = [str(root.relative_to(ROOT)) for root in roots]

        def included(name):
            path = Path(name)
            return any(is_source(path, Path(root), suffixes) for root in self.roots)

        new = _names("ls-files", "--others", "--exclude-standard", "-z", "--", *self.roots)
        changed = _names("diff", "--no-renames", "--name-only", "-z", base, "--", *self.roots)
        self.changed = {name for name in new | changed if included(name)}
        self.current: set[str] = set()
        self.previous: set[str] = set()
        if not self.changed:
            return

        # Download old blobs together on partial clones. A failed search must fail the gate.
        subprocess.run(["git", "diff", "--shortstat", "--no-renames", base, "--", *sorted(self.changed)],
                       check=True, cwd=ROOT, stdout=subprocess.DEVNULL)
        tracked = _names("ls-files", "-z", "--", *self.roots)
        self.current = {name for name in tracked | new if included(name) and (ROOT / name).is_file()}
        self.previous = {name for name in _names("ls-tree", "-r", "--name-only", "-z", base, "--", *self.roots)
                         if included(name)}
        for name in self.current:
            if (ROOT / name).is_symlink() or not (ROOT / name).resolve().is_relative_to(ROOT):
                raise ValueError(f"Unexpected linked project source {name}")

    def before(self, name: str) -> bytes:
        if name in self.changed:
            return subprocess.check_output(["git", "show", f"{self.base}:{name}"], cwd=ROOT)
        return (ROOT / name).read_bytes()
