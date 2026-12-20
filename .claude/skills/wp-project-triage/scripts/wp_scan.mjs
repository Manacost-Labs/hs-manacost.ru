// Local adaptation of the pinned WordPress/agent-skills detectors for hs-manacost.ru.
import fs from "node:fs";
import path from "node:path";

const DEFAULT_IGNORES = new Set([
  ".git",
  ".artifacts",
  ".worktrees",
  "node_modules",
  "vendor",
  "dist",
  "build",
  "coverage",
  ".next",
  ".turbo",
]);

function isDirectory(dir) {
  try {
    return fs.lstatSync(dir).isDirectory();
  } catch {
    return false;
  }
}

export function contentRoot(repoRoot) {
  const standard = path.join(repoRoot, "wp-content");
  const source = path.join(repoRoot, "wordpress");
  if (isDirectory(standard) || !isDirectory(source)) return standard;
  const hasContent = ["mu-plugins", "plugins", "themes"].some((name) => isDirectory(path.join(source, name)));
  return hasContent ? source : standard;
}

export function findFilesRecursive(repoRoot, predicate, options = {}) {
  const { maxFiles = 6000, maxDepth = 8, prioritizeContent = true } = options;
  const results = [];
  const queue = [{ dir: repoRoot, depth: 0 }];
  const content = contentRoot(repoRoot);
  // Scan entrypoints before unrelated files, even in a crowded repository root.
  // Both queues share the same depth and file budgets. Never seed a symlink.
  const priority = prioritizeContent && isDirectory(content) ? [{ dir: content, depth: 1 }] : [];
  const mu = path.join(content, "mu-plugins");
  const plugins = path.join(content, "plugins");
  const themes = path.join(content, "themes");
  let visited = 0;

  while (priority.length || queue.length) {
    const { dir, depth } = priority.shift() ?? queue.shift();
    if (depth > maxDepth) continue;

    let entries;
    try {
      entries = fs.readdirSync(dir, { withFileTypes: true });
    } catch {
      continue;
    }

    for (const ent of entries) {
      const fullPath = path.join(dir, ent.name);
      if (ent.isDirectory()) {
        if (DEFAULT_IGNORES.has(ent.name) || (prioritizeContent && fullPath === content)) continue;
        const muSource = fullPath === mu || fullPath.startsWith(mu + path.sep);
        const entrypoints = fullPath === plugins || dir === plugins || fullPath === themes || dir === themes;
        const target = prioritizeContent && (muSource || entrypoints) ? priority : queue;
        target.push({ dir: fullPath, depth: depth + 1 });
        continue;
      }
      if (!ent.isFile()) continue;

      visited += 1;
      if (visited > maxFiles) return { results, truncated: true };
      if (predicate(fullPath)) results.push(fullPath);
    }
  }

  return { results, truncated: false };
}

// WordPress get_file_data() only considers the first 8 KiB of a file.
export function readHeader(filePath) {
  let fd;
  try {
    fd = fs.openSync(filePath, "r");
    const buffer = Buffer.alloc(8192);
    const length = fs.readSync(fd, buffer, 0, buffer.length, 0);
    return buffer.toString("utf8", 0, length);
  } catch {
    return "";
  } finally {
    if (fd !== undefined) fs.closeSync(fd);
  }
}

export function headerValue(contents, label) {
  const match = contents.match(new RegExp(`^[ \\t/*#@]*${label}:(.*)$`, "im"));
  return match?.[1].replace(/(?:\*\/|\?>).*/, "").trim() || null;
}
