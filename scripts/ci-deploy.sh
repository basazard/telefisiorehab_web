#!/usr/bin/env bash
# scripts/ci-deploy.sh: run by GitHub Actions (.github/workflows/deploy.yml) to send a release to the server.
#
#   bash scripts/ci-deploy.sh <staging|production> <commit> <release.tar.gz>
#
# Needs the secrets as environment variables: DEPLOY_SSH_KEY (private key), DEPLOY_KNOWN_HOSTS (the server's host key
# line), DEPLOY_HOST, DEPLOY_PORT, DEPLOY_USER. The key only works for scripts/ci-deploy-gate.sh on the server, which
# saves the archive and runs scripts/deploy.sh. Never prints a secret; the key file is private and removed at the end.
set -euo pipefail

ENVIRONMENT="${1:-}"
COMMIT="${2:-}"
ARCHIVE="${3:-}"

fail() { echo "ERROR: $1" >&2; exit 1; }

case "$ENVIRONMENT" in staging|production) ;; *) fail "usage: ci-deploy.sh <staging|production> <commit> <archive>" ;; esac
[[ "$COMMIT" =~ ^[0-9a-f]{40}$ ]] || fail "the commit must be a full 40-character hash"
[ -s "$ARCHIVE" ] || fail "archive '$ARCHIVE' not found or empty"
for name in DEPLOY_SSH_KEY DEPLOY_KNOWN_HOSTS DEPLOY_HOST DEPLOY_PORT DEPLOY_USER; do
    [ -n "${!name:-}" ] || fail "the secret $name is not set (repository settings, Secrets and variables, Actions)"
done

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
umask 077
printf '%s\n' "$DEPLOY_SSH_KEY" > "$WORK/key"
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$WORK/known_hosts"

echo "Deploying ${COMMIT:0:7} to $ENVIRONMENT ..."
ssh -i "$WORK/key" -p "$DEPLOY_PORT" \
    -o BatchMode=yes -o IdentitiesOnly=yes \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$WORK/known_hosts" \
    -o ServerAliveInterval=30 \
    "$DEPLOY_USER@$DEPLOY_HOST" "deploy $ENVIRONMENT $COMMIT" < "$ARCHIVE"
