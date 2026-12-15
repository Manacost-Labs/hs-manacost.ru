import assert from 'node:assert/strict';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { launchFixtureBrowser } from './fixture-browser.cjs';

// Even a broken guard must only reach our loopback canary during this check.
const browser = await launchFixtureBrowser({ args: ['--host-resolver-rules=MAP * 127.0.0.1'] });
const leaks = [];
const server = createServer((request, response) => {
  if (request.headers.host !== new URL(local).host) leaks.push(request.headers.host);
  if (request.url === '/redirect') response.writeHead(302, { location: assets[1] });
  response.end('fixture');
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const local = 'http://127.0.0.1:' + server.address().port;
const assets = ['hs-manacost.ru', 'hs-manacost.com', 'test.hs-manacost.ru'].map(
  host => `http://${host}:${server.address().port}/wp-content/mu-plugins/site-header.css?ver=future`
);
try {
  const page = await browser.newPage();
  assert.equal((await page.goto(local)).status(), 200);
  const failed = [];
  page.on('requestfailed', request => failed.push(request.url()));
  await page.route('**/*', route => route.continue());
  await page.setContent(assets.map(url => `<link rel="stylesheet" href="${url}">`).join(''));
  assert.deepEqual(failed.sort(), [...assets].sort());

  const context = await browser.newContext();
  const tab = await context.newPage();
  await assert.rejects(tab.goto(assets[0].replace('http:', 'https:')), /ERR_PROXY_CONNECTION_FAILED/);
  await assert.rejects(tab.goto(local + '/redirect'), /ERR_PROXY_CONNECTION_FAILED/);
  assert.deepEqual(leaks, []);
  console.log('Fixture browser blocks live asset hosts, including redirects');
} finally {
  await browser.close();
  server.close();
}
