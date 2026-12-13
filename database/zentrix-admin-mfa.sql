-- Zentrix administrator TOTP MFA
-- Run manually in Supabase SQL Editor after reviewing the matching application PR.
-- Application accesses these tables only with SUPABASE_SERVICE_ROLE_KEY.

CREATE TABLE IF NOT EXISTS public.zentrix_admin_mfa (
    profile_id uuid PRIMARY KEY REFERENCES public.profiles(id) ON DELETE CASCADE,
    secret_ciphertext text NOT NULL,
    is_enabled boolean NOT NULL DEFAULT false,
    last_used_step bigint NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS public.zentrix_admin_mfa_recovery (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    profile_id uuid NOT NULL REFERENCES public.profiles(id) ON DELETE CASCADE,
    code_hash char(64) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT zentrix_admin_mfa_recovery_profile_hash_unique UNIQUE (profile_id, code_hash)
);

CREATE INDEX IF NOT EXISTS zentrix_admin_mfa_recovery_profile_idx
    ON public.zentrix_admin_mfa_recovery (profile_id);

ALTER TABLE public.zentrix_admin_mfa ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.zentrix_admin_mfa_recovery ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON TABLE public.zentrix_admin_mfa FROM PUBLIC, anon, authenticated;
REVOKE ALL ON TABLE public.zentrix_admin_mfa_recovery FROM PUBLIC, anon, authenticated;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.zentrix_admin_mfa TO service_role;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public.zentrix_admin_mfa_recovery TO service_role;

-- The recovery table uses an identity sequence. Keep it unavailable to client roles.
REVOKE ALL ON SEQUENCE public.zentrix_admin_mfa_recovery_id_seq FROM PUBLIC, anon, authenticated;
GRANT USAGE, SELECT ON SEQUENCE public.zentrix_admin_mfa_recovery_id_seq TO service_role;

COMMENT ON TABLE public.zentrix_admin_mfa IS
    'Encrypted TOTP secrets for Zentrix administrator accounts; service-role access only.';
COMMENT ON TABLE public.zentrix_admin_mfa_recovery IS
    'Hashed, single-use recovery codes for Zentrix administrator MFA; service-role access only.';
