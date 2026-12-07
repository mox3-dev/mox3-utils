-- Loaded on both clusters. E2ETestCase sets the passwords.
CREATE ROLE app_owner LOGIN;
CREATE ROLE app_rw LOGIN;
CREATE ROLE app_ro LOGIN;
GRANT app_ro TO app_rw;
GRANT app_rw TO app_owner;
