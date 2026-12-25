# 導入手順（XREA + Supabase + Cloudflare D1）

## 0. 作業前の注意

- 本番データがある場合はSupabaseをバックアップしてください。
- 今回の構成はSupabaseをメインDB、D1をチャットログ専用DBとします。
- 既存の `coc_messages` / `coc_log_events` は移行確認が終わるまで削除しません。
- `config.php` とWorker秘密鍵をGitHubへアップロードしないでください。

## 1. Supabase

1. CoC専用Supabaseプロジェクトを開きます。
2. Project URLと `service_role` keyを取得します。
3. SQL Editorで `database/schema.sql` を実行します。
4. 既存テーブルを削除するSQLは含めていません。実行前に念のためバックアップしてください。
5. 画像投稿は未実装なので、現時点ではStorage bucketを作成する必要はありません。

## 2. Cloudflare D1

1. Cloudflare DashboardでCoC専用D1データベースを作成します。
2. DB名とDatabase IDを確認します。
3. `wrangler.toml` の `database_name` と `database_id` を実際の値へ変更します。
4. Cloudflare Workersの開発環境でWranglerを使えるようにします。
5. プロジェクトルートで次を実行します。

```bash
npx wrangler d1 execute YOUR_D1_DATABASE_NAME --remote --file=worker/schema.sql
```

6. SQL実行後、D1のテーブル一覧に `coc_chat_messages`、`coc_chat_retention`、`coc_schema_version`、`coc_worker_requests` があることを確認します。

## 3. Cloudflare Worker

1. `wrangler.toml` のD1名・IDを確認します。
2. PHP側と共有する長いランダム秘密鍵を生成します（32文字以上、推奨64文字以上）。
3. 次を実行してWorker Secretを登録します。

```bash
npx wrangler secret put PHP_WORKER_SECRET
```

4. プロンプトが出たら生成した秘密鍵を入力します。
5. Workerをデプロイします。

```bash
npx wrangler deploy
```

6. 発行されたWorker URLを控えます。WorkerはPOSTかつHMAC署名付きリクエストだけを受け付けます。ブラウザから直接呼び出す用途ではありません。

## 4. XREA / config.php

1. `config.sample.php` を `config.php` にコピーします。
2. 次を設定します。
   - `supabase_url`
   - `supabase_service_role_key`
   - `common_password_hash`
   - `app_secret`
   - `worker_url`（末尾 `/` を含むWorker URL）
   - `worker_secret`（Workerの `PHP_WORKER_SECRET` と完全に同じ値）
3. `worker_url` はHTTPS URLにしてください。
4. `config.php` を `public/` の外に置きます。
5. XREAの公開ディレクトリへ `public/` の中身を配置します。
6. PHP 8.1以上、cURL、mbstring、HTTPSが利用可能であることを確認します。
7. `public/index.php` の `$configPath` が実際の配置先を指すか確認します。

## 5. 初回セットアップ

1. サイト共通パスワードを設定します。平文ではなくPHP `password_hash()` の結果を `common_password_hash` に設定します。
2. 初回管理者セットアップAPIを利用して管理者を作成します。初回管理者作成画面は実装されています。
3. 管理者でログインし、ユーザーを発行します。
4. ルームを作成し、別アカウントで参加します。

## 6. 初回の動作確認

`docs/INSPECTION.md` のテストを実施してください。特に、通常発言・秘匿発言・GM発言・セッション終了・保存・削除・TXT出力を複数アカウントで確認します。

## 7. ロールバック

Worker連携で問題が起きた場合、まずXREA側の変更を停止し、ログと設定を確認してください。D1のテーブルを削除してはいけません。Supabase側の旧メッセージテーブルも移行検証完了まで保持してください。
