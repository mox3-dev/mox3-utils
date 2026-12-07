-- Local side: data and database-level settings that are clearly not production's.
BEGIN;

REVOKE ALL ON DATABASE :"DBNAME" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"DBNAME" TO app_rw, app_ro;
GRANT TEMPORARY ON DATABASE :"DBNAME" TO app_rw;
ALTER DATABASE :"DBNAME" SET search_path = app, "Mixed Case", public;
ALTER DATABASE :"DBNAME" SET statement_timeout = '45s';
ALTER ROLE app_ro IN DATABASE :"DBNAME" SET work_mem = '5MB';

CREATE SCHEMA sales AUTHORIZATION app_owner;

SET LOCAL ROLE app_owner;

CREATE TABLE public.local_canary (id serial PRIMARY KEY, note text NOT NULL);
INSERT INTO public.local_canary (note) VALUES ('local data, not production');
CREATE TABLE sales.orders (id bigint PRIMARY KEY, note text);
INSERT INTO sales.orders VALUES (1, 'local order');

COMMIT;
