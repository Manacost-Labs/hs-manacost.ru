import { createServer } from 'node:http';
import { realpathSync } from 'node:fs';
import { isAbsolute } from 'node:path';
import { Readable } from 'node:stream';
import { fileURLToPath } from 'node:url';
import { ReaderStore } from './core.js';
import { ReaderProfiles } from './profiles.js';
import { createIdentityClient } from './identity-client.js';
import { createReaderHandler, drainRevocations } from './http.js';
import { createCommunity } from './community.js';
import { createMcpOAuth } from './mcp-oauth-config.js';
import { BodyTooLarge } from './profile-http.js';

function boundedRequestBody(request, limit) {
  let size = 0;
  return Readable.toWeb(request).pipeThrough(new TransformStream({
    transform(chunk, controller) {
      size += chunk.byteLength;
      if (size > limit) throw new BodyTooLarge();
      controller.enqueue(chunk);
    },
  }));
}

export function createReaderServer({ origin, handle, community }) {
  const authority = new URL(origin).host;
  let uploads = 0;
  return createServer({ maxHeaderSize: 8192, requestTimeout: 10_000, headersTimeout: 6000 }, async (req, res) => {
    if (req.headers.host !== authority || !req.url?.startsWith('/') || req.url.startsWith('//')) {
      res.writeHead(400, { 'Cache-Control': 'private, no-store' }); res.end(); return;
    }
    const url = new URL(req.url, origin);
    const upload = req.method === 'PUT' && [
      '/reader-api/v1/profile/avatar',
      '/reader-api/v1/comment-attachments',
    ].includes(url.pathname);
    const limit = upload ? 4 * 1024 * 1024 : 4096;
    const reject = status => {
      res.writeHead(status, { 'Cache-Control': 'private, no-store', Connection: 'close' });
      res.end(); res.once('finish', () => req.destroy());
    };
    if (Number(req.headers['content-length'] ?? 0) > limit) { reject(413); return; }
    // Bound memory even for concurrent unauthenticated uploads; decoding has its own tighter limit.
    if (upload && uploads >= 2) { reject(503); return; }
    if (upload) uploads++;
    const controller = new AbortController();
    const deadline = setTimeout(() => { controller.abort(); if (!res.headersSent) reject(408); }, upload ? 9500 : 6000);
    try {
      const init = { method: req.method, headers: req.headers, signal: controller.signal };
      if (req.method !== 'GET' && req.method !== 'HEAD') {
        const body = boundedRequestBody(req, limit);
        if (upload) {
          init.body = body;
          init.duplex = 'half';
        } else {
          // Small JSON/control requests remain dispatch-after-validation.
          // Only image uploads need early streaming into the Reader handler.
          init.body = await new Response(body).arrayBuffer();
        }
      }
      const request = new Request(url, init);
      const response = req.url === '/reader-internal/interest-report' && community?.interestReport
        ? await community.interestReport(request, req.socket.remoteAddress) : await handle(request);
      // Routes that reject before parsing still have to drain the bounded body.
      // Cancelling Readable.toWeb while IncomingMessage is emitting can enqueue
      // into a closed controller on Node 22, so consume the guarded stream.
      if (request.body && !request.bodyUsed) await request.arrayBuffer();
      if (controller.signal.aborted || res.headersSent) return;
      const headers = Object.fromEntries(response.headers);
      const cookies = response.headers.getSetCookie();
      if (cookies.length) headers['set-cookie'] = cookies;
      res.writeHead(response.status, headers); res.end(Buffer.from(await response.arrayBuffer()));
    } catch (error) { if (!res.headersSent) reject(error instanceof BodyTooLarge ? 413 : 503); }
    finally { clearTimeout(deadline); if (upload) uploads--; }
  });
}

function start() {
  process.umask(0o077);
  const options = { origin: process.env.READER_ORIGIN, issuer: process.env.READER_ISSUER,
    clientId: process.env.READER_CLIENT_ID, clientSecret: process.env.READER_CLIENT_SECRET,
    deployment: process.env.READER_DEPLOYMENT,
    allowProductionIdentityForStaging: process.env.READER_ALLOW_PRODUCTION_IDENTITY_FOR_STAGING === '1' };
  const identity = createIdentityClient(options);
  const filename = process.env.READER_DATABASE;
  if (!filename || !isAbsolute(filename)) throw new Error('An absolute private READER_DATABASE path is required');
  const store = new ReaderStore({ filename, encryptionKey: Buffer.from(process.env.READER_ENCRYPTION_KEY ?? '', 'base64url') });
  const profiles = new ReaderProfiles({ db: store.db, issuer: options.issuer });
  const community = createCommunity({ options, db: store.db, cursorKey: store.key });
  const mcpOAuth = createMcpOAuth({ options, store, identity });
  const handle = createReaderHandler({ origin: options.origin, identity, store, profiles, community,
    communityProductionEnabled: process.env.READER_ALLOW_PRODUCTION_COMMUNITY === '1',
    csrfKey: Buffer.from(process.env.READER_CSRF_KEY ?? '', 'base64url'), mcpOAuth });
  const server = createReaderServer({ origin: options.origin, handle, community });
  const port = Number(process.env.READER_PORT || 18081);
  if (!Number.isInteger(port) || port < 1024 || port > 65535) throw new Error('Invalid reader port');
  let draining = false;
  const timer = setInterval(async () => {
    if (draining) return;
    draining = true;
    try { store.cleanup(); community?.comments.cleanup(); community?.history.cleanup(); await drainRevocations(store, identity); } catch { /* Retry on the next tick; never log tokens. */ }
    finally { draining = false; }
  }, 15_000);
  timer.unref();
  server.listen(port, '127.0.0.1');
  for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => { clearInterval(timer); server.close(() => { store.close(); }); });
}
if (process.argv[1] && realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try { start(); } catch { process.stderr.write('Reader configuration invalid; service not started.\n'); process.exitCode = 1; }
}
