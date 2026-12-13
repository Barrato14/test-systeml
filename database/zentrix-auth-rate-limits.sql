-- Zentrix Phase 2: distributed authentication rate limiting.
-- Apply manually in Supabase SQL Editor only after reviewing this migration.
-- Application code calls this function using the server-only service-role key.

create table if not exists public.zentrix_auth_rate_limits (
    scope text not null,
    key_hash text not null,
    window_started_at timestamptz not null default clock_timestamp(),
    attempts integer not null default 0 check (attempts >= 0),
    primary key (scope, key_hash)
);

alter table public.zentrix_auth_rate_limits enable row level security;
revoke all on table public.zentrix_auth_rate_limits from public, anon, authenticated;

create or replace function public.zentrix_consume_rate_limit(
    p_scope text,
    p_key_hash text,
    p_limit integer,
    p_window_seconds integer
)
returns boolean
language plpgsql
security definer
set search_path = pg_catalog, public
as $$
declare
    v_attempts integer;
    v_now timestamptz := clock_timestamp();
begin
    if p_scope is null or length(p_scope) > 80
       or p_key_hash is null or length(p_key_hash) <> 64
       or p_limit < 1 or p_limit > 1000
       or p_window_seconds < 1 or p_window_seconds > 86400 then
        raise exception 'Invalid rate-limit parameters';
    end if;

    insert into public.zentrix_auth_rate_limits as current_limit
        (scope, key_hash, window_started_at, attempts)
    values
        (p_scope, p_key_hash, v_now, 1)
    on conflict (scope, key_hash) do update
        set window_started_at = case
                when current_limit.window_started_at <= v_now - make_interval(secs => p_window_seconds)
                then v_now else current_limit.window_started_at end,
            attempts = case
                when current_limit.window_started_at <= v_now - make_interval(secs => p_window_seconds)
                then 1 else current_limit.attempts + 1 end
    returning attempts into v_attempts;

    -- Bound storage growth from arbitrary email addresses and network keys.
    delete from public.zentrix_auth_rate_limits
    where window_started_at < v_now - interval '1 day';

    return v_attempts <= p_limit;
end;
$$;

revoke all on function public.zentrix_consume_rate_limit(text, text, integer, integer) from public, anon, authenticated;
grant execute on function public.zentrix_consume_rate_limit(text, text, integer, integer) to service_role;

create index if not exists zentrix_auth_rate_limits_window_idx
    on public.zentrix_auth_rate_limits (window_started_at);

comment on table public.zentrix_auth_rate_limits is
    'Stores HMAC-hashed account/network rate-limit keys; no raw emails or IP addresses are stored.';
