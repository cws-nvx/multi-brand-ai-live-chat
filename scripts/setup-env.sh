#!/usr/bin/env sh
# Creates the root .env from .env.example and fills two local secrets with
# fresh random values (APP_KEY, DB_PASSWORD). macOS / Linux / Git Bash.
#
# Safety: if .env already exists, the script stops and changes nothing.
# Usage:  sh scripts/setup-env.sh
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
EXAMPLE="$ROOT/.env.example"
TARGET="$ROOT/.env"

if [ -e "$TARGET" ]; then
  echo ".env already exists - nothing changed. Delete it yourself first if you really want a fresh one."
  exit 1
fi
if [ ! -f "$EXAMPLE" ]; then
  echo ".env.example not found."
  exit 1
fi

APP_KEY="base64:$(openssl rand -base64 32)"
DB_PASSWORD="$(openssl rand -hex 24)"

# Build the file line by line (no sed -i differences between macOS and Linux).
while IFS= read -r line || [ -n "$line" ]; do
  case "$line" in
    APP_KEY=*)     printf 'APP_KEY=%s\n' "$APP_KEY" ;;
    DB_PASSWORD=*) printf 'DB_PASSWORD=%s\n' "$DB_PASSWORD" ;;
    *)             printf '%s\n' "$line" ;;
  esac
done < "$EXAMPLE" | tr -d '\r' > "$TARGET"

echo "Created .env with a new APP_KEY and DB_PASSWORD."
echo "Values were not printed. Pusher and DeepSeek keys stay empty until you add them (README, 'Keys')."
