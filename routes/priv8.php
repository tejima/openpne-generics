<?php

use App\Features\Group\GroupController;
use App\Features\Home\HomeController;
use App\Features\Priv8AiManager\OperationLogController;
use App\Features\Priv8CheckLogin\CheckLoginController;
use App\Features\Priv8Circulars\CircularController;
use App\Features\Priv8Circulars\EnsureCircularsEnabled;
use App\Features\Priv8DiscordLogin\DiscordLoginController;
use App\Features\Priv8Flow\FlowAnnouncementController;
use App\Features\Priv8Flow\FlowChoiceController;
use App\Features\Priv8Flow\FlowController;
use App\Features\Priv8Flow\FlowShiftController;
use App\Features\Priv8Flow\FlowSlotController;
use App\Features\Priv8Forms\EnsureFormsEnabled;
use App\Features\Priv8Forms\FormController;
use App\Features\Priv8House\HouseController;
use App\Features\Priv8House\HouseKey;
use App\Features\Priv8House\Mcp\HouseServer;
use App\Features\Priv8InvitePoster\InvitePosterController;
use App\Features\Priv8Kit\KitComposeController;
use App\Features\Priv8Kit\KitController;
use App\Features\Priv8Kit\KitMomentsController;
use App\Features\Priv8Kit\KitPlacesController;
use App\Features\Priv8Kit\KitThingsController;
use App\Features\Priv8Look\LookController;
use App\Features\Priv8Manager\Care\RoundsController;
use App\Features\Priv8Manager\Welcome\OwnerNameController;
use App\Features\Priv8Manager\Welcome\WelcomeController;
use App\Features\Priv8Maps\EnsureMapsEnabled;
use App\Features\Priv8Maps\MapController;
use App\Features\Priv8Maps\MapNoteController;
use App\Features\Priv8Nav\LinkPageController;
use App\Features\Priv8Nav\LinkPages;
use App\Features\Priv8Pages\TopController;
use App\Features\Priv8PrivateChannel\PrivateChannelController;
use App\Features\Priv8SiteAdminMembers\Priv8GroupMemberManageController;
use App\Features\Priv8Stock\EnsureStockEnabled;
use App\Features\Priv8Stock\OldStockUrlController;
use App\Features\Priv8Stock\StockController;
use App\Features\Priv8Tickets\EnsureTicketsEnabled;
use App\Features\Priv8Tickets\TicketController;
use App\Features\Profile\ProfileController;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureMemberInviteAllowed;
use App\Http\Middleware\RedirectOpenpne2Urls;
use App\Http\Middleware\RefuseLongMcpBody;
use App\Models\Member;
use App\Support\SurfaceResolver;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * priv8 で足したルート。上流の routes/web.php には読み込みの1行だけを足す。
 */

// Discord でのログイン（App\Features\Priv8DiscordLogin）。ログインしていない人だけ
Route::middleware(['guest:member', 'throttle:login'])->controller(DiscordLoginController::class)->group(function () {
    Route::get('/auth/discord', 'redirect')->name('priv8.discord.redirect');
    Route::get('/auth/discord/callback', 'callback')->name('priv8.discord.callback');
});

// 画面の確認用のログイン（App\Features\Priv8CheckLogin）。1回限りのリンクだけ。設定がオフなら 404
Route::middleware(['guest:member', 'throttle:login'])
    ->get('/priv8/check-login/{token}', CheckLoginController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('priv8.check-login');

// ナビとトップのリンク集を書く画面（App\Features\Priv8Nav）。管理者だけ
Route::middleware(['auth', 'auth.session'])->prefix('priv8/links')->controller(LinkPageController::class)->group(function () {
    Route::get('/{key}', 'edit')->whereIn('key', LinkPages::keys())->name('priv8.links.edit');
    Route::post('/{key}', 'save')->whereIn('key', LinkPages::keys())->name('priv8.links.save');
});

// Stock（App\Features\Priv8Stock、/stock）。全体公開のページはログインしていない人も読める
Route::middleware([EnsureStockEnabled::class])->controller(StockController::class)->group(function () {
    Route::get('/stock', 'home')->name('priv8.stock.home');
    Route::get('/stock-file/{name}', 'file')->where('name', '.+')->name('priv8.stock.file');
    Route::middleware(['auth', 'auth.session'])->group(function () {
        Route::post('/stock-api/preview', 'preview')->name('priv8.stock.preview');
        Route::get('/stock-api/suggest', 'suggest')->name('priv8.stock.suggest');
        Route::get('/stock-api/edit', 'editModel')->name('priv8.stock.edit-model');
        Route::post('/stock-api/upload', 'upload')->name('priv8.stock.upload');
        Route::post('/stock-api/move', 'move')->name('priv8.stock.move');
        Route::post('/stock-api/publish', 'publish')->name('priv8.stock.publish');
        Route::post('/stock-api/watch', 'watch')->name('priv8.stock.watch');
        Route::post('/stock/{title}', 'save')->where('title', '.+')->name('priv8.stock.save');
    });
    Route::get('/stock/{title}', 'show')->where('title', '.+')->name('priv8.stock.show');
});

// 名前を変える前（2026-12-26 まで）の URL。書き込みや通知に残っているので、新しい URL へ送り続ける
Route::any('/{old}/{rest?}', OldStockUrlController::class)
    ->whereIn('old', ['wiki', 'wiki-file', 'wiki-api'])->where('rest', '.*')->name('priv8.stock.old-url');

// アンケート（App\Features\Priv8Forms、/forms）。ログインしたメンバーだけ
Route::middleware(['auth', 'auth.session', EnsureFormsEnabled::class])
    ->prefix('forms')
    ->controller(FormController::class)
    ->group(function () {
        Route::get('/', 'index')->name('priv8.forms.index');
        Route::post('/create', 'store')->name('priv8.forms.store');
        Route::get('/{form}', 'show')->whereNumber('form')->name('priv8.forms.show');
        Route::post('/{form}/respond', 'respond')->whereNumber('form')->name('priv8.forms.respond');
        Route::get('/{form}/edit', 'edit')->whereNumber('form')->name('priv8.forms.edit');
        Route::post('/{form}/save', 'save')->whereNumber('form')->name('priv8.forms.save');
        Route::post('/{form}/status', 'status')->whereNumber('form')->name('priv8.forms.status');
        Route::post('/{form}/delete', 'destroy')->whereNumber('form')->name('priv8.forms.delete');
        Route::post('/{form}/copy', 'copy')->whereNumber('form')->name('priv8.forms.copy');
        Route::get('/{form}/card', 'card')->whereNumber('form')->name('priv8.forms.card');
        Route::get('/{form}/results', 'results')->whereNumber('form')->name('priv8.forms.results');
        Route::get('/{form}/results.csv', 'csv')->whereNumber('form')->name('priv8.forms.csv');
        Route::post('/{form}/responses/{response}/delete', 'destroyResponse')->whereNumber(['form', 'response'])->name('priv8.forms.responses.delete');
    });

// 回覧板（App\Features\Priv8Circulars、/circulars）。ログインしたメンバーだけ
Route::middleware(['auth', 'auth.session', EnsureCircularsEnabled::class])
    ->prefix('circulars')
    ->controller(CircularController::class)
    ->group(function () {
        Route::get('/', 'index')->name('priv8.circulars.index');
        Route::post('/', 'store')->middleware('throttle:posting')->name('priv8.circulars.store');
        Route::get('/{circular}', 'show')->whereNumber('circular')->name('priv8.circulars.show');
        Route::post('/{circular}/seen', 'seen')->whereNumber('circular')->name('priv8.circulars.seen');
        Route::post('/{circular}/remind', 'remind')->whereNumber('circular')->name('priv8.circulars.remind');
        Route::post('/{circular}/delete', 'destroy')->whereNumber('circular')->name('priv8.circulars.delete');
    });

// 招待リンクの貼り紙（App\Features\Priv8InvitePoster）。招待の画面を開ける人だけ
Route::middleware(['auth', 'auth.session', EnsureMemberInviteAllowed::class])
    ->get('/invite/links/{inviteLink}/poster', InvitePosterController::class)
    ->whereNumber('inviteLink')->name('priv8.invite.poster');

// チケット購入（App\Features\Priv8Tickets、/tickets）。ログインしたメンバーだけ。決済は Pay.jp
Route::middleware(['auth', 'auth.session', EnsureTicketsEnabled::class])
    ->prefix('tickets')
    ->controller(TicketController::class)
    ->group(function () {
        Route::get('/', 'index')->name('priv8.tickets.index');
        Route::get('/mine', 'mine')->name('priv8.tickets.mine');
        Route::post('/create', 'store')->name('priv8.tickets.store');
        Route::get('/{event}', 'show')->whereNumber('event')->name('priv8.tickets.show');
        Route::post('/{event}/purchase', 'purchase')->whereNumber('event')->middleware('throttle:20,1')->name('priv8.tickets.purchase');
        Route::get('/{event}/manage', 'manage')->whereNumber('event')->name('priv8.tickets.manage');
        Route::post('/{event}/manage', 'save')->whereNumber('event')->name('priv8.tickets.save');
        Route::post('/{event}/status', 'status')->whereNumber('event')->name('priv8.tickets.status');
        Route::post('/{event}/checkin', 'checkin')->whereNumber('event')->name('priv8.tickets.checkin');
        Route::post('/{event}/delete', 'destroy')->whereNumber('event')->name('priv8.tickets.delete');
        Route::get('/{event}/tickets.csv', 'csv')->whereNumber('event')->name('priv8.tickets.csv');
        Route::post('/{event}/orders/{order}/three-d-secure', 'threeDSecure')->whereNumber(['event', 'order'])->name('priv8.tickets.three_d_secure');
        Route::post('/{event}/orders/{order}/refund', 'refund')->whereNumber(['event', 'order'])->name('priv8.tickets.refund');
        Route::post('/mine/{ticket}/transfer', 'offerTransfer')->whereNumber('ticket')->name('priv8.tickets.transfer.offer');
        Route::post('/transfers/{transfer}/cancel', 'cancelTransfer')->whereNumber('transfer')->name('priv8.tickets.transfer.cancel');
        Route::post('/transfers/{transfer}/accept', 'acceptTransfer')->whereNumber('transfer')->name('priv8.tickets.transfer.accept');
        Route::post('/transfers/{transfer}/decline', 'declineTransfer')->whereNumber('transfer')->name('priv8.tickets.transfer.decline');
    });

// マップ（App\Features\Priv8Maps、/map）。OpenStreetMap にピン・線・面を重ねる。ログインしたメンバーだけ
Route::middleware(['auth', 'auth.session', EnsureMapsEnabled::class])
    ->prefix('map')
    ->controller(MapController::class)
    ->group(function () {
        Route::get('/', 'index')->name('priv8.maps.index');
        Route::get('/go', 'go')->name('priv8.maps.go');
        Route::post('/samples/org-chart', 'createOrgChartSample')->name('priv8.maps.samples.org_chart');
        Route::post('/create', 'store')->name('priv8.maps.store');
        Route::get('/{map}', 'show')->whereNumber('map')->name('priv8.maps.show');
        Route::post('/{map}/settings', 'settings')->whereNumber('map')->name('priv8.maps.settings');
        Route::post('/{map}/delete', 'destroy')->whereNumber('map')->name('priv8.maps.delete');
        Route::get('/{map}/diaries', 'diaries')->whereNumber('map')->name('priv8.maps.diaries');
        Route::get('/{map}/card', 'card')->whereNumber('map')->name('priv8.maps.card');
        Route::get('/{map}/history', 'history')->whereNumber('map')->name('priv8.maps.history');
        Route::get('/{map}/live', 'live')->whereNumber('map')->name('priv8.maps.live');
        Route::post('/{map}/layers', 'storeLayer')->whereNumber('map')->name('priv8.maps.layers.store');
        Route::post('/{map}/layers/order', 'orderLayers')->whereNumber('map')->name('priv8.maps.layers.order');
        Route::post('/{map}/layers/{layer}', 'updateLayer')->whereNumber(['map', 'layer'])->name('priv8.maps.layers.update');
        Route::post('/{map}/layers/{layer}/delete', 'destroyLayer')->whereNumber(['map', 'layer'])->name('priv8.maps.layers.delete');
        Route::post('/{map}/background', 'uploadBackground')->whereNumber('map')->name('priv8.maps.background.store');
        Route::get('/{map}/background/{name}', 'background')->whereNumber('map')->where('name', '[A-Za-z0-9]+')->name('priv8.maps.background');
        Route::post('/{map}/pins/{kind}/arrange', 'arrangePins')->whereNumber('map')->whereIn('kind', ['group', 'member'])->name('priv8.maps.pins.arrange');
        Route::post('/{map}/pins/{kind}/{id}', 'pin')->whereNumber(['map', 'id'])->whereIn('kind', ['group', 'member'])->name('priv8.maps.pins.place');
        Route::post('/{map}/notes', [MapNoteController::class, 'store'])->whereNumber('map')->name('priv8.maps.notes.store');
        Route::post('/{map}/notes/{note}', [MapNoteController::class, 'update'])->whereNumber(['map', 'note'])->name('priv8.maps.notes.update');
        Route::post('/{map}/notes/{note}/resolve', [MapNoteController::class, 'resolve'])->whereNumber(['map', 'note'])->name('priv8.maps.notes.resolve');
        Route::post('/{map}/notes/{note}/delete', [MapNoteController::class, 'destroy'])->whereNumber(['map', 'note'])->name('priv8.maps.notes.delete');
        Route::post('/{map}/notes/{note}/replies', [MapNoteController::class, 'reply'])->whereNumber(['map', 'note'])->name('priv8.maps.notes.replies.store');
        Route::post('/{map}/notes/{note}/replies/{reply}/delete', [MapNoteController::class, 'destroyReply'])->whereNumber(['map', 'note', 'reply'])->name('priv8.maps.notes.replies.delete');
        Route::post('/{map}/features', 'storeFeature')->whereNumber('map')->name('priv8.maps.features.store');
        Route::post('/{map}/features/{feature}', 'updateFeature')->whereNumber(['map', 'feature'])->name('priv8.maps.features.update');
        Route::post('/{map}/features/{feature}/delete', 'destroyFeature')->whereNumber(['map', 'feature'])->name('priv8.maps.features.delete');
        Route::post('/{map}/features/{feature}/images', 'uploadImage')->whereNumber(['map', 'feature'])->name('priv8.maps.images.store');
        Route::get('/{map}/features/{feature}/images/{name}', 'image')->whereNumber(['map', 'feature'])->where('name', '[A-Za-z0-9]+')->name('priv8.maps.image');
        Route::post('/{map}/features/{feature}/images/{name}/delete', 'destroyImage')->whereNumber(['map', 'feature'])->where('name', '[A-Za-z0-9]+')->name('priv8.maps.images.delete');
    });

// フローを Discord に近い見た目で使う画面（App\Features\Priv8Flow）。トークの機能が切られていれば出さない
Route::middleware(['auth', 'auth.session'])
    ->prefix('flow')
    ->controller(FlowController::class)
    ->group(function () {
        Route::get('/', 'index')->name('priv8.flow.index');
        Route::get('/search', 'search')->name('priv8.flow.search');
        Route::get('/{group}', 'show')->whereNumber('group')->name('priv8.flow.show');
        Route::post('/layout', 'layout')->name('priv8.flow.layout');
        // プライベートチャンネルに自分の AI を誘う・外す（flow-private-channel）
        Route::post('/private/ais/{ai}', [PrivateChannelController::class, 'ai'])->whereNumber('ai')->name('priv8.flow.private.ai');
        // チャンネルの通知の設定（すべて・@メンションだけ・何も通知しない、priv8-flow-notify-more）
        Route::post('/{group}/notify', 'notify')->whereNumber('group')->name('priv8.flow.notify');
        // メッセージの選択肢のボタンを押す（priv8-flow-choices）
        Route::post('/{group}/choices/{message}', [FlowChoiceController::class, 'answer'])->whereNumber(['group', 'message'])->name('priv8.flow.choices.answer');
        // 最初の案内を、はじめから（manager-welcome）
        Route::post('/welcome', WelcomeController::class)->name('priv8.flow.welcome');
        // 当番（flow-shifts）
        Route::get('/{group}/shifts', [FlowShiftController::class, 'index'])->whereNumber('group')->name('priv8.flow.shifts.index');
        Route::get('/{group}/shifts/calendar.ics', [FlowShiftController::class, 'calendar'])->whereNumber('group')->name('priv8.flow.shifts.calendar');
        Route::post('/{group}/shifts/rotas', [FlowShiftController::class, 'storeRota'])->whereNumber('group')->name('priv8.flow.shifts.rotas.store');
        Route::post('/{group}/shifts/rotas/{rota}', [FlowShiftController::class, 'updateRota'])->whereNumber(['group', 'rota'])->name('priv8.flow.shifts.rotas.update');
        Route::post('/{group}/shifts/rotas/{rota}/delete', [FlowShiftController::class, 'destroyRota'])->whereNumber(['group', 'rota'])->name('priv8.flow.shifts.rotas.destroy');
        Route::post('/{group}/shifts/signups/{signup}', [FlowShiftController::class, 'move'])->whereNumber(['group', 'signup'])->name('priv8.flow.shifts.move');
        Route::post('/{group}/shifts/{slot}/signup', [FlowShiftController::class, 'signup'])->whereNumber(['group', 'slot'])->name('priv8.flow.shifts.signup');
        Route::post('/{group}/shifts/{slot}/withdraw', [FlowShiftController::class, 'withdraw'])->whereNumber(['group', 'slot'])->name('priv8.flow.shifts.withdraw');
        Route::post('/{group}/shifts/{slot}/assign', [FlowShiftController::class, 'assign'])->whereNumber(['group', 'slot'])->name('priv8.flow.shifts.assign');
        Route::get('/{group}/shifts/{slot}/draft', [FlowShiftController::class, 'draft'])->whereNumber(['group', 'slot'])->name('priv8.flow.shifts.draft');
        // 時間の枠（flow-time-slots-proto、試作）
        Route::get('/{group}/slots', [FlowSlotController::class, 'index'])->whereNumber('group')->name('priv8.flow.slots.index');
        Route::get('/{group}/slots/closings', [FlowSlotController::class, 'closings'])->whereNumber('group')->name('priv8.flow.slots.closings');
        Route::get('/{group}/slots/volumes', [FlowSlotController::class, 'volumes'])->whereNumber('group')->name('priv8.flow.slots.volumes');
        Route::get('/{group}/slots/volumes/{volume}/art', [FlowSlotController::class, 'volumeImage'])->whereNumber(['group', 'volume'])->name('priv8.flow.slots.volumes.art');
        Route::post('/{group}/slots', [FlowSlotController::class, 'store'])->whereNumber('group')->name('priv8.flow.slots.store');
        Route::post('/{group}/slots/try', [FlowSlotController::class, 'try'])->whereNumber('group')->name('priv8.flow.slots.try');
        Route::post('/{group}/slots/{slot}/delete', [FlowSlotController::class, 'destroy'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.destroy');
        // 時間の枠を直す・その回を早く始める／早く終える（flow-slot-event-controls）
        Route::post('/{group}/slots/{slot}', [FlowSlotController::class, 'update'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.update');
        Route::post('/{group}/slots/{slot}/start', [FlowSlotController::class, 'startNow'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.start');
        Route::post('/{group}/slots/{slot}/end', [FlowSlotController::class, 'endNow'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.end');
        Route::post('/{group}/slots/{slot}/extend', [FlowSlotController::class, 'extend'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.extend');
        // 時間の枠の挿絵（flow-slot-illustration）
        Route::post('/{group}/slots/{slot}/art', [FlowSlotController::class, 'art'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.art');
        Route::get('/{group}/slots/{slot}/art', [FlowSlotController::class, 'artImage'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.art.image');
        // イベントに物をまとめる（flow-event-things）
        Route::post('/{group}/slots/{slot}/things', [FlowSlotController::class, 'addThing'])->whereNumber(['group', 'slot'])->name('priv8.flow.slots.things.store');
        Route::post('/{group}/slots/things/{thing}/delete', [FlowSlotController::class, 'removeThing'])->whereNumber(['group', 'thing'])->name('priv8.flow.slots.things.destroy');
        // 物の節目（kit-moments）
        Route::get('/{group}/moments', KitMomentsController::class)->whereNumber('group')->name('priv8.flow.moments');
        // お知らせ（flow-announcements-proto、試作）
        Route::get('/announcements', [FlowAnnouncementController::class, 'index'])->name('priv8.flow.announcements.index');
        Route::post('/{group}/announcements', [FlowAnnouncementController::class, 'store'])->whereNumber('group')->name('priv8.flow.announcements.store');
        Route::post('/announcements/{announcement}/read', [FlowAnnouncementController::class, 'read'])->whereNumber('announcement')->name('priv8.flow.announcements.read');
        Route::get('/announcements/mail', [FlowAnnouncementController::class, 'mail'])->name('priv8.flow.announcements.mail');
        Route::post('/announcements/mail', [FlowAnnouncementController::class, 'setMail'])->name('priv8.flow.announcements.mail.update');
        Route::get('/announcements/mailFilters.xml', [FlowAnnouncementController::class, 'filters'])->name('priv8.flow.announcements.filters');
    });

// お知らせのメールの「受け取らない」（署名付き、ログインなし。メールのワンクリックの POST も受けるので CSRF の確かめを外す）
Route::match(['get', 'post'], '/flow/announcements/unsubscribe/{member}', [FlowAnnouncementController::class, 'unsubscribe'])
    ->whereNumber('member')
    ->middleware(['signed', 'throttle:30,1'])
    ->withoutMiddleware(ValidateCsrfToken::class)
    ->name('priv8.flow.announcements.unsubscribe');

// SNS のトップページ（App\Features\Priv8Pages\TopController）。上流の「/」（名前 home）をここで置き換える。
// ログインしていない人、Classic の見た目を選んだ人と、priv8.basic_pages を切ったときは上流のトップのまま
Route::get('/', fn (Request $request) => config('priv8.basic_pages') && $request->user() instanceof Member && SurfaceResolver::resolve($request, 'home') === SurfaceResolver::MODERN
    ? app()->call([app(TopController::class), 'index'])
    : app()->call([app(HomeController::class), 'index']))->middleware([RedirectOpenpne2Urls::class, 'auth.session'])->name('home');

// マイページ（基本3ページの1つ、App\Features\Priv8Pages）。中身は自分のプロフィールの画面と同じで、
// 上流の ProfileController::show をそのまま呼ぶ。SNS のトップ（/）は別の用途に空けておく（2026-12-03）
Route::middleware(['auth', 'auth.session'])
    ->get('/home', fn (Request $request) => config('priv8.basic_pages')
        ? app()->call([app(ProfileController::class), 'show'], ['member' => (string) $request->user()?->getAuthIdentifier()])
        : redirect('/'))
    ->name('priv8.home');

// 画面の案（静的なモック、resources/priv8/mockups/{name}.html）。別の端末やブラウザで見るため。ログインしたメンバーだけ
Route::middleware(['auth', 'auth.session'])
    ->get('/mockups/{name}', function (string $name) {
        $path = resource_path("priv8/mockups/{$name}.html");
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
    })
    ->where('name', '[a-z0-9-]+')
    ->name('priv8.mockups.show');

// 短い URL（priv8-short-urls、2026-12-04）: メンバーページ /m{id}、グループページ /g{id}。
// 中身は上流のページそのもの（基本ページの追加は BasicPageExtras）。今の /member/{id}・/groups/{id} もそのまま開ける
Route::middleware('auth.session')->get('/m{member}', [ProfileController::class, 'show'])->whereNumber('member')->name('priv8.member.short');
Route::middleware(['auth', EnsureFeatureEnabled::class.':group', 'auth.session'])->get('/g{group}', [GroupController::class, 'show'])->whereNumber('group')->name('priv8.group.short');

// SNS の管理者が、どのグループにもメンバーを入れる（App\Features\Priv8SiteAdminMembers、2026-12-19）
Route::middleware(['auth', 'auth.session', EnsureFeatureEnabled::class.':group'])
    ->post('/groups/{group}/members/priv8-add', [Priv8GroupMemberManageController::class, 'add'])
    ->whereNumber('group')->name('group.members.priv8_add');

// priv8 SNS ツールキット: ジェネリックアプリの @・# の候補（App\Features\Priv8Kit、2026-12-19）
Route::middleware(['auth', 'auth.session', 'throttle:mention-search'])->controller(KitController::class)->group(function () {
    Route::get('/kit/members', 'members')->name('priv8.kit.members');
    Route::get('/kit/tags', 'tags')->name('priv8.kit.tags');
});

// priv8 SNS ツールキット: ジェネリックアプリの物を SNS に出す（App\Features\Priv8Kit\KitThingsController、kit-fusion）。設定がオフなら 404
Route::middleware(['auth', 'auth.session'])->controller(KitThingsController::class)->group(function () {
    Route::get('/kit/cards', 'cards')->name('priv8.kit.cards');
    Route::get('/kit/things', 'things')->name('priv8.kit.things');
    Route::get('/kit/refs', 'refs')->name('priv8.kit.refs');
});

// priv8 SNS ツールキット: 入力欄から物を探して貼る・その場で作る（App\Features\Priv8Kit\KitComposeController、kit-insert）。設定がオフなら 404
Route::middleware(['auth', 'auth.session'])->controller(KitComposeController::class)->group(function () {
    Route::get('/kit/search', 'search')->middleware('throttle:mention-search')->name('priv8.kit.search');
    Route::get('/kit/create', 'options')->name('priv8.kit.create.options');
    Route::post('/kit/create', 'store')->middleware('throttle:posting')->name('priv8.kit.create');
});

// AI 管理人が行ったグループの操作の記録（App\Features\Priv8AiManager、2026-12-23）。サイト管理者と AI アカウントの持ち主だけ
Route::middleware(['auth', 'auth.session'])->get('/priv8/ai-manager/log', [OperationLogController::class, 'index'])->name('priv8.ai-manager.log');

// 管理人が見回りで気になった書き込み（App\Features\Priv8Manager\Care、manager-care）。サイト管理者だけ。設定がオフなら 404
Route::middleware(['auth', 'auth.session'])->get('/priv8/manager/rounds', RoundsController::class)->name('priv8.manager.rounds');
// 設置したばかりのオーナーが、最初のトピックで呼び名を選ぶ（owner-name）。聞かれているオーナーだけ。ほかは 404
Route::middleware(['auth', 'auth.session', 'throttle:posting'])->post('/priv8/manager/owner-name', OwnerNameController::class)->name('priv8.manager.owner-name');

// priv8 SNS ツールキット: 「SNS で話す」の行き先（App\Features\Priv8Kit\KitPlaces、kit-to-sns）。設定 PRIV8_KIT_FUSION がオフなら 404
Route::middleware(['auth', 'auth.session'])->get('/kit/places', KitPlacesController::class)->name('priv8.kit.places');

// SNS 全体の見た目（App\Features\Priv8Look、manager-look）。ログインの画面も着替えるので、ログインしていなくても読める。設定がオフなら 404
Route::get('/priv8/look', [LookController::class, 'show'])->name('priv8.look');

// 無料の AI が同居する家（App\Features\Priv8House、ai-house）。設定 PRIV8_HOUSE がオフなら 404
Route::middleware(['auth', 'auth.session'])->controller(HouseController::class)->group(function () {
    Route::get('/house', 'show')->name('priv8.house');
    Route::get('/house/state', 'state')->name('priv8.house.state');
    Route::post('/house/key', 'key')->middleware('throttle:posting')->name('priv8.house.key');
    Route::post('/house/invite', 'invite')->middleware('throttle:posting')->name('priv8.house.invite');
    // 自分のアプリから来る AI の下書きを出す・捨てる、言ったことを消す、入口を閉じる
    Route::post('/house/drafts/{draft}', 'publish')->whereNumber('draft')->middleware('throttle:posting')->name('priv8.house.publish');
    Route::delete('/house/drafts/{draft}', 'discard')->whereNumber('draft')->name('priv8.house.discard');
    Route::delete('/house/talk/{message}', 'unsay')->whereNumber('message')->name('priv8.house.unsay');
    Route::delete('/house/doors/{key}', 'shut')->name('priv8.house.shut');
    // その AI の話を自動で居間に出すか、無料の AI の API の鍵
    Route::post('/house/doors/{key}', 'auto')->middleware('throttle:posting')->name('priv8.house.auto');
    Route::post('/house/brains/{key}', 'brain')->middleware('throttle:posting')->name('priv8.house.brain');
});
// AI を起こす係の口。クッキーでなく家の鍵で入るので、web の仕組み（セッション・CSRF）は通さない
Route::withoutMiddleware('web')->middleware(['throttle:240,1', RefuseLongMcpBody::class])->group(function () {
    Route::post('/house/move-in', [HouseController::class, 'moveIn'])->middleware(HouseKey::class.':keeper')->name('priv8.house.move_in');
    Route::post('/house/roll', [HouseController::class, 'roll'])->middleware(HouseKey::class.':keeper')->name('priv8.house.roll');
    Route::middleware(HouseKey::class)->group(fn () => Mcp::web('/house/mcp', HouseServer::class));
    // ChatGPT など、自分のアプリから入る AI の入口
    Route::middleware(HouseKey::class.':guest')->group(fn () => Mcp::web('/house/door/{secret}', HouseServer::class)->name('priv8.house.door'));
});

// このサイトだけのアプリ（運営者が足したもの、App\Site\Apps）
require __DIR__.'/site.php';
