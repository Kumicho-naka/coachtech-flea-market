# COACHTECH フリマ

商品の出品・購入から、購入後の取引チャットと相互評価までを行えるフリマアプリです（プログラミングスクールの模擬案件として制作）。

## 使用技術

| 分類 | 技術 |
|---|---|
| 言語・フレームワーク | PHP 8.1 / Laravel 8.83 |
| データベース | MySQL 8.0（テスト時はSQLite） |
| 認証 | Laravel Fortify（会員登録・ログイン・メール認証） |
| 決済 | Stripe Checkout（カード・コンビニ） |
| 画面 | Blade / CSS / JavaScript |
| 環境 | Docker Compose（nginx・PHP・MySQL・phpMyAdmin・MailHog） |
| テスト | PHPUnit |

## 機能一覧

- **会員**：会員登録、ログイン・ログアウト、メール認証、プロフィール編集
- **商品**：一覧、商品名検索、詳細、出品（画像・複数カテゴリ）、いいね、マイリスト、コメント
- **購入**：Stripeによるカード・コンビニ支払い、配送先の変更、売り切れ表示
- **取引**：購入者と出品者のチャット（画像添付・編集・削除）、未読件数の表示、取引完了のメール通知、相互評価

## 起動手順

Docker Desktopが必要です。ポート80・8080・8025・1025を使用します。

```bash
git clone https://github.com/Kumicho-naka/coachtech-flea-market.git
cd coachtech-flea-market
docker compose up -d --build
```

PHPコンテナに入り、初期設定をします。

```bash
docker compose exec php bash
```

```bash
composer install
cp .env.example .env
chmod -R 777 storage bootstrap/cache
php artisan key:generate
php artisan storage:link
php artisan migrate --seed
```

- `chmod` は、Linux / WSLで発生する書き込みエラーを防ぐためのローカル開発用の設定です。
- `migrate` で接続エラーになる場合は、MySQLの起動完了を待ってから再実行してください。

| 画面 | URL |
|---|---|
| アプリ | http://localhost/ |
| MailHog（送信メールの確認） | http://localhost:8025/ |
| phpMyAdmin | http://localhost:8080/ |

### テスト用アカウント

パスワードはすべて `password` です。

| 役割 | メールアドレス | 初期データ |
|---|---|---|
| 出品者1 | seller1@example.com | 腕時計、HDDなど5商品を出品 |
| 出品者2 | seller2@example.com | マイク、タンブラーなど5商品を出品 |
| 購入者 | buyer@example.com | 出品者1の2商品を取引中 |

購入者でログインし、マイページの「取引中の商品」を開くと、取引チャットを試せます。

### 決済を試す場合（Stripe）

[Stripe](https://dashboard.stripe.com/register) のテスト用キーを `src/.env` に設定します。未設定でも、購入以外の機能は使えます。

```env
STRIPE_KEY=pk_test_xxxxx
STRIPE_SECRET=sk_test_xxxxx
```

カード支払いは、番号 `4242 4242 4242 4242`、未来の有効期限、任意のCVCで確認できます。

コンビニ支払いは、入金の通知（Webhook）を受け取った時点で購入が確定します。ローカルで確認するには、Stripe CLIで通知を転送し、表示された `whsec_xxxxx` を `src/.env` の `STRIPE_WEBHOOK_SECRET` に設定してください。

```bash
docker run --rm -it -v ~/.config/stripe:/root/.config/stripe stripe/stripe-cli:latest listen --forward-to host.docker.internal/webhook/stripe
```

## テスト方法

```bash
docker compose exec php php artisan test
```

メモリ上のSQLiteを使うため、開発用DBのデータは消えません。Stripeとの通信はモック化しており、キーの設定も不要です。

## ER図

![ER図](docs/erd.png)

## 未実装・既知の課題

- **コンビニ支払いの確定時期**：入金が確認できるまで購入は確定せず、商品は販売中のままです。その間に別の人が購入できるため、在庫の仮押さえが必要です。
- **売り切れ後の入金**：先に売り切れた商品へ入金があった場合は、ログに記録するだけです。自動返金は未実装です。
- **初期データの不整合**：「玉ねぎ3束」は取引完了済みですが、販売中と表示されます。購入しても新しい取引チャットは始まりません。
- **支払い方法の表示**：購入画面で支払い方法を選ぶ前から、小計欄に「コンビニ支払い」と表示されます。
- **0円の商品**：出品はできますが、Stripeでは決済できません。
- **チャットの編集エラー**：メッセージの編集中に入力エラーになると、編集中の内容は残りません（新規送信時は残ります）。
- **サポート終了バージョン**：PHP 8.1とLaravel 8は公式サポートが終了しており、更新が必要です。
