// Every live card of the shortcode gallery renders in its preview without an error and shows no unpublished
// or hidden data. HS_BROWSER_JOBS tabs share the list, less one for browser.mjs when it runs on the same stand.
import assert from 'node:assert/strict';
import { assertNoSecrets, card, check, env, finish, gallery, login, report, waitPreview, watch } from './suite.mjs';

const { context, page } = await login(env.WP_TEST_ADMIN_USER, env.WP_TEST_ADMIN_PASSWORD, 1440, 1000, `${gallery}&show=all`);
const live = await page.$$eval('.mcs-group', sections => sections.map(section => ({
  group: section.dataset.group,
  tags: [...section.querySelectorAll('.mcs-card[data-mode="live"]')].map(node => node.dataset.tag),
})));
const every = live.flatMap(entry => entry.tags);
assert.ok(every.length > 0, 'The gallery shows no live previews');
const tabs = [page];
while (tabs.length < Number(process.env.HS_BROWSER_JOBS || 1) - (process.env.GALLERY_SHARD ? 0 : 1)) {
  tabs.push(watch(await context.newPage(), 1440));
}
const sweepStarted = Date.now();
await Promise.all(tabs.map(async (tab, index) => {
  if (index) await tab.goto(`${gallery}&show=all`);
  // Neighbours stay together: the gallery itself loads the previews next to the visible one.
  for (const tag of every.slice(Math.ceil(every.length / tabs.length) * index, Math.ceil(every.length / tabs.length) * (index + 1))) {
    await waitPreview(tab, tag);
    const frame = await (await card(tab, tag).locator('iframe').elementHandle()).contentFrame();
    assertNoSecrets(await frame.content(), `Preview of [${tag}]`);
    // A checked preview is unloaded, so hundreds of theme pages do not pile up in memory.
    await card(tab, tag).locator('iframe').evaluate(node => { node.src = 'about:blank'; });
  }
}));
report.sweepMs = Date.now() - sweepStarted;
for (const { group, tags } of live) {
  assert.deepEqual(tags.filter(tag => !report.previews[tag]), [], `Previews of ${group} that never rendered`);
  check(`group ${group}: all ${tags.length} live previews rendered without errors or hidden data`);
}
const rendered = Object.keys(report.previews).length;
assert.equal(rendered, every.length);
check(`every live preview rendered: ${rendered} in ${Math.round(report.sweepMs / 1000)} s`);
await finish();
console.log(`Shortcode gallery previews: ${report.checks.length} checks passed; ${rendered} previews in ${tabs.length} tabs, ${Math.round(report.sweepMs / 1000)} s`);
