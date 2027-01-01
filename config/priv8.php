<?php

use App\Support\Priv8SiteSettings;

/*
 * priv8 の機能の設定。上流の config に手を入れないよう、ここにまとめる。
 * サイトごとのオン・オフは config/priv8_sites.php に書く（書いた項目は shared/.env より優先される。ファイルは無くてもよい）。
 */
return Priv8SiteSettings::apply([
    // 本文の `#グループ名` をそのグループへのリンクにする（App\Support\GroupTags）。
    'group_tags' => (bool) env('PRIV8_GROUP_TAGS', true),

    // タイムラインの `#語` ハッシュタグ。priv8 では `#` をグループの指定に使うので既定で切る
    // （TimelinePost::linkableTags()）。保存時の解析は上流のまま行うので、戻せばそのまま出る。
    'hashtags' => (bool) env('PRIV8_HASHTAGS', false),

    // ナビからタイムラインを、グループの入口の見出しからトピック・イベントのタブを消す（機能は切らない）
    'nav_trim' => (bool) env('PRIV8_NAV_TRIM', true),

    // サイドメニュー（ナビ）から外す項目のリンク先。カンマ区切り（例: /map,/forms）。機能そのものは使えるまま
    // （トップのアクションや直接のリンクからは開ける）。2026-12-16、メンバーのいるサイトで Stock と Form を外すため
    // イベントを作れるグループの id（SNS 全体のイベント用。全員が入る is_default のグループにする）。空ならどのグループでも作れる（上流のまま）。
    // ほかのグループの画面からはイベントの入口が消える（App\Features\Priv8SiteEvents、2026-12-16）
    'site_events_group' => env('PRIV8_SITE_EVENTS_GROUP'),

    // 前の名前の /wiki は /stock と読む
    'nav_hidden' => array_values(array_filter(array_map(fn (string $href): string => trim($href) === '/wiki' ? '/stock' : trim($href), explode(',', (string) env('PRIV8_NAV_HIDDEN', ''))))),

    // 呼び名の試し: 日本語のサーバーの文言（通知・メール）で「トーク」を「フロー」と呼ぶ
    'flow_wording' => (bool) env('PRIV8_FLOW_WORDING', true),

    // トークの画面（/groups/{id}/talk）を開いたら、同じグループの Flow へ送る（talk-to-flow、App\Features\Priv8Flow\TalkToFlow）。既定はオフ
    'talk_to_flow' => (bool) env('PRIV8_TALK_TO_FLOW', false),

    // Flow の時間の枠（上の帯と、タイムラインの開始・終わりの線、flow-time-slots-proto）。試作なので既定はオフ、priv8 だけオン
    'flow_time_slots' => (bool) env('PRIV8_FLOW_TIME_SLOTS', false),

    // 当番（flow-shifts）。時間の枠に役目と人数を足し、手を挙げる・足りない順の一覧・前日の催促。時間の枠がオンのときだけ効く。既定はオフ
    'flow_shifts' => (bool) env('PRIV8_FLOW_SHIFTS', false),

    // 当番の呼び名（Kiez Burn の調べ #12）。カンマ区切りで「当番・役目・世話役」の順。サイトごとに言い換える
    'shift_words' => env('PRIV8_SHIFT_WORDS', '当番,役目,世話役'),

    // 監査ログの最小形（Kiez Burn の調べ #10）。「誰が・いつ・誰の・何を」を足すだけの表に残す。既定はオフ
    'audit' => (bool) env('PRIV8_AUDIT', false),

    // 時間の枠を1巻の巻物に見せる（枠の間の背景色と、終わりの締めのカード、flow-slot-scroll）。時間の枠がオンのときだけ効く。既定はオフ
    'flow_slot_scroll' => (bool) env('PRIV8_FLOW_SLOT_SCROLL', false),

    // 予定の終わりに「終わりますか？」と聞き、答えを待つ分（flow-slot-ask-end）。0 なら聞かずに、予定の時刻で終わる（既定）。
    // 誰も答えなければ、この分だけ待って終わる
    'flow_slot_ask_end' => max(0, (int) env('PRIV8_FLOW_SLOT_ASK_END', 0)),

    // 時間の枠の挿絵を頼む、OpenPNE の挿絵のサーバー（flow-slot-illustration、App\Features\Priv8Flow\SlotArt）。
    // 空なら使わない（既定）。送るのは題名と種類だけ
    'slot_art_server' => env('PRIV8_SLOT_ART_SERVER'),

    // プライベートチャンネル（flow-private-channel、App\Features\Priv8PrivateChannel）。本人と本人が誘った AI だけのチャンネルを
    // 1人に1つ自動で用意し、通知の控えを残す。既定はオフ
    'private_channel' => (bool) env('PRIV8_PRIVATE_CHANNEL', false),

    // Flow のお知らせ（@everyone、flow-announcements-proto）。試作なので既定はオフ、priv8 だけオン。
    // group はお知らせを写す全員のグループの id（空なら写さず、元の書き込みへ案内する）。上限はサイト全体で数える（日本時間の日・暦の月）
    'flow_announcements' => (bool) env('PRIV8_FLOW_ANNOUNCEMENTS', false),
    'flow_announcements_group' => env('PRIV8_FLOW_ANNOUNCEMENTS_GROUP') === null ? null : (int) env('PRIV8_FLOW_ANNOUNCEMENTS_GROUP'),
    'flow_announcements_daily' => (int) env('PRIV8_FLOW_ANNOUNCEMENTS_DAILY', 2),
    'flow_announcements_monthly' => (int) env('PRIV8_FLOW_ANNOUNCEMENTS_MONTHLY', 10),

    // 基本3ページ（マイページ /home・メンバー・グループ）を「立体化」の画面で出す（App\Features\Priv8Pages）。
    // 切れば上流の画面に戻る。/home は切ると今のトップ（/）へ移る
    'basic_pages' => (bool) env('PRIV8_BASIC_PAGES', true),

    // アンケート（App\Features\Priv8Forms、/forms）。Google フォームのように質問を並べて答えを集める専用の画面
    'forms' => (bool) env('PRIV8_FORMS', true),

    // チケット購入（App\Features\Priv8Tickets、/tickets、2026-12-23）。買えるのは SNS のメンバーだけ
    'tickets' => (bool) env('PRIV8_TICKETS', true),

    // Pay.jp の鍵（App\Features\Priv8Tickets\Payjp）。どちらか空なら決済を止め、画面で案内する。
    // 本番の鍵（pk_live_・sk_live_）は allow_live を true にしない限り使わない
    'payjp' => [
        'public_key' => env('PAYJP_PUBLIC_KEY', ''),
        'secret_key' => env('PAYJP_SECRET_KEY', ''),
        'allow_live' => (bool) env('PAYJP_ALLOW_LIVE', false),
        // 手元のブラウザーでの通しの確認用の偽の決済（Pay.jp に何も送らない）。APP_ENV=local のときだけ効く
        'fake' => env('APP_ENV') === 'local' && (bool) env('PAYJP_FAKE', false),
        // 3D セキュア（本人認証）。支払いを作るときに three_d_secure を付け、画面で認証のウィンドウを開く
        'three_d_secure' => (bool) env('PAYJP_THREE_D_SECURE', true),
        // 決済待ちのまま残った注文の在庫を戻すまでの分（ReleaseStaleTicketOrders、5分おき）
        'stale_minutes' => (int) env('PAYJP_STALE_MINUTES', 30),
    ],

    // Stock（App\Features\Priv8Stock、/stock）。長く残す情報をまとめる、SNS 全体で1つのページの集まり。表示は Parsoid（wikimedia/parsoid）。
    // 2026-12-26 に Wiki から名前を変えた（大家）。前の名前の PRIV8_WIKI が shared/.env に残っていれば、それも読む
    'stock' => (bool) env('PRIV8_STOCK', env('PRIV8_WIKI', true)),

    // AI 管理人（App\Features\Priv8AiManager、2026-12-23）。切ると、グループを書き換える priv8:group:* のコマンドは
    // 断り、操作の記録のページ（/priv8/ai-manager/log）は 404 になる。一覧・記録を見るだけのコマンドと、記録の表は残る
    'ai_manager' => (bool) env('PRIV8_AI_MANAGER', true),

    // Flow の投稿を HQ にすぐ知らせる webhook（App\Features\Priv8HqWebhook）。
    // URL・秘密・グループ（カンマ区切りの group id）が揃ったときだけ送る。本文は送らない
    'hq_webhook' => [
        'url' => env('PRIV8_HQ_WEBHOOK_URL'),
        'secret' => env('PRIV8_HQ_WEBHOOK_SECRET'),
        'groups' => array_values(array_filter(array_map('intval', explode(',', (string) env('PRIV8_HQ_WEBHOOK_GROUPS', ''))))),
    ],

    // Discord でのログイン（App\Features\Priv8DiscordLogin、/auth/discord）。
    // 3つ（アプリの ID・シークレット・サーバーの ID）が揃ったときだけログインの画面にボタンが出る。
    // Discord のアプリの OAuth2 のリダイレクト先に https://<このサイト>/auth/discord/callback を足しておくこと
    'discord_login' => [
        'client_id' => env('PRIV8_DISCORD_CLIENT_ID'),
        'client_secret' => env('PRIV8_DISCORD_CLIENT_SECRET'),
        'guild_id' => env('PRIV8_DISCORD_GUILD_ID'),
        // カンマ区切りのロールの ID。空なら、サーバーに参加している人なら誰でも
        'role_ids' => env('PRIV8_DISCORD_ROLE_IDS', ''),
    ],

    // 画面の確認用のログイン（App\Features\Priv8CheckLogin）。既定はオフ。オンにすると、サーバーの中の priv8:check-login が
    // 確認専用のメンバーの1回限りのリンクを出せる。ログインは見るだけで、短い時間で切れる
    'check_login' => (bool) env('PRIV8_CHECK_LOGIN', false),

    // マップ（App\Features\Priv8Maps、/map）。OpenStreetMap にピン・線・面を重ね、会場の施設・設備・区画を残す
    'maps' => (bool) env('PRIV8_MAPS', true),

    // SNS とジェネリックアプリの融合（kit-fusion、App\Features\Priv8Kit の KitSource・KitRefs）。/kit/cards・/kit/things・/kit/refs と、
    // それを使う画面をまとめて入り切りする。既定はオフ
    'kit_fusion' => (bool) env('PRIV8_KIT_FUSION', false),

    // 物の節目を Flow の会話に 1 行で挟む（kit-moments、App\Features\Priv8Kit\KitMoments）: アンケートの締め切り・チケットの販売開始。
    // 既定はオフ。kit_fusion もオンのときだけ動く
    'kit_moments' => (bool) env('PRIV8_KIT_MOMENTS', false),

    // イベント（時間の枠）に、チケット・マップ・アンケート・あとの Stock をまとめる（flow-event-things、App\Features\Priv8Flow\SlotThings）。
    // 既定はオフ。flow_time_slots と kit_fusion もオンのときだけ動く
    'flow_event_things' => (bool) env('PRIV8_FLOW_EVENT_THINGS', false),

    // マップの付箋の一覧（map-note-list）。既定はオフで、レイヤーのパネルに入口が出ない
    'map_note_list' => (bool) env('PRIV8_MAP_NOTE_LIST', false),

    // マップの付箋と SNS のつなぎ（map-note-notify・map-note-link-card）。既定はオフ。オンにすると、自分の付箋への返信・解決が
    // お知らせに届き、付箋のリンクを本文に貼るとカードになる
    'map_note_social' => (bool) env('PRIV8_MAP_NOTE_SOCIAL', false),

    // Stock・Form・Map・チケットを MCP から使う道具（kit-mcp、App\Features\Priv8Kit\Mcp\KitTools）。既定はオフ。
    // オンにすると、AI が自分のアカウントで見える範囲を読み、Stock を書き、アンケートに答え、付箋を貼って返信できる
    'kit_mcp' => (bool) env('PRIV8_KIT_MCP', false),

    // SNS 本体の、上流の MCP にまだ無い操作の道具（priv8-mcp、App\Features\Priv8SnsMcp\SnsTools）。既定はオフ。
    // オンにすると、グループに入る／抜ける・友だちの一覧・日記を消すを MCP から使える
    'sns_mcp' => (bool) env('PRIV8_SNS_MCP', false),

    // 管理人へのお願い（manager-ask、App\Features\Priv8Manager\ManagerDesk）。Flow で「管理人さん、…して」と書くと、AI 管理人が変えるものを
    // 見せ、決められる人が押したら変え、あとから元に戻せる。既定はオフ。ai_manager もオンのときだけ動く
    'manager_ask' => (bool) env('PRIV8_MANAGER_ASK', false),

    // 管理人が、頼んだ人の権限を見ずに、人が画面でできることを何でもでき、何でも読める形（manager-power、App\Features\Priv8Manager\Power\ManagerPower、
    // 2026-12-25）。ほかの人がいるサイトではオンにしない。オンにしても、priv8 のほかのサイトと、SNS の管理者でない人がログインしたことのあるサイトでは動かない
    'manager_power' => (bool) env('PRIV8_MANAGER_POWER', false),
    // メンバーのいるサイトで使うとき、この時刻（UNIX 時刻の秒）までに登録した人だけの場とみなす。あとから新しい人が登録したら止まって、SNS の管理者に知らせる。
    // その人にも使わせてよければ、時刻を進めてデプロイする。0 なら、SNS の管理者のほかにログインした人がいたら止まる（priv8）
    'manager_power_members_until' => (int) env('PRIV8_MANAGER_POWER_MEMBERS_UNTIL', 0),

    // 管理人に SNS 全体の色と背景を頼む（manager-look、App\Features\Priv8Look）。頼んだ人だけが先に試着し、「これにする」で全員に広がる。
    // manager_ask もオンのときだけ効く。オフにすると、着ていた見た目も外れる（記録は残る）
    'manager_look' => (bool) env('PRIV8_MANAGER_LOOK', false),

    // 管理人に、会話へ貼った画像への差し替えを頼む（manager-image、App\Features\Priv8Manager\Site\PictureChanges）。グループのアイコン・ロゴ・ファビコン・
    // ログインページ・メンバーの写真・SNS の背景。manager_power も動いているときだけ頼める。オフにすると、ログインページの画像と Flow のグループの画像は隠れる
    'manager_image' => (bool) env('PRIV8_MANAGER_IMAGE', false),

    // 管理人室（manager-room、App\Features\Priv8Manager\ManagerRoom）。Flow のいちばん上に、管理人に頼む部屋を 1 つ置き、頼みはそこだけで受ける。
    // manager_ask もオンのときだけ効く。オフにすると、部屋はふつうのグループとして残り、頼みはどのチャンネルでも受ける
    'manager_room' => (bool) env('PRIV8_MANAGER_ROOM', false),

    // 最初の案内（manager-welcome、App\Features\Priv8Manager\Welcome\WelcomeTour）。設置した人が初めてログインすると、管理人室で管理人が呼びかけ、
    // 見た目・名前・最初の部屋を 1 つずつ一緒に決める。もう人や書き込みのある SNS では自分からは始めず、管理人室のボタンで始める。manager_room もオンのときだけ
    'manager_welcome' => (bool) env('PRIV8_MANAGER_WELCOME', false),

    // この SNS を入れた AI が、同じ PC の見張り役（.agents/skills/openpne-local）を通して管理人室で話す（manager-local、
    // App\Features\Priv8Manager\Reader\LocalReader）。管理人は DM も日記も書かない。manager_room がオンで、manager_power がオフのときだけ
    'manager_local' => (bool) env('PRIV8_MANAGER_LOCAL', false),

    // 管理人が、新しい人を出迎え、オーナーに頼まれたら毎日見回る（manager-care、App\Features\Priv8Manager\Care\ManagerCare）。manager_local も動いているときだけ。
    // 見回りは知らせるだけで、消したり止めたりしない
    'manager_care' => (bool) env('PRIV8_MANAGER_CARE', false),

    // 隠した部屋を作れるようにする（secret-room、App\Features\Priv8SecretRoom）。入っていない人には、一覧・検索・プロフィール・通知のどこにも出ない。
    // オフにしても、すでに隠した部屋は隠れたまま
    'secret_room' => (bool) env('PRIV8_SECRET_ROOM', false),

    // 設置した直後の相談とオーナーへの知らせを、オーナーと管理人だけの部屋で行う（manager-owner-room、App\Features\Priv8Manager\OwnerRoom）。
    // manager_local と secret_room も動いているときだけ
    'manager_owner_room' => (bool) env('PRIV8_MANAGER_OWNER_ROOM', false),

    // 管理人が最初のトピックで、オーナーの呼び名を聞く（owner-name、App\Features\Priv8Manager\Welcome\OwnerName）。manager_local が動いているときだけ
    'manager_ask_name' => (bool) env('PRIV8_MANAGER_ASK_NAME', false),

    // 選んだ色を、ホームの大きな絵と Stock の画面にも通す（look-reach）。色も見た目も変えていないサイトでは、今までどおり
    'look_reach' => (bool) env('PRIV8_LOOK_REACH', false),

    // 管理人に、アプリ（Stock・Map・Form など）の出し入れを頼む（manager-apps、App\Features\Priv8Site\SiteApps）。manager_power も動いているときだけ頼める。
    // オフにすると、出し入れは無かったことになり、上の設定のまま動く
    'manager_apps' => (bool) env('PRIV8_MANAGER_APPS', false),

    // アンケートの「送ったあとに出す文」と「先着の人数」（form-after-submit、App\Features\Priv8Forms\Form）。既定はオフ。
    // オフにすると設定の欄が消え、決めてあった文と人数も効かなくなる（列の中身は残る）
    'form_finish' => (bool) env('PRIV8_FORM_FINISH', false),

    // 無料の AI が同居する家（ai-house、App\Features\Priv8House）。/house で、だれがどの部屋で何をしているかが見える。
    // オフにすると画面が消え、住んでいる AI は何も読めず何も書けない（AI アカウントと書き込みは残る）
    'house' => (bool) env('PRIV8_HOUSE', false),

    // 家の無料の AI を、このサーバーのスケジューラーが起こす（ai-house、App\Features\Priv8House\HouseWaker）。API の鍵は /house で入れる。
    // 別の機械から起こすなら、二重に起こさないようにオフにする
    'house_wake' => (bool) env('PRIV8_HOUSE_WAKE', false),

    // 定期実行の bot（config/priv8_bots.php）の調子を、グループへの参加で表す（name-signs、App\Features\Priv8House\HouseHealth）。動いている bot は「AI 正常」🟢、
    // 困っている bot は「AI トラブル」⚠️ に自動で入り、名前の後ろに出る。オフにするとどちらの絵文字も出ない（グループは残る）
    'ai_status' => (bool) env('PRIV8_AI_STATUS', false),

    // バッジにするグループの絵文字を、日記・トピック・メッセージなど SNS の画面でも名前の後ろに出す（name-signs、App\Features\Priv8MemberNames）。
    // オフなら今までどおり、Flow などのアプリとプロフィールにだけ出る
    'name_signs' => (bool) env('PRIV8_NAME_SIGNS', false),

    // ランチランダマイザー（App\Features\Priv8Lunch、/lunch）。平日の決まった時刻に声をかけ、くじでランチの組を決める。既定はオフ。
    // オンにしても、サイトの管理者が /lunch で始めるか、管理人に頼むまで、何も起きない
    'lunch' => (bool) env('PRIV8_LUNCH', false),

    // マップを新しく作ったときの既定。背景のタイルはマップごとにも変えられる。OSM の標準タイルを使うときは
    // Tile Usage Policy（https://operations.osmfoundation.org/policies/tiles/）を守る: 見ている範囲だけを取り、
    // 先読み・一括の取得・オフライン用の保存はしない
    'map' => [
        // 東京駅
        'center_lat' => (float) env('PRIV8_MAP_CENTER_LAT', 35.681236),
        'center_lng' => (float) env('PRIV8_MAP_CENTER_LNG', 139.767125),
        'zoom' => (int) env('PRIV8_MAP_ZOOM', 18),
        'tile_url' => env('PRIV8_MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'tile_attribution' => env('PRIV8_MAP_TILE_ATTRIBUTION', '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'),
        // タイルの最大のズーム（OSM の標準タイルは 19 まで）
        'max_zoom' => (int) env('PRIV8_MAP_MAX_ZOOM', 19),
        'default_layers' => [
            ['name' => '施設', 'color' => '#2563eb', 'icon' => '🏠'],
            ['name' => '設備', 'color' => '#d97706', 'icon' => '⚡'],
            ['name' => 'インフラ', 'color' => '#0891b2', 'icon' => '🔧'],
            ['name' => 'アート', 'color' => '#db2777', 'icon' => '🎨'],
            ['name' => '区画', 'color' => '#16a34a', 'icon' => '⬛'],
            ['name' => '安全・危険情報', 'color' => '#dc2626', 'icon' => '⚠️'],
            ['name' => '運営拠点', 'color' => '#7c3aed', 'icon' => '🚩'],
        ],
    ],
], is_file(__DIR__.'/priv8_sites.php') ? require __DIR__.'/priv8_sites.php' : [], env('APP_URL'));
