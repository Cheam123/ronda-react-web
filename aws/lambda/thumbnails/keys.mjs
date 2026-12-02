/**
 * Which S3 keys get a thumbnail, and where it goes. No AWS or sharp imports,
 * so `npm test` runs these checks on any machine.
 *
 * Keep the prefixes and extensions in step with app/Support/Thumbnails.php,
 * which builds the thumbnail URLs the web and phone apps load.
 */

/** Where the app stores uploads (the upload models' getFilePathAttribute). */
export const UPLOAD_PREFIXES = ['lead/', 'task/', 'ife/', 'form/'];

/** Thumbnails sit at thumbs/<the original key>. */
export const THUMB_PREFIX = 'thumbs/';

/** Photos only: other files (PDFs, videos) keep their file icon. */
const IMAGE = /\.(jpe?g|png|webp)$/i;

/**
 * An S3 event key as the object's real key. S3 URL-encodes keys in events,
 * with spaces as "+", so "lead/7/my photo.jpg" arrives as "lead/7/my+photo.jpg".
 */
export function keyFromEvent(rawKey) {
  return decodeURIComponent(String(rawKey).replace(/\+/g, ' '));
}

/** Why a key is skipped, or null when it should get a thumbnail. */
export function skipReason(key, prefixes = UPLOAD_PREFIXES) {
  if (!key || key.endsWith('/')) return 'folder';
  if (key.startsWith(THUMB_PREFIX)) return 'already a thumbnail';
  if (!prefixes.some((prefix) => key.startsWith(prefix))) return 'not an upload folder';
  if (!IMAGE.test(key)) return 'not a photo';
  return null;
}

export function thumbKey(key) {
  return THUMB_PREFIX + key;
}

/** UPLOAD_PREFIXES, or a comma-separated override from the environment. */
export function prefixesFrom(value) {
  const list = String(value ?? '')
    .split(',')
    .map((prefix) => prefix.trim())
    .filter(Boolean)
    .map((prefix) => (prefix.endsWith('/') ? prefix : `${prefix}/`));
  return list.length ? list : UPLOAD_PREFIXES;
}
