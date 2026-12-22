import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// Diagnostics only: include every sample even on a contended runner.
function cpuCounters() {
    try {
        const read = name => readFileSync('/sys/fs/cgroup/' + name, 'utf8');
        return {
            pressure: Number(read('cpu.pressure').match(/^some .*total=(\d+)/m)?.[1]),
            throttled: Number(read('cpu.stat').match(/^throttled_usec (\d+)/m)?.[1]),
            time: performance.now(),
        };
    } catch { return null; } // No cgroup v2 on some developer machines.
}

// 'report' records time without judging it. Local, nightly and manual runs judge.
export const judgesTime = () => process.env.HS_TIME_BUDGETS !== 'report';

// Each sample covers the full sequence. Use the worst frame of every sample,
// then the median across samples. Functional and attribution checks throw immediately.
export async function frameBudget(measure, limits, count = 3, { stopOnMajority = false } = {}) {
    assert(Number.isSafeInteger(count) && count >= 3 && count % 2 === 1, 'Expected odd sample count >= 3');
    const judge = judgesTime();
    const samples = [];
    for (let index = 1; index <= count; index++) {
        const before = cpuCounters();
        const sample = await measure(index);
        const after = cpuCounters();
        if (before && after) console.log('Frame sample', JSON.stringify({
            index, elapsedMs: Math.round(after.time - before.time),
            pressureUs: after.pressure - before.pressure, throttledUs: after.throttled - before.throttled,
        }));
        for (const metric of Object.keys(limits)) {
            assert(Number.isFinite(sample[metric]) && sample[metric] >= 0, 'Invalid ' + metric);
        }
        samples.push(sample);
        if (!judge) {
            console.log('Frame maxima (ms), recorded only', sample, 'limits', limits);
            return;
        }
        // A strict majority of the planned count fixes the verdict for that metric,
        // even if every remaining run would fail. Keep the full series on failure.
        if (stopOnMajority && index < count && index > count / 2 && Object.entries(limits).every(
            ([metric, limit]) => samples.filter(value => value[metric] <= limit).length > count / 2
        )) {
            console.log('Frame maxima (ms)', samples);
            console.log(`Passing majority for every budget after ${index} of ${count} planned samples`);
            return;
        }
    }
    console.log('Frame maxima (ms)', samples);
    for (const [metric, limit] of Object.entries(limits)) {
        const median = samples.map(sample => sample[metric]).sort((a, b) => a - b)[Math.floor(count / 2)];
        assert(median <= limit, metric + ' median ' + median + ' ms exceeds ' + limit + ' ms');
    }
}
