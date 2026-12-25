// Runs the parts of one suite as separate Node processes inside its single browser container:
//   node tests/support/run-parts.mjs tests/card-library/browser.mjs tests/card-library/widths.mjs
// A container for every part is no option: starting or stopping one changes the host network, and
// browsers already at work lose their requests.
//
// HS_BROWSER_JOBS says how many parts run at once. One is the default: a shared server stays as
// free as before, and a run that judges time leaves the machine to the part it measures.
import { spawn } from 'node:child_process';

const jobs = process.env.HS_BROWSER_JOBS || '1';
const parts = process.argv.slice(2).map(script => ({ script, text: '', done: false, failed: false }));
if (!/^[1-8]$/.test(jobs)) throw new Error('HS_BROWSER_JOBS must be a number from 1 to 8');
if (!parts.length) throw new Error('No parts to run');
const seconds = since => ((performance.now() - since) / 1000).toFixed(1);

// The log keeps the order of the list: the first unfinished part prints live, the others wait.
let shown = 0;
const say = (part, text) => {
    part.text += text;
    while (shown < parts.length) {
        process.stdout.write(parts[shown].text);
        parts[shown].text = '';
        if (!parts[shown].done) return;
        shown++;
    }
};

const run = part => new Promise(resolve => {
    const started = performance.now();
    const child = spawn(process.execPath, [part.script], { stdio: ['ignore', 'pipe', 'pipe'] });
    say(part, `== ${part.script}\n`);
    for (const stream of [child.stdout, child.stderr]) {
        stream.setEncoding('utf8').on('data', text => say(part, text));
    }
    child.on('close', (code, signal) => {
        part.done = true;
        part.failed = code !== 0;
        const result = part.failed ? `failed with ${signal || 'code ' + code}` : 'passed';
        say(part, `== ${part.script} ${result} in ${seconds(started)} s\n`);
        resolve();
    });
});

// Every part runs, also after a failure, so one run shows everything that is broken.
const began = performance.now();
let next = 0;
await Promise.all(Array.from({ length: Number(jobs) }, async () => {
    while (next < parts.length) await run(parts[next++]);
}));
console.log(`${parts.length} parts, ${jobs} at once, ${seconds(began)} s`);
const failed = parts.filter(part => part.failed).map(part => part.script);
if (failed.length) {
    console.error(`Failed: ${failed.join(', ')}`);
    process.exitCode = 1;
}
