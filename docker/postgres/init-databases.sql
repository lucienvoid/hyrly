-- Create dedicated database for automated PHPUnit tests so tests run on real PostgreSQL
-- without touching the development database.
SELECT 'CREATE DATABASE hyrly_testing OWNER ' || quote_ident(current_user)
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'hyrly_testing')\gexec
