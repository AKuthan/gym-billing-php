-- Runs once, when the postgres volume is first created.
-- The application database comes from POSTGRES_DB; this adds the one PHPUnit uses.
CREATE DATABASE gym_billing_test OWNER gym_billing;
