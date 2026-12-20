#!/bin/bash
set -e

SSH_HOST=kyosserver.sakura.ne.jp
SSH_USER=kyosserver
SSH_PORT=22
REMOTE_APP=/home/kyosserver/netnavi
REMOTE_PUBLIC=/home/kyosserver/www/netnavi
LOCAL_SOURCE=/mnt/c/xampp/htdocs/netnavi/
LOCAL_PUBLIC=/mnt/c/xampp/htdocs/netnavi/public/

mkdir -p ~/.ssh && chmod 700 ~/.ssh
cp /mnt/c/Users/kyosg/.ssh/id_ed25519 ~/.ssh/id_ed25519
chmod 600 ~/.ssh/id_ed25519

SSH_CMD="ssh -i ~/.ssh/id_ed25519 -p $SSH_PORT -o StrictHostKeyChecking=no -o BatchMode=yes"

echo "Preparing remote directories..."
$SSH_CMD "$SSH_USER@$SSH_HOST" "mkdir -p '$REMOTE_APP' '$REMOTE_PUBLIC'"

echo "Uploading application files..."
rsync -rt --chmod=D755,F644 --info=progress2 \
  --exclude='.git/' \
  --exclude='config/env.php' \
  --exclude='public/bootstrap-path.php' \
  --exclude='storage/app.key' \
  --exclude='storage/database/netnavi.sqlite*' \
  --exclude='storage/database/migrate.lock' \
  --exclude='storage/backups/*.sqlite' \
  --exclude='storage/logs/*.log' \
  --exclude='storage/cache/*' \
  --exclude='storage/skills/*' \
  --exclude='storage/initial-admin-password.txt' \
  -e "$SSH_CMD" \
  "$LOCAL_SOURCE" \
  "$SSH_USER@$SSH_HOST:$REMOTE_APP/"

echo "Uploading public files..."
rsync -rt --chmod=D755,F644 --info=progress2 \
  --exclude='bootstrap-path.php' \
  -e "$SSH_CMD" \
  "$LOCAL_PUBLIC" \
  "$SSH_USER@$SSH_HOST:$REMOTE_PUBLIC/"

echo "Writing production bootstrap path..."
$SSH_CMD "$SSH_USER@$SSH_HOST" "cat > '$REMOTE_PUBLIC/bootstrap-path.php'" <<'PHP'
<?php
return '/home/kyosserver/netnavi/app/bootstrap.php';
PHP

echo "Writing production env when absent..."
TMP_ENV=$(mktemp)
cat > "$TMP_ENV" <<'PHP'
<?php

return [
    'NETNAVI_ENV' => 'production',
    'OPENROUTER_API_KEY' => '',
    'OPENROUTER_BASE_URL' => 'https://openrouter.ai/api/v1',
    'OPENROUTER_REFERER' => 'https://kyosserver.sakura.ne.jp/netnavi/',
    'OPENROUTER_APP_NAME' => 'NETNAVI',
    'NETNAVI_ALLOW_WEB_SETUP' => 'false',
    'NETNAVI_SESSION_SECURE_COOKIE' => 'true',
    'NETNAVI_PUBLIC_PATH' => '/home/kyosserver/www/netnavi',
];
PHP
$SSH_CMD "$SSH_USER@$SSH_HOST" "if [ ! -f '$REMOTE_APP/config/env.php' ]; then cat > '$REMOTE_APP/config/env.php'; fi" < "$TMP_ENV"
rm -f "$TMP_ENV"

echo "Running migrations..."
$SSH_CMD "$SSH_USER@$SSH_HOST" "php '$REMOTE_APP/bin/netnavi.php' migrate"

echo "Recording deployed commit..."
COMMIT_HASH=$(cd /mnt/c/xampp/htdocs/netnavi && git rev-parse HEAD 2>/dev/null || echo "")
if [ -n "$COMMIT_HASH" ]; then
  $SSH_CMD "$SSH_USER@$SSH_HOST" "echo '$COMMIT_HASH' > '$REMOTE_APP/storage/deployed-commit.txt'"
fi

echo "Upload finished."
echo "App: $REMOTE_APP"
echo "Public: $REMOTE_PUBLIC"
