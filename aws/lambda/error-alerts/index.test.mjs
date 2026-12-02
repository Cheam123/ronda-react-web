// Run with: node --test aws/lambda/error-alerts/index.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { gzipSync } from 'node:zlib';
import { compose, group, logEvents, malaysiaTime, parseEntry, run } from './index.mjs';

const T = Date.parse('2026-12-03T01:02:03Z'); // 9:02 am in Kuala Lumpur

/** A Laravel error entry as the server's log writes it, stack trace and all. */
const queryError = [
  '[2026-12-03 09:02:03] production.ERROR: SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, Host: ronda-db.example, Database: ronda, SQL: select * from `leads` where `id` = 3 limit 1) {"userId":4,"exception":"[object] (Illuminate\\\\Database\\\\QueryException(code: 2002): SQLSTATE[HY000] [2002] Connection refused at /var/www/ronda/vendor/laravel/framework/src/Illuminate/Database/Connection.php:838)',
  '[stacktrace]',
  '#0 /var/www/ronda/vendor/laravel/framework/src/Illuminate/Database/Connection.php(792): Illuminate\\Database\\Connection->runQueryCallback()',
  '#1 {main}',
  '"} {"url":"GET /lead/view/3"}',
].join('\n');

const plainError = '[2026-12-03 09:05:00] production.ERROR: Daily digest: Claude failed 3 times {"error":"timeout"}';

/** A CloudWatch Logs subscription delivery of these entries. */
function delivery(messages, messageType = 'DATA_MESSAGE') {
  const payload = { messageType, logGroup: '/ronda/laravel', logStream: 'i-test', logEvents: messages.map((message, i) => ({ id: String(i), timestamp: T + i * 1000, message })) };
  return { awslogs: { data: gzipSync(Buffer.from(JSON.stringify(payload))).toString('base64') } };
}

test('a delivery is unpacked, and the test message sent on setup is ignored', () => {
  assert.equal(logEvents(delivery([plainError])).length, 1);
  assert.deepEqual(logEvents(delivery([], 'CONTROL_MESSAGE')), []);
});

test('an entry is read into its message, exception, place, page and time', () => {
  const e = parseEntry(queryError, T);
  assert.match(e.message, /^SQLSTATE\[HY000\] \[2002\] Connection refused/);
  assert.ok(e.message.length <= 300, 'long messages (whole SQL queries) are cut');
  assert.equal(e.exception, 'Illuminate\\Database\\QueryException');
  assert.equal(e.where, 'vendor/laravel/framework/src/Illuminate/Database/Connection.php:838');
  assert.equal(e.url, 'GET /lead/view/3');
  assert.equal(malaysiaTime(e.at), '3 Dec, 9:02 am');
  assert.doesNotMatch(JSON.stringify(e), /stacktrace|#0 /, 'the stack trace stays in the log');

  const p = parseEntry(plainError, T);
  assert.equal(p.message, 'Daily digest: Claude failed 3 times');
  assert.equal(p.exception, null);
  assert.equal(p.url, null);
});

test('the same error is one group however often it happens; numbers in the words do not split it', () => {
  const a = parseEntry(plainError, T);
  const b = parseEntry(plainError.replace('3 times', '4 times'), T + 1000);
  const c = parseEntry(queryError, T + 2000);
  const groups = group([a, b, c]);
  assert.equal(groups.length, 2);
  assert.equal(groups[0].count, 2);
});

test('the email names each error and says where to look', () => {
  const one = compose([{ ...parseEntry(queryError, T), count: 3, repeatsBefore: 7 }]);
  assert.match(one.subject, /^Ronda error: SQLSTATE\[HY000\] \[2002\] Connection refused/);
  assert.ok(one.subject.length <= 100);
  assert.match(one.message, /Page: GET \/lead\/view\/3/);
  assert.match(one.message, /Where: vendor\/laravel\/framework\/src\/Illuminate\/Database\/Connection\.php:838/);
  assert.match(one.message, /When: 3 Dec, 9:02 am \(Malaysia time\)/);
  assert.match(one.message, /Happened: 3 times in a row/);
  assert.match(one.message, /it also happened 7 more times/);

  const job = compose([{ ...parseEntry(plainError, T), count: 1, repeatsBefore: 0 }]);
  assert.match(job.message, /Page: not a web request/);

  const many = compose(Array.from({ length: 7 }, (_, i) => ({ ...parseEntry(`${plainError} #${'x'.repeat(i)}`, T), count: 1, repeatsBefore: 0 })));
  assert.equal(many.subject, 'Ronda: 7 new errors');
  assert.match(many.message, /…and 2 more different errors\./);
});

test('one email per delivery, leaving out errors emailed in the last 15 minutes', async () => {
  const emails = [];
  const recent = new Set();
  const deps = {
    // Emailed recently: null (and the repeat is counted). Otherwise ours, with no repeats before.
    claim: async (error) => (recent.has(error.fingerprint) ? null : (recent.add(error.fingerprint), 0)),
    publish: async (email) => emails.push(email),
  };

  await run(delivery([queryError, queryError, plainError]), deps);
  assert.equal(emails.length, 1);
  assert.equal(emails[0].subject, 'Ronda: 2 new errors');

  await run(delivery([queryError]), deps);
  assert.equal(emails.length, 1, 'the same error again within the window sends nothing');
});
