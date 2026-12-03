#!/bin/sh
# Runs once, the first time the database volume is created (after 01-...).
#
# P4-05 layer L3 - the "physical lock" for the assistant's tools:
# a separate database role, chat_agent, that cannot log in, cannot bypass
# Row-Level Security, and (via the migration
# 2026_12_04_100100_grant_agent_readonly_role) may only READ four tables:
# accounts, transactions, promotions, faqs. The app switches to this role
# (SET ROLE) only while a tool runs, so even a bug in our code could not make
# a tool read e-mails, messages, logins or the other brand, or change data.
#
# For an EXISTING database volume, run the same two statements once by hand.
set -eu

: "${APP_DB_USER:?APP_DB_USER is required}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres -v app_user="$APP_DB_USER" <<'SQL'
CREATE ROLE chat_agent NOLOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE NOREPLICATION;
GRANT chat_agent TO :"app_user";
SQL

echo "init: created read-only role chat_agent for the assistant's tools."
