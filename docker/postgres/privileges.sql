-- The privileges in the database of a service, for psql in that database with the variable service: only its owner, app
-- and system roles connect, and app and system get row access to what the owner creates. Run as the owner, by init.sh in
-- development and by the migration jobs of the chart; it takes back every other privilege and is idempotent.
\set owner :service '_owner'
\set app :service '_app'
\set system :service '_system'

SELECT DISTINCT format('REVOKE ALL ON DATABASE %I FROM %s CASCADE', datname,
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_database, aclexplode(datacl) AS acl
WHERE datname = current_database() AND acl.grantee <> datdba
\gexec
REVOKE ALL ON DATABASE :"DBNAME" FROM PUBLIC CASCADE;
GRANT ALL ON DATABASE :"DBNAME" TO :"owner";
GRANT CONNECT ON DATABASE :"DBNAME" TO :"app", :"system";

SELECT DISTINCT format('REVOKE ALL ON SCHEMA public FROM %s CASCADE',
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_namespace, aclexplode(nspacl) AS acl
WHERE nspname = 'public' AND acl.grantee <> nspowner
\gexec
REVOKE ALL ON SCHEMA public FROM PUBLIC CASCADE;
GRANT USAGE ON SCHEMA public TO :"app", :"system";

SELECT DISTINCT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I%s REVOKE ALL ON %s FROM %s CASCADE',
    :'owner',
    CASE defaclnamespace WHEN 0 THEN '' ELSE ' IN SCHEMA ' || quote_ident(nspname) END,
    CASE defaclobjtype
        WHEN 'r' THEN 'TABLES' WHEN 'S' THEN 'SEQUENCES' WHEN 'f' THEN 'FUNCTIONS'
        WHEN 'T' THEN 'TYPES' WHEN 'n' THEN 'SCHEMAS' WHEN 'L' THEN 'LARGE OBJECTS'
    END,
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_default_acl
LEFT JOIN pg_namespace ON pg_namespace.oid = defaclnamespace
CROSS JOIN LATERAL aclexplode(defaclacl) AS acl
WHERE defaclrole = :'owner'::regrole AND acl.grantee <> defaclrole
\gexec
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
