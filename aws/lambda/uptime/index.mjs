/**
 * ronda-uptime: is Ronda up, seen from outside the server?
 *
 * EventBridge Scheduler runs this every 5 minutes. It opens SITE_URL
 * (https://ronda.asia/up) through CloudFront, the way a visitor would, and:
 *   - records Ronda › WebsiteUp in CloudWatch: 1 when the site answers, 0 when not
 *     (Ronda's System health page shows it as "Website up");
 *   - emails the ronda-alerts SNS topic when the site has failed
 *     FAILS_BEFORE_ALERT checks in a row, and again when it recovers;
 *   - emails once when a deploy has kept the site in maintenance mode for
 *     MAINTENANCE_ALERT_MINUTES (a deploy that failed half way).
 * What it remembers between runs sits in one DynamoDB item (TABLE, id "uptime").
 *
 * Node.js 22, no packages to install: the AWS SDK comes with the runtime.
 * Environment: SITE_URL, TOPIC_ARN, TABLE, and optionally METRIC_NAMESPACE (Ronda),
 * FAILS_BEFORE_ALERT (2), MAINTENANCE_ALERT_MINUTES (30), TIMEOUT_MS (10000).
 */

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

/** "about 15 minutes", "about 2 hours" */
export function about(ms) {
  const minutes = Math.max(1, Math.round(ms / 60000));
  if (minutes < 90) return `about ${minutes} minute${minutes === 1 ? '' : 's'}`;
  const hours = Math.round(minutes / 60);
  return `about ${hours} hour${hours === 1 ? '' : 's'}`;
}

/**
 * One check of the site. status: ok, maintenance (a deploy is under way) or
 * down; detail says what was wrong in words.
 */
export async function check(url, { fetchImpl = fetch, timeoutMs = 10000 } = {}) {
  const started = Date.now();
  try {
    const response = await fetchImpl(url, {
      signal: AbortSignal.timeout(timeoutMs),
      headers: { 'User-Agent': 'ronda-uptime', 'Cache-Control': 'no-cache' },
      redirect: 'manual',
    });
    const ms = Date.now() - started;
    let body = null;
    try {
      body = await response.json();
    } catch {
      body = null;
    }

    if (response.status === 200 && body?.status === 'ok') return { status: 'ok', httpStatus: 200, ms, detail: null };
    if (response.status === 200 && body?.status === 'maintenance') return { status: 'maintenance', httpStatus: 200, ms, detail: 'in maintenance mode' };

    const why =
      body?.status === 'down' && body?.reason === 'demo'
        ? "a demo outage started from Ronda's System health page (the site itself is working)"
        : body?.status === 'down'
        ? "Ronda is running but its database didn't answer"
        : response.status >= 500 && !body
          ? 'the server or CloudFront returned an error page'
          : response.status >= 300 && response.status < 400
            ? `it redirected to ${response.headers.get('location') ?? 'another address'}`
            : 'it gave an unexpected answer';
    return { status: 'down', httpStatus: response.status, ms, detail: `HTTP ${response.status}: ${why}` };
  } catch (error) {
    const ms = Date.now() - started;
    const timedOut = error?.name === 'TimeoutError' || error?.name === 'AbortError';
    const detail = timedOut
      ? `no answer within ${Math.round(timeoutMs / 1000)} seconds`
      : `could not connect (${error?.cause?.code ?? error?.message ?? 'unknown error'})`;
    return { status: 'down', httpStatus: null, ms, detail };
  }
}

/** What the function remembers before its first run. */
export const FRESH = { state: 'up', fails: 0, firstFailAt: null, downSince: null, maintenanceSince: null, maintenanceAlerted: false };

/**
 * The next remembered state, and the email to send (or null), after one
 * check. Pure: everything it needs is passed in, so it can be tested.
 */
export function decide(previous, result, now, { url, failsBeforeAlert = 2, maintenanceAlertMinutes = 30 } = {}) {
  const prev = { ...FRESH, ...(previous ?? {}) };
  const at = now.toISOString();

  if (result.status === 'down') {
    const fails = prev.fails + 1;
    const firstFailAt = prev.firstFailAt ?? at;
    const next = { ...prev, fails, firstFailAt, maintenanceSince: null, maintenanceAlerted: false };

    if (prev.state !== 'down' && fails >= failsBeforeAlert) {
      return {
        next: { ...next, state: 'down', downSince: firstFailAt },
        email: {
          subject: 'Ronda is down',
          message: [
            `Ronda's uptime check has failed ${fails} times in a row, since ${malaysiaTime(new Date(firstFailAt))} (Malaysia time).`,
            '',
            `Address checked: ${url}`,
            `Last answer: ${result.detail}.`,
            '',
            'Where to look:',
            '- HTTP 502/503/504 or no answer: is the EC2 instance running? On the server: sudo systemctl status nginx php8.3-fpm',
            "- Database didn't answer: is the RDS database running (not stopped)?",
            "- Ronda's System health page and the CloudWatch alarms, if the site loads for you.",
            '',
            "You'll get another email when it's back up.",
          ].join('\n'),
        },
      };
    }

    return { next, email: null };
  }

  // The site answered (normally, or with "maintenance" during a deploy).
  let email = null;
  const recovered = prev.state === 'down';
  if (recovered) {
    const downFor = now.getTime() - new Date(prev.downSince ?? prev.firstFailAt ?? at).getTime();
    email = {
      subject: 'Ronda is back up',
      message: [
        `Ronda answered ${result.status === 'maintenance' ? '(in maintenance mode) ' : ''}at ${malaysiaTime(now)} (Malaysia time), after being down for ${about(downFor)}.`,
        '',
        `Address checked: ${url}`,
      ].join('\n'),
    };
  }

  const next = { ...prev, state: 'up', fails: 0, firstFailAt: null, downSince: null };

  if (result.status === 'maintenance') {
    next.maintenanceSince = prev.maintenanceSince ?? at;
    const minutes = (now.getTime() - new Date(next.maintenanceSince).getTime()) / 60000;
    if (!prev.maintenanceAlerted && minutes >= maintenanceAlertMinutes && !email) {
      next.maintenanceAlerted = true;
      email = {
        subject: `Ronda has been in maintenance mode for ${Math.round(minutes)} minutes`,
        message: [
          `Ronda has shown its maintenance page since ${malaysiaTime(new Date(next.maintenanceSince))} (Malaysia time).`,
          'A deploy may have stopped half way: deploy.sh leaves the site in maintenance mode when a step fails.',
          '',
          'On the server: fix the error and run bash ~/deploy.sh again, or bring the old version back with:',
          'cd /var/www/ronda && php artisan up',
        ].join('\n'),
      };
    } else if (!prev.maintenanceAlerted && minutes >= maintenanceAlertMinutes) {
      next.maintenanceAlerted = true;
    }
  } else {
    next.maintenanceSince = null;
    next.maintenanceAlerted = false;
  }

  return { next, email };
}

/** One run: check, record, remember, and email when something changed. */
export async function run(deps, settings) {
  const now = deps.now();
  const result = await check(settings.url, { fetchImpl: deps.fetch, timeoutMs: settings.timeoutMs });

  await deps.putMetric(result.status === 'down' ? 0 : 1);

  const previous = await deps.getState();
  const { next, email } = decide(previous, result, now, settings);
  await deps.saveState(next);
  if (email) await deps.publish(email);

  // One line per run in the function's own log group.
  console.log(JSON.stringify({ status: result.status, http: result.httpStatus, ms: result.ms, detail: result.detail, state: next.state, fails: next.fails, emailed: email?.subject ?? null }));

  return { ...result, state: next.state, emailed: email?.subject ?? null };
}

function settingsFromEnv(env = process.env) {
  return {
    url: env.SITE_URL ?? 'https://ronda.asia/up',
    timeoutMs: Number(env.TIMEOUT_MS ?? 10000),
    failsBeforeAlert: Number(env.FAILS_BEFORE_ALERT ?? 2),
    maintenanceAlertMinutes: Number(env.MAINTENANCE_ALERT_MINUTES ?? 30),
  };
}

/** The real AWS calls, loaded only when the function runs in Lambda. */
async function awsDeps(env = process.env) {
  const [{ CloudWatchClient, PutMetricDataCommand }, { DynamoDBClient, GetItemCommand, PutItemCommand }, { SNSClient, PublishCommand }] = await Promise.all([
    import('@aws-sdk/client-cloudwatch'),
    import('@aws-sdk/client-dynamodb'),
    import('@aws-sdk/client-sns'),
  ]);
  const cloudwatch = new CloudWatchClient({});
  const dynamodb = new DynamoDBClient({});
  const sns = new SNSClient({});
  const key = { id: { S: 'uptime' } };

  return {
    now: () => new Date(),
    fetch,
    putMetric: (value) =>
      cloudwatch.send(new PutMetricDataCommand({ Namespace: env.METRIC_NAMESPACE ?? 'Ronda', MetricData: [{ MetricName: 'WebsiteUp', Value: value, Unit: 'None' }] })),
    getState: async () => {
      const { Item } = await dynamodb.send(new GetItemCommand({ TableName: env.TABLE, Key: key, ConsistentRead: true }));
      return Item?.data?.S ? JSON.parse(Item.data.S) : null;
    },
    saveState: (state) => dynamodb.send(new PutItemCommand({ TableName: env.TABLE, Item: { ...key, data: { S: JSON.stringify(state) } } })),
    publish: ({ subject, message }) => sns.send(new PublishCommand({ TopicArn: env.TOPIC_ARN, Subject: subject.slice(0, 100), Message: message })),
  };
}

export const handler = async () => run(await awsDeps(), settingsFromEnv());
