
<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $secure,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    session_start();
}

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('設定ファイル config.php が見つかりません。docs/INSTALL.md を確認してください。');
}

$config = require $configPath;
date_default_timezone_set($config['timezone'] ?? 'Asia/Tokyo');

function json_out(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body_json(): array {
    $raw = file_get_contents('php://input');
    $v = json_decode($raw ?: '{}', true);
    return is_array($v) ? $v : [];
}

function supabase_request(string $method, string $path, ?array $payload=null, array $extraHeaders=[]): array {
    global $config;
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL拡張が必要です。');

    $base = rtrim($config['supabase_url'], '/');
    $url = $base . '/rest/v1/' . ltrim($path, '/');

    $headers = array_merge([
        'apikey: '.$config['supabase_secret_key'],
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    ]);

    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) throw new RuntimeException('Supabase通信エラー: '.$err);

    $data = json_decode($raw, true);
    if ($code < 200 || $code >= 300) {
        error_log('Supabase API error '.$code.': '.$raw);
        throw new RuntimeException('データベース処理に失敗しました。管理者に確認してください。');
    }

    return is_array($data) ? $data : [];
}

function select_rows(string $table, string $query): array {
    return supabase_request('GET', $table.'?'.$query);
}

function insert_row(string $table, array $data, bool $representation=true): array {
    return supabase_request('POST', $table, $data, ['Prefer: return=representation']);
}

function patch_rows(string $table, string $query, array $data): array {
    return supabase_request('PATCH', $table.'?'.$query, $data, ['Prefer: return=representation']);
}

function delete_rows(string $table, string $query): array {
    return supabase_request('DELETE', $table.'?'.$query);
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function require_login(): array {
    $u=current_user();
    if (!$u) json_out(['error'=>'ログインしてください。'],401);
    return $u;
}

function csrf_check(): void {
    $token=$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        json_out(['error'=>'セキュリティトークンが無効です。ページを再読み込みしてください。'],403);
    }
}

function is_member(string $roomId, string $userId): bool {
    return count(select_rows('coc_room_members','select=user_id&room_id=eq.'.rawurlencode($roomId).'&user_id=eq.'.rawurlencode($userId).'&limit=1'))>0;
}

function room_row(string $roomId): array {
    $r=select_rows('coc_rooms','select=*&id=eq.'.rawurlencode($roomId).'&limit=1');
    if (!$r) json_out(['error'=>'ルームが見つかりません。'],404);
    return $r[0];
}

function require_room_access(string $roomId, array $u): array {
    $r=room_row($roomId);
    if (($u['role']??'')!=='admin' && !is_member($roomId,$u['id'])) {
        json_out(['error'=>'このルームへのアクセス権がありません。'],403);
    }
    return $r;
}

function is_gm(array $room, array $u): bool {
    return ($room['gm_user_id']??'')===($u['id']??'') || ($u['role']??'')==='admin';
}

function audit(array $u, string $action, ?string $type=null, ?string $id=null, array $detail=[]): void {
    try {
        insert_row('coc_audit_logs',[
            'actor_user_id'=>$u['id']??null,
            'action'=>$action,
            'target_type'=>$type,
            'target_id'=>$id,
            'detail'=>$detail
        ]);
    } catch(Throwable $e) {
        error_log($e->getMessage());
    }
}

function safe_text($v, int $max=4000): string {
    $s=trim((string)$v);
    if (mb_strlen($s)>$max) throw new RuntimeException('入力文字数が上限を超えています。');
    return $s;
}

/**
 * Supabaseでルーム参加者とGM権限を毎回再確認し、署名してWorkerを呼び出す。
 * ブラウザから渡されたauth情報は一切使用しない。
 */
function worker_call(string $action, string $roomId, array $u, array $payload=[]): array {
    global $config;

    $workerUrl = trim((string)($config['worker_url'] ?? ''));
    $secret = (string)($config['worker_secret'] ?? '');
    $workerParts = parse_url($workerUrl);

    if ($workerUrl === '' || !filter_var($workerUrl, FILTER_VALIDATE_URL) || ($workerParts['scheme'] ?? '') !== 'https' || strlen($secret) < 32) {
        throw new RuntimeException('Cloudflare Workerの設定が未完了です。config.phpを確認してください。');
    }

    $room = room_row($roomId);
    $memberRows = select_rows('coc_room_members', 'select=user_id&room_id=eq.'.rawurlencode($roomId));
    $memberIds = array_values(array_unique(array_map(static fn($row) => (string)$row['user_id'], $memberRows)));

    if (count($memberIds) < 1 || count($memberIds) > 10 || !in_array((string)$u['id'], $memberIds, true)) {
        throw new RuntimeException('チャットルームの参加者情報を確認できません。');
    }

    $auth = [
        'user_id' => (string)$u['id'],
        'is_gm' => is_gm($room, $u),
        'room_id' => $roomId,
        'member_user_ids' => $memberIds,
    ];

    $body = array_merge($payload, [
        'action' => $action,
        'auth' => $auth,
        'request_id' => sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0,65535), random_int(0,65535), random_int(0,65535), random_int(0,4095), random_int(0,16383)|0x8000, random_int(0,65535), random_int(0,65535), random_int(0,65535)),
    ]);

    $bodyText = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $timestamp = (string)round(microtime(true) * 1000);
    $parts = parse_url($workerUrl);
    $path = ($parts['path'] ?? '/') ?: '/';
    $query = isset($parts['query']) ? '?'.$parts['query'] : '';
    $signedText = implode("\n", [$timestamp, 'POST', $path.$query, $bodyText]);
    $signature = hash_hmac('sha256', $signedText, $secret);

    $ch = curl_init($workerUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Coc-Timestamp: '.$timestamp,
            'X-Coc-Signature: '.$signature,
        ],
        CURLOPT_POSTFIELDS => $bodyText,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) throw new RuntimeException('Cloudflare Worker通信エラー: '.$error);

    $decoded = json_decode($response, true);
    if ($status < 200 || $status >= 300) {
        $message = is_array($decoded) && isset($decoded['error']) ? (string)$decoded['error'] : 'チャットログ処理に失敗しました。';
        throw new RuntimeException($message);
    }

    return [
        'status'=>$status,
        'body'=>$response,
        'json'=>is_array($decoded)?$decoded:null,
        'content_type'=>'application/json'
    ];
}

function api(): void {
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path=trim(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH),'/');
    $apiPos=strpos($path,'api/');

    if ($apiPos!==false) $path=substr($path,$apiPos+4);
    else return;

    $input=body_json();

    if ($method==='GET' && $path==='status') {
        json_out(['ok'=>true,'app'=>'CoC Session Web']);
    }

    if ($method==='POST' && $path==='gate') {
        $candidate=(string)($input['password']??'');
        $hash=$GLOBALS['config']['common_password_hash']??'';

        if (!$hash || !password_verify($candidate,$hash)) {
            json_out(['error'=>'共通パスワードが違います。'],403);
        }

        $_SESSION['gate']=true;
        $_SESSION['csrf']=bin2hex(random_bytes(32));
        json_out(['ok'=>true,'csrf'=>$_SESSION['csrf']]);
    }

    if ($method==='POST' && $path==='setup-admin') {
        if (!($_SESSION['gate']??false)) {
            json_out(['error'=>'先に共通パスワードを確認してください。'],403);
        }

        $existing=select_rows('coc_users','select=id&role=eq.admin&limit=1');
        if ($existing) json_out(['error'=>'管理者は既に作成されています。'],409);

        $login=safe_text($input['login_id']??'',60);
        $display=safe_text($input['display_name']??'管理者',60);
        $pw=(string)($input['password']??'');

        if (!preg_match('/^[A-Za-z0-9_.-]{4,60}$/',$login) || strlen($pw)<12) {
            json_out(['error'=>'IDは4文字以上、パスワードは12文字以上にしてください。'],400);
        }

        $row=insert_row('coc_users',[
            'login_id'=>$login,
            'display_name'=>$display,
            'password_hash'=>password_hash($pw,PASSWORD_DEFAULT),
            'role'=>'admin',
            'is_active'=>true
        ]);

        unset($row[0]['password_hash']);
        $_SESSION['user']=$row[0];
        $_SESSION['csrf']=bin2hex(random_bytes(32));

        json_out(['ok'=>true,'user'=>$_SESSION['user'],'csrf'=>$_SESSION['csrf']]);
    }

    if ($method==='POST' && $path==='login') {
        if (!($_SESSION['gate']??false)) {
            json_out(['error'=>'先に共通パスワードを入力してください。'],403);
        }

        $id=safe_text($input['login_id']??'',60);
        $rows=select_rows('coc_users','select=*&login_id=eq.'.rawurlencode($id).'&is_active=eq.true&limit=1');

        if (!$rows || !password_verify((string)($input['password']??''),$rows[0]['password_hash'])) {
            json_out(['error'=>'ログイン情報が正しくありません。'],403);
        }

        session_regenerate_id(true);
        unset($rows[0]['password_hash']);
        $_SESSION['user']=$rows[0];
        $_SESSION['csrf']=bin2hex(random_bytes(32));

        json_out(['ok'=>true,'user'=>$_SESSION['user'],'csrf'=>$_SESSION['csrf']]);
    }

    if ($method==='POST' && $path==='logout') {
        csrf_check();
        $_SESSION=[];
        session_destroy();
        json_out(['ok'=>true]);
    }

    if ($method==='GET' && $path==='me') {
        $admins=select_rows('coc_users','select=id&role=eq.admin&limit=1');
        json_out([
            'gate'=>(bool)($_SESSION['gate']??false),
            'user'=>current_user(),
            'csrf'=>$_SESSION['csrf']??null,
            'admin_exists'=>(bool)$admins
        ]);
    }

    $u=require_login();
    if ($method!=='GET') csrf_check();

    if ($method==='GET' && $path==='rooms') {
        $rows=select_rows('coc_room_members','select=room_id&user_id=eq.'.rawurlencode($u['id']));
        $ids=array_column($rows,'room_id');
        $rooms=$ids ? select_rows('coc_rooms','select=*&id=in.('.implode(',',$ids).')&status=neq.deleted&order=created_at.desc') : [];
        json_out(['rooms'=>$rooms]);
    }

    if ($method==='POST' && $path==='rooms') {
        $name=safe_text($input['room_name']??'',100);
        $rules=(int)($input['ruleset']??6);
        $max=(int)($input['max_members']??10);

        if ($name==='' || !in_array($rules,[6,7],true) || $max<2 || $max>10) {
            json_out(['error'=>'ルーム設定を確認してください。'],400);
        }

        $code=strtoupper(bin2hex(random_bytes(4)));
        $r=insert_row('coc_rooms',[
            'room_name'=>$name,
            'join_code'=>$code,
            'ruleset'=>$rules,
            'owner_user_id'=>$u['id'],
            'gm_user_id'=>$u['id'],
            'max_members'=>$max
        ]);

        insert_row('coc_room_members',[
            'room_id'=>$r[0]['id'],
            'user_id'=>$u['id'],
            'room_role'=>'gm'
        ]);

        audit($u,'room.create','room',$r[0]['id']);
        json_out(['room'=>$r[0]]);
    }

    if ($method==='POST' && $path==='rooms/join') {
        $code=strtoupper(safe_text($input['join_code']??'',20));
        $rs=select_rows('coc_rooms','select=*&join_code=eq.'.rawurlencode($code).'&status=eq.active&limit=1');

        if (!$rs || $rs[0]['is_locked']) {
            json_out(['error'=>'ルームが見つからないか、参加できません。'],404);
        }

        $r=$rs[0];
        $members=select_rows('coc_room_members','select=user_id&room_id=eq.'.$r['id']);

        if (!is_member($r['id'],$u['id']) && count($members)>=(int)$r['max_members']) {
            json_out(['error'=>'参加人数の上限です。'],409);
        }

        if (!is_member($r['id'],$u['id'])) {
            insert_row('coc_room_members',['room_id'=>$r['id'],'user_id'=>$u['id'],'room_role'=>'pl']);
        }

        json_out(['room'=>$r]);
    }

    if (preg_match('#^rooms/([0-9a-f-]+)/messages$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if ($method==='GET') {
            $result=worker_call('list',$roomId,$u);
            json_out([
                'messages'=>$result['json']['messages']??[],
                'retention_choice'=>$result['json']['retention_choice']??null,
                'room'=>$room
            ]);
        }

        if ($method==='POST') {
            if (($room['status']??'active') !== 'active') {
                json_out(['error'=>'終了済みのセッションには発言できません。'],409);
            }

            $channel=$input['channel_type']??'public';
            if (!in_array($channel,['public','gm','secret'],true)) {
                json_out(['error'=>'チャンネルが不正です。'],400);
            }

            if ($channel==='gm' && !is_gm($room,$u)) {
                json_out(['error'=>'GM専用です。'],403);
            }

            $result=worker_call('send',$roomId,$u,[
                'channel_type'=>$channel,
                'recipient_user_ids'=>$input['recipient_user_ids']??[],
                'message_type'=>$input['message_type']??'text',
                'character_name'=>safe_text($input['character_name']??'',80),
                'body'=>safe_text($input['body']??'',4000),
            ]);

            json_out(['message'=>$result['json']['message']??null]);
        }
    }

    if ($method==='POST' && preg_match('#^rooms/([0-9a-f-]+)/end-session$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if (!is_gm($room,$u)) json_out(['error'=>'現在のGMのみ終了できます。'],403);
        if (($room['status']??'active') !== 'active') json_out(['error'=>'このセッションは既に終了しています。'],409);

        $result=worker_call('end-session',$roomId,$u);
        patch_rows('coc_rooms','id=eq.'.$roomId,['status'=>'ended','ended_at'=>gmdate('c')]);
        audit($u,'room.end','room',$roomId);

        json_out($result['json']??['ok'=>true]);
    }

    if ($method==='POST' && preg_match('#^rooms/([0-9a-f-]+)/retention$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if (!is_gm($room,$u)) json_out(['error'=>'現在のGMのみ操作できます。'],403);

        $choice=$input['retention_choice']??'';
        if (!in_array($choice,['keep','delete'],true)) {
            json_out(['error'=>'保存方法が不正です。'],400);
        }

        $result=worker_call('set-retention',$roomId,$u,['retention_choice'=>$choice]);
        patch_rows('coc_rooms','id=eq.'.$roomId,['retention_choice'=>$choice]);
        audit($u,'room.retention_'.$choice,'room',$roomId);

        json_out($result['json']??['ok'=>true]);
    }

    if ($method==='POST' && preg_match('#^rooms/([0-9a-f-]+)/delete-saved-log$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if (!is_gm($room,$u)) json_out(['error'=>'現在のGMのみ操作できます。'],403);

        $result=worker_call('delete-saved-log',$roomId,$u);
        patch_rows('coc_rooms','id=eq.'.$roomId,['retention_choice'=>'delete']);
        audit($u,'room.log_delete','room',$roomId);

        json_out($result['json']??['ok'=>true]);
    }

    if ($method==='GET' && $path==='characters') {
        $rows=select_rows('coc_characters','select=*&owner_user_id=eq.'.rawurlencode($u['id']).'&order=updated_at.desc');
        json_out(['characters'=>$rows]);
    }

    if ($method==='POST' && $path==='characters') {
        $name=safe_text($input['name']??'',100);
        $rules=(int)($input['ruleset']??6);

        if ($name==='' || !in_array($rules,[6,7],true)) {
            json_out(['error'=>'キャラクター情報を確認してください。'],400);
        }

        $row=insert_row('coc_characters',[
            'owner_user_id'=>$u['id'],
            'name'=>$name,
            'ruleset'=>$rules,
            'visibility'=>$input['visibility']??'private',
            'sheet'=>$input['sheet']??new stdClass(),
            'chat_palette'=>safe_text($input['chat_palette']??'',10000)
        ]);

        json_out(['character'=>$row[0]]);
    }

    if (preg_match('#^characters/([0-9a-f-]+)$#',$path,$m) && $method==='PATCH') {
        $id=$m[1];
        $found=select_rows('coc_characters','select=id&id=eq.'.$id.'&owner_user_id=eq.'.$u['id'].'&limit=1');

        if (!$found) json_out(['error'=>'編集権限がありません。'],403);

        $row=patch_rows('coc_characters','id=eq.'.$id.'&owner_user_id=eq.'.$u['id'],[
            'name'=>safe_text($input['name']??'',100),
            'sheet'=>$input['sheet']??new stdClass(),
            'chat_palette'=>safe_text($input['chat_palette']??'',10000),
            'updated_at'=>gmdate('c')
        ]);

        json_out(['character'=>$row[0]??null]);
    }

    if (preg_match('#^rooms/([0-9a-f-]+)/notes$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if ($method==='GET') {
            $rows=select_rows('coc_notes','select=*&room_id=eq.'.$roomId.'&owner_user_id=eq.'.$u['id'].'&order=updated_at.desc');
            json_out(['notes'=>$rows]);
        }

        if ($method==='POST') {
            $row=insert_row('coc_notes',[
                'room_id'=>$roomId,
                'owner_user_id'=>$u['id'],
                'title'=>safe_text($input['title']??'',120),
                'body'=>safe_text($input['body']??'',10000),
                'visibility'=>'private'
            ]);

            json_out(['note'=>$row[0]]);
        }
    }

    if (preg_match('#^rooms/([0-9a-f-]+)/logs\.txt$#',$path,$m) && $method==='GET') {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if (!is_gm($room,$u)) json_out(['error'=>'ログの出力はGM専用です。'],403);

        $result=worker_call('export',$roomId,$u);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="coc-session-'.date('Ymd-His').'.txt"');
        header('Cache-Control: no-store');
        echo $result['body'];
        exit;
    }

    if ($method==='POST' && $path==='admin/users') {
        if (($u['role']??'')!=='admin') json_out(['error'=>'管理者専用です。'],403);

        $login=safe_text($input['login_id']??'',60);
        $pw=(string)($input['password']??'');

        if (!preg_match('/^[A-Za-z0-9_.-]{4,60}$/',$login) || strlen($pw)<12) {
            json_out(['error'=>'ID形式またはパスワード長が不正です。'],400);
        }

        $row=insert_row('coc_users',[
            'login_id'=>$login,
            'display_name'=>safe_text($input['display_name']??$login,60),
            'password_hash'=>password_hash($pw,PASSWORD_DEFAULT),
            'role'=>'user',
            'is_active'=>true
        ]);

        audit($u,'user.create','user',$row[0]['id']);
        unset($row[0]['password_hash']);
        json_out(['user'=>$row[0]]);
    }

    if ($method==='GET' && $path==='admin/users') {
        if (($u['role']??'')!=='admin') json_out(['error'=>'管理者専用です。'],403);

        $rows=select_rows('coc_users','select=id,login_id,display_name,role,is_active,created_at&order=created_at.desc');
        json_out(['users'=>$rows]);
    }

    if ($method==='POST' && $path==='admin/common-password') {
        if (($u['role']??'')!=='admin') json_out(['error'=>'管理者専用です。'],403);

        $pw=(string)($input['password']??'');
        if (strlen($pw)<12) json_out(['error'=>'共通パスワードは12文字以上にしてください。'],400);

        // config.phpはWebから書き換えず、管理者にハッシュ値を表示して手動設定させる。
        json_out([
            'password_hash'=>password_hash($pw,PASSWORD_DEFAULT),
            'instruction'=>'このハッシュをconfig.phpのcommon_password_hashへ設定し、config.phpを公開ディレクトリ外に保管してください。'
        ]);
    }

    if ($method==='POST' && $path==='admin/health-check') {
        if (($u['role']??'')!=='admin') json_out(['error'=>'管理者専用です。'],403);

        $now=gmdate('c');
        insert_row('coc_app_state',[
            'key'=>'health_check',
            'value'=>['checked_at'=>$now,'checked_by'=>$u['id']],
            'updated_at'=>$now
        ]);

        json_out([
            'ok'=>true,
            'checked_at'=>$now,
            'note'=>'このアクセスは稼働確認の記録です。一時停止回避を保証するものではありません。'
        ]);
    }

    if ($method==='POST' && preg_match('#^rooms/([0-9a-f-]+)/handover$#',$path,$m)) {
        $roomId=$m[1];
        $room=require_room_access($roomId,$u);

        if (!is_gm($room,$u)) json_out(['error'=>'現在のGMのみ交代できます。'],403);

        $new=(string)($input['new_gm_user_id']??'');
        if (!is_member($roomId,$new)) {
            json_out(['error'=>'新しいGMはルーム参加者である必要があります。'],400);
        }

        patch_rows('coc_rooms','id=eq.'.$roomId,['gm_user_id'=>$new]);
        patch_rows('coc_room_members','room_id=eq.'.$roomId.'&user_id=eq.'.$new,['room_role'=>'gm']);
        patch_rows('coc_room_members','room_id=eq.'.$roomId.'&user_id=eq.'.$u['id'],['room_role'=>'pl']);

        audit($u,'room.gm_handover','room',$roomId,['new_gm_user_id'=>$new]);
        json_out(['ok'=>true]);
    }

    json_out(['error'=>'未対応のAPIです。'],404);
}

try {
    if (str_contains($_SERVER['REQUEST_URI']??'','/api/')) api();
} catch(Throwable $e) {
    error_log((string)$e);
    json_out([
        'error'=>$e instanceof RuntimeException ? $e->getMessage() : 'サーバー内部エラーが発生しました。'
    ],500);
}

?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=htmlspecialchars($config['app_name']??'CoC Session Web',ENT_QUOTES,'UTF-8')?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar"><div class="brand">◈ CoC Session Web</div><div id="userbar"></div></header>
<main id="app" class="shell"><section class="panel"><h1>CoC Session Web</h1><p>読み込み中...</p></section></main>
<script>window.APP_CONFIG={appName:<?=json_encode($config['app_name']??'CoC Session Web')?>};</script>
<script src="assets/app.js" defer></script>
</body>
</html>
