#!/bin/sh
# Runs once, the first time the database volume is created.
#
# WHY: PostgreSQL superusers ignore Row-Level Security. The Docker image makes
# its first user ($POSTGRES_USER = "postgres") a superuser, so the app must NOT
# use it. This script creates the app's own login role:
#   - NOSUPERUSER, NOBYPASSRLS  -> Row-Level Security applies to it
#   - owns the dev and test databases -> it can create its own tables
# Then it replaces the superuser's password with a random one nobody knows.
# The superuser stays reachable only from inside the container
# (docker compose exec postgres psql -U postgres), never over the network.
set -eu

: "${APP_DB_USER:?APP_DB_USER is required}"
: "${APP_DB_PASSWORD:?APP_DB_PASSWORD is required}"
: "${APP_DB_NAME:?APP_DB_NAME is required}"

ADMIN_RANDOM_PASSWORD="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
  -v app_user="$APP_DB_USER" \
  -v app_password="$APP_DB_PASSWORD" \
  -v app_db="$APP_DB_NAME" \
  -v admin_user="$POSTGRES_USER" \
  -v admin_password="$ADMIN_RANDOM_PASSWORD" <<'SQL'
CREATE ROLE :"app_user" LOGIN PASSWORD :'app_password'
  NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE NOREPLICATION;
CREATE DATABASE :"app_db" OWNER :"app_user";
CREATE DATABASE chat_testing OWNER :"app_user";
ALTER ROLE :"admin_user" PASSWORD :'admin_password';
SQL

echo "init: created app role, databases '$APP_DB_NAME' and 'chat_testing'; superuser password randomised."
