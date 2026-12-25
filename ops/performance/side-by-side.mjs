// Runs `work` for every item, HS_BROWSER_JOBS of them at once (integration_browsers in ops/integration/scope.sh).
// One, the default, takes them in turn: a run that judges time leaves the machine to a single page.
export async function sideBySide(items, work, jobs = Number(process.env.HS_BROWSER_JOBS || 1)) {
  const results = [];
  const queue = items.entries();
  await Promise.all(Array.from({ length: jobs }, async () => {
    for (const [index, item] of queue) results[index] = await work(item);
  }));
  return results;
}

// A part with pages of its own starts beside the rest of its script. With one job it waits until the script calls
// for its end: `const phone = aside(async () => { ... }); ...; await phone();` An error of the part comes out there,
// where the script saves its report.
export function aside(work, jobs = Number(process.env.HS_BROWSER_JOBS || 1)) {
  const started = jobs > 1 ? work() : null;
  started?.catch(() => {});
  return () => started ?? work();
}
