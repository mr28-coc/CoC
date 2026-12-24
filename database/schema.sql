-- CoC Session Web: 追加用スキーマ
-- 既存プロジェクトを流用するため、既存テーブルの削除・変更は行いません。
-- Supabase SQL Editorで実行してください。

create extension if not exists pgcrypto;

create table if not exists public.coc_users (
  id uuid primary key default gen_random_uuid(),
  login_id text unique not null,
  display_name text not null,
  password_hash text not null,
  role text not null default 'user' check (role in ('admin','user')),
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.coc_rooms (
  id uuid primary key default gen_random_uuid(),
  room_name text not null,
  join_code text unique not null,
  ruleset smallint not null check (ruleset in (6,7)),
  owner_user_id uuid not null references public.coc_users(id),
  gm_user_id uuid not null references public.coc_users(id),
  max_members smallint not null default 10 check (max_members between 2 and 10),
  is_locked boolean not null default false,
  status text not null default 'active' check (status in ('active','ended','deleted')),
  retention_choice text check (retention_choice in ('keep','delete')),
  created_at timestamptz not null default now(),
  ended_at timestamptz
);

create table if not exists public.coc_room_members (
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  user_id uuid not null references public.coc_users(id) on delete cascade,
  room_role text not null default 'pl' check (room_role in ('gm','pl')),
  joined_at timestamptz not null default now(),
  primary key (room_id,user_id)
);

create table if not exists public.coc_characters (
  id uuid primary key default gen_random_uuid(),
  owner_user_id uuid not null references public.coc_users(id),
  name text not null,
  ruleset smallint not null check (ruleset in (6,7)),
  visibility text not null default 'private' check (visibility in ('private','room','gm')),
  sheet jsonb not null default '{}'::jsonb,
  chat_palette text not null default '',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.coc_room_characters (
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  character_id uuid not null references public.coc_characters(id) on delete cascade,
  owner_user_id uuid not null references public.coc_users(id),
  current_hp numeric,
  current_mp numeric,
  current_san numeric,
  updated_at timestamptz not null default now(),
  primary key (room_id,character_id)
);

create table if not exists public.coc_messages (
  id bigint generated always as identity primary key,
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  sender_user_id uuid not null references public.coc_users(id),
  character_name text,
  channel_type text not null default 'public'
    check (channel_type in ('public','gm','secret')),
  recipient_user_ids uuid[] not null default '{}',
  message_type text not null default 'text'
    check (message_type in ('text','dice','system','image')),
  body text not null default '',
  attachment_path text,
  created_at timestamptz not null default now()
);

create table if not exists public.coc_notes (
  id uuid primary key default gen_random_uuid(),
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  owner_user_id uuid not null references public.coc_users(id),
  visibility text not null default 'private'
    check (visibility in ('private','gm','recipients')),
  recipient_user_ids uuid[] not null default '{}',
  title text not null default '',
  body text not null default '',
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.coc_log_events (
  id bigint generated always as identity primary key,
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  actor_user_id uuid references public.coc_users(id),
  event_type text not null,
  visibility text not null default 'public'
    check (visibility in ('public','gm','secret')),
  recipient_user_ids uuid[] not null default '{}',
  event_data jsonb not null default '{}'::jsonb,
  created_at timestamptz not null default now()
);

create table if not exists public.coc_uploads (
  id uuid primary key default gen_random_uuid(),
  room_id uuid not null references public.coc_rooms(id) on delete cascade,
  uploader_user_id uuid not null references public.coc_users(id),
  storage_path text not null unique,
  original_name text not null,
  mime_type text not null,
  size_bytes bigint not null,
  created_at timestamptz not null default now()
);

create table if not exists public.coc_audit_logs (
  id bigint generated always as identity primary key,
  actor_user_id uuid references public.coc_users(id),
  action text not null,
  target_type text,
  target_id text,
  detail jsonb not null default '{}'::jsonb,
  created_at timestamptz not null default now()
);

create table if not exists public.coc_app_state (
  key text primary key,
  value jsonb not null default '{}'::jsonb,
  updated_at timestamptz not null default now()
);

create index if not exists coc_messages_room_created_idx on public.coc_messages(room_id, created_at);
create index if not exists coc_log_events_room_created_idx on public.coc_log_events(room_id, created_at);
create index if not exists coc_rooms_gm_idx on public.coc_rooms(gm_user_id);
create index if not exists coc_characters_owner_idx on public.coc_characters(owner_user_id);

-- 本アプリはPHPサーバーからservice_role keyでアクセスし、
-- 全APIで本人・ルーム参加者・GM・秘匿宛先を検証します。
-- anon/authenticatedロールへ直接テーブルアクセスを許可しないでください。
alter table public.coc_users enable row level security;
alter table public.coc_rooms enable row level security;
alter table public.coc_room_members enable row level security;
alter table public.coc_characters enable row level security;
alter table public.coc_room_characters enable row level security;
alter table public.coc_messages enable row level security;
alter table public.coc_notes enable row level security;
alter table public.coc_log_events enable row level security;
alter table public.coc_uploads enable row level security;
alter table public.coc_audit_logs enable row level security;
alter table public.coc_app_state enable row level security;

-- service_roleはRLSをバイパスします。service_role keyはPHPサーバーだけに保管します。
