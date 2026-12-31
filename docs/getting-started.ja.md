# はじめかた

OpenPNE Generics を自分の手で動かし、機能をオンにし、サーバーに置くまでの案内です。AI に任せるなら、これを読む必要はありません（[README](../README.md#to-try-or-develop-docker-compose)）。上流の OpenPNE の文書（英語）にある細かい話は、そのつどリンクします。

## AI に入れてもらう

Claude Code か Codex に「ねえ AI github.com/tejima/openpne-generics をインストールして」と頼みます。パソコンに Docker が無ければ、AI が入れ方を案内します。

- AI が使う手順は [.agents/skills/openpne-local](../.agents/skills/openpne-local/SKILL.md) にあります。SNS は `http://localhost:8080` で動き、パソコンを止めると SNS も止まります
- はじめに出ているのは日記だけです。Flow や Map などのアプリは、管理人に頼むと出てきます
- 管理人と話す場所は、グループ「管理人室」のトピックです。あなたと管理人にしか見えません（グループの印は 🗝️）。最初にログインすると開き、あとからはメニューの「管理人と話す」で戻れます。ほかのメンバーは、同じ名前のもう 1 つの「管理人室」（印は 🛎️、全員が読めます）で頼めます。だれが読めるかは、書く欄の上に出ます。管理人は、メッセージ（DM）と日記は書きません。あなたの最初の日記だけは、管理人が読んで、あなただけの管理人室で応えます（自分だけに公開した日記は読みません）。考えるのはあなたの Claude Code か Codex なので、その契約の枠を使い、SNS での会話はその AI の会社に送られます
- SNS の中の言葉だけで変えられるのは、サイトの名前、背景まで含めた色、お知らせとログイン画面の文、日記やタイムラインなどの機能のオン・オフ、Flow や Map などのアプリの出し入れ、グループのこと、朝会などの時間の枠です。画面の作り、新しい機能は、入れてくれた AI の画面で頼みます
- 最初に、管理人があなたの呼び名を聞きます。ボタンで選ぶか、自分で書いて決めます。ほかのメンバーにもその名前で見えます。次に、何のコミュニティとして使うかを聞かれるので、ひとことで答えてください
- SNS の名前と色は、ログインしていない人にも見えます。「人に知られたくない」と頼むと、管理人は SNS の名前そのものを、集まりの正体が分からないものにします
- 「この人たちだけの、人に知られない部屋がほしい」と頼むと、隠した部屋ができます。入っていない人には、名前も中身も見えません（管理人は中にいます）
- 設定を変えられるのは、オーナーの頼みだけです。グループのことは、ほかのメンバーの頼みでも、オーナーが OK すれば行います

- 入れたあとは「最新にして」「控えを取って」「開かないので見て」と頼めます（[openpne-support](../.agents/skills/openpne-support/SKILL.md)）
- スマホやほかの人から開けるようにしたいときは「公開して」と頼みます。SNS の中で管理人に言うと、まずお試しの公開をすすめ、AI の画面に貼る一文を用意します。始めるのは、入れてくれた AI の画面です。Cloudflare Tunnel を使い、公開の前に、だれが開けるようになるかを AI が確かめます（[openpne-publish](../.agents/skills/openpne-publish/SKILL.md)）。ドメインが無くても、決めた人だけが開ける一時的な URL で試せます

Claude Code、Codex、GitHub Copilot CLI、OpenCode、Antigravity、OpenClaw は、このフォルダで開けば上の手順を見つけます。Hermes Agent は、先に `hermes skills trust` が要ります。SNS の中で管理人が返事をするのは、Claude Code か Codex があるときです。

## 自分で動かす（Docker）

```bash
git clone https://github.com/tejima/openpne-generics.git && cd openpne-generics
bin/dev-up
docker compose exec app php artisan openpne:install
docker compose exec app php artisan openpne:admin:invite you@example.com
```

1. `bin/dev-up` は、初回だけイメージのビルドで数分かかります。終わると <http://localhost:8080> で開けます
2. `openpne:admin:invite` が出すリンクを開き、名前とパスワードを決めると、最初のメンバー兼管理者になります
3. 管理画面は <http://localhost:8080/admin> です

メールは外へは送られず、すべて <http://localhost:8025> に届きます。

| したいこと | コマンド |
|---|---|
| 人を招く | `docker compose exec app php artisan openpne:member:invite taro@example.com`、または管理画面の「メンバー招待」 |
| 止める | `docker compose down`（データは残ります） |
| また動かす | `bin/dev-up` |
| ログを見る | `docker compose logs -f app` |

8080 番がふさがっているときは、`OPENPNE_HTTP_PORT=18080 bin/dev-up` のように番号を変えます。前に一度動かしていたら、`.env` の `APP_URL` の番号も同じにしてください。

## Docker を使わずに動かす

PHP 8.5 か 8.6、Composer 2、Node.js 26 以上が要ります。

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
```

`.env` の `APP_URL` を `http://localhost:8000` にしてから、続けます。

```bash
php artisan openpne:install
php artisan openpne:admin:invite you@example.com
php artisan serve         # http://localhost:8000
npm run dev               # 別の端末で
```

この動かし方では、メールは `storage/logs/` のログに書かれます。`php artisan queue:work` を動かしている間だけ処理されます。

## 機能をオンにする

足した機能の設定は `.env` に書きます。たとえば、イベントを Flow の流れの中に出し、当番を付けられるようにするには、次の 2 行を足します。

```ini
PRIV8_FLOW_TIME_SLOTS=true
PRIV8_FLOW_SHIFTS=true
```

主なもの（どれも試作）:

| 設定（`.env`） | できること |
|---|---|
| `PRIV8_FLOW_TIME_SLOTS`、`PRIV8_FLOW_SLOT_SCROLL` | イベントを、時間の枠として Flow の流れの中に、挿絵付きで出す |
| `PRIV8_FLOW_SHIFTS` | 時間の枠に役目と人数を付け、手を挙げてもらう当番 |
| `PRIV8_BLUEPRINT` | 見取り図。紹介文を管理人に渡すと、SNS の形の案が出て、何をする所かの紹介を読みながら、一つずつ作っていける |
| `PRIV8_PRIVATE_CHANNEL` | 招かれた人だけのチャンネル |
| `PRIV8_KIT_FUSION`、`PRIV8_FLOW_EVENT_THINGS` | 日記やイベントから、地図・アンケート・チケットなどをつなぐ |
| `PRIV8_KIT_MCP`、`PRIV8_SNS_MCP` | 足した機能を AI から使う MCP の道具 |
| `PRIV8_MANAGER_ASK`、`PRIV8_MANAGER_ROOM`、`PRIV8_MANAGER_LOOK`、`PRIV8_MANAGER_APPS` | SNS の色やアプリの出し入れを、管理人に文章で頼む |
| `PRIV8_HOUSE` | いろいろな AI が同居する「AI の家」 |

最初からオンのものを消すときは、`PRIV8_STOCK=false` のように書きます。全部の設定と説明は [config/priv8.php](../config/priv8.php) にあります。`PRIV8_` は、この開発が始まったサイトの名前の名残です。サーバーで `php artisan config:cache` を使っているときは、書いたあとにもう一度実行します。

名前に `MANAGER_POWER` が付くものは、人に使ってもらうサイトではオンにしないでください（[SECURITY.md](../SECURITY.md)）。

チケットの販売には [PAY.JP](https://pay.jp/) の鍵が要ります。`.env` の `PAYJP_PUBLIC_KEY` と `PAYJP_SECRET_KEY` に書きます。本番の鍵は、`PAYJP_ALLOW_LIVE=true` も書くまで使われません。

## 自分たちのアプリを足す

いまあるアプリで足りないときは、「貸し借りできる場所がほしい」のように、ほしいものをそのまま AI に頼んでください。画面はその用途に合わせた専用のものになり、名前・写真・グループ・フレンドは SNS のものがそのまま使われます。日記や Flow にリンクを貼ればカードになり、プロフィールやグループのページにも並びます。

メンバーが決めた公開範囲（フレンドまで、グループだけ、ブロックなど）は、足したアプリでもそのまま守られるように作ります。頼み方しだいで外れることのない、いちばん強い決まりにしてあります。

頼み方の例は、[チュートリアル](../README.md#tutorial)にあります。AI が読む作り方の決まりと、動く見本は [.agents/skills/openpne-app](../.agents/skills/openpne-app/SKILL.md) にあります。

## サーバーに置く

> まだリリースが無く、更新で保存データの形が変わることがあります。いまは、試す場所として使ってください。

要るもの:

- PHP 8.5 か 8.6、Composer 2、Node.js 26（リリースのアーカイブがまだ無いので、サーバーの上でビルドします）
- SQLite、MySQL、MariaDB のどれか
- nginx か Apache
- サイト専用のホスト名（`sns.example.com` など）。`https://example.com/sns/` のようなパスの下では動きません

手順は上流の [installing.md](installing.md)（英語）のとおりです。違うのは、最初にソースを置くところだけです。

1. **ソースを置いてビルドする**（ここだけ上流と違います）

   ```bash
   git clone https://github.com/tejima/openpne-generics.git /srv/openpne/site
   cd /srv/openpne/site
   composer install --no-dev --optimize-autoloader
   npm ci
   npm run build
   ```

2. **設定を書く**（[Write the settings](installing.md#2-write-the-settings)）: `.env.example` を `.env` に写し、少なくとも `APP_ENV=production`、`APP_DEBUG=false`、`APP_URL`、`APP_TIMEZONE=Asia/Tokyo`、データベースを書きます。`APP_TIMEZONE` は、画面に出る時計です
3. **サイトを作る**（[Create the site](installing.md#3-create-the-site)）: `php artisan key:generate` と `php artisan openpne:install`
4. **Web サーバーにつなぐ**（[Serve it](installing.md#4-serve-it)）: 公開するのは `public/` だけです
5. **まわりを整える**: 5〜7 の手順で、[HTTPS](installing.md#5-https-and-a-proxy-in-front)、[キューと定期実行](installing.md#6-background-work)、[メール](installing.md#7-mail) を用意します。キューが動いていないと、メールも通知も出ません
6. **最初の管理者をつくる**（[The first administrator](installing.md#9-the-first-administrator)）: `php artisan openpne:admin:invite you@example.com` が出すリンクを開きます
7. **点検する**: `php artisan openpne:check` が、足りないものを教えてくれます

すべてのコマンドは、サイトを動かすユーザーで実行します。`root` で実行すると、サイトが書けないファイルが残って 500 エラーになることがあります。

## ほかの文書

[docs/](.) のほかの文書は、上流の OpenPNE のもの（英語）です。リリースの場所などは上流を指しています。

## ライセンスの補足

OpenPNE Generics は、OpenPNE 4 を変更したもので、Apache License 2.0 です。Stock の表示に使う Parsoid などの Wikimedia のライブラリは GPL-2.0-or-later で、Composer が別に入れます。`vendor/` を含めて配るときは、そちらの条件にも従ってください。

## 困ったとき

[Issues](https://github.com/tejima/openpne-generics/issues/new/choose) に日本語で書いてください。招待やパスワードの再設定のリンク、`APP_KEY`、パスワード、メンバーの情報は、貼る前に消してください。
