#!/usr/bin/env python3
"""Audit project AI skills without loading secrets or runtime data."""

from __future__ import annotations

import argparse
import ast
import hashlib
import json
import os
import re
import shutil
import subprocess
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

ALLOWED_FRONTMATTER = {"name", "description", "license", "allowed-tools", "metadata"}
NAME_PATTERN = re.compile(r"^[a-z0-9]+(?:-[a-z0-9]+)*$")
GIT_SHA_PATTERN = re.compile(r"^[0-9a-f]{40}$")
MARKDOWN_LINK_PATTERN = re.compile(r"(?<!!)\[[^]]*]\(([^)]+)\)")
MAX_SKILL_LINES = 500
# Agents list every description at session start and drop the ones over budget.
MAX_DESCRIPTION_CHARS = 240
CODE_SPAN_PATTERN = re.compile(r"`([^`\n]+)`")
FENCE_PATTERN = re.compile(r"^```.*?^```", re.DOTALL | re.MULTILINE)
REPO_PATH_PATTERN = re.compile(
    r"(?<![\w./-])((?:wordpress|ops|docs|config|tests|services|\.agents|\.github)/[\w./*{},@-]+)([<$]?)")
MODULE_FILE_PATTERN = re.compile(r"^((?:hs|manacost)-[\w-]+(?:\.php|/[\w./-]*))$")
# Constants such as HS_S3_DELETE_LOCAL carry no lower-case letter and are not classes.
SYMBOL_PATTERN = re.compile(r"\b((?:HS|Manacost)_(?=[A-Z]\w*[a-z])[A-Z]\w*)(?:::\$?(\w+))?")
MAKE_PATTERN = re.compile(r"(?<![\w-])make ([a-z][a-z0-9-]+)")
SKILL_NAME_PATTERN = re.compile(r"^(?:wordpress|newspaper|hearthpulse|hearthstone)-[a-z0-9-]+$")
# Plugins that guides still name although production does not run them: plugin slug => wording.
RETIRED_PLUGINS = {
    "all-in-one-seo-pack": re.compile(r"\bAIOSEO\b|All in One SEO"),
    "redirection": re.compile(r"\bRedirection\b"),
    "td-cloud-library": re.compile(r"Cloud Library"),
}
NEGATION_PATTERN = re.compile(r"\b(?:не|нет|not|no|inactive)\b", re.IGNORECASE)
PROJECT_GUIDES = ("AGENTS.md", "docs/tool-ui-system.md")
GLOBAL_SKILL_ROOTS = (Path.home() / ".agents/skills", Path("/opt/ai-agent-resources/skills"))


@dataclass
class AuditResult:
    errors: list[str] = field(default_factory=list)
    warnings: list[str] = field(default_factory=list)
    skills: int = 0
    scripts: int = 0

    def error(self, message: str) -> None:
        self.errors.append(message)

    def warning(self, message: str) -> None:
        self.warnings.append(message)


def parse_frontmatter(path: Path, result: AuditResult) -> tuple[dict[str, str], str]:
    text = path.read_text(encoding="utf-8")
    match = re.match(r"^---\n(.*?)\n---(?:\n|$)", text, re.DOTALL)
    if match is None:
        result.error(f"{path}: missing or malformed YAML frontmatter")
        return {}, text

    raw = match.group(1)
    keys = re.findall(r"(?m)^([A-Za-z0-9_-]+):(?:\s|$)", raw)
    unexpected = sorted(set(keys) - ALLOWED_FRONTMATTER)
    if unexpected:
        result.error(f"{path}: unsupported frontmatter keys: {', '.join(unexpected)}")

    values: dict[str, str] = {}
    lines = raw.splitlines()
    for index, line in enumerate(lines):
        field_match = re.match(r"^([A-Za-z0-9_-]+):\s*(.*)$", line)
        if field_match is None:
            continue
        key, value = field_match.groups()
        if value in {">", ">-", "|", "|-"}:
            continuation: list[str] = []
            for following in lines[index + 1 :]:
                if following and not following.startswith((" ", "\t")):
                    break
                if following.strip():
                    continuation.append(following.strip())
            value = " ".join(continuation)
        values[key] = value.strip().strip("\"'")

    return values, text[match.end() :]


def audit_openai_metadata(skill_dir: Path, skill_name: str, result: AuditResult) -> None:
    metadata_path = skill_dir / "agents/openai.yaml"
    if not metadata_path.is_file():
        result.error(f"{skill_name}: agents/openai.yaml is required")
        return

    text = metadata_path.read_text(encoding="utf-8")
    if not re.search(r"(?m)^interface:\s*$", text):
        result.error(f"{metadata_path}: interface section is required")

    fields: dict[str, str] = {}
    for name in ("display_name", "short_description", "default_prompt"):
        match = re.search(rf'(?m)^  {name}:\s*"([^"]+)"\s*$', text)
        if match is None:
            result.error(f"{metadata_path}: quoted interface.{name} is required")
            continue
        fields[name] = match.group(1)

    short_description = fields.get("short_description", "")
    if short_description and not 25 <= len(short_description) <= 64:
        result.error(
            f"{metadata_path}: short_description must contain 25-64 characters"
        )
    prompt = fields.get("default_prompt", "")
    if prompt and f"${skill_name}" not in prompt:
        result.error(f"{metadata_path}: default_prompt must mention ${skill_name}")


def audit_markdown_links(skill_dir: Path, result: AuditResult) -> None:
    for markdown in skill_dir.rglob("*.md"):
        text = markdown.read_text(encoding="utf-8")
        for raw_target in MARKDOWN_LINK_PATTERN.findall(text):
            target = raw_target.strip().strip("<>")
            if not target or target.startswith(("#", "http://", "https://", "mailto:")):
                continue
            target = target.split("#", 1)[0]
            if not target:
                continue
            resolved = (markdown.parent / target).resolve()
            if not resolved.exists():
                result.error(f"{markdown}: broken local link: {raw_target}")


@dataclass
class RepositoryFacts:
    """What the project guides may refer to, read from the sources once."""

    root: Path
    skills: set[str]
    plugins: set[str]
    targets: set[str]
    classes: dict[str, str]

    @classmethod
    def load(cls, root: Path, skills: set[str]) -> RepositoryFacts:
        makefile = root / "Makefile"
        targets = set(re.findall(r"(?m)^([a-z][a-z0-9-]*):", makefile.read_text(encoding="utf-8"))) if makefile.is_file() else set()
        inventory = root / "config/wordpress-plugins.json"
        plugins = {item["slug"] for item in json.loads(inventory.read_text(encoding="utf-8"))["plugins"]} if inventory.is_file() else set()
        classes: dict[str, str] = {}
        for php in (root / "wordpress").glob("*plugins/**/*.php"):
            source = php.read_text(encoding="utf-8", errors="replace")
            for name in re.findall(r"(?m)^\s*(?:abstract |final )*(?:class|trait|interface) ((?:HS|Manacost)_\w+)", source):
                classes[name] = classes.get(name, "") + source
        return cls(root, skills, plugins, targets, classes)

    def has_path(self, target: str) -> bool:
        braces = re.search(r"\{([^{}]*)\}", target)
        if braces:
            return all(self.has_path(target[: braces.start()] + option + target[braces.end() :])
                       for option in braces.group(1).split(","))
        if "*" in target:
            # pathlib accepts "**" only as a whole folder name, so docs/**.md is read as docs/*.md.
            return any(self.root.glob(re.sub(r"(?<=[^/])\*{2,}|\*{2,}(?=[^/])", "*", target.rstrip("/"))))
        return (self.root / target).exists()

    def has_member(self, name: str, member: str, seen: frozenset[str] = frozenset()) -> bool:
        """Look in the class, then in the traits it uses and the classes it extends."""
        source = self.classes.get(name, "")
        if re.search(rf"\b{re.escape(member)}\b", source):
            return True
        seen |= {name}
        return any(self.has_member(other, member, seen)
                   for line in re.findall(r"(?m)\bextends (\w+)|^\s+use ([\w\s,]+)[;{]", source)
                   for other in re.findall(r"\w+", " ".join(line)) if other not in seen)

    def has_module_file(self, target: str) -> bool:
        return any(any((self.root / "wordpress").glob(f"{place}/{target.rstrip('/')}"))
                   for place in ("mu-plugins", "mu-plugins/*", "plugins", "plugins/*"))


def audit_guide_facts(guide: Path, facts: RepositoryFacts, result: AuditResult) -> None:
    """A guide that names a missing file, class, command or skill sends the agent to build its own."""
    text = guide.read_text(encoding="utf-8")
    label = guide.relative_to(facts.root)
    spans = CODE_SPAN_PATTERN.findall(FENCE_PATTERN.sub("", text))
    commands = [line for fence in FENCE_PATTERN.findall(text) for line in fence.splitlines()[1:-1]]
    for code in (*spans, *commands):
        for target, placeholder in REPO_PATH_PATTERN.findall(code):
            if not placeholder and not facts.has_path(target.rstrip(".,")):
                result.error(f"{label}: missing repository path: {target}")
        for target in MAKE_PATTERN.findall(code):
            if target not in facts.targets:
                result.error(f"{label}: unknown make target: {target}")
        for name, member in SYMBOL_PATTERN.findall(code):
            if name not in facts.classes:
                result.error(f"{label}: unknown class: {name}")
            elif member and not facts.has_member(name, member):
                result.error(f"{label}: unknown member: {name}::{member}")
    for code in spans:
        if MODULE_FILE_PATTERN.fullmatch(code) and not facts.has_module_file(code):
            result.error(f"{label}: missing module file: {code}")
        # Imported guides write a skill as `$name`.
        skill = code.removeprefix("$")
        if SKILL_NAME_PATTERN.fullmatch(skill) and skill not in facts.skills:
            result.error(f"{label}: unknown skill: {skill}")
    for number, line in enumerate(text.splitlines(), 1):
        for slug, wording in RETIRED_PLUGINS.items():
            if slug not in facts.plugins and wording.search(line) and not NEGATION_PATTERN.search(line):
                result.error(f"{label}:{number}: presents {slug} as active, but production does not run it")


def audit_skill_resources(skill_dir: Path, result: AuditResult) -> None:
    """A guide or script that no page of the skill mentions is never opened."""
    pages = {path: path.read_text(encoding="utf-8") for path in skill_dir.rglob("*.md")}
    # Skills share helper modules, so an import from any skill script counts as a mention.
    scripts = {path: path.read_text(encoding="utf-8") for path in skill_dir.parent.glob("*/scripts/*.py")}
    for path in sorted(skill_dir.rglob("*")):
        if not path.is_file() or path.name == "SKILL.md" or "__pycache__" in path.parts or path.parent.name == "agents":
            continue
        imported = path.suffix == ".py" and any(
            re.search(rf"\bimport {path.stem}\b|\bfrom {path.stem} import\b", text) for text in scripts.values())
        if not imported and not any(path.name in text for page, text in pages.items() if page != path):
            result.error(f"{path}: no page of the skill mentions this file")
    for page, text in pages.items():
        if re.search(r"\bTODO\b", text):
            result.error(f"{page}: unfinished TODO")


def audit_project_guides(repo_root: Path, result: AuditResult) -> None:
    """Check the facts in guides written here; imported skills keep their upstream wording."""
    try:
        registry = json.loads((repo_root / "config/ai-skills.json").read_text(encoding="utf-8"))
        own = [entry["name"] for entry in registry["project_local"] if entry.get("source") == "project"]
        facts = RepositoryFacts.load(repo_root, {entry["name"] for entry in registry["project_local"]})
    except (OSError, ValueError, KeyError, TypeError) as exc:
        result.error(f"config: cannot check facts in project guides: {exc}")
        return
    for name in own:
        audit_skill_resources(repo_root / ".agents/skills" / name, result)
    guides = [path for name in own for path in sorted((repo_root / ".agents/skills" / name).rglob("*.md"))]
    guides += [repo_root / path for path in PROJECT_GUIDES if (repo_root / path).is_file()]
    for guide in guides:
        audit_guide_facts(guide, facts, result)


def audit_scripts(skill_dir: Path, result: AuditResult) -> None:
    scripts_dir = skill_dir / "scripts"
    if not scripts_dir.is_dir():
        return

    for script in sorted(path for path in scripts_dir.rglob("*") if path.is_file()):
        result.scripts += 1
        data = script.read_bytes()
        if script.suffix in {".sh", ".py"} and b"\r\n" in data:
            result.error(f"{script}: executable source must use LF line endings")

        text = data.decode("utf-8", errors="replace")
        has_shebang = text.startswith("#!")
        if has_shebang and not os.access(script, os.X_OK):
            result.error(f"{script}: shebang script is not executable")

        if script.suffix == ".sh":
            completed = subprocess.run(
                ["bash", "-n", str(script)], capture_output=True, text=True, check=False
            )
            if completed.returncode:
                detail = completed.stderr.strip() or "bash -n failed"
                result.error(f"{script}: {detail}")
        elif script.suffix == ".py":
            try:
                ast.parse(text, filename=str(script))
            except SyntaxError as exc:
                result.error(f"{script}: Python syntax error: {exc}")
        elif script.suffix in {".js", ".mjs"}:
            node = shutil.which("node")
            if node is None:
                result.error(f"{script}: Node.js is required to validate this script")
                continue
            completed = subprocess.run(
                [node, "--check", str(script)], capture_output=True, text=True, check=False
            )
            if completed.returncode:
                detail = completed.stderr.strip() or "node --check failed"
                result.error(f"{script}: {detail}")


def comparable_files(root: Path) -> dict[Path, bytes]:
    comparable: dict[Path, bytes] = {}
    text_suffixes = {
        ".css",
        ".html",
        ".js",
        ".json",
        ".md",
        ".mjs",
        ".php",
        ".scss",
        ".sh",
        ".stub",
        ".txt",
        ".xml",
        ".yaml",
        ".yml",
    }
    for path in root.rglob("*"):
        if not path.is_file() or "__pycache__" in path.parts or path.suffix == ".pyc":
            continue
        data = path.read_bytes()
        if path.suffix in text_suffixes or path.name == "LICENSE":
            data = data.replace(b"\r\n", b"\n")
        comparable[path.relative_to(root)] = data
    return comparable


def audit_registry(repo_root: Path, skill_dirs: list[Path], result: AuditResult,
                   skill_digests: list[str] | None = None) -> None:
    registry_path = repo_root / "config/ai-skills.json"
    try:
        registry: dict[str, Any] = json.loads(registry_path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        result.error(f"{registry_path}: invalid JSON: {exc}")
        return

    entries = registry.get("project_local")
    if not isinstance(entries, list):
        result.error(f"{registry_path}: project_local must be a list")
        return

    registered: dict[str, dict[str, Any]] = {}
    for entry in entries:
        if not isinstance(entry, dict) or not isinstance(entry.get("name"), str):
            result.error(f"{registry_path}: every project_local entry needs a name")
            continue
        name = entry["name"]
        if name in registered:
            result.error(f"{registry_path}: duplicate skill registration: {name}")
        registered[name] = entry

        expected_path = f".agents/skills/{name}/SKILL.md"
        if entry.get("path") != expected_path:
            result.error(f"{registry_path}: {name} path must be {expected_path}")
        if not isinstance(entry.get("required_for"), list) or not entry["required_for"]:
            result.error(f"{registry_path}: {name}.required_for must be non-empty")
        source_commit = entry.get("source_commit")
        if source_commit is not None and (
            not isinstance(source_commit, str) or not GIT_SHA_PATTERN.fullmatch(source_commit)
        ):
            result.error(f"{registry_path}: {name}.source_commit must be a full Git SHA")

    directory_names = {path.name for path in skill_dirs}
    registered_names = set(registered)
    if missing := sorted(directory_names - registered_names):
        result.error(f"{registry_path}: unregistered skill directories: {', '.join(missing)}")
    if missing := sorted(registered_names - directory_names):
        result.error(f"{registry_path}: registered skills without directories: {', '.join(missing)}")

    used = set(registry.get("baseline_for_project_tasks", []))
    used.update(registry.get("baseline_for_code_changes", []))
    used.update(registry.get("supporting_for_code_changes", []))
    routes = registry.get("task_routes", {})
    if not isinstance(routes, dict):
        result.error(f"{registry_path}: task_routes must be an object")
        routes = {}
    by_members: dict[frozenset[str], str] = {}
    for route, skills in routes.items():
        if not isinstance(skills, list) or not skills:
            result.error(f"{registry_path}: task route {route} must be non-empty")
            continue
        if not all(isinstance(name, str) and NAME_PATTERN.fullmatch(name) for name in skills):
            result.error(f"{registry_path}: task route {route} contains invalid skill names")
            continue
        members = frozenset(skills)
        original = by_members.setdefault(members, route)
        if original != route:
            result.error(f"{registry_path}: task route {route} duplicates {original}")
        if len(skills) != len(members):
            result.error(f"{registry_path}: task route {route} contains duplicates")
        used.update(skills)
    if unused := sorted(registered_names - used):
        result.error(f"{registry_path}: registered but unrouted skills: {', '.join(unused)}")

    audit_claude_settings(repo_root, used | registered_names, result)

    external = sorted(used - registered_names)
    if not external:
        return
    if skill_digests is not None:
        missing_external = [name for name in external
                            if hashlib.sha256(name.encode()).hexdigest() not in skill_digests]
    else:
        roots = [root for root in GLOBAL_SKILL_ROOTS if root.is_dir()]
        if not roots:
            result.warning(f"{registry_path}: no global skill catalogs installed, external routes unchecked")
            return

        missing_external = [
            name
            for name in external
            if not NAME_PATTERN.fullmatch(name)
            or not any((root / name / "SKILL.md").is_file() for root in roots)
        ]
    if missing_external:
        result.error(
            f"{registry_path}: routed global skills are unavailable: {', '.join(missing_external)}"
        )


def audit_claude_settings(repo_root: Path, needed: set[str], result: AuditResult) -> None:
    """Project settings must never hide a skill the project uses from Claude Code."""
    path = repo_root / ".claude/settings.json"
    if not path.is_file():
        return
    try:
        impact_map = repo_root / "config/change-impact-map.json"
        if impact_map.is_file():
            rules = json.loads(impact_map.read_text(encoding="utf-8"))["rules"]
            needed = needed.union(*(rule.get("skills", []) for rule in rules))
        overrides = json.loads(path.read_text(encoding="utf-8")).get("skillOverrides", {})
        hidden = sorted(name for name, mode in overrides.items() if mode != "on" and name in needed)
    except (OSError, ValueError, AttributeError, KeyError) as exc:
        result.error(f"{path}: cannot check hidden skills: {exc}")
        return
    if hidden:
        result.error(f"{path}: hides skills the project uses: {', '.join(hidden)}")


def audit_sync(repo_root: Path, canonical: Path, result: AuditResult) -> None:
    synchronized = repo_root / ".claude/skills"
    if not synchronized.is_dir():
        result.error(f"{synchronized}: synchronized skill directory is missing")
    elif comparable_files(canonical) != comparable_files(synchronized):
        result.error(f"{synchronized}: skills are not synchronized with .agents/skills")
    duplicate = repo_root / ".codex/skills"
    if duplicate.exists():
        result.error(f"{duplicate}: Codex already reads .agents/skills; a copy lists every skill twice")


def audit(repo_root: Path, skill_digests: list[str] | None = None) -> AuditResult:
    result = AuditResult()
    canonical = repo_root / ".agents/skills"
    skill_dirs = sorted(path for path in canonical.iterdir() if path.is_dir())
    result.skills = len(skill_dirs)

    for skill_dir in skill_dirs:
        skill_path = skill_dir / "SKILL.md"
        if not skill_path.is_file():
            result.error(f"{skill_dir}: SKILL.md is required")
            continue
        frontmatter, body = parse_frontmatter(skill_path, result)
        name = frontmatter.get("name", "")
        description = frontmatter.get("description", "")
        if name != skill_dir.name:
            result.error(f"{skill_path}: name must match directory {skill_dir.name}")
        if not NAME_PATTERN.fullmatch(name):
            result.error(f"{skill_path}: name must use lowercase hyphen-case")
        if not description:
            result.error(f"{skill_path}: description is required")
        elif "<" in description or ">" in description:
            result.error(f"{skill_path}: description violates skill metadata limits")
        elif len(description) > MAX_DESCRIPTION_CHARS:
            result.error(
                f"{skill_path}: description has {len(description)} characters, "
                f"the limit is {MAX_DESCRIPTION_CHARS}"
            )
        if len(body.strip()) < 100:
            result.error(f"{skill_path}: instruction body is too small to be actionable")
        line_count = len(skill_path.read_text(encoding="utf-8").splitlines())
        if line_count > MAX_SKILL_LINES:
            result.error(
                f"{skill_path}: {line_count} lines exceeds the {MAX_SKILL_LINES}-line context budget"
            )

        audit_openai_metadata(skill_dir, skill_dir.name, result)
        audit_markdown_links(skill_dir, result)
        audit_scripts(skill_dir, result)

    audit_registry(repo_root, skill_dirs, result, skill_digests)
    audit_project_guides(repo_root, result)
    audit_sync(repo_root, canonical, result)
    return result


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "--repo",
        type=Path,
        default=Path(__file__).resolve().parents[2],
        help="repository root",
    )
    parser.add_argument("--json", action="store_true", help="emit machine-readable output")
    parser.add_argument("--origin", action="store_true", help="verify global routes against the origin collector")
    args = parser.parse_args()

    evidence = None
    if args.origin:
        try:
            report = Path("/var/lib/hs-site-audit/report.json")
            evidence = json.loads(report.read_text())["skill_digests"]
            if not isinstance(evidence, list) or not evidence or not all(
                isinstance(value, str) and re.fullmatch(r"[a-f0-9]{64}", value) for value in evidence
            ):
                raise ValueError
        except (OSError, KeyError, TypeError, ValueError):
            parser.error("Missing or invalid origin skill inventory. Check the installed collector.")
    result = audit(args.repo.resolve(), evidence)
    payload = {
        "skills": result.skills,
        "scripts": result.scripts,
        "errors": sorted(result.errors),
        "warnings": sorted(result.warnings),
    }
    if args.json:
        print(json.dumps(payload, ensure_ascii=False, indent=2))
    else:
        for error in payload["errors"]:
            print(f"ERROR: {error}")
        for warning in payload["warnings"]:
            print(f"WARNING: {warning}")
        print(
            f"AI skills audit: {result.skills} skills, {result.scripts} scripts, "
            f"{len(result.errors)} errors, {len(result.warnings)} warnings"
        )
    return 1 if result.errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
