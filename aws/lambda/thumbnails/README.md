# ronda-thumbnails

A Lambda function that makes a small preview of every photo uploaded to the
Ronda bucket. The web and phone galleries load the preview instead of the
full phone photo, which is often 3-5 MB.

- **Trigger:** S3 "object created" events under `lead/`, `task/`, `ife/` and `form/`.
- **What it does:** for a `.jpg`, `.jpeg`, `.png` or `.webp`, it writes a JPEG at
  most 480 px on its long side to `thumbs/<same key>` in the same bucket. For
  example `lead/12/menu_12-1.png` gets `thumbs/lead/12/menu_12-1.png` (JPEG data,
  served as `image/jpeg`). The photo is turned upright and its EXIF data,
  including any GPS position, is left out.
- **Skips:** keys already under `thumbs/`, other folders, and other files (PDFs,
  videos). These keep their file icon in the apps.
- **The apps:** `thumb_url` on the upload models gives
  `AWS_URL/thumbs/<key>`. Pages show it and fall back to the full photo if it
  has not been made yet. Opening or zooming a photo always loads the full one.
- **Older photos:** `php artisan thumbs:backfill` asks the function for every
  photo that has no thumbnail yet.

The key rules are in `keys.mjs` and in `app/Support/Thumbnails.php`. If you add
an upload folder, change both.

## Files

| File | What it is |
| --- | --- |
| `index.mjs` | The handler (`index.handler`). |
| `keys.mjs` | Which keys get a thumbnail, and where it goes. |
| `keys.test.mjs` | `npm test`: checks the key rules. |
| `build.mjs` | `npm run build`: makes `ronda-thumbnails.zip`. |
| `test-event.json` | A sample S3 event for the console's Test tab. |

## Build the zip

You need Node.js 22 or later and npm 10.4 or later, on any machine.

```powershell
cd aws/lambda/thumbnails
```

```powershell
npm test
```

```powershell
npm run build
```

This installs `sharp` for Lambda's platform (Linux x64) with
`npm install --os=linux --cpu=x64 --libc=glibc sharp`, whatever machine you are
on, and writes `ronda-thumbnails.zip` (about 7 MB). The AWS SDK comes with the
Node.js 22 runtime, so it is not packaged.

## Console steps

Do these in **Asia Pacific (Sydney) ap-southeast-2**, the bucket's region.
Replace `ronda-uploads-XXXX` with your bucket name and `<ACCOUNT_ID>` with your
12-digit account ID (top right of the console).

### 1. The function's role

1. IAM → Roles → **Create role**. Trusted entity **AWS service**, use case
   **Lambda** → Next.
2. Attach **`AWSLambdaBasicExecutionRole`** (lets it write CloudWatch logs) → Next.
3. Name it **`ronda-thumbnails-role`** → Create role.
4. Open the role → Add permissions → **Create inline policy** → JSON, paste the
   policy below, and name it `ronda-thumbnails-s3`.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ReadUploadedPhotos",
      "Effect": "Allow",
      "Action": "s3:GetObject",
      "Resource": [
        "arn:aws:s3:::ronda-uploads-XXXX/lead/*",
        "arn:aws:s3:::ronda-uploads-XXXX/task/*",
        "arn:aws:s3:::ronda-uploads-XXXX/ife/*",
        "arn:aws:s3:::ronda-uploads-XXXX/form/*"
      ]
    },
    {
      "Sid": "WriteThumbnails",
      "Effect": "Allow",
      "Action": "s3:PutObject",
      "Resource": "arn:aws:s3:::ronda-uploads-XXXX/thumbs/*"
    }
  ]
}
```

The bucket uses SSE-S3 encryption, so no KMS permission is needed.

### 2. The function

1. Lambda → **Create function** → Author from scratch.
   - Name **`ronda-thumbnails`**
   - Runtime **Node.js 22.x**
   - Architecture **x86_64** (the zip's sharp binary is for x64)
   - Change default execution role → **Use an existing role** →
     `ronda-thumbnails-role`
2. Code → **Upload from** → .zip file → `ronda-thumbnails.zip` → Save. The
   handler stays `index.handler` (Runtime settings).
3. Configuration → General configuration → Edit:
   - Memory **1024 MB** (sharp runs faster with more memory, and Lambda bills
     by time × memory, so it costs about the same)
   - Timeout **30 sec**
   - Ephemeral storage: leave 512 MB
4. Optional, under Configuration → Environment variables: `MAX_SIDE` (default
   `480`), `JPEG_QUALITY` (default `78`), `UPLOAD_PREFIXES` (default
   `lead/,task/,ife/,form/`). You do not need any of them.

### 3. Test it before adding the trigger

1. S3 → your bucket → Create folder `lead/0/` (no lead has id 0) → upload any
   phone photo, renamed to **`test photo.jpg`**.
2. Lambda → `ronda-thumbnails` → **Test** tab → Create new event, name
   `s3-put`, paste `test-event.json`, change `ronda-uploads-XXXX` to your bucket
   name → Save → **Test**. Its key, `lead/0/test+photo.jpg`, is how S3 writes
   `lead/0/test photo.jpg` in an event.
3. It should say *Succeeded* with `"thumbnails": 1`, and the bucket should now
   have `thumbs/lead/0/test photo.jpg`, a JPEG of a few tens of KB.
4. Delete `lead/0/` and `thumbs/lead/0/` from the bucket.

If it fails with **AccessDenied**, check the role's inline policy and the
bucket name in it. S3 also answers AccessDenied (not NoSuchKey) when the key does
not exist, because the role cannot list the bucket, so check the key's spelling too.

### 4. The S3 trigger

S3 → your bucket → **Properties** → Event notifications → **Create event
notification**, four times, one per upload folder:

| Name | Prefix | Suffix |
| --- | --- | --- |
| `thumbs-lead` | `lead/` | (empty) |
| `thumbs-task` | `task/` | (empty) |
| `thumbs-ife` | `ife/` | (empty) |
| `thumbs-form` | `form/` | (empty) |

For each: Event types **All object create events**, Destination **Lambda
function** → `ronda-thumbnails` → Save. The console adds the permission that
lets S3 call the function.

- Leave the suffix empty. A rule takes one suffix, and suffixes are
  case-sensitive (`.JPG` vs `.jpg`), so the function picks the photos itself.
- **Do not** add a rule without a prefix or one for `thumbs/`. The function writes
  to `thumbs/`, so that would make it trigger itself. It skips `thumbs/` keys
  anyway, and Lambda stops loops it detects, but there is no reason to risk it.

### 5. Check it

Add a photo to a follow-up in the app. Within a few seconds the bucket has
`thumbs/task/<id>/<file>`, and Lambda → `ronda-thumbnails` → Monitor → View
CloudWatch logs shows a line like
`{"key":"task/7/...jpg","thumb":"thumbs/task/7/...jpg",...}`.

CloudFront serves `thumbs/` with no change: the bucket policy the OAC wizard
wrote covers `ronda-uploads-XXXX/*`. A page opened in the second or two
before a thumbnail exists shows the full photo instead.

### 6. Thumbnails for older photos

1. The server's role needs to invoke the function. **If `ronda-server` already
   has `aws/iam/ronda-server-services-policy.json`** (see `aws/README.md`), its
   `ThumbnailBackfill` statements cover this: skip to step 2. Otherwise: IAM →
   Roles → **`ronda-server`** → Add permissions → Create inline policy → JSON,
   paste the policy below, and name it `ronda-thumbnails-backfill`.
   `ronda-uploads-access` already allows `s3:ListBucket`. The statement is
   repeated here so the backfill still works if that policy changes.

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "AskForThumbnails",
      "Effect": "Allow",
      "Action": "lambda:InvokeFunction",
      "Resource": "arn:aws:lambda:ap-southeast-2:<ACCOUNT_ID>:function:ronda-thumbnails"
    },
    {
      "Sid": "ListUploads",
      "Effect": "Allow",
      "Action": "s3:ListBucket",
      "Resource": "arn:aws:s3:::ronda-uploads-XXXX"
    }
  ]
}
```

2. On the server, after deploying this code, run each command on its own:

```bash
cd /var/www/ronda
```

```bash
php artisan thumbs:backfill --dry-run
```

```bash
php artisan thumbs:backfill
```

The first lists the photos that have no thumbnail. The second asks the function
for each (an asynchronous invoke, so it returns at once). Run the dry run again
a minute later: it should find none. `--limit=5` tries a few first.

If the function has another name, set `THUMBNAILS_FUNCTION=` in `.env`.

## Cost

All of this fits in the free tier: Lambda gives 1 million requests and 400,000
GB-seconds a month, and a thumbnail takes about 0.3 s at 1 GB. S3 event
notifications are free. Each thumbnail adds about 20-60 KB of storage and one
PUT request.

## Updating the code

Change `index.mjs` or `keys.mjs`, run `npm test` and `npm run build`, then
upload the new zip in the console (Code → Upload from → .zip file).
