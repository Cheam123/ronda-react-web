/**
 * ronda-error-alerts: an email that says which error happened.
 *
 * A CloudWatch Logs subscription on /ronda/laravel sends this function every
 * ERROR line Laravel writes (the CloudWatch agent ships the log from the
 * server). For each new error it emails the ronda-alerts SNS topic a short
 * summary: the message, the exception and where it was thrown, the page that
 * failed and when. Stack traces stay in the log.
 *
 * The same error again within REPEAT_MINUTES is not emailed again: a DynamoDB
 * item per error (TABLE, id "error#<fingerprint>") remembers when it was last
 * sent and counts the repeats, and the next email says how many there were.
 *
 * Node.js 22, no packages to install: the AWS SDK comes with the runtime.
 * Environment: TOPIC_ARN, TABLE, and optionally REPEAT_MINUTES (15).
 */
import { createHash } from 'node:crypto';
import { gunzipSync } from 'node:zlib';

/** How many errors one email lists in full. */
const SHOWN = 5;
/** Error messages are cut here: some (SQL errors) quote whole queries. */
const MESSAGE_LIMIT = 300;
/** The app's folder on the server, left off file paths. */
const APP_ROOT = /^\/var\/www\/ronda\//;

const MALAYSIA = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Kuala_Lumpur',
  day: 'numeric',
  month: 'short',
  hour: 'numeric',
  minute: '2-digit',
  hour12: true,
});

/** "3 Dec, 1:05 am" in Malaysia time. */
export function malaysiaTime(date) {
  return MALAYSIA.format(date).replace(' at ', ', ').replace('AM', 'am').replace('PM', 'pm');
}

/** The log lines inside a CloudWatch Logs subscription event (base64 gzip JSON). */
export function logEvents(event) {
  const payload = JSON.parse(gunzipSync(Buffer.from(event.awslogs.data, 'base64')).toString('utf8'));
  // CloudWatch sends a CONTROL_MESSAGE when the subscription is created, to test it.
  return payload.messageType === 'DATA_MESSAGE' ? payload.logEvents : [];
}

function cut(text, limit) {
  const clean = text.replace(/\s+/g, ' ').trim();
  return clean.length > limit ? `${clean.slice(0, limit - 1)}…` : clean;
}

/**
 * One Laravel log entry, read into its parts. A line looks like:
 *   [2026-12-03 09:02:03] production.ERROR: Message {"exception":"[object] (Class(code: 0):
 *   Message at /var/www/ronda/app/X.php:12)\n[stacktrace]\n#0 ..."} {"url":"GET /lead/view/3"}
 * The trailing {"url":...} comes from App\Http\Middleware\AddRequestContext.
 */
export function parseEntry(text, timestamp) {
  const head = text.match(/^\[([^\]]+)\]\s+[\w-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY):\s*([\s\S]*)$/);
  const level = head?.[2] ?? 'ERROR';
  const rest = head?.[3] ?? text;

  // The message is everything before the context's JSON (or the end of the first line).
  const firstLine = rest.split('\n')[0];
  const jsonAt = firstLine.search(/\s\{"/);
  const message = cut(jsonAt >= 0 ? firstLine.slice(0, jsonAt) : firstLine, MESSAGE_LIMIT) || '(no message)';

  const thrown = rest.match(/\[object\] \(([^\s(]+)\(code: [^)]*\): [\s\S]*? at (\S+?):(\d+)\)/);
  const exception = thrown ? thrown[1].replace(/\\\\/g, '\\') : null;
  const where = thrown ? `${thrown[2].replace(/\\\//g, '/').replace(APP_ROOT, '')}:${thrown[3]}` : null;

  const url = rest.match(/\{"url":"((?:[^"\\]|\\.)*)"\}\s*$/)?.[1]?.replace(/\\\//g, '/') ?? null;

  // The same error: same exception thrown at the same line, or the same words with the numbers taken out.
  const fingerprint = createHash('sha1')
    .update(exception && where ? `${exception}|${where}` : `${level}|${message.replace(/\d+/g, '#')}`)
    .digest('hex')
    .slice(0, 16);

  return { level, message, exception, where, url, at: new Date(timestamp), fingerprint };
}

/** The entries in one delivery, grouped by error, in the order they first appeared. */
export function group(entries) {
  const groups = new Map();
  for (const entry of entries) {
    const known = groups.get(entry.fingerprint);
    if (known) known.count += 1;
    else groups.set(entry.fingerprint, { ...entry, count: 1, repeatsBefore: 0 });
  }
  return [...groups.values()];
}

/** The email for the errors that are new (not sent in the last REPEAT_MINUTES). */
export function compose(errors, repeatMinutes = 15) {
  const total = errors.reduce((sum, e) => sum + e.count, 0);
  const subject =
    errors.length === 1 ? `Ronda error: ${cut(errors[0].message, 80)}` : `Ronda: ${errors.length} new errors`;

  const blocks = errors.slice(0, SHOWN).map((e) => {
    const lines = [`Error: ${e.message}`];
    if (e.exception) lines.push(`Type: ${e.exception}`);
    if (e.where) lines.push(`Where: ${e.where}`);
    lines.push(`Page: ${e.url ?? 'not a web request (a job, a command or the scheduler)'}`);
    lines.push(`When: ${malaysiaTime(e.at)} (Malaysia time)`);
    if (e.count > 1) lines.push(`Happened: ${e.count} times in a row`);
    if (e.repeatsBefore > 0) lines.push(`Since the last email about it, it also happened ${e.repeatsBefore} more time${e.repeatsBefore === 1 ? '' : 's'}.`);
    return lines.join('\n');
  });

  const more = errors.length > SHOWN ? [`…and ${errors.length - SHOWN} more different errors.`] : [];

  return {
    subject,
    message: [
      total === 1 ? 'Ronda logged an error.' : `Ronda logged ${total} errors.`,
      '',
      blocks.join('\n\n'),
      ...more,
      '',
      `The same error isn't emailed again for ${repeatMinutes} minutes.`,
      'Full details: CloudWatch → Log groups → /ronda/laravel (search for the time), or the System health page in Ronda.',
    ].join('\n'),
  };
}

/**
 * One delivery: read, group, keep the errors not already emailed, send one
 * email. deps.claim(error) answers null when the error was emailed recently
 * (and counts the repeat), or the number of repeats since the last email.
 */
export async function run(event, deps, { repeatMinutes = 15 } = {}) {
  const entries = logEvents(event).map((e) => parseEntry(e.message, e.timestamp));
  const fresh = [];
  for (const error of group(entries)) {
    const repeatsBefore = await deps.claim(error);
    if (repeatsBefore !== null) fresh.push({ ...error, repeatsBefore });
  }

  if (fresh.length) await deps.publish(compose(fresh, repeatMinutes));

  console.log(JSON.stringify({ lines: entries.length, errors: group(entries).length, emailed: fresh.length }));
  return { lines: entries.length, emailed: fresh.map((e) => e.fingerprint) };
}

/** The real AWS calls, loaded only when the function runs in Lambda. */
async function awsDeps(env = process.env) {
  const [{ DynamoDBClient, PutItemCommand, UpdateItemCommand, ConditionalCheckFailedException }, { SNSClient, PublishCommand }] = await Promise.all([
    import('@aws-sdk/client-dynamodb'),
    import('@aws-sdk/client-sns'),
  ]);
  const dynamodb = new DynamoDBClient({});
  const sns = new SNSClient({});
  const repeatSeconds = Number(env.REPEAT_MINUTES ?? 15) * 60;

  return {
    claim: async (error) => {
      const now = Math.floor(Date.now() / 1000);
      const key = { id: { S: `error#${error.fingerprint}` } };
      try {
        // Ours to email unless the same error was emailed less than REPEAT_MINUTES ago.
        // expires_at is also the table's TTL, so DynamoDB deletes old items by itself.
        const { Attributes } = await dynamodb.send(
          new PutItemCommand({
            TableName: env.TABLE,
            Item: { ...key, expires_at: { N: String(now + repeatSeconds) }, repeats: { N: '0' }, message: { S: error.message } },
            ConditionExpression: 'attribute_not_exists(id) OR expires_at < :now',
            ExpressionAttributeValues: { ':now': { N: String(now) } },
            ReturnValues: 'ALL_OLD',
          }),
        );
        return Number(Attributes?.repeats?.N ?? 0);
      } catch (err) {
        if (!(err instanceof ConditionalCheckFailedException) && err?.name !== 'ConditionalCheckFailedException') throw err;
        await dynamodb.send(
          new UpdateItemCommand({
            TableName: env.TABLE,
            Key: key,
            UpdateExpression: 'ADD repeats :n',
            ExpressionAttributeValues: { ':n': { N: String(error.count) } },
          }),
        );
        return null;
      }
    },
    publish: ({ subject, message }) => sns.send(new PublishCommand({ TopicArn: env.TOPIC_ARN, Subject: subject.slice(0, 100), Message: message })),
  };
}

export const handler = async (event) => run(event, await awsDeps(), { repeatMinutes: Number(process.env.REPEAT_MINUTES ?? 15) });
