#!/usr/bin/env bash
# Deploy the latest Ronda code from GitHub to this server.
# Lives at ~/deploy.sh on the server (not inside the app folder). Run it with: bash ~/deploy.sh
# Kept in the repo at aws/server/deploy.sh; refresh the server copy with: cp /var/www/ronda/aws/server/deploy.sh ~/deploy.sh
set -euo pipefail

APP=/var/www/ronda
BRANCH=main
cd "$APP"

# 1. Stop if someone edited code directly on the server, so nothing is lost silently.
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "Stopped: these files were changed on the server:"
  git status --short --untracked-files=no
  echo "Undo them with 'git checkout -- <file>' (or commit them), then run this again."
  exit 1
fi

# 2. Maintenance mode: visitors see the 503 page, pre-rendered so it shows even while files change.
echo "==> Maintenance mode on"
php artisan down --render="errors::503" --retry=15 || true
trap 'echo; echo "DEPLOY FAILED at line $LINENO. The site is still in maintenance mode."; echo "Fix the error and run this script again, or bring the old version back up with: cd $APP && php artisan up"' ERR

# 3. Get the new code (fast-forward only: never merges or overwrites anything).
echo "==> Pulling $BRANCH"
git pull --ff-only origin "$BRANCH"

# 4. PHP packages, exactly as in composer.lock.
echo "==> PHP packages"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction

# 5. Front-end: packages exactly as in package-lock.json, then the Vite build into public/build.
echo "==> Front-end build"
npm ci --no-audit --no-fund
NODE_OPTIONS="--max-old-space-size=2048" npm run build

# 6. Forget old cached settings, then run any new database migrations.
echo "==> Database migrations"
php artisan optimize:clear
php artisan migrate --force

# 7. Rebuild the caches (config, routes, views, events) for speed.
echo "==> Caches"
php artisan optimize

# 8. Reload PHP so it drops the old compiled code it keeps in memory (OPcache).
echo "==> Reloading PHP"
sudo systemctl reload php8.3-fpm

# 9. The SQS worker (ronda-worker.service) finishes its current job, exits, and
#    systemd starts it again on the new code. Harmless before the worker exists.
echo "==> Restarting the queue worker"
php artisan queue:restart

# 10. Back online.
php artisan up
echo "==> Deployed: $(git log -1 --format='%h %s (%cr)')"
