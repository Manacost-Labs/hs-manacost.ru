import { articleFromWordPress } from './content.js';

export async function syncArticles(store, source, { full = false } = {}) {
  const catalog = (await source.catalog()).filter(row => !row.content.protected);
  const versions = store.versions(); const recent = Date.parse(store.lastSync()) - 120000;
  const changes = catalog.filter(row => full || versions.get(row.id) !== row.modified_gmt || Date.parse(`${row.modified_gmt}Z`) >= recent);
  store.beginSync(); let updated = 0; const denied = new Set();
  for (let start = 0; start < changes.length; start += 25) {
    const expected = new Map(changes.slice(start, start + 25).map(row => [row.id, row.modified_gmt]));
    const rows = await source.documents([...expected.keys()]);
    // Missing documents may be a truncated response, not a confirmed withdrawal.
    const documents = [];
    for (const row of rows) {
      const version = expected.get(row.id);
      if (!expected.delete(row.id)) throw new Error('source_incomplete_documents');
      if (row.content.protected) {
        denied.add(row.id);
        continue;
      }
      if (row.modified_gmt !== version) throw new Error('source_changed_during_scan');
      documents.push(articleFromWordPress(row, source.origin));
    }
    if (expected.size) throw new Error('source_incomplete_documents');
    store.stage(documents); updated += documents.length;
    if (source.pauseMs) await new Promise(resolve => setTimeout(resolve, source.pauseMs));
  }
  store.replace(catalog.map(row => row.id).filter(id => !denied.has(id)));
  return { articles: store.count(), updated };
}
