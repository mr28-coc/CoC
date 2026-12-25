<?php
// このファイルを config.php にコピーし、public/ の外に置いてください。
// service_role keyは秘密情報です。GitHubやブラウザに絶対に公開しないでください。
return [
    'supabase_url' => 'https://YOUR-PROJECT-REF.supabase.co',
    'supabase_service_role_key' => 'YOUR_SUPABASE_SERVICE_ROLE_KEY',
    'common_password_hash' => '', // 管理画面で設定するまで空欄。平文パスワードは保存しない
    'app_secret' => 'REPLACE_WITH_AT_LEAST_64_RANDOM_CHARACTERS',
    // Cloudflare WorkerのURL（例：https://coc-chat.example.workers.dev/）
    'worker_url' => 'https://YOUR-WORKER.workers.dev/',
    // Worker側のPHP_WORKER_SECRETと同じ値。32文字以上のランダム値を設定
    'worker_secret' => 'REPLACE_WITH_AT_LEAST_64_RANDOM_CHARACTERS',
    // Cloudflare WorkerのURL（例：https://coc-chat.example.workers.dev/）
    'worker_url' => 'https://YOUR-WORKER.workers.dev/',
    // Worker側のPHP_WORKER_SECRETと同じ値。32文字以上のランダム値を設定
    'worker_secret' => 'REPLACE_WITH_AT_LEAST_64_RANDOM_CHARACTERS',
    'app_name' => 'CoC Session Web',
    'upload_bucket' => 'coc-uploads',
    'upload_max_bytes' => 5 * 1024 * 1024,
    'timezone' => 'Asia/Tokyo',
];
