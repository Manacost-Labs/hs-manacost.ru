// Local, read-only and single-profile. Read the number from stdin, never a URL or process argument.
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import { teamReport } from './reading-interests.js';

const input = readFileSync(0, 'utf8').trim();
if (!/^[1-9][0-9]{0,15}$/.test(input) || !Number.isSafeInteger(Number(input))) {
  console.error('Укажите один номер профиля.');
  process.exitCode = 2;
} else {
  const db = new DatabaseSync('/var/lib/manacost-reader/reader.sqlite', { readOnly: true });
  try {
    db.exec('BEGIN');
    const report = teamReport(db, Number(input));
    db.exec('COMMIT');
    console.log(report ? JSON.stringify(report, null, 2) : 'Нет доступного отчёта.');
  } finally { db.close(); }
}
