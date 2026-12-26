#!/usr/bin/env bash
set -euo pipefail

SSH_KEY="$HOME/.ssh/oracle"
SSH_HOST="ubuntu@144.21.36.217"
FRONTEND_REMOTE="/var/www/app.fringelo.com/public_html/"
BACKEND_REMOTE="/var/www/api.fringelo.com/public_html/"

echo "==> Building frontend"
npm run build

echo "==> Deploying frontend to app.fringelo.com"
rsync -az --exclude '/index.html' -e "ssh -i $SSH_KEY" dist/ "$SSH_HOST:$FRONTEND_REMOTE"
rsync -az -e "ssh -i $SSH_KEY" dist/index.html "$SSH_HOST:$FRONTEND_REMOTE"

echo "==> Deploying backend to api.fringelo.com"
rsync -az -e "ssh -i $SSH_KEY" \
  --exclude 'mcp-server' \
  --exclude 'vendor' \
  --exclude '.git' \
  --exclude 'helpers/db_connection.php' \
  backend/ "$SSH_HOST:$BACKEND_REMOTE"

echo "==> Deploy complete"
