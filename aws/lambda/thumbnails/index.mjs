/**
 * ronda-thumbnails: makes a small JPEG preview of each photo uploaded to the
 * Ronda bucket.
 *
 * S3 calls this for every new object under lead/, task/, ife/ and form/. For a
 * .jpg, .jpeg, .png or .webp it writes a JPEG, at most MAX_SIDE px on its long
 * side, to thumbs/<same key> in the same bucket. The web and phone galleries
 * load that instead of the full phone photo, and fall back to the full photo
 * while it does not exist yet.
 *
 * `php artisan thumbs:backfill` calls this too, with the same event shape, for
 * photos uploaded before the trigger existed.
 *
 * The AWS SDK v3 comes with the Node.js 22 runtime, so only sharp is packaged.
 */
import { GetObjectCommand, PutObjectCommand, S3Client } from '@aws-sdk/client-s3';
import sharp from 'sharp';
import { keyFromEvent, prefixesFrom, skipReason, thumbKey } from './keys.mjs';

const MAX_SIDE = Number(process.env.MAX_SIDE) || 480;
const QUALITY = Number(process.env.JPEG_QUALITY) || 78;
const PREFIXES = prefixesFrom(process.env.UPLOAD_PREFIXES);

const s3 = new S3Client({});

/** The photo as a thumbnail: upright, flattened onto white, metadata dropped. */
export async function makeThumbnail(input) {
  return sharp(input, { failOn: 'none' })
    // Phone photos are often stored sideways with an EXIF orientation flag.
    .rotate()
    .resize({ width: MAX_SIDE, height: MAX_SIDE, fit: 'inside', withoutEnlargement: true })
    // JPEG has no transparency; a transparent PNG would otherwise turn black.
    .flatten({ background: '#ffffff' })
    // sharp drops EXIF by default, so a photo's GPS position stays out of it.
    .jpeg({ quality: QUALITY, mozjpeg: true })
    .toBuffer();
}

async function thumbnailOne(bucket, key) {
  const original = await s3.send(new GetObjectCommand({ Bucket: bucket, Key: key }));
  const input = Buffer.from(await original.Body.transformToByteArray());
  const output = await makeThumbnail(input);

  await s3.send(
    new PutObjectCommand({
      Bucket: bucket,
      Key: thumbKey(key),
      Body: output,
      ContentType: 'image/jpeg',
      // A thumbnail never changes: a re-upload gets a new file name.
      CacheControl: 'public, max-age=31536000, immutable',
    }),
  );

  return { key, thumb: thumbKey(key), bytes: input.length, thumbBytes: output.length };
}

export async function handler(event) {
  const results = [];
  const failed = [];

  for (const record of event?.Records ?? []) {
    const bucket = record?.s3?.bucket?.name;
    const rawKey = record?.s3?.object?.key;
    if (!bucket || !rawKey) continue;

    const key = keyFromEvent(rawKey);
    const reason = skipReason(key, PREFIXES);
    if (reason) {
      console.log(JSON.stringify({ skipped: key, reason }));
      results.push({ key, skipped: reason });
      continue;
    }

    try {
      const done = await thumbnailOne(bucket, key);
      console.log(JSON.stringify(done));
      results.push(done);
    } catch (error) {
      console.error(JSON.stringify({ failed: key, error: error?.message ?? String(error) }));
      failed.push(key);
    }
  }

  // Failing the invocation shows it in the function's Errors metric, and S3
  // retries it twice. Writing the same thumbnail again is harmless.
  if (failed.length) {
    throw new Error(`Could not make ${failed.length} thumbnail(s): ${failed.join(', ')}`);
  }

  return { thumbnails: results.filter((r) => r.thumb).length, results };
}
