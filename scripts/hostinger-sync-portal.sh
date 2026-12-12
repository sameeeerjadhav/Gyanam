#!/usr/bin/env bash
# Sync ONLY gyanamindia/ into portal.gyanamindia.com public_html.
# Never sync the monorepo root (that installs exam routing on the ops portal).
set -euo pipefail

REPO="${PORTAL_REPO:-$HOME/domains/portal.gyanamindia.com/public_html/portal}"
LIVE="${PORTAL_LIVE:-$HOME/domains/portal.gyanamindia.com/public_html}"
BRANCH="${PORTAL_BRANCH:-main}"
APP="$REPO/gyanamindia"

if [[ ! -d "$REPO/.git" ]]; then
  echo "ERROR: git repo not found at $REPO" >&2
  exit 1
fi
if [[ ! -d "$APP" ]]; then
  echo "ERROR: gyanamindia app not found at $APP" >&2
  exit 1
fi
if [[ ! -d "$LIVE" ]]; then
  echo "ERROR: live docroot not found at $LIVE" >&2
  exit 1
fi

cd "$REPO"
git fetch origin "$BRANCH"
git checkout "$BRANCH"
git pull --ff-only origin "$BRANCH"
COMMIT="$(git rev-parse --short HEAD)"
echo "repo=$COMMIT"

# Overlay app files into docroot; keep uploads + live secrets.
tar -C "$APP" \
  --exclude='.git' \
  --exclude='uploads' \
  --exclude='config/db.php' \
  --exclude='config/config.php' \
  --exclude='config/mail.php' \
  --exclude='config/razorpay.php' \
  --exclude='config/.schema_*' \
  --exclude='health_probe.php' \
  --exclude='health_probe2.php' \
  --exclude='health_db_only.php' \
  --exclude='*.zip' \
  -cf - . | tar -C "$LIVE" -xf -

# Remove diagnostic probes if an older sync left them on live.
rm -f "$LIVE/health_probe.php" "$LIVE/health_probe2.php" "$LIVE/health_db_only.php"

# Sanity checks — fail the deploy if ops portal files are missing or broken.
for f in index.php authenticate.php .htaccess includes/functions.php; do
  if [[ ! -f "$LIVE/$f" ]]; then
    echo "ERROR: missing $LIVE/$f after sync" >&2
    exit 1
  fi
done

if ! head -n 5 "$LIVE/index.php" | grep -q 'Gyanam Portal'; then
  echo "ERROR: live index.php does not look like the ops portal login" >&2
  exit 1
fi
if head -n 5 "$LIVE/.htaccess" | grep -qi 'exam.gyanamindia'; then
  echo "ERROR: live .htaccess looks like exam routing — aborting" >&2
  exit 1
fi
if command -v php >/dev/null 2>&1; then
  php -l "$LIVE/includes/functions.php" >/dev/null
  php -l "$LIVE/authenticate.php" >/dev/null
fi

echo "deploy_ok commit=$COMMIT live=$LIVE"
echo "$COMMIT" > "$LIVE/.deploy_commit"
date -u '+%Y-%m-%dT%H:%M:%SZ' > "$LIVE/.deploy_time"
