
-- ============================================================
-- CoC Session Web
-- Cloudflare D1 Chat Log Database
-- ============================================================
-- Supabaseとは独立したチャットログ専用データベースです。
--
-- 保存対象：
--   public : 通常チャット
--   gm     : GM専用チャット
--   secret : PL個別の秘匿チャット
--
-- 注意：
--   このSQLはCloudflare D1で実行します。
--   Supabase SQL Editorでは実行しないでください。
-- ============================================================

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------
-- チャットメッセージ
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS coc_chat_messages (
    id TEXT PRIMARY KEY,

    room_id TEXT NOT NULL,

    sender_user_id TEXT NOT NULL,

    character_name TEXT,

    channel_type TEXT NOT NULL DEFAULT 'public'
        CHECK (
            channel_type IN ('public', 'gm', 'secret')
        ),

    -- 秘匿チャットの参加者IDをJSON配列で保存
    -- 例: ["user-id-1", "user-id-2"]
    recipient_user_ids TEXT NOT NULL DEFAULT '[]'
        CHECK (json_valid(recipient_user_ids))
        CHECK (json_type(recipient_user_ids) = 'array'),

    message_type TEXT NOT NULL DEFAULT 'text'
        CHECK (
            message_type IN ('text', 'dice')
        ),

    body TEXT NOT NULL DEFAULT '',

    attachment_path TEXT,

    -- UTCのISO 8601形式
    created_at TEXT NOT NULL
);

-- ------------------------------------------------------------
-- ルーム単位のログ取得
-- ------------------------------------------------------------

CREATE INDEX IF NOT EXISTS
    coc_chat_messages_room_created_idx
ON coc_chat_messages (
    room_id,
    created_at,
    id
);

-- ------------------------------------------------------------
-- 送信者単位の検索
-- ------------------------------------------------------------

CREATE INDEX IF NOT EXISTS
    coc_chat_messages_sender_idx
ON coc_chat_messages (
    sender_user_id,
    created_at
);

-- ------------------------------------------------------------
-- チャンネル単位の検索
-- ------------------------------------------------------------

CREATE INDEX IF NOT EXISTS
    coc_chat_messages_channel_idx
ON coc_chat_messages (
    room_id,
    channel_type,
    created_at
);

-- ------------------------------------------------------------
-- 秘匿チャット検索用
-- ------------------------------------------------------------

CREATE INDEX IF NOT EXISTS
    coc_chat_messages_secret_idx
ON coc_chat_messages (
    room_id,
    channel_type,
    created_at
);

-- ------------------------------------------------------------
-- ログ管理状態
-- ------------------------------------------------------------
-- セッション終了後の保存・削除選択状態を記録します。
--
-- pending : GMの選択待ち
-- keep    : 保存
-- delete  : 削除
--
-- 最終的な権限・ルーム状態はSupabase側を正とします。
-- このテーブルはD1側のログ管理状態を補助します。
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS coc_chat_retention (
    room_id TEXT PRIMARY KEY,

    retention_choice TEXT NOT NULL DEFAULT 'pending'
        CHECK (
            retention_choice IN ('pending', 'keep', 'delete')
        ),

    ended_at TEXT,

    updated_at TEXT NOT NULL
);

-- ------------------------------------------------------------
-- D1側のスキーマバージョン
-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS coc_schema_version (
    version INTEGER PRIMARY KEY,
    applied_at TEXT NOT NULL
);

INSERT OR IGNORE INTO coc_schema_version (
    version,
    applied_at
)
VALUES (
    1,
    strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
);


-- PHPからの署名済みリクエストの再利用を防ぐnonce台帳
CREATE TABLE IF NOT EXISTS coc_worker_requests (
    request_id TEXT PRIMARY KEY,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS coc_worker_requests_created_idx
ON coc_worker_requests (created_at);
