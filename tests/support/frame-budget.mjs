import assert from 'node:assert/strict';

// Each sample covers the full sequence. Use the worst frame of every sample,
// then the median across samples. Functional and attribution checks throw immediately.
export async function frameBudget(measure, limits, count = 3) {
    assert(Number.isSafeInteger(count) && count >= 3 && count % 2 === 1, 'Expected odd sample count >= 3');
    const samples = [];
    for (let index = 1; index <= count; index++) {
        const sample = await measure(index);
        for (const metric of Object.keys(limits)) {
            assert(Number.isFinite(sample[metric]) && sample[metric] >= 0, 'Invalid ' + metric);
        }
        samples.push(sample);
    }
    console.log('Frame maxima (ms)', samples);
    for (const [metric, limit] of Object.entries(limits)) {
        const median = samples.map(sample => sample[metric]).sort((a, b) => a - b)[Math.floor(count / 2)];
        assert(median <= limit, metric + ' median ' + median + ' ms exceeds ' + limit + ' ms');
    }
}
