/**
 * Packages the function as ronda-thumbnails.zip, ready to upload in the
 * Lambda console (Code → Upload from → .zip file).
 *
 *   cd aws/lambda/thumbnails
 *   npm run build
 *
 * sharp ships a native binary per platform, so it is installed for Lambda's
 * platform (Linux, x86_64, glibc) whatever machine this runs on: Windows,
 * macOS or the server. The zip holds the code, package.json and node_modules
 * at its root, which is where Lambda looks for index.mjs.
 */
import { execFileSync, execSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const build = join(here, 'build');
const zip = join(here, 'ronda-thumbnails.zip');
const files = ['index.mjs', 'keys.mjs', 'package.json'];
const windows = process.platform === 'win32';

const run = (command, args, cwd) => execFileSync(command, args, { cwd, stdio: 'inherit' });

rmSync(build, { recursive: true, force: true });
rmSync(zip, { force: true });
mkdirSync(build);
for (const file of files) cpSync(join(here, file), join(build, file));

const sharpVersion = JSON.parse(readFileSync(join(here, 'package.json'), 'utf8')).dependencies.sharp;

console.log(`Installing sharp ${sharpVersion} for Linux x64...`);
// Through the shell, because npm is npm.cmd on Windows.
execSync(`npm install --omit=dev --no-audit --no-fund --os=linux --cpu=x64 --libc=glibc "sharp@${sharpVersion}"`, {
  cwd: build,
  stdio: 'inherit',
});

if (!existsSync(join(build, 'node_modules', '@img', 'sharp-linux-x64'))) {
  console.error('sharp\'s Linux x64 binary was not installed. Update npm (10.4 or later) and run the build again.');
  process.exit(1);
}

console.log('Zipping...');
const entries = [...files, 'node_modules'];
if (windows) {
  // Windows' own bsdtar writes forward-slash paths, which Lambda's Linux
  // needs. (Compress-Archive in Windows PowerShell 5.1 writes backslashes.)
  run(join(process.env.SystemRoot ?? 'C:\\Windows', 'System32', 'tar.exe'), ['-a', '-c', '-f', zip, ...entries], build);
} else {
  run('zip', ['-q', '-r', zip, ...entries], build);
}

rmSync(build, { recursive: true, force: true });
console.log(`Built ${zip} (${(statSync(zip).size / 1024 / 1024).toFixed(1)} MB).`);
