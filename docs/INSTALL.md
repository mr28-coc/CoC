# XREA Free + 既存Supabase 導入手順

## 0. 既存プロジェクトを保護
既存Supabaseプロジェクトを流用します。実行前にデータベースのバックアップを取り、既存テーブル名との衝突がないか確認してください。SQLは `coc_` 接頭辞の新規テーブルのみを作成します。

## 1. Supabase
1. Supabase Dashboardで対象プロジェクトを開く。
2. Project URLとservice_role keyを取得する。
3. service_role keyは管理者だけが扱い、GitHub・ブラウザ・チャットへ貼らない。
4. SQL Editorで `database/schema.sql` を実行。
5. Storageで `coc-uploads` バケットを作成し、Privateにする。
6. Storageポリシーは公開アクセスを許可しない。初期版の画像アップロードAPI実装を追加する際もPHP経由にする。

## 2. config.php
`config.sample.php` を `config.php` にコピーし、次を設定します。
- `supabase_url`
- `supabase_service_role_key`
- `app_secret`（十分に長いランダム文字列）
- `common_password_hash`（初回は空のままでは共通ゲートを通過できません）

共通パスワードのハッシュは、PHPで次を実行して作成できます。

```php
<?php echo password_hash('十分に長い共通パスワード', PASSWORD_DEFAULT);
```

出力されたハッシュを `common_password_hash` に設定してください。平文パスワードは設定ファイルへ保存しません。

## 3. XREA
1. HTTPSを有効にする。
2. `public/` の中身をXREAの公開ディレクトリへアップロード。
3. `config.php` を公開ディレクトリの1つ上など、Webから直接アクセスできない場所に置く。
4. `public/index.php` の `$configPath` が実際の配置に合っているか確認。
5. PHP 8.1以上とcURL拡張を確認。
6. `https://あなたのドメイン/` を開く。

## 4. 初回管理者
1. 共通パスワードを入力。
2. 初回管理者作成画面を追加実装するか、初回セットアップAPIを使って管理者を作成する。
3. 管理者作成APIは `/api/setup-admin` です。ブラウザUIは今後の実装対象です。開発時は安全な管理端末からAPIを呼び出してください。
4. 管理者でログイン後、ユーザー発行を利用します。

## 5. 動作確認
- 共通パスワード誤入力が拒否される
- 未発行アカウントでログインできない
- 停止アカウントがログインできない
- ルーム参加IDで入室できる
- GM以外がGM専用チャットへ投稿できない
- ルーム外ユーザーが閲覧できない
- 秘匿チャットの宛先外ユーザーに本文が返らない
- ログTXTに閲覧権限のない秘匿情報が含まれない
- service_role keyがHTML/JS/Networkレスポンスに現れない
