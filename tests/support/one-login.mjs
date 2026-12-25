// WordPress keeps every session of a user in one row: a login reads the row, adds its session and writes the row
// back. Two logins of one user at the same moment lose one of the two sessions. Browser scripts that run together
// (run-parts.mjs, Playwright workers) therefore log in one after another. Other requests only read the row.
import { mkdirSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const turn = join(tmpdir(), 'hs-wordpress-login');

function taken() {
    try {
        mkdirSync(turn);
        return false;
    } catch (error) {
        if (error.code !== 'EEXIST') throw error;
        return true;
    }
}

// A script that died during its login must not hold the others forever.
function abandoned() {
    try {
        return Date.now() - statSync(turn).mtimeMs > 30_000;
    } catch {
        return false;
    }
}

/** Runs `login`, up to its first signed-in page, while no other script of this machine logs in. */
export async function oneLoginAtATime(login) {
    while (taken()) {
        if (abandoned()) rmSync(turn, { recursive: true, force: true });
        await delay(50);
    }
    try {
        return await login();
    } finally {
        rmSync(turn, { recursive: true, force: true });
    }
}
