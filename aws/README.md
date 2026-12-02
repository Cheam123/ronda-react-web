# Ronda on AWS: setup for the added services

Ronda runs in **Asia Pacific (Sydney), ap-southeast-2**. Besides EC2, RDS, S3, CloudFront, Route 53, ACM and Amazon Location, it uses:

| Service | What it does for Ronda |
|---|---|
| **Amazon SQS** | Background jobs (push notifications, emails, area lookups) wait in the `ronda-jobs` queue and a worker on the server runs them, so a slow or failing job never holds up or rolls back a rep's save. Jobs that crash the worker end up in `ronda-jobs-dlq`. |
| **Amazon EventBridge Scheduler** | Starts the timed jobs (Morning Round-Up at 07:00, hourly risk check, nightly clean-ups) by putting a message on the queue, instead of relying on the server's crontab. |
| **Amazon SES** | Sends Ronda's emails: new users' sign-in details, account-deletion requests, and the Morning Round-Up to managers. |
| **Amazon CloudWatch** | Collects the app, web server and worker logs, server memory and disk, and Claude token use; ten alarms watch them, and a dashboard shows them. Ronda's own System health page (admins) reads the same data. |
| **AWS Lambda** | `ronda-uptime` opens `https://ronda.asia/up` every 5 minutes from outside the server and emails you when the site goes down or comes back. `ronda-error-alerts` emails a short summary of each new app error: the message, where it happened and which page failed. |
| **Amazon DynamoDB** | Table `ronda-alert-state`: what the two Lambdas remember between runs (whether the site was already down, which errors were already emailed). |
| **Amazon SNS** | Emails you when an alarm goes off or recovers, the site goes down or an error happens (topic `ronda-alerts`). |

Everything here fits in the AWS free allowances at Ronda's size. Files in this folder:

- `iam/ronda-server-services-policy.json`: permissions for the server's role `ronda-server`
- `iam/scheduler-send-to-queue-policy.json`: permission for EventBridge Scheduler
- `iam/ronda-ops-lambda-policy.json`: permissions for the two Lambdas' role `ronda-ops-lambda`
- `lambda/uptime/index.mjs` and `lambda/error-alerts/index.mjs`: the two Lambdas' code, one file each (tests beside them: `node --test aws/lambda/uptime/index.test.mjs`)
- `server/ronda-worker.service`: the queue worker
- `server/deploy.sh`: the deploy script (the server copy lives at `~/deploy.sh`)
- `cloudwatch/agent.json`: what the CloudWatch agent collects
- `cloudwatch/dashboard.json`: the `Ronda` dashboard

In the JSON files, replace `ACCOUNT_ID` (12 digits, top right of the console), `BUCKET_NAME` (the uploads bucket), `INSTANCE_ID` (EC2 → Instances, `i-…`) and `DB_INSTANCE_ID` (RDS → Databases → DB identifier).

Server commands are one per line: run each on its own.

---

## 0. Before you start

1. In the console, with the Region set to Sydney, open **SES, SQS, SNS, CloudWatch, Lambda, DynamoDB** and **EventBridge Scheduler** once each. If any asks you to upgrade your plan, stop and tell me; that service then comes out of the plan.
2. **SNS** → Topics → **Create topic**: Standard, name `ronda-alerts`. Open it → **Create subscription**: protocol Email, your address. Click the link in the email AWS sends.
3. Commit and push the code, then deploy it with the server's current script. The pull brings this folder to the server, and nothing switches on until you change `.env`. Then copy the new deploy script, which also restarts the queue worker:

```bash
bash ~/deploy.sh
```
```bash
cp /var/www/ronda/aws/server/deploy.sh ~/deploy.sh
```

## 1. Permissions for the server (IAM)

1. IAM → Roles → `ronda-server` → **Add permissions → Create inline policy** → JSON. Paste `iam/ronda-server-services-policy.json` with your account ID and bucket name, and name it `ronda-services`.
2. Same role → **Add permissions → Attach policies**: tick **CloudWatchAgentServerPolicy**.

No AWS keys go in `.env`: the server signs every call with this role.

## 2. SQS: the job queue

1. SQS → **Create queue**: Standard, name `ronda-jobs-dlq`, message retention **14 days**. Create.
2. **Create queue** again: Standard, name `ronda-jobs`:
   - Visibility timeout **11 minutes**: longer than the longest job, the 10-minute scheduled commands.
   - Message retention **4 days**.
   - Receive message wait time **20 seconds** (long polling, so an idle worker costs almost nothing).
   - Encryption: keep the default, SQS-managed (SSE-SQS).
   - Dead-letter queue: **Enabled**, `ronda-jobs-dlq`, maximum receives **5**.

   Laravel retries a failing job 3 times itself and then records it in `failed_jobs`. The dead-letter queue catches the rarer job that crashes or freezes the worker.
3. On the server, edit `.env`:

```bash
nano /var/www/ronda/.env
```
Set these three lines (account ID from the queue's URL):
```
QUEUE_CONNECTION=sqs
SQS_PREFIX=https://sqs.ap-southeast-2.amazonaws.com/ACCOUNT_ID
SQS_QUEUE=ronda-jobs
```
4. Install and start the worker:

```bash
sudo cp /var/www/ronda/aws/server/ronda-worker.service /etc/systemd/system/ronda-worker.service
```
```bash
sudo systemctl daemon-reload
```
```bash
sudo systemctl enable --now ronda-worker
```
```bash
cd /var/www/ronda && php artisan config:cache && sudo systemctl reload php8.3-fpm && php artisan queue:restart
```
```bash
systemctl status ronda-worker --no-pager
```

**Check:** post a comment on a task in the app. The push arrives, and SQS → `ronda-jobs` → Monitoring shows a message sent and received. `tail -n 20 /var/log/ronda-worker.log` lists the job as DONE.

## 3. EventBridge Scheduler: the timed jobs

1. Print the schedules to create:

```bash
cd /var/www/ronda && php artisan eventbridge:schedules
```

2. For each one listed, go to EventBridge → Scheduler → Schedules → **Create schedule**:
   - Name as listed (for example `ronda-digest-daily`).
   - Recurring schedule, **Cron-based**, the expression as listed (e.g. `cron(0 7 * * ? *)`). The console has a box for each part: minutes, hours, day of month, month, day of week, year (for `cron(0 7 * * ? *)`: 0, 7, *, *, ?, *).
   - Time zone **Asia/Kuala_Lumpur**, flexible time window **Off**.
   - Target: **Amazon SQS SendMessage**, queue `ronda-jobs`, message body = the Message JSON printed for it.
   - Permissions: on the first schedule choose **Create new role for this schedule**. On the others, choose that same role. It only needs `iam/scheduler-send-to-queue-policy.json`.

   It lists three. Outlet areas need no schedule: nearby places are looked up only when someone adds an outlet or moves its pin. Task references need none either: they restart at 0001 on each day's first task by themselves.
3. **Test it once:** create a **One-time schedule** two minutes from now (time zone Asia/Kuala_Lumpur too, or the time is read as UTC), with the `ronda-digest-daily` message, the same role, and "Action after schedule completion" set to Delete. When it fires, the dashboard's Morning Round-Up updates, and `/var/log/ronda-worker.log` shows `App\Queue\ScheduledCommand`.
4. Hand the timed jobs over to EventBridge. Add `SCHEDULE_SOURCE=eventbridge` to `.env`, then:

```bash
cd /var/www/ronda && php artisan config:cache && php artisan queue:restart
```
```bash
crontab -e
```
Delete the `schedule:run` line, save and exit.

## 4. SES: email

1. SES → Configuration → **Identities → Create identity** → Domain `ronda.asia`. Keep Easy DKIM (RSA 2048) and tick **Publish DNS records to Route 53**. It turns *Verified* within minutes.
2. New SES accounts start in the **sandbox**: it only sends to addresses you have verified. Either:
   - **Request production access** (SES → Account dashboard): Transactional, website `https://ronda.asia`, and describe the use: "Sign-in details for new staff accounts and a daily summary email to managers of a field-sales app. About 50 emails a day, recipients are the company's own staff." Or,
   - for the demo, verify each recipient: **Create identity → Email address**, and they click the link.
3. Add to `.env`:
```
MAIL_MAILER=ses
MAIL_FROM_ADDRESS=no-reply@ronda.asia
MAIL_FROM_NAME=Ronda
DIGEST_EMAIL=true
```
```bash
cd /var/www/ronda && php artisan config:cache && sudo systemctl reload php8.3-fpm && php artisan queue:restart
```
4. **Check:** send yourself a test (use a verified address while in the sandbox):

```bash
cd /var/www/ronda && php artisan tinker --execute="Mail::raw('SES works for Ronda.', fn (\$m) => \$m->to('you@example.com')->subject('Ronda SES test'));"
```
Then create a staff account in Users → Create: the new person gets their sign-in email. The next 07:00 Round-Up also reaches managers and admins.

## 5. CloudWatch: logs, metrics, alarms and dashboard

1. Install the agent and give it Ronda's settings:

```bash
wget -q https://amazoncloudwatch-agent.s3.amazonaws.com/ubuntu/amd64/latest/amazon-cloudwatch-agent.deb -O /tmp/amazon-cloudwatch-agent.deb
```
```bash
sudo dpkg -i /tmp/amazon-cloudwatch-agent.deb
```
```bash
sudo cp /var/www/ronda/aws/cloudwatch/agent.json /opt/aws/amazon-cloudwatch-agent/etc/amazon-cloudwatch-agent.json
```
```bash
sudo /opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl -a fetch-config -m ec2 -s -c file:/opt/aws/amazon-cloudwatch-agent/etc/amazon-cloudwatch-agent.json
```
```bash
sudo /opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl -a status
```
Within a few minutes, CloudWatch → Log groups shows `/ronda/laravel`, `/ronda/metrics`, `/ronda/worker` and `/ronda/nginx` (kept 14 days). Metrics → CWAgent → InstanceId shows `mem_used_percent` and `disk_used_percent`.

2. **Metric filters** (Log groups → the group → Metric filters → Create metric filter), all in namespace **Ronda**:

| Log group | Filter pattern | Metric name | Metric value | Default value |
|---|---|---|---|---|
| `/ronda/laravel` | `"production.ERROR"` | `LaravelErrors` | `1` | `0` |
| `/ronda/metrics` | `{ $.message = "claude" }` | `ClaudeInputTokens` | `$.context.input_tokens` | (none) |
| `/ronda/metrics` | `{ $.message = "claude" }` | `ClaudeOutputTokens` | `$.context.output_tokens` | (none) |

3. **Alarms** (CloudWatch → Alarms → Create alarm). For each one: notification **In alarm** and **OK** → `ronda-alerts`, and missing data treated as **not breaching**.

| Name | Metric | Statistic, period | Condition |
|---|---|---|---|
| `ronda-ec2-status` | EC2 › Per-Instance › StatusCheckFailed | Maximum, 5 min | ≥ 1 for 1 period |
| `ronda-ec2-cpu` | EC2 › Per-Instance › CPUUtilization | Average, 5 min | > 80 for 3 periods |
| `ronda-ec2-memory` | CWAgent › InstanceId › mem_used_percent | Average, 5 min | > 85 for 3 periods |
| `ronda-ec2-disk` | CWAgent › InstanceId › disk_used_percent | Maximum, 5 min | > 80 for 1 period |
| `ronda-rds-cpu` | RDS › DBInstanceIdentifier › CPUUtilization | Average, 5 min | > 80 for 3 periods |
| `ronda-rds-storage` | RDS › DBInstanceIdentifier › FreeStorageSpace | Minimum, 5 min | < 2147483648 (2 GB) for 1 period |
| `ronda-dlq-messages` | SQS › `ronda-jobs-dlq` › ApproximateNumberOfMessagesVisible | Maximum, 5 min | ≥ 1 for 1 period |
| `ronda-queue-stuck` | SQS › `ronda-jobs` › ApproximateAgeOfOldestMessage | Maximum, 5 min | > 300 for 2 periods |
| `ronda-lambda-errors` | Lambda › Across All Functions › Errors | Sum, 5 min | ≥ 1 for 1 period |
| `ronda-laravel-errors` | Ronda › LaravelErrors | Sum, 5 min | ≥ 1 for 1 period |

That's the free tier's 10 alarms. All `ronda-` names, which Ronda's System health page looks for.

4. **Dashboard:** CloudWatch → Dashboards → **Create dashboard** `Ronda` → Actions → **View/edit source**. Paste `cloudwatch/dashboard.json` with your IDs filled in.

5. **Check:** force an error and watch the alarm email arrive within about 5 minutes, then the OK email once it clears:

```bash
cd /var/www/ronda && php artisan tinker --execute="Log::error('Alarm test from the CloudWatch setup');"
```

## 6. DynamoDB and Lambda: uptime check and error emails

Two small functions that email through `ronda-alerts`, and one table where they remember things between runs. Do this after step 5: the error emails read the `/ronda/laravel` log group the CloudWatch agent creates.

1. **Check the health page** the uptime check opens (it comes with this deploy). It should print `{"status":"ok"}`:

```bash
curl -s https://ronda.asia/up
```

2. **DynamoDB** → Tables → **Create table**: name `ronda-alert-state`, partition key `id` (String). Under Table settings choose **Customize settings** → capacity mode **On-demand** → Create table. When it's Active, open it → **Additional settings** → Time to Live (TTL) → **Turn on**, attribute name `expires_at`. Old items then delete themselves.

3. **IAM** → Roles → **Create role**: trusted entity **AWS service**, use case **Lambda** → permissions policy `AWSLambdaBasicExecutionRole` (lets the functions write their own logs) → role name `ronda-ops-lambda` → Create. Open the role → **Add permissions → Create inline policy** → JSON → paste `iam/ronda-ops-lambda-policy.json` with your account ID → name `ronda-ops` → Create.

4. **The uptime check.** Lambda → **Create function** → Author from scratch: name `ronda-uptime`, runtime **Node.js 22.x**, Change default execution role → **Use an existing role** → `ronda-ops-lambda` → Create function.
   - **Code** tab: replace everything in `index.mjs` with `lambda/uptime/index.mjs` → **Deploy**.
   - **Configuration → General configuration** → Edit: timeout **30 sec**, memory 128 MB.
   - **Configuration → Environment variables** → Edit: `SITE_URL` = `https://ronda.asia/up`, `TOPIC_ARN` = `arn:aws:sns:ap-southeast-2:ACCOUNT_ID:ronda-alerts`, `TABLE` = `ronda-alert-state`.
   - **Test** tab → event JSON `{}` → Test. The result should include `"status": "ok"`.

5. **Run it every 5 minutes.** EventBridge → Scheduler → Schedules → **Create schedule**: name `ronda-uptime-check`, **Recurring**, **Rate-based**, every **5 minutes**, flexible time window **Off** → Next. Target **AWS Lambda Invoke** → function `ronda-uptime`, payload `{}` → Next. Settings: Retry policy **off** (the next run is 5 minutes away anyway), Permissions → **Create new role for this schedule** → Next → Create schedule.

6. **The error emails.** Lambda → **Create function**: name `ronda-error-alerts`, runtime **Node.js 22.x**, existing role `ronda-ops-lambda`.
   - **Code**: replace `index.mjs` with `lambda/error-alerts/index.mjs` → **Deploy**.
   - **General configuration**: timeout **30 sec**.
   - **Environment variables**: `TOPIC_ARN` = the same topic ARN, `TABLE` = `ronda-alert-state`.

7. **Send it Laravel's errors.** CloudWatch → Log groups → `/ronda/laravel` → **Subscription filters** tab → Create → **Create Lambda subscription filter**: function `ronda-error-alerts`, log format **Other**, subscription filter pattern `?"production.ERROR" ?"production.CRITICAL" ?"production.ALERT" ?"production.EMERGENCY"`, filter name `ronda-error-alerts` → **Start streaming**. The console gives CloudWatch Logs permission to call the function.

8. **Check both:**
   - Error email: run this, and within a minute or two an email "Ronda error: Error email test" arrives. Run it again straight away: no second email for 15 minutes.

```bash
cd /var/www/ronda && php artisan tinker --execute="Log::error('Error email test');"
```

   - Uptime: on `ronda-uptime`, set `SITE_URL` to `https://ronda.asia/no-such-page` and press **Test** twice. The second run emails "Ronda is down". Put `SITE_URL` back to `https://ronda.asia/up` and press Test: "Ronda is back up" arrives.
   - After a few runs, Ronda's System health page shows **Website up** at 100%.

During a deploy the site answers "maintenance", which isn't treated as an outage. If a deploy leaves it in maintenance mode for 30 minutes (a step failed), you get one email about that.

## 7. System health page

Admins → **System health** shows the alarms and the same metrics inside Ronda, using `DescribeAlarms` and `GetMetricStatistics` (free API calls, cached 5 minutes). Add to `.env`:
```
CLOUDWATCH_ENABLED=true
CLOUDWATCH_EC2_INSTANCE_ID=i-...
CLOUDWATCH_RDS_INSTANCE=your-db-identifier
```
The queue names, alarm prefix and namespaces already default to the names in this guide; every setting is described in `config/cloudwatch.php`. Then:

```bash
cd /var/www/ronda && php artisan config:cache && sudo systemctl reload php8.3-fpm
```

## Undoing a step

- **Jobs back to running inside requests:** `QUEUE_CONNECTION=sync`, `config:cache`, `sudo systemctl disable --now ronda-worker`.
- **Timed jobs back to the server:** `SCHEDULE_SOURCE=cron`, `config:cache`, put back the crontab line `* * * * * cd /var/www/ronda && php artisan schedule:run >> /dev/null 2>&1`, then disable the EventBridge schedules.
- **Email back to the log:** `MAIL_MAILER=log`, `config:cache`.
- **Uptime check off:** EventBridge Scheduler → `ronda-uptime-check` → Disable.
- **Error emails off:** CloudWatch → `/ronda/laravel` → Subscription filters → delete `ronda-error-alerts`.
