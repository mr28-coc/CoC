
<?php
// このファイルを config.php にコピーし、public/ の外に置いてください。
// Supabase Secret keyはサーバー専用です。
// GitHubやブラウザ、公開ディレクトリに絶対に置かないでください。

return [
    // SupabaseプロジェクトURL
    'supabase_url' => 'https://YOUR-PROJECT-REF.supabase.co',

    // Supabase DashboardのSecret keysにあるdefaultキー
    'supabase_secret_key' => 'YOUR_SUPABASE_SECRET_KEY',

    // 共通パスワードのハッシュ
    // 初期設定後に管理画面で表示されたハッシュを設定します。
    'common_password_hash' => '',

    // アプリケーション内部で使用する秘密鍵
    // 64文字以上のランダムな値を設定してください。
    'app_secret' => 'REPLACE_WITH_AT_LEAST_64_RANDOM_CHARACTERS',

    // Cloudflare Worker URL
    'worker_url' => 'https://coc-cf.cocmr.workers.dev/',

    // Cloudflare Worker側のPHP_WORKER_SECRETと同じ値
    // 32文字以上のランダムな値を設定してください。
    'worker_secret' => 'REPLACE_WITH_THE_SAME_PHP_WORKER_SECRET',

    // アプリ名
    'app_name' => 'CoC Session Web',

    // 将来の画像アップロード用設定
    'upload_bucket' => 'coc-uploads',
    'upload_max_bytes' => 5 * 1024 * 1024,

    // タイムゾーン
    'timezone' => 'Asia/Tokyo',
];
