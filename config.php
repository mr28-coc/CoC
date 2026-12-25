
<?php
return [
    // SupabaseのProject URL
    'supabase_url' => 'https://YOUR-PROJECT-REF.supabase.co',

    // Supabaseのservice_role key
    'supabase_service_role_key' => 'YOUR_SUPABASE_SERVICE_ROLE_KEY',

    // 共通パスワードのハッシュ（初期設定時に別途準備）
    'common_password_hash' => '',

    // アプリケーション用のランダムな秘密鍵
    'app_secret' => 'ここに64文字以上のランダムな値',

    // Cloudflare Worker
    'worker_url' => 'https://coc-cf.cocmr.workers.dev/',

    // Cloudflareに登録したPHP_WORKER_SECRETと完全に同じ値
    'worker_secret' => 'Cloudflareに登録した200文字超の秘密鍵',

    'app_name' => 'CoC Session Web',
    'upload_bucket' => 'coc-uploads',
    'upload_max_bytes' => 5 * 1024 * 1024,
    'timezone' => 'Asia/Tokyo',
];
