-- Runs once, the first time the database volume is created.
-- A separate database for automated tests, so tests can wipe and rebuild
-- their tables without ever touching the development data.
CREATE DATABASE chat_testing;
