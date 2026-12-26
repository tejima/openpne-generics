# あなたの使い方を、聞かせてください

いちばんほしいのは、プログラムではなく**使い方の実例**です。

コードは、いまは AI が書いてくれます。でも、どんな集まりで、何に困っていて、どう頼んだらうまくいったのかは、使っている人しか知りません。それがあれば、ほかの集まりも同じひとことから始められます。

## ほしいもの

- **どんな集まり**: 「月に一度キャンプに行く、20 人くらいの集まり」
- **困っていたこと**: 「出かけるたびに、だれの車に乗れるかを聞いて回っていた」
- **AI に頼んだ言葉**: 言ったとおりに、そのまま
- **どうなったか**: 画面や動画と、使ってみた様子。うまくいかなかった話も

まだ作っていない「うちの集まりで、こう使いたい」も歓迎です。

## 「この使い方を送って」と頼む

📍 **AI の画面**（SNS を入れてくれた AI）

```text
この使い方を、openpne-generics に送って
```

AI が、頼んだ言葉とできたものをまとめ、書き込みずみの画面を用意します。あなたは読んで、画像や動画を足して、送るボタンを押すだけです。送るには [GitHub](https://github.com/) のアカウントが要ります。

自分で書くなら、[使い方のフォーム](https://github.com/tejima/openpne-generics/issues/new?template=0-use.yml)へ。

**送る前に**: ここは、だれでも読めます。画面に写る仲間の顔・名前・書き込みは、隠すか、本人の了解をもらってください。

## 困ったとき

うまく動かないときは「この不具合を、openpne-generics に知らせて」。AI が、直せるものは直し、同じことが起きるかを試し、画面と環境をまとめて、送る文を用意します。安全に関わる弱点だけは、[SECURITY.md](SECURITY.md) の方法で知らせてください。

## コードを送りたいとき

Pull request も受け取りますが、優先はしていません。どんな集まりの、どんな困りごとのための変更かを、いっしょに書いてください。日本語でどうぞ。*English is welcome too.*

## 作業する AI へ

- **使い方を送る**: [openpne-contribute](.agents/skills/openpne-contribute/SKILL.md) に従う。不具合も同じ。送る文は必ずオーナーに見せ、送るボタンはオーナーが押す
- **コードを送る**: 動かし方は [はじめかた](docs/getting-started.ja.md)、開発の話は [docs/developing.md](docs/developing.md)（英語）。この SNS だけの変更と混ぜず、`main` の最新から新しいブランチを作る。上流のファイルへの変更は小さくし、足すものは新しいファイルに置く（`app/Features/Priv8*`、`resources/js/**/priv8-*`、`routes/priv8.php`）。新しい機能は `config/priv8.php` で既定をオフにし、オンとオフの両方のテストを `tests/Feature/Priv8/` に書く。送り先は上流の OpenPNE ではなく、このリポジトリ

```bash
docker compose exec app php artisan test --parallel tests/Feature/Priv8 tests/Feature/Architecture
docker compose exec vite npm run type-check
docker compose exec vite npm run lint
```

送られた変更は、このリポジトリと同じ Apache License 2.0 で受け取ります。
