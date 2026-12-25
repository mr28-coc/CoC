interface Env {
  DB: D1Database;
  PHP_WORKER_SECRET: string;
}

interface AuthContext {
  user_id: string;
  is_gm: boolean;
  room_id: string;
  member_user_ids: string[];
}

interface RequestBody {
  action: string;
  auth: AuthContext;
  request_id: string;
  [key: string]: unknown;
}

interface ChatMessage {
  id: string;
  room_id: string;
  sender_user_id: string;
  character_name: string | null;
  channel_type: "public" | "gm" | "secret";
  recipient_user_ids: string[];
  message_type: "text" | "dice";
  body: string;
  attachment_path: null;
  created_at: string;
}

type RetentionChoice = "pending" | "keep" | "delete";
const MAX_BODY_LENGTH = 4000;
const MAX_TIMESTAMP_DIFF = 60_000;
const MAX_REQUEST_SIZE = 100_000;
const MAX_MESSAGES_PER_REQUEST = 5000;
const MAX_ROOM_MEMBERS = 10;

function jsonResponse(data: unknown, status = 200): Response {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      "Content-Type": "application/json; charset=utf-8",
      "Cache-Control": "no-store",
      "X-Content-Type-Options": "nosniff",
    },
  });
}
function errorResponse(message: string, status: number): Response {
  return jsonResponse({ error: message }, status);
}
function isString(value: unknown): value is string {
  return typeof value === "string";
}
function isUuid(value: unknown): value is string {
  return typeof value === "string" && /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value);
}
function validateAuth(auth: unknown): auth is AuthContext {
  if (!auth || typeof auth !== "object") return false;
  const value = auth as Record<string, unknown>;
  if (!isUuid(value.user_id) || !isUuid(value.room_id) || typeof value.is_gm !== "boolean") return false;
  if (!Array.isArray(value.member_user_ids) || value.member_user_ids.length < 1 || value.member_user_ids.length > MAX_ROOM_MEMBERS) return false;
  if (!value.member_user_ids.every(isUuid)) return false;
  if (new Set(value.member_user_ids).size !== value.member_user_ids.length) return false;
  return value.member_user_ids.includes(value.user_id);
}
function canReadMessage(message: ChatMessage, auth: AuthContext): boolean {
  if (message.channel_type === "public") return true;
  if (message.channel_type === "gm") return auth.is_gm;
  if (message.channel_type === "secret") {
    // GMでも宛先に含まれていない秘匿ログは閲覧できない。
    return message.sender_user_id === auth.user_id || message.recipient_user_ids.includes(auth.user_id);
  }
  return false;
}
function parseMessage(row: Record<string, unknown>): ChatMessage {
  let recipients: string[] = [];
  try {
    const parsed = JSON.parse(String(row.recipient_user_ids || "[]"));
    if (Array.isArray(parsed)) recipients = parsed.filter(isUuid);
  } catch { recipients = []; }
  return {
    id: String(row.id),
    room_id: String(row.room_id),
    sender_user_id: String(row.sender_user_id),
    character_name: row.character_name ? String(row.character_name) : null,
    channel_type: row.channel_type === "gm" || row.channel_type === "secret" ? row.channel_type : "public",
    recipient_user_ids: recipients,
    message_type: row.message_type === "dice" ? "dice" : "text",
    body: String(row.body || ""),
    attachment_path: null,
    created_at: String(row.created_at),
  };
}
async function verifySignature(request: Request, bodyText: string, secret: string): Promise<boolean> {
  const timestamp = request.headers.get("X-Coc-Timestamp") || "";
  const signature = request.headers.get("X-Coc-Signature") || "";
  if (!/^\d{13}$/.test(timestamp) || !/^[0-9a-f]{64}$/i.test(signature)) return false;
  const requestTime = Number(timestamp);
  if (!Number.isSafeInteger(requestTime) || Math.abs(Date.now() - requestTime) > MAX_TIMESTAMP_DIFF) return false;
  const url = new URL(request.url);
  const signedText = [timestamp, request.method.toUpperCase(), url.pathname + url.search, bodyText].join("\n");
  const encoder = new TextEncoder();
  const key = await crypto.subtle.importKey("raw", encoder.encode(secret), { name: "HMAC", hash: "SHA-256" }, false, ["sign"]);
  const mac = new Uint8Array(await crypto.subtle.sign("HMAC", key, encoder.encode(signedText)));
  const received = new Uint8Array(signature.match(/.{2}/g)!.map(v => parseInt(v, 16)));
  if (mac.length !== received.length) return false;
  let difference = 0;
  for (let i = 0; i < mac.length; i++) difference |= mac[i] ^ received[i];
  return difference === 0;
}
async function consumeRequestId(db: D1Database, requestId: string): Promise<boolean> {
  if (!isUuid(requestId)) return false;
  const now = new Date().toISOString();
  try {
    await db.prepare("INSERT INTO coc_worker_requests (request_id, created_at) VALUES (?, ?)").bind(requestId, now).run();
    // 古いnonceを定期的に掃除する。現在の署名窓より十分長い期間を保持。
    await db.prepare("DELETE FROM coc_worker_requests WHERE created_at < datetime('now', '-1 day')").run();
    return true;
  } catch {
    return false;
  }
}
async function getRetention(db: D1Database, roomId: string): Promise<RetentionChoice | null> {
  const row = await db.prepare("SELECT retention_choice FROM coc_chat_retention WHERE room_id = ?").bind(roomId).first<{ retention_choice: string }>();
  if (!row) return null;
  return row.retention_choice === "pending" || row.retention_choice === "keep" || row.retention_choice === "delete" ? row.retention_choice : null;
}
async function handleListMessages(env: Env, auth: AuthContext): Promise<Response> {
  const result = await env.DB.prepare("SELECT * FROM coc_chat_messages WHERE room_id = ? ORDER BY created_at ASC, id ASC LIMIT ?")
    .bind(auth.room_id, MAX_MESSAGES_PER_REQUEST).all();
  const messages = (result.results || []).map(row => parseMessage(row as Record<string, unknown>)).filter(message => canReadMessage(message, auth));
  return jsonResponse({ messages, retention_choice: await getRetention(env.DB, auth.room_id) });
}
async function handleSendMessage(env: Env, auth: AuthContext, input: RequestBody): Promise<Response> {
  const channel = input.channel_type;
  if (channel !== "public" && channel !== "gm" && channel !== "secret") return errorResponse("チャンネルが不正です。", 400);
  if (channel === "gm" && !auth.is_gm) return errorResponse("GM専用チャンネルです。", 403);
  const messageType = input.message_type === undefined ? "text" : input.message_type;
  if (messageType !== "text" && messageType !== "dice") return errorResponse("現在、このメッセージ形式には対応していません。", 400);
  if (!isString(input.body)) return errorResponse("メッセージ内容が不正です。", 400);
  const body = input.body.trim();
  if (!body || body.length > MAX_BODY_LENGTH) return errorResponse("メッセージの文字数が不正です。", 400);
  const recipients: string[] = [];
  if (channel === "secret") {
    if (!Array.isArray(input.recipient_user_ids) || input.recipient_user_ids.length < 1 || input.recipient_user_ids.length > MAX_ROOM_MEMBERS || !input.recipient_user_ids.every(isUuid)) return errorResponse("秘匿先の指定が不正です。", 400);
    const requested = input.recipient_user_ids as string[];
    if (new Set(requested).size !== requested.length) return errorResponse("秘匿先に重複があります。", 400);
    if (!requested.every(id => auth.member_user_ids.includes(id))) return errorResponse("ルーム参加者以外は指定できません。", 403);
    recipients.push(...requested);
    if (!recipients.includes(auth.user_id)) recipients.push(auth.user_id);
  }
  const id = crypto.randomUUID();
  const createdAt = new Date().toISOString();
  const characterName = isString(input.character_name) ? input.character_name.trim().slice(0, 80) : null;
  // セッション終了と送信の競合を防ぐため、active状態（retention行なし）の時だけ挿入する。
  const result = await env.DB.prepare(`INSERT INTO coc_chat_messages
    (id, room_id, sender_user_id, character_name, channel_type, recipient_user_ids, message_type, body, attachment_path, created_at)
    SELECT ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?
    WHERE NOT EXISTS (SELECT 1 FROM coc_chat_retention WHERE room_id = ?)`)
    .bind(id, auth.room_id, auth.user_id, characterName, channel, JSON.stringify(recipients), messageType, body, createdAt, auth.room_id).run();
  if ((result.meta?.changes || 0) !== 1) return errorResponse("セッションは終了済みです。新しいメッセージは送信できません。", 409);
  const message: ChatMessage = { id, room_id: auth.room_id, sender_user_id: auth.user_id, character_name: characterName, channel_type: channel, recipient_user_ids: recipients, message_type: messageType, body, attachment_path: null, created_at: createdAt };
  return jsonResponse({ ok: true, message }, 201);
}
async function handleEndSession(env: Env, auth: AuthContext): Promise<Response> {
  if (!auth.is_gm) return errorResponse("GM専用の操作です。", 403);
  const now = new Date().toISOString();
  const result = await env.DB.prepare("INSERT INTO coc_chat_retention (room_id, retention_choice, ended_at, updated_at) VALUES (?, 'pending', ?, ?) ON CONFLICT(room_id) DO NOTHING")
    .bind(auth.room_id, now, now).run();
  if ((result.meta?.changes || 0) !== 1) return errorResponse("このセッションは既に終了処理されています。", 409);
  return jsonResponse({ ok: true, retention_choice: "pending", ended_at: now });
}
async function handleSetRetention(env: Env, auth: AuthContext, input: RequestBody): Promise<Response> {
  if (!auth.is_gm) return errorResponse("GM専用の操作です。", 403);
  if (input.retention_choice !== "keep" && input.retention_choice !== "delete") return errorResponse("保存方法が不正です。", 400);
  const choice = input.retention_choice as "keep" | "delete";
  const now = new Date().toISOString();
  if (choice === "keep") {
    const result = await env.DB.prepare("UPDATE coc_chat_retention SET retention_choice='keep', updated_at=? WHERE room_id=? AND retention_choice='pending'").bind(now, auth.room_id).run();
    if ((result.meta?.changes || 0) !== 1) return errorResponse("ログの保存・削除を選択できる状態ではありません。", 409);
  } else {
    const results = await env.DB.batch([
      env.DB.prepare("UPDATE coc_chat_retention SET retention_choice='delete', updated_at=? WHERE room_id=? AND retention_choice='pending'").bind(now, auth.room_id),
      env.DB.prepare("DELETE FROM coc_chat_messages WHERE room_id=? AND EXISTS (SELECT 1 FROM coc_chat_retention WHERE room_id=? AND retention_choice='delete' AND updated_at=?)").bind(auth.room_id, auth.room_id, now),
    ]);
    if (!results[0] || (results[0].meta?.changes || 0) !== 1) return errorResponse("ログの保存・削除を選択できる状態ではありません。", 409);
  }
  return jsonResponse({ ok: true, retention_choice: choice });
}
async function handleExport(env: Env, auth: AuthContext): Promise<Response> {
  if (!auth.is_gm) return errorResponse("ログの出力はGM専用です。", 403);
  if (await getRetention(env.DB, auth.room_id) !== "keep") return errorResponse("保存が確定したログのみ出力できます。", 409);
  const result = await env.DB.prepare("SELECT * FROM coc_chat_messages WHERE room_id=? ORDER BY created_at ASC, id ASC LIMIT ?").bind(auth.room_id, MAX_MESSAGES_PER_REQUEST).all();
  const messages = (result.results || []).map(row => parseMessage(row as Record<string, unknown>)).filter(message => canReadMessage(message, auth));
  const lines = messages.map(message => `[${message.created_at}] [${message.channel_type}] [${message.message_type}] ${message.character_name || message.sender_user_id}: ${message.body}`);
  return new Response(lines.join("\n"), { headers: { "Content-Type": "text/plain; charset=utf-8", "Content-Disposition": 'attachment; filename="coc-session-log.txt"', "Cache-Control": "no-store", "X-Content-Type-Options": "nosniff" } });
}
async function handleDeleteSavedLog(env: Env, auth: AuthContext): Promise<Response> {
  if (!auth.is_gm) return errorResponse("GM専用の操作です。", 403);
  const now = new Date().toISOString();
  const results = await env.DB.batch([
    env.DB.prepare("DELETE FROM coc_chat_messages WHERE room_id=? AND EXISTS (SELECT 1 FROM coc_chat_retention WHERE room_id=? AND retention_choice='keep')").bind(auth.room_id, auth.room_id),
    env.DB.prepare("UPDATE coc_chat_retention SET retention_choice='delete', updated_at=? WHERE room_id=? AND retention_choice='keep'").bind(now, auth.room_id),
  ]);
  if (!results[1] || (results[1].meta?.changes || 0) !== 1) return errorResponse("削除できる保存済みログがありません。", 409);
  return jsonResponse({ ok: true, retention_choice: "delete" });
}
export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    if (request.method !== "POST") return errorResponse("POSTのみ対応しています。", 405);
    if (!env.PHP_WORKER_SECRET || env.PHP_WORKER_SECRET.length < 32) return errorResponse("Workerの秘密鍵設定が不正です。", 500);
    const bodyText = await request.text();
    if (new TextEncoder().encode(bodyText).length > MAX_REQUEST_SIZE) return errorResponse("リクエストが大きすぎます。", 413);
    let valid = false;
    try { valid = await verifySignature(request, bodyText, env.PHP_WORKER_SECRET); }
    catch (error) { console.error("Signature verification failed", error); return errorResponse("署名の検証に失敗しました。", 401); }
    if (!valid) return errorResponse("認証に失敗しました。", 401);
    let input: RequestBody;
    try { input = JSON.parse(bodyText) as RequestBody; }
    catch { return errorResponse("JSON形式が正しくありません。", 400); }
    if (!input || typeof input !== "object" || Array.isArray(input)) return errorResponse("リクエスト形式が不正です。", 400);
    if (!validateAuth(input.auth)) return errorResponse("認証情報が不正です。", 403);
    if (!isString(input.action) || !isString(input.request_id)) return errorResponse("操作またはリクエストIDが不正です。", 400);
    // PHPがSupabaseを照会して構築した認証情報であることをHMACで担保する。
    // ブラウザからauthを受け取り、そのまま署名してはならない。
    if (!await consumeRequestId(env.DB, input.request_id)) return errorResponse("リクエストが再利用されたか、IDが不正です。", 409);
    try {
      switch (input.action) {
        case "list": return await handleListMessages(env, input.auth);
        case "send": return await handleSendMessage(env, input.auth, input);
        case "end-session": return await handleEndSession(env, input.auth);
        case "set-retention": return await handleSetRetention(env, input.auth, input);
        case "export": return await handleExport(env, input.auth);
        case "delete-saved-log": return await handleDeleteSavedLog(env, input.auth);
        default: return errorResponse("未対応の操作です。", 404);
      }
    } catch (error) {
      console.error("D1 operation failed", error);
      return errorResponse("チャットデータベースの処理に失敗しました。", 500);
    }
  },
};
