import { createInterestReportRoute } from './interest-http.js';
import { ReaderReadingHistory } from './reading-history.js';
import { ReaderComments } from './comments-store.js';
import { ReaderCommentAttachments } from './comment-attachments.js';
import { ReaderArticleFavorites } from './article-favorites.js';
import { createEditorialClient, createFavoriteEditorialClient, createPaidTitleClient, createReaderPermissionsClient, createRoleMarks, createSiteAuthorsClient } from './community-clients.js';

/** Validate the deployment and identity boundary before creating the community tables. */
export function createCommunity({ options, db, cursorKey, env = process.env, transport = fetch }) {
  if (env.READER_COMMENTS_ENABLED !== '1') return null;
  const staging = options.deployment === 'staging' && options.origin === 'https://test.hs-manacost.ru'
    && options.issuer === 'https://hearthpulse.net/identity' && options.clientId === 'manacost-reader-staging';
  const production = env.READER_ALLOW_PRODUCTION_COMMUNITY === '1'
    && options.deployment === 'production' && options.origin === 'https://hs-manacost.ru'
    && options.issuer === 'https://hearthpulse.net/identity' && options.clientId === 'manacost-reader-production';
  if (!staging && !production) throw new Error('Community requires an explicit Manacost identity boundary');
  const signed = { key: env.READER_EDITORIAL_KEY,
    username: env.READER_EDITORIAL_USERNAME, password: env.READER_EDITORIAL_PASSWORD,
    origin: options.origin, editorialOrigin: env.READER_EDITORIAL_ORIGIN };
  const editorial = createEditorialClient(signed, transport);
  const favoriteEditorial = createFavoriteEditorialClient(signed, transport);
  const siteAuthors = createSiteAuthorsClient(signed, transport);
  const entitlements = createPaidTitleClient(options, transport);
  const permissions = createReaderPermissionsClient(options, transport);
  const attachments = new ReaderCommentAttachments({ db, issuer: options.issuer });
  const comments = new ReaderComments({ db, issuer: options.issuer, origin: options.origin, attachments });
  const favorites = new ReaderArticleFavorites({ db, issuer: options.issuer, cursorKey });
  const history = new ReaderReadingHistory({ db });
  const boundary = Object.freeze({ origin: options.origin, deployment: options.deployment });
  return { interestReport: createInterestReportRoute(db, options.issuer, signed.key),
    comments, attachments, favorites, history, editorial, favoriteEditorial, entitlements, permissions, siteAuthors,
    paidMarks: createRoleMarks(entitlements.shown), administratorMarks: createRoleMarks(permissions.get), boundary };
}
