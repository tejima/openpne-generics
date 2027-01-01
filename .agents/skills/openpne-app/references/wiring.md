# 作り方

動く見本が [example/](../example/) にある。フォルダーの形は、リポジトリの中と同じ。ここでは、作る順と、間違えやすい所を書く。
OpenPNE の元の作りは `docs/internals/`、サイトの手直しの決まりは `docs/changing-the-source.md`。

名前の決まり（アプリを `Lend`・`/lend` とすると）:

| 何 | どこ・どんな名前 |
|---|---|
| サーバーの側 | `app/Site/Lend/`（`App\Site\Lend`） |
| 画面 | `resources/js/pages/site/lend/index.tsx`・`show.tsx`（`Inertia::render('site/lend/index')`） |
| 表 | `site_lend_…` |
| ルートの名前 | `site.lend.…`。URL は `/lend` と `/lend/3`（数字だけ）。OpenPNE が使っている URL とぶつからないか、`php artisan route:list --path=lend` で先に見る |
| カードの種類 | `site-lend`（`site-` で始め、16 字まで。あとから変えない） |

## 1. 表とモデル

- 人は `foreignId(…)->constrained('members')`、グループは `constrained('groups')`。外部キーにはどれも索引を付ける
- 見せる相手は `owner_id`・`audience`・`group_id` の 3 列で持つ（下の `KitAudience` がこの名前を使う）
- 名前・写真・所属は持たない
- モデルに `use App\Models\Concerns\StoresTimesInUtc;` を付け、時刻の列を `App\Site\Apps::INSTANT_COLUMNS` に書く
- 移行のファイルの名前は、作った日の日付にする

## 2. だれに見えるか

決まりは `LendAccess` の 1 つに書き、画面・カード・写真・通知のどれもそこに聞く。中身は `App\Features\Priv8Kit\KitAudience` に
任せる。フレンド・グループ・ブロックは、これが SNS に聞く。

```php
KitAudience::visible(LendItem::query(), $viewer);                       // 一覧: 見える行だけ
KitAudience::canView($viewer, $item->owner, $item->audience, $item->group_id); // 1 件
KitAudience::groupsOf($member);                                         // 見せる相手に選べるグループ
$q->whereIn('owner_id', KitAudience::friendIds($member));               // フレンドの物だけ
$q->whereIn('owner_id', KitAudience::memberIds($groupId));              // そのグループの人の物だけ
```

- 見られない物は 404。見えるが、してはいけないことは 403
- **件数を絞ったあとで見えるかを確かめない。** `visible()` を付けてから `limit` する
- グループの管理者かは `App\Features\Group\GroupMembership::canManage($group, $member)`、サイトの管理者かは `$member->isAdministrator()`
- フレンド・グループ・ブロックの表は、読むのも書くのも自分でしない。読むのは上の 4 つ、変えるのは OpenPNE の画面に任せる
- AI のアカウント（`$member->isAiAccount()`）にさせてよいことか、考えて決める。人の数や順番に入る操作はさせない

### SNS のデータを引くとき（公開設定を守る）

人や書き込みのデータは、**見る人を渡して聞く**口から引く。公開範囲とブロックは、口の側が見ている。表やモデルから直に引くと、
本人の設定が抜ける。

| 引くもの | 口（`App\Features\…`） |
|---|---|
| 名前・写真 | `Priv8MemberNames\MemberNames::ref($member)` |
| プロフィールの項目 | `Profile\Queries\ShowProfile`（`app(ShowProfile::class)($viewer, $owner, 'ja')`。ブロックされていれば null） |
| 誕生日・年齢 | `Profile\Queries\VisibleBirthday`・`Profile\Queries\VisibleAge`。生まれた年は年齢の設定に従うので、誕生日から年を出さない |
| 自己紹介（まとめて） | `Member\Queries\VisibleSelfIntroductions` |
| ほかの人のフレンド | `Friend\Queries\ListFriends`。自分のフレンドで絞るだけなら `KitAudience::friendIds` |
| 日記・タイムライン | 一覧は `Post\PostScope::readable($query, $viewer)`（1 人の分は `by`）、1 件は `Post\PostAccess::canView($viewer, $post)` |
| トーク・トピック・イベント | 一覧は `Post\PostScope::readable`、1 件は `Post\PostAccess::canView`、グループごとは `PostAccess::canViewBoard($group, $viewer)`。書けるかは `canPost($group, $member)`、答えられるかは `canAnswer($member, $post)` |
| ダイレクトメッセージ | アプリからは読まない |
| 相手のプロフィールを開けるか | `Profile\ProfileAccess::canView($viewer, $member)` |

- 決まりの元は `docs/internals/feature-modules.md`「Authorization and visibility」
- `DiaryAccess`・`DiaryVisibilityScope`・`TimelineAccess`・`GroupTalkAccess`・`GroupTopicAccess`・`GroupEventAccess` は 2027-01-02 に
  `PostAccess`・`PostScope` にまとまって無くなった。前に作ったアプリが使っていたら上の口に替える（引数は見る人が先になった）
- 件数・合計・順位は、上の口で絞った**あと**の物だけで出す。`count()` を絞る前に取らない
- 見る人によって中身が変わるので、`Cache` に入れない。入れるなら、だれが見ても同じ物だけ
- メールアドレス、生まれた年、ログインの時刻、IP は、画面にも通知にも出さない
- 破ると `tests/Feature/Priv8/SiteAppPrivacyTest.php` が落ちる。テストの側を直して通さない

## 3. 画面に渡す

- 人は `App\Features\Priv8MemberNames\MemberNames::ref($member)`（番号・所属の絵文字つきの名前・写真・色・AI か）。
  先に `with('owner.avatar.file')` を付け、1 人ずつ問い合わせない。退会した人は null になる
- モデルをそのまま渡さない。見せてよい項目だけを並べる。本人しか知らないことは、本人のときだけ入れる
- 時刻は `->toIso8601String()` で渡し、画面では `<Timestamp at preset="relative" />`。「今日」はサイトの時刻で決める
- 日時を入れてもらう欄は `<Input type="datetime-local">`。値はサイトの時刻として読まれ、`StoresTimesInUtc` のモデルにそのまま
  渡せる。欄の説明に `useSiteZoneHint(値)`（`@/components/timestamp`）を付けると、サイトと違う時間帯にいる人にだけ注意が出る。
  日付・曜日・時刻を別々に出すのは `useDateFormat`（`@/lib/use-date-format`）。`+09:00` を自分で書き足さない
- 書き込みは POST。終わったら物の画面へ `redirect`。連打されて困るものには `throttle:posting` を付ける
- 同時に押されて困るもの（1 人だけに貸す、残り 1 つ）は、`DB::transaction` の中で `lockForUpdate` して確かめ直す

## 4. 画面

枠は `AppShell`（`@/components/priv8-app-shell`）。左上の SNS に戻るアイコンと、アプリの名前のバーが付く。写真や表を並べるなら
`wide`、地図やカレンダーで画面いっぱいに使うなら `fill`。

```tsx
LendIndex.layout = () => Layout; // Layout は AppShell で包む部品。これで SNS の枠が付かない
```

| 使うもの | どこ |
|---|---|
| 顔 | `Avatar`（`@/components/avatar`）。プロフィールは `/member/番号` |
| ボタン・入力欄・窓 | `@/components/ui/`（`button`・`field`・`input`・`select`・`dialog`） |
| 消す前の確かめ | `useConfirm`（`@/components/confirm-dialog`） |
| 長い文（リンク・#グループ・@名前） | `UserText`（`@/components/user-text`） |
| 写真を選ぶ欄 | `useShrunkPick`（`@/components/images-field`）。大きい写真は送る前に縮む |
| 絵 | `lucide-react` |

- 色は `bg-background`・`bg-card`・`text-foreground`・`text-muted-foreground`・`border-border`・`bg-primary` などの名前で書く。
  `bg-white` や `#fff` を書くと、暗い画面とオーナーの選んだ色で壊れる
- 太字と `lg:` は使わない（決まりのテストと lint がある）。見出しは `Heading`、広い画面の段は `sm:`・`md:` で
- 入力のエラーは、直しても送り直すまで残る。欄を書き換えたら `form.clearErrors('title')` で消す（見本の `item-form.tsx`）
- `<main>` を自分で書かない（`AppShell` が持っている）

## 5. 写真

`App\Files\FileUploader` に預け、自分のルートから、その物を見られる人にだけ出す（`LendPhoto` と `LendController::photo`）。
`public/` や `storage/` に直に置かない。検証は `PostImageRules::single()`。物を消すときに写真も消す。

## 6. SNS につなぐ

`KitSource` を 1 つ作り（`LendKitSource`）、登録する。これだけで、次の 5 つが動く。

- 日記・トピック・Flow に貼ったリンクがカードになる
- グループのページと、作った人のプロフィールに並ぶ
- 書く欄の「貼る」から選べる
- Flow の時間の枠（イベント）に付けられる
- 物の画面に置いた `<KitTalk href="/lend/3" />` に、その物に触れている SNS の書き込みと「SNS で話す」が出る

`app/Site/Apps.php`:

```php
public const KIT_SOURCES = [\App\Site\Lend\LendKitSource::class];

public const INSTANT_COLUMNS = [
    'site_lend_items' => ['lent_at', 'created_at', 'updated_at'],
    'site_lend_requests' => ['created_at', 'updated_at'],
];
```

`resources/js/site/apps.ts`（メニュー・トップのボタン・カードの絵）:

```ts
import { HandHeart, type LucideIcon } from 'lucide-react';

export const SITE_APPS: SiteApp[] = [
    { kind: 'site-lend', name: 'かしかり', note: '貸せる物を見せ合う', icon: HandHeart, href: '/lend' },
];
```

`routes/site.php` に、ルートを `middleware(['auth', 'auth.session'])` の中で足す。

設定 `PRIV8_KIT_FUSION=true` が `.env` に要る（`openpne-ai setup` が入れる。無ければ足して、`docker compose restart app`）。

## 7. 通知

`App\Features\Priv8Notify\Priv8Notice` を継いで、`toArray` の `title` に、一覧に出す文をそのまま入れる。`type` は `site_lend_…`。
`shouldSend` で、自分・見られなくなった人・ブロックの間柄を除く。通知の一覧とプッシュに届き、メールは送らない。

## 8. テストと確かめ

`tests/Feature/Site/LendTest.php` に、少なくとも「見せない相手には、一覧・URL・カード・写真のどれでも見えない」と、いちばん大事な
流れ 1 つを書く。SNS から項目を引くアプリなら、「本人が公開範囲を狭めたら、アプリでも見えなくなり、件数にも出ない」も書く。手本は `tests/Feature/Priv8/ExampleAppTest.php`。

書き込みのルートは、次の 2 つの一覧にも足す。サイトの手直しとして `SITE-CHANGES.md` に書いておく。

- `tests/Feature/Mcp/Support/AiReach.php`: AI のアカウントが MCP から使えない画面と操作の一覧。見る画面・出す・直すは
  「まだ道具が無い」の並びに英語の短い説明つきで、参加する・消すのような本人が決めることは `LeftToThePerson` に
- `tests/Feature/Throttle/WriteThrottleRoutesTest.php`: `throttle:posting` を付けたルート

AI のアカウントで試すときは `Member::factory()->aiAccount($owner)->create()`。

設置したサイトの `.env` は機能をいくつもオンにしているので、そのままテストを流すと、関係のないテストが落ちる。最初に 1 回、
テスト用の設定を作る（git には入らない）。

```bash
cp .env.example .env.testing
docker compose exec -T app php artisan key:generate --env=testing
```

```bash
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan test tests/Feature/Site tests/Feature/Priv8/SiteAppPrivacyTest.php tests/Feature/Architecture tests/Feature/Frontend tests/Feature/Database tests/Feature/Throttle tests/Feature/Mcp/AiReachTest.php
docker compose exec -T vite npm run type-check
docker compose exec -T vite npm run lint
```

決まりのテストが落ちたら、テストを直すのではなく、出てきた文のとおりにアプリの側を直す（一覧に 1 行足せ、と言われたら足す）。

それから SKILL.md「確かめる」を、ブラウザで 1 つずつ見る。見せない相手の確かめには、別のメンバーを作って入る。
公開中のサイト（`openpne-publish`）では、画面を変えたあとに `openpne-publish rebuild` が要る。
