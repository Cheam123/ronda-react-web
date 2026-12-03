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

## 5. CloudWatch: logs, metrics and alarms

Done when Ronda's logs show up in CloudWatch, the nine alarms exist, and a test error sends you an alarm email and then an OK email. Do this after step 2, so the queues exist for their alarms.

### Part A: on the server (SSH terminal)

The CloudWatch agent is a small program that runs on the EC2 server. It sends Ronda's log files and the server's memory and disk use to CloudWatch.

1. In the console, check IAM → Roles → `ronda-server` → Permissions lists **CloudWatchAgentServerPolicy** (added in step 1). Without it the agent runs but can't send anything.
2. Check what kind of server it is. It must print `x86_64` (the download below is for that kind):
```bash
uname -m
```
3. Download the agent:
```bash
wget -q https://amazoncloudwatch-agent.s3.amazonaws.com/ubuntu/amd64/latest/amazon-cloudwatch-agent.deb -O /tmp/amazon-cloudwatch-agent.deb
```
4. Install it:
```bash
sudo dpkg -i /tmp/amazon-cloudwatch-agent.deb
```
5. Copy in Ronda's settings (which logs to send, plus memory and disk):
```bash
sudo cp /var/www/ronda/aws/cloudwatch/agent.json /opt/aws/amazon-cloudwatch-agent/etc/amazon-cloudwatch-agent.json
```
6. Load the settings and start the agent:
```bash
sudo /opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl -a fetch-config -m ec2 -s -c file:/opt/aws/amazon-cloudwatch-agent/etc/amazon-cloudwatch-agent.json
```
7. Check it runs. It prints `"status": "running"`:
```bash
sudo /opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl -a status
```

### Part B: in the console, check the data arrives

Wait about 5 minutes after Part A.

- CloudWatch → **Logs → Log groups** lists `/ronda/laravel` and `/ronda/nginx`. `/ronda/worker` and `/ronda/metrics` appear the first time something is written to them (a job runs, Claude is called). All are kept 14 days.
- CloudWatch → **Metrics → All metrics** → **CWAgent** → **InstanceId** lists `mem_used_percent` and `disk_used_percent`.

### Part C: metric filters (log lines become numbers)

Make the three filters in the table. For each one:

1. CloudWatch → **Logs → Log groups** → click the log group's name → **Metric filters** tab → **Create metric filter**.
2. **Filter pattern**: as in the table → **Next**.
3. **Filter name**, **Metric namespace**, **Metric name**, **Metric value** and **Default value**: as in the table. Leave Unit and Dimensions empty → **Next** → **Create metric filter**.

| # | Log group | Filter pattern | Filter name | Namespace | Metric name | Metric value | Default value |
|---|---|---|---|---|---|---|---|
| 1 | `/ronda/laravel` | `"production.ERROR"` | `laravel-errors` | `Ronda` | `LaravelErrors` | `1` | `0` |
| 2 | `/ronda/metrics` | `{ $.message = "claude" }` | `claude-input` | `Ronda` | `ClaudeInputTokens` | `$.context.input_tokens` | leave empty |
| 3 | `/ronda/metrics` | `{ $.message = "claude" }` | `claude-output` | `Ronda` | `ClaudeOutputTokens` | `$.context.output_tokens` | leave empty |

`/ronda/metrics` not listed yet? In Ronda, open an outlet and press **Write a visit brief** (it calls Claude), wait 5 minutes, then make filters 2 and 3.

Then write one test error, so the `LaravelErrors` metric exists for the alarm in Part D. Within 5 minutes, Metrics → All metrics → **Ronda** → **Metrics with no dimensions** lists `LaravelErrors`:
```bash
cd /var/www/ronda && php artisan tinker --execute="Log::error('Alarm test from the CloudWatch setup');"
```

### Part D: nine alarms

Each alarm emails you through `ronda-alerts` when something goes wrong, and again when it's back to normal. The wizard is the same for all nine:

1. CloudWatch → **Alarms → All alarms** → **Create alarm** → **Select metric**.
2. On the **Browse** tab, click through as the "Find the metric" column says, tick the one row, then **Select metric**.
3. Under *Metric*: **Statistic** and **Period** as in the table.
4. Under *Conditions*: threshold type **Static**, then the comparison and the number from the "Alarm when" column.
5. Open **Additional configuration**: **Datapoints to alarm** as in the table; **Missing data treatment**: *Treat missing data as good (not breaching threshold)* → **Next**.
6. *Notification*: **In alarm** → **Select an existing SNS topic** → `ronda-alerts`. Click **Add notification**, choose **OK** → `ronda-alerts` → **Next**.
7. **Alarm name** from the table → **Next** → **Create alarm**.

| Alarm name | Find the metric (Browse tab) | Statistic | Period | Alarm when | Datapoints |
|---|---|---|---|---|---|
| `ronda-ec2-status` | EC2 → Per-Instance Metrics → your instance's **StatusCheckFailed** | Maximum | 5 minutes | Greater/Equal **1** | 1 out of 1 |
| `ronda-ec2-cpu` | EC2 → Per-Instance Metrics → your instance's **CPUUtilization** | Average | 5 minutes | Greater **80** | 3 out of 3 |
| `ronda-ec2-memory` | CWAgent → InstanceId → **mem_used_percent** | Average | 5 minutes | Greater **85** | 3 out of 3 |
| `ronda-ec2-disk` | CWAgent → InstanceId → **disk_used_percent** | Maximum | **1 minute** | Greater **80** | 1 out of 1 |
| `ronda-rds-cpu` | RDS → Per-Database Metrics → your database's **CPUUtilization** | Average | 5 minutes | Greater **80** | 3 out of 3 |
| `ronda-rds-storage` | RDS → Per-Database Metrics → your database's **FreeStorageSpace** | Minimum | 5 minutes | Lower **2147483648** (2 GB, in bytes) | 1 out of 1 |
| `ronda-dlq-messages` | SQS → Queue Metrics → `ronda-jobs-dlq` **ApproximateNumberOfMessagesVisible** | Maximum | 5 minutes | Greater/Equal **1** | 1 out of 1 |
| `ronda-queue-stuck` | SQS → Queue Metrics → `ronda-jobs` **ApproximateAgeOfOldestMessage** | Maximum | 5 minutes | Greater **300** (seconds) | 2 out of 2 |
| `ronda-laravel-errors` | Ronda → Metrics with no dimensions → **LaravelErrors** | Sum | **1 minute** | Greater/Equal **1** | 1 out of 1 |

`ronda-ec2-disk` and `ronda-laravel-errors` use a 1-minute period (their data arrives every minute), so they react within a couple of minutes: that is what makes them demonstrable live. The viva demo script is in the plan doc.

The tenth alarm (`ronda-lambda-errors`) and the dashboard come in step 6, once the Lambdas exist. Ten is the free tier's limit, and Ronda's System health page shows every alarm whose name starts with `ronda-`.

### Part E: test

Run the test error again. Within about 5 minutes `ronda-laravel-errors` turns red (*In alarm*) and an email arrives; about 5 minutes after that it turns green and an OK email arrives:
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

8. **The tenth alarm**, with the wizard from step 5 Part D: name `ronda-lambda-errors`, Browse **Lambda → Across All Functions → Errors** (listed once a function has run), Statistic **Sum**, Greater/Equal **1**, Datapoints 1 out of 1.

9. **The dashboard.** On your PC, open `aws/cloudwatch/dashboard.json` in Notepad and use Replace All (Ctrl+H) in this order:
   - `DB_INSTANCE_ID` → your RDS DB identifier (first, since it contains `INSTANCE_ID`)
   - `INSTANCE_ID` → your EC2 instance ID (`i-…`)
   - `ACCOUNT_ID` → your account ID (12 digits)

   Then CloudWatch → **Dashboards → Create dashboard** → name `Ronda` → Create dashboard → close the "Add widget" box → **Actions → View/edit source** → delete everything in the box, paste the file → **Update** → **Save**.

10. **Check both:**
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

At the bottom of the page, **Demo tools** set off the alerts on purpose, to show them working (the viva): log a test error, fail the uptime check for 10 minutes while the site keeps working, and queue a job that fails. Each is harmless and ends by itself. Hide them with `CLOUDWATCH_DEMO_TOOLS=false`.

## Undoing a step

- **Jobs back to running inside requests:** `QUEUE_CONNECTION=sync`, `config:cache`, `sudo systemctl disable --now ronda-worker`.
- **Timed jobs back to the server:** `SCHEDULE_SOURCE=cron`, `config:cache`, put back the crontab line `* * * * * cd /var/www/ronda && php artisan schedule:run >> /dev/null 2>&1`, then disable the EventBridge schedules.
- **Email back to the log:** `MAIL_MAILER=log`, `config:cache`.
- **Uptime check off:** EventBridge Scheduler → `ronda-uptime-check` → Disable.
- **Error emails off:** CloudWatch → `/ronda/laravel` → Subscription filters → delete `ronda-error-alerts`.
