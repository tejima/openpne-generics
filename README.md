# OpenPNE Generics

[English](README.en.md)

**仲間だけの SNS を、AI にひとこと頼むだけで。**

OpenPNE Generics は、サークル、地域、趣味の集まりなどが、自分たちの SNS を持つためのオープンソースです。日記やグループのある SNS に、チャット、みんなで書きためるページ、地図、アンケート、チケットまで、ひとつにまとまっています。入れるのも、整えるのも、世話をするのも、AI が引き受けます。

<sub>開発中です。OpenPNE プロジェクトの公式の配布物ではありません。</sub>

<p align="center"><a href="docs/images/intro.mp4"><img src="docs/images/intro.webp" width="100%" alt="導入の動画。同じひとことから、会社のチャット、お祭りの参加者ガイド、夏まつりの会場図、ものづくりの集まりのアンケートと受付ができていく"></a></p>

<p align="center"><sub>画面は本物、人と会話は作り物です。押すと、大きな動画が開きます。</sub></p>

## はじまりは、いつも同じひとこと

### 1. 「会社のチャットが、高いんです」

> **あなた**　ねえ AI github.com/tejima/openpne-generics をインストールして
>
> **AI**　入りました。どんな場所にしましょう？
>
> **あなた**　社内チャットの料金が高いんだよね。チャットだけでいいんだけど
>
> **AI**　それなら **Flow** がいいですね。ほかの機能は隠して、会社の名前と色にしておきました。はい、どうぞ

<p align="center"><img src="docs/images/apps/case1.webp" width="85%" alt="つばめ商会のチャット。今日の配達のやりとり"></p>

### 2. 「イベントの参加者ガイドを作りたい」

> **あなた**　ねえ AI github.com/tejima/openpne-generics をインストールして
>
> **AI**　入りました。どんな場所にしましょう？
>
> **あなた**　お祭りに出る人向けのガイドを作りたいんだけど、どうやればいいかな
>
> **AI**　それなら **Stock** ですね。情報をためて、参加者みんなで見て、気づいた人が直せます。はい、どうぞ

<p align="center"><img src="docs/images/apps/case2.webp" width="85%" alt="湖畔の手づくり祭の、搬入の手引きのページ"></p>

### 3. 「会場のことが、文字だけだと伝わらない」

> **あなた**　ねえ AI github.com/tejima/openpne-generics をインストールして
>
> **AI**　入りました。どんな場所にしましょう？
>
> **あなた**　夏まつりの会場づくり。「あの木の横」って言っても、みんな違う木を見てるんだ
>
> **AI**　それなら **Map** です。会場図の上に付箋を貼って、その場所のまま話せます。はい、どうぞ

<p align="center"><img src="docs/images/apps/case3.webp" width="85%" alt="夏まつり実行委員会の会場図。付箋に返信が付いている"></p>

### 4. 「申し込みと受付を、まとめたい」

> **あなた**　ねえ AI github.com/tejima/openpne-generics をインストールして
>
> **AI**　入りました。どんな場所にしましょう？
>
> **あなた**　ものづくりの集まりを開くよ。希望を聞いて、当日の受付もしたい
>
> **AI**　聞くのは **Form**、受付は **Ticket** ですね。答えはグラフに、入口は QR コードで。はい、どうぞ

<p align="center"><img src="docs/images/apps/case4.webp" width="85%" alt="週末ものづくり部のアンケートの結果のグラフ"></p>

<p align="center"><img src="docs/images/apps/four-places.webp" width="95%" alt="同じ SNS から生まれた 4 つの場所。つばめ商会、湖畔の手づくり祭、夏まつり実行委員会、週末ものづくり部。それぞれ名前と色が違う"></p>

同じひとことから始まって、名前も、色も、使う機能も、ぜんぶ違う場所になりました。必要になった機能は、あとからひと声で増やせます。

<p align="center"><sub>会話は一例です。人・会話・催しは、すべて架空のものです。</sub></p>

## もとからある、SNS の力

どの場所にも、日記、グループ、メッセージ、フレンドといった SNS の土台があります。集まった人のつながりが、そのまま残ります。

<p align="center">
  <img src="docs/images/ja/home.webp" width="30%" alt="ホーム">
  <img src="docs/images/ja/talk.webp" width="30%" alt="グループのトーク">
  <img src="docs/images/ja/entry.webp" width="30%" alt="日記">
</p>

土台は、オープンソースの SNS [OpenPNE 4](https://github.com/openpne/openpne) です。**OpenPNE の開発最新版に追従します。** 開発のあいだは、安定版を待たずに上流の [`main`](https://github.com/openpne/openpne/commits/main) の変更を定期的に取り込み、いつも最新の OpenPNE の上でジェネリックアプリが動く形を保ちます。

> **いまは開発中です。** リリースはまだ無く、動作も保存データの形も予告なく変わります。まずは試す場所としてどうぞ。
>
> **OpenPNE プロジェクトの公式の配布物ではありません。** 質問や不具合は、このリポジトリの [Issues](https://github.com/tejima/openpne-generics/issues) へ。
>
> [はじめかた](docs/getting-started.ja.md)・[開発に加わる](CONTRIBUTING.md)・[脆弱性の知らせ方](SECURITY.md)・[Apache License 2.0](LICENSE)（[NOTICE](NOTICE)）

## ジェネリックアプリ

有名なアプリでおなじみの機能を、オープンソースで作り直したものです（それらのアプリそのものは入っていません）。

- **使いやすく、シンプルに**。よく使う機能にしぼり、特殊な機能は省きます
- **得意なことは、得意なアプリに任せる**。Flow は今のコミュニケーションに集中し、残しておきたい情報は Stock に任せます
- **軽い**。SNS と同じサーバーで動き、アプリごとのサーバーは要りません
- **サービスの費用はゼロ**。オープンソースなので、人数が増えても利用料はかかりません（サーバー代と、有料チケットの決済の手数料は別です）
- **SNS とつながって、価値は 10 倍に**。SNS のメンバー・グループ・人のつながり（ソーシャルグラフ）をそのまま使います。別のアカウントも、招待のし直しも要りません
- **コミュニティどうしでも**。OpenPNE を使っているコミュニティのあいだで、おたがいの利用価値が上がる工夫にも取り組んでいます

さっきの 4 つの場所で働いていた機能を、ひとつずつ紹介します。5 つとも、入れたらすぐに使えます。

### Flow — いま話す

「今夜どうする？」が、すぐ届くチャットです。SNS のグループが、そのままチャンネルになります。集まりの予定は、別の画面に隠れず、会話の流れの中に時間の枠として現れます。リアクション、返信、画像、検索、未読の印もそろっています。

<p align="center">
  <img src="docs/images/apps/flow-timeline.webp" width="70%" alt="Flow の画面。左にチャンネルとメンバー、右に会話と、ミーティングの時間の枠">
  <img src="docs/images/apps/flow-talk.webp" width="23%" alt="スマートフォンで見た Flow の会話">
</p>

### Stock — 残しておく

Flow が「いま」の会話なら、Stock は長く残しておきたい情報の置き場所です。流れていく話の中から、決まったことや手順、思い出を Wiki 形式のページにして、みんなで育てます。見たままの編集でも、ウィキテキストでも書けます。表、目次、変更の履歴と差分、ウォッチリストもあります。

ページの表示には、Wikipedia を動かす MediaWiki と同じエンジン [Parsoid](https://www.mediawiki.org/wiki/Parsoid) を使っています。オープンソースどうし、すぐれたライブラリは積極的に使います。

<p align="center">
  <img src="docs/images/apps/stock-page.webp" width="48%" alt="Stock のページ。目次、表、箇条書き">
  <img src="docs/images/apps/stock-edit.webp" width="48%" alt="同じページを、見たまま編集しているところ">
</p>

### Map — 場所で考える

「ここに集合」「ここは段差に注意」を、地図の上で話せます。ピン・線・範囲と、付箋を置けます。背景は OpenStreetMap か、会場図などの 1 枚の画像。付箋には返信でき、片付いたら「解決」にします。

<p align="center">
  <img src="docs/images/apps/map-note.webp" width="48%" alt="会場図の上の付箋に、返信が付いているところ">
  <img src="docs/images/apps/map-osm.webp" width="48%" alt="OpenStreetMap の上に置いたピン">
</p>

### Form — 聞いてまとめる

出欠も、希望の日も、感想も、まとめて聞けるアンケートと申し込みです。選択、目盛り、記述などの質問を並べて出し、答えはその場でグラフになります。CSV でも書き出せます。

<p align="center">
  <img src="docs/images/apps/form-results.webp" width="70%" alt="集まった回答のグラフ">
  <img src="docs/images/apps/form-answer.webp" width="23%" alt="スマートフォンで答えるところ">
</p>

### Ticket — 催しに来てもらう

イベントのチケットを、自分たちの SNS で出せます。券種と枚数を決めて出し、買った人には QR コードと番号が届きます。ほかのメンバーに譲ることも、入口で入場済みにすることもできます。無料のチケットはそのまま使え、有料のチケットには [PAY.JP](https://pay.jp/) との契約が要ります。

<p align="center">
  <img src="docs/images/apps/ticket-event.webp" width="30%" alt="チケットを選ぶ画面">
  <img src="docs/images/apps/ticket-mine.webp" width="30%" alt="QR コードの付いた自分のチケット">
</p>

<a id="to-try-or-develop-docker-compose"></a>

## AI フレンドリー

むずかしい設定は、ひとつも覚えなくてかまいません。OpenPNE Generics は、AI に入れてもらい、AI に世話をしてもらう SNS です。

### 1. セットアップも AI 任せ

Claude Code や Codex のような、パソコンの中で作業できる AI に、ひとこと頼みます。あとは AI が必要なものをそろえ、SNS を立ち上げ、あなたの入口を用意します。できあがったら、ログインのしかたを教えてくれます。

### 2. 入れた AI が、そのまま管理人に

インストールした AI は、そこで仕事を終えません。「コミュニティ管理人」として SNS に住みはじめ、あなたが最初にログインすると、「管理人室」のトピックで「どんな SNS にしますか」と聞いてきます。はじめは、日記やグループなど、もとからある機能だけです。コメントで話すと、必要なものから出てきます。

自分で設定やカスタマイズをする必要はありません。

### 3. あなたはオーナーとして、言うだけ

管理人室のトピックに、思いついたことを書いてください。

> 名前を「週末キャンプ部」にして
>
> 森っぽい緑色にして
>
> 写真が好きな人の集まるグループを作って

<p align="center">
  <img src="docs/images/apps/manager-before.webp" width="30%" alt="頼む前のホーム。名前は OpenPNE、色は青">
  <img src="docs/images/apps/manager-talk.webp" width="30%" alt="管理人室のトピックで頼み、返事が来たところ">
  <img src="docs/images/apps/manager-after.webp" width="30%" alt="頼んだあとのホーム。名前は週末キャンプ部、色は緑">
</p>

<p align="center"><sub>入れたばかりの SNS。ひとこと頼むと、名前と色が変わり、グループができます（返事の文は一例です）。</sub></p>

見た目や機能をもっと大きく変えたくなったら、入れてくれた AI の画面で、同じように頼みます。プログラムごと作り変えてくれます。

ひとこと言うたびに、どこにでもある SNS が、あなたたちだけの場所になっていきます。

まずはあなたのパソコンの中に、あなただけの SNS ができます。仲間を招きたくなったら、公開のしかたも AI に相談できます。

### 4. もっと先へ

ほしいアプリを AI と作る。スマホで開く。仲間を招く。1 ページにひとつずつ、例題をたどって進めます。

<p align="center">
  <a href="docs/tutorial/2-noriai.md"><img src="docs/tutorial/images/ride-list.webp" width="30%" alt="例題「のりあい」。車に乗り合わせる相手を見つけるアプリ"></a>
  <a href="docs/tutorial/3-kashikari.md"><img src="docs/tutorial/images/lend-list.webp" width="30%" alt="例題「かしかり」。使っていない物を貸し合うアプリ"></a>
</p>

<p align="center"><b><a href="docs/tutorial/1-talk.md">次のページへ: 自分たちのアプリを、AI と作る →</a></b></p>

---

SNS の構築からカスタマイズ、参加者のお世話まで、すべての管理は AI がやってくれます。

オリジナルの SNS を持つためのキーワードは、ただひとつです。

## 「ねえ AI github.com/tejima/openpne-generics をインストールして」
