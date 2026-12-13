-- Zentrix: restrict default privileges for future objects in the public schema.
--
-- This migration changes DEFAULT privileges only. It does not alter existing
-- tables, rows, RLS policies, functions, sequences, or grants in other schemas.
--
-- Zentrix accesses Supabase through its server-side PHP service role. If a future
-- public RPC is intentionally exposed to anon/authenticated, grant EXECUTE on
-- that specific function explicitly after reviewing its authorization logic.

ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE ALL ON TABLES FROM anon, authenticated;

ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM anon, authenticated;

ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    REVOKE EXECUTE ON FUNCTIONS FROM anon, authenticated;

ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin IN SCHEMA public
    REVOKE ALL ON TABLES FROM anon, authenticated;

ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM anon, authenticated;

ALTER DEFAULT PRIVILEGES FOR ROLE supabase_admin IN SCHEMA public
    REVOKE EXECUTE ON FUNCTIONS FROM anon, authenticated;

-- Verification: after applying, this query should return no rows for anon or
-- authenticated on public objects owned by postgres or supabase_admin.
SELECT
    pg_get_userbyid(d.defaclrole) AS object_owner,
    n.nspname AS schema_name,
    CASE d.defaclobjtype
        WHEN 'r' THEN 'tables'
        WHEN 'S' THEN 'sequences'
        WHEN 'f' THEN 'functions'
        ELSE d.defaclobjtype::text
    END AS object_type,
    COALESCE(gr.rolname, 'PUBLIC') AS grantee,
    a.privilege_type
FROM pg_default_acl AS d
JOIN pg_namespace AS n
    ON n.oid = d.defaclnamespace
CROSS JOIN LATERAL aclexplode(d.defaclacl) AS a
LEFT JOIN pg_roles AS gr
    ON gr.oid = a.grantee
WHERE n.nspname = 'public'
  AND pg_get_userbyid(d.defaclrole) IN ('postgres', 'supabase_admin')
  AND gr.rolname IN ('anon', 'authenticated')
ORDER BY object_owner, object_type, grantee, a.privilege_type;
