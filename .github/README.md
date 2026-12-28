<p align="center"><sub><a href="https://github.com/tejima/openpne-generics">OpenPNE Generics</a> ・ 日替わりの章</sub></p>

<h1 align="center">Day 2<br>マンションの管理組合</h1>

<p align="center"><b>「さっきの回覧板、誰が見たかって、どこ見れば分かるの？」</b></p>

毎日ちがう団体になりきって、AI に頼みながら SNS をひとつ仕上げています。2 日目は、輪番で回ってきたマンションの理事長になりました。

> **理事長**　回覧板ってハンコ押すでしょ。書いただけだと誰も気づかないと思うんだけど。見た人が分かるようにもしたい
>
> **AI**　画面右上に「閲覧確認」ボタンがあります
>
> **理事長**　探したけど無いんだけど

ありませんでした。だから、作りました。

| 受け取った人は「見ました」を押す | 回した人には、まだの人が分かる |
|---|---|
| <img src="../docs/images/chapters/day2/read.webp" width="320" alt="断水のお知らせの回覧。下に「見ました」のボタン"> | <img src="../docs/images/chapters/day2/unread.webp" width="320" alt="同じ回覧。あと 2 人、まだの人の名前と「まだの人に、もう一度知らせる」のボタン"> |

## できるようになったこと

- **回覧板**: 全員かグループに回すと、一人ずつに通知が届きます。読んだ人は「見ました」を押すだけ。だれがまだかは、回した人とサイトの管理者にだけ見えます。まだの人に、もう一度知らせることもできます
- **招待の貼り紙**: QR コードの入った 1 枚を印刷して、エレベーターに。スマホで読み取ると、登録の画面が開きます

<p align="center"><img src="../docs/images/chapters/day2/poster.webp" width="320" alt="「参加しませんか」と QR コードの入った貼り紙の見本"></p>

## 使ってみる

パソコンの中で作業できる AI（Claude Code や Codex）に、これを貼ります。

```text
ねえ AI github.com/tejima/openpne-generics の day2 をインストールして
```

もう入れてあるなら、入れてくれた AI に「**day2 を試したい**」。書いたものはそのままです。戻すときは「本線に戻して」。

入ったら、管理人室でこう頼みます。

> **あなた**　土曜の 10 時から 12 時まで断水するって、みんなに回覧して。だれがまだ見てないかも知りたい

町会、PTA、同窓会、部活の連絡にも。

<p align="center"><a href="https://github.com/tejima/openpne-generics/tree/day1">← Day 1　悪の秘密結社</a> ・ <a href="https://github.com/tejima/openpne-generics#days">ほかの章を見る</a></p>

<sub>章は、生まれたばかりの試作です。団体と会話は架空です。画面は本物ですが、見た目は変わることがあります。会話は短くしています。スマホに通知が届くのは、SNS を公開したあと、受け取る人が自分のスマホで許可したときです。</sub>
