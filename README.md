# CoC Session Web

XREA Free（PHP）+ Supabase（メインデータ）+ Cloudflare Workers / D1（チャットログ）で動かす、クトゥルフ神話TRPG第6版・第7版向けWebアプリの開発パッケージです。

## 重要な注意

- このパッケージは実装・検証用です。実環境での受入試験が終わるまでは本番セッションに使用しないでください。
- Supabaseの `service_role` キーと `worker_secret` は秘密情報です。ブラウザ、GitHub、公開ディレクトリ、チャットへ絶対に出さないでください。
- `config.php` は `public/` の外に置きます。
- D1はWorker経由でのみアクセスします。ブラウザからD1へ直接接続しません。
- Supabaseの既存 `coc_messages` / `coc_log_events` テーブルは移行検証中に削除しないでください。
- チャット画像投稿は未実装です。Workerは `text` と `dice` のみ受け付けます。
- Supabase Freeの停止回避を保証する機能はありません。

## 構成

- `public/` : XREAの公開ディレクトリへ配置するPHP・CSS・JavaScript
- `database/schema.sql` : Supabase SQL Editor用。CoC用テーブルの作成
- `src/index.ts` : Cloudflare Worker本体
- `worker/schema.sql` : Cloudflare D1用SQL
- `wrangler.toml` : Worker / D1の設定テンプレート。DB名・IDは実環境の値へ変更
- `config.sample.php` : XREA側の設定テンプレート
- `docs/` : 導入・セキュリティ・検査資料

## データの分担

- Supabase：ユーザー、ログイン、ルーム、参加者、キャラクター、メモ、権限、セッション状態
- D1：通常チャット、GMチャット、秘匿チャット、ダイス結果、セッションログの保存状態
- PHP：ブラウザとの窓口。Supabaseで参加者とGM権限を確認し、署名付きリクエストだけをWorkerへ送信
- Worker：HMAC署名・再利用防止ID・入力・閲覧権限を確認してD1を操作

## セッションログ仕様

1. セッション中はD1へ自動保存。
2. GMがセッション終了を実行すると、D1は `pending`（保存選択待ち）になる。
3. 終了後は新しい発言を拒否する。閲覧権限はセッション中と同じ。
4. GMが保存を選ぶと `keep` となり、GMだけがTXT出力・後日削除を行える。
5. GMが削除を選ぶとD1の該当ルームログを削除する。
6. GMでも参加していない秘匿チャットは閲覧できない。

## 導入順序

1. `docs/INSTALL.md` と `docs/SECURITY.md` を読む。
2. Supabaseのバックアップ後、`database/schema.sql` をCoC専用Supabaseで実行。
3. Cloudflare D1のDB名・IDを `wrangler.toml` に設定し、`worker/schema.sql` をD1へ実行。
4. `PHP_WORKER_SECRET` をWorker Secretとして設定し、Workerをデプロイ。
5. `config.sample.php` を `config.php` にコピーし、SupabaseとWorkerのURL・秘密鍵を設定。
6. `public/` をXREAの公開ディレクトリへ配置。
7. `docs/INSPECTION.md` のテストを複数アカウントで実施。

## 現段階で未実装・未検証

- 画像アップロード
- リアルタイムPush（初期版は画面再読込・再取得）
- キャラクターシートの完全な編集UI・全技能の網羅
- いあきゃらチャパレの完全互換
- HP/SAN/MPの包括的な共有同期
- 負荷試験、外部セキュリティ監査
- XREA実環境とCloudflare / Supabase間の本番接続試験

機能の一部は既存UIやDBに土台がありますが、未実装機能を完成済みとして扱わないでください。
