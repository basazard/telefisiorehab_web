#!/usr/bin/env bash
# scripts/ci-deploy-gate.sh: the ONLY thing the GitHub Actions deploy key may run on the server (CI/CD).
#
# Installed once as ~/bin/ci-deploy-gate.sh and forced on the deploy key in ~/.ssh/authorized_keys:
#   command="bash /home/<user>/bin/ci-deploy-gate.sh",no-pty,no-port-forwarding,no-agent-forwarding,no-X11-forwarding ssh-ed25519 AAAA... github-actions-deploy
# so every login with that key runs this script, whatever command was asked for.
#
# It accepts exactly one command (in SSH_ORIGINAL_COMMAND):   deploy <staging|production> <40-character commit>
# reads the release archive from standard input, checks that it was built from that commit, saves it in the app folder
# of that environment and runs scripts/deploy.sh there (which does all the other checks). Anything else is refused.
# The app folders come from ~/.config/telefisiorehab-deploy.conf (never from GitHub):
#   STAGING_DIR=/home/<user>/...
#   PRODUCTION_DIR=/home/<user>/...
set -euo pipefail

CONFIG="${CI_DEPLOY_GATE_CONFIG:-$HOME/.config/telefisiorehab-deploy.conf}"
MAX_BYTES=$((300 * 1024 * 1024))       # a release is about 20 MB; refuse anything absurd

refuse() { echo "REFUSED: $1" >&2; exit 2; }

COMMAND="${SSH_ORIGINAL_COMMAND:-}"
if [[ ! "$COMMAND" =~ ^deploy\ (staging|production)\ ([0-9a-f]{40})$ ]]; then
    refuse "only 'deploy <staging|production> <commit>' is allowed"
fi
ENVIRONMENT="${BASH_REMATCH[1]}"
COMMIT="${BASH_REMATCH[2]}"

[ -f "$CONFIG" ] || refuse "missing $CONFIG"
# read KEY=value lines only; the file is never executed
conf() { sed -n "s/^$1=//p" "$CONFIG" | tail -n 1 | sed -e 's/^["'\'']//' -e 's/["'\'']$//'; }
case "$ENVIRONMENT" in
    staging)    APP_DIR="$(conf STAGING_DIR)" ;;
    production) APP_DIR="$(conf PRODUCTION_DIR)" ;;
esac
[ -n "$APP_DIR" ] && [ -f "$APP_DIR/scripts/deploy.sh" ] || refuse "no app folder configured for $ENVIRONMENT"

ARCHIVE="$APP_DIR/release-ci.tar.gz"
PARTIAL="$ARCHIVE.partial"
trap 'rm -f "$PARTIAL"' EXIT

head -c "$((MAX_BYTES + 1))" > "$PARTIAL"
SIZE="$(wc -c < "$PARTIAL" | tr -d ' ')"
[ "$SIZE" -gt 0 ] || refuse "no archive received"
[ "$SIZE" -le "$MAX_BYTES" ] || refuse "archive larger than $MAX_BYTES bytes"

BUILT="$(tar -xzf "$PARTIAL" -O RELEASE_COMMIT 2>/dev/null | tr -d '\r\n ' || true)"
[ "$BUILT" = "$COMMIT" ] || refuse "the archive was built from '${BUILT:0:7}', not ${COMMIT:0:7}"
mv "$PARTIAL" "$ARCHIVE"

mkdir -p "$APP_DIR/storage/logs"
printf '%s ci-deploy env=%s commit=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$ENVIRONMENT" "${COMMIT:0:7}" >> "$APP_DIR/storage/logs/deploy-ci.log"

cd "$APP_DIR"
exec bash scripts/deploy.sh "$ENVIRONMENT" release-ci.tar.gz
