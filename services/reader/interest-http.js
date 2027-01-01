import { createHmac, timingSafeEqual } from 'node:crypto';
import { isFavoriteClass } from './profiles.js';
import { adminDirectory, adminReport, retentionMs } from './reading-interests.js';

const windowSeconds = 30;
const json = (status, data) => Response.json(data, { status, headers: { 'Cache-Control': 'private, no-store' } });

function authenticate(headers, body, key, used) {
  const time = headers.get('x-reader-time');
  const nonce = headers.get('x-reader-nonce');
  const signature = headers.get('x-reader-signature');
  const now = Math.floor(Date.now() / 1000);
  if (!/^\d{10}$/.test(time) || Math.abs(now - Number(time)) > windowSeconds
    || !/^[a-f0-9]{32}$/.test(nonce) || !/^[a-f0-9]{64}$/.test(signature)) return false;
  const expected = createHmac('sha256', key).update(`reader-admin-report-v1\n${time}\n${nonce}\n`).update(body).digest();
  if (!timingSafeEqual(expected, Buffer.from(signature, 'hex'))) return false;
  for (const [id, expiry] of used) if (expiry < now) used.delete(id);
  if (used.has(nonce) || used.size >= 4096) return false;
  used.set(nonce, Number(time) + windowSeconds);
  return true;
}

function selector(body) {
  try {
    const input = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(body));
    if (!input || Object.keys(input).length !== 1) return null;
    const filter = input.directory;
    if (filter && Object.keys(filter).length === 4
      && Number.isSafeInteger(filter.page) && filter.page > 0
      && (filter.hero === '' || isFavoriteClass(filter.hero))
      && [1, 7, 30, 45].includes(filter.days)
      && ['recent', 'articles', 'saved', 'days'].includes(filter.sort)) return input;
    if (Number.isSafeInteger(input.number) && input.number > 0) return input;
    if (typeof input.nickname === 'string' && input.nickname.trim() && [...input.nickname].length <= 40
      && !/\p{Cc}/u.test(input.nickname)) return input;
  } catch { /* Invalid JSON or UTF-8. */ }
  return null;
}

function direct(request, address) {
  return ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(address)
    && request.method === 'POST' && /^application\/json(?:;|$)/i.test(request.headers.get('content-type'))
    && ![...request.headers.keys()].some(name => /^(?:cookie$|origin$|forwarded$|x-forwarded|x-real-ip$|cf-connecting-ip$)/.test(name));
}

export function createInterestReportRoute(db, issuer, key) {
  const used = new Map();
  // SQLite NOCASE folds ASCII only. Exact lookup returns public numbers only.
  db.function('reader_lower', { deterministic: true }, value => value.toLowerCase());
  const lookup = db.prepare(`SELECT public_number FROM reader_profiles p
    LEFT JOIN reader_report_preferences r ON r.profile_id=p.id
    WHERE p.issuer=? AND reader_lower(p.display_name)=?
    AND EXISTS (SELECT 1 FROM reader_reading_history h WHERE h.profile_id=p.id AND h.read_at>?
      AND (r.started_at IS NOT NULL AND EXISTS (SELECT 1 FROM reader_report_signals s
        WHERE s.profile_id=p.id AND s.post_id=h.post_id AND s.seconds>0)
      OR r.profile_id IS NULL AND EXISTS (SELECT 1 FROM reader_interest_signals s
        WHERE s.profile_id=p.id AND s.post_id=h.post_id AND s.seconds>0)))
    ORDER BY public_number LIMIT 10`);
  return async (request, address) => {
    if (!direct(request, address)) return json(403, { error: 'forbidden' });
    const body = Buffer.from(await request.arrayBuffer());
    if (!authenticate(request.headers, body, key, used)) return json(403, { error: 'forbidden' });
    const input = selector(body);
    if (!input) return json(400, { error: 'invalid_input' });
    const now = Date.now();
    if (input.directory) return json(200, adminDirectory(db, issuer, input.directory, now));
    if (input.nickname) {
      const matches = lookup.all(issuer, input.nickname.toLowerCase(), now - retentionMs);
      return json(200, { matches: matches.map(row => row.public_number) });
    }
    db.exec('BEGIN');
    try { return json(200, { report: adminReport(db, issuer, input.number, now) }); }
    finally { db.exec('ROLLBACK'); }
  };
}
