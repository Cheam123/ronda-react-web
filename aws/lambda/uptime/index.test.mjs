// Run with: node --test aws/lambda/uptime/index.test.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { about, check, decide, FRESH, malaysiaTime, run } from './index.mjs';

const URL = 'https://ronda.asia/up';
const settings = { url: URL, failsBeforeAlert: 2, maintenanceAlertMinutes: 30, timeoutMs: 50 };

const answer = (status, body) => async () => new Response(body === undefined ? null : JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
const minutes = (base, n) => new Date(base.getTime() + n * 60000);
const T0 = new Date('2026-12-03T01:00:00Z'); // 9:00 am in Kuala Lumpur

test('times are said in Malaysia time', () => {
  assert.equal(malaysiaTime(T0), '3 Dec, 9:00 am');
  assert.equal(about(15 * 60000), 'about 15 minutes');
  assert.equal(about(3 * 3600000), 'about 3 hours');
});

test('a check reads ok, maintenance and the ways a site can be down', async () => {
  assert.equal((await check(URL, { fetchImpl: answer(200, { status: 'ok' }) })).status, 'ok');
  assert.equal((await check(URL, { fetchImpl: answer(200, { status: 'maintenance' }) })).status, 'maintenance');

  const database = await check(URL, { fetchImpl: answer(503, { status: 'down' }) });
  assert.equal(database.status, 'down');
  assert.match(database.detail, /HTTP 503: Ronda is running but its database didn't answer/);

  const demo = await check(URL, { fetchImpl: answer(503, { status: 'down', reason: 'demo' }) });
  assert.equal(demo.status, 'down');
  assert.match(demo.detail, /HTTP 503: a demo outage started from Ronda's System health page/);

  const gateway = await check(URL, { fetchImpl: async () => new Response('<html>502</html>', { status: 502 }) });
  assert.match(gateway.detail, /HTTP 502: the server or CloudFront returned an error page/);

  const refused = await check(URL, { fetchImpl: async () => { throw Object.assign(new TypeError('fetch failed'), { cause: { code: 'ECONNREFUSED' } }); } });
  assert.equal(refused.detail, 'could not connect (ECONNREFUSED)');

  const slow = await check(URL, { timeoutMs: 20, fetchImpl: (url, { signal }) => new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason))) });
  assert.equal(slow.detail, 'no answer within 0 seconds');
});

test('one failed check is not an alert; the second in a row is, and only once', () => {
  const down = { status: 'down', detail: 'HTTP 502: the server or CloudFront returned an error page' };

  const first = decide(FRESH, down, T0, settings);
  assert.equal(first.email, null);
  assert.equal(first.next.fails, 1);
  assert.equal(first.next.state, 'up');

  const second = decide(first.next, down, minutes(T0, 5), settings);
  assert.equal(second.email.subject, 'Ronda is down');
  assert.match(second.email.message, /failed 2 times in a row, since 3 Dec, 9:00 am/);
  assert.match(second.email.message, /Last answer: HTTP 502/);
  assert.equal(second.next.state, 'down');

  const third = decide(second.next, down, minutes(T0, 10), settings);
  assert.equal(third.email, null, 'Still down: no repeat email every five minutes');
});

test('a blip that recovers on the next check sends nothing', () => {
  const blip = decide(FRESH, { status: 'down', detail: 'x' }, T0, settings);
  const back = decide(blip.next, { status: 'ok' }, minutes(T0, 5), settings);
  assert.equal(back.email, null);
  assert.deepEqual(back.next, FRESH);
});

test('recovery is emailed with how long it was down', () => {
  const down = { status: 'down', detail: 'x' };
  const a = decide(FRESH, down, T0, settings);
  const b = decide(a.next, down, minutes(T0, 5), settings);
  const back = decide(b.next, { status: 'ok' }, minutes(T0, 20), settings);
  assert.equal(back.email.subject, 'Ronda is back up');
  assert.match(back.email.message, /after being down for about 20 minutes/);
  assert.deepEqual(back.next, FRESH);
});

test('a deploy is not an outage, but one stuck in maintenance for 30 minutes is emailed once', () => {
  const maintenance = { status: 'maintenance', detail: 'in maintenance mode' };
  let state = FRESH;
  for (const n of [0, 5, 10, 25]) {
    const step = decide(state, maintenance, minutes(T0, n), settings);
    assert.equal(step.email, null, `no email at ${n} minutes`);
    state = step.next;
  }
  const stuck = decide(state, maintenance, minutes(T0, 30), settings);
  assert.equal(stuck.email.subject, 'Ronda has been in maintenance mode for 30 minutes');
  assert.match(stuck.email.message, /php artisan up/);

  const later = decide(stuck.next, maintenance, minutes(T0, 35), settings);
  assert.equal(later.email, null);

  const done = decide(later.next, { status: 'ok' }, minutes(T0, 40), settings);
  assert.equal(done.next.maintenanceSince, null);
  assert.equal(done.next.maintenanceAlerted, false);
});

test('a run records the metric, keeps the state and emails on a change', async () => {
  let saved = null;
  const metrics = [];
  const emails = [];
  const deps = (fetchImpl, now) => ({
    now: () => now,
    fetch: fetchImpl,
    putMetric: async (value) => metrics.push(value),
    getState: async () => saved,
    saveState: async (state) => { saved = state; },
    publish: async (email) => emails.push(email),
  });

  await run(deps(answer(503, { status: 'down' }), T0), settings);
  await run(deps(answer(503, { status: 'down' }), minutes(T0, 5)), settings);
  await run(deps(answer(200, { status: 'ok' }), minutes(T0, 10)), settings);

  assert.deepEqual(metrics, [0, 0, 1]);
  assert.deepEqual(emails.map((e) => e.subject), ['Ronda is down', 'Ronda is back up']);
  assert.equal(saved.state, 'up');
});
