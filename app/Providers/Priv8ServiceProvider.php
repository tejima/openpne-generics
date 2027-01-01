<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewMember;
use App\Features\Auth\Events\MemberRegistered;
use App\Features\Group\Actions\DropMember;
use App\Features\Group\Actions\QuitGroup;
use App\Features\Group\GroupController;
use App\Features\Group\GroupMemberManageController;
use App\Features\Group\Queries\SearchGroups;
use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupEvent\GroupEventController;
use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8CheckLogin\CheckLoginSession;
use App\Features\Priv8DiscordLogin\LinkDiscordOnRegistration;
use App\Features\Priv8DiscordLogin\Priv8CreateNewMember;
use App\Features\Priv8Flow\SilenceFlowNotifications;
use App\Features\Priv8Flow\TalkChoices;
use App\Features\Priv8Flow\TalkToFlow;
use App\Features\Priv8GroupAdmins\NotifyGroupMentions;
use App\Features\Priv8GroupAdmins\Priv8DropMember;
use App\Features\Priv8GroupAdmins\Priv8QuitGroup;
use App\Features\Priv8GroupFlags\Priv8ProfileController;
use App\Features\Priv8GroupFlags\Priv8SearchGroups;
use App\Features\Priv8GroupIcon\Priv8GroupController;
use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseFriends;
use App\Features\Priv8HqWebhook\NotifyHqOfPost;
use App\Features\Priv8Kit\KitRefs;
use App\Features\Priv8Look\LookHead;
use App\Features\Priv8Lunch\Lunch;
use App\Features\Priv8Lunch\QuietLunch;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Power\PowerStopped;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8Manager\Welcome\NotifyTheOneCalled;
use App\Features\Priv8Manager\Welcome\WelcomeDoor;
use App\Features\Priv8Manager\Welcome\WelcomeFriends;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Features\Priv8Maps\MapDiaryLinks;
use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8Pages\BasicPageExtras;
use App\Features\Priv8PrivateChannel\KeepReceipt;
use App\Features\Priv8PrivateChannel\Priv8WithdrawMember;
use App\Features\Priv8PrivateChannel\PrivateChannelRoutes;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Features\Priv8PrivateChannel\QuietPrivateChannel;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\Priv8GroupMemberManageController;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Features\Priv8SiteEvents\Priv8GroupEventController;
use App\Features\Priv8Stock\StockGroupPages;
use App\Features\Priv8Wording\WordingLoader;
use App\Features\Profile\ProfileController;
use App\Listeners\GroupEvent\NotifyEventCommentPosted;
use App\Listeners\GroupTopic\NotifyTopicCommentPosted;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\LayoutHook;
use App\Support\LayoutHooks;
use App\Support\Priv8PreloadedRows;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/** priv8: 上流のファイルを書き換えずに足すもの */
class Priv8ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 呼び名の試し: トーク → フロー（App\Features\Priv8Wording\WordingLoader）
        $this->app->extend('translation.loader', fn (Loader $loader) => new WordingLoader($loader));

        // Discord から登録に来た人はパスワードを決めなくてよい（App\Features\Priv8DiscordLogin\Priv8CreateNewMember）
        $this->app->bind(CreateNewMember::class, Priv8CreateNewMember::class);

        // グループのアイコンの絵文字（App\Features\Priv8GroupIcon）
        $this->app->bind(GroupController::class, Priv8GroupController::class);

        // イベントは SNS 全体のもの（イベント用のグループ）だけ（App\Features\Priv8SiteEvents）
        $this->app->bind(GroupEventController::class, Priv8GroupEventController::class);

        // SNS の管理者は、どのグループにもメンバーを入れたり外したりできる（App\Features\Priv8SiteAdminMembers）
        $this->app->bind(GroupMemberManageController::class, Priv8GroupMemberManageController::class);
        Gate::before(fn ($actor, string $ability) => $ability === 'moderateMembers' && $actor instanceof Member && SiteAdmin::is($actor) ? true : null);

        // 管理人が変えられるサイトの小さな値と、アプリの出し入れ（App\Features\Priv8Site）
        $this->app->scoped(SiteValues::class);
        $this->app->singleton(SiteApps::class);

        // 最初の案内の「友達の AI を呼びますか？」に、AI の家をつなぐ（App\Features\Priv8House\HouseFriends）
        if (House::enabled()) {
            $this->app->bind(WelcomeFriends::class, HouseFriends::class);
        }

        // メンバーの名前のバッジ（App\Features\Priv8MemberNames）。1回のリクエストの中で読んだものを使い回す
        $this->app->scoped(MemberNames::class);
        $this->app->scoped(Priv8PreloadedRows::class);

        // グループの表示の属性（App\Features\Priv8GroupFlags）: 一覧に出さないグループを検索から除き、プロフィールの一覧とバッジを出し分ける
        $this->app->bind(SearchGroups::class, Priv8SearchGroups::class);
        $this->app->bind(ProfileController::class, Priv8ProfileController::class);

        // 固定のグループ（全員が自動で入るグループ）は、抜けることも外すこともできない（App\Features\Priv8GroupAdmins）
        $this->app->bind(QuitGroup::class, Priv8QuitGroup::class);
        $this->app->bind(DropMember::class, Priv8DropMember::class);

        // 退会のとき、プライベートチャンネルも消す（App\Features\Priv8PrivateChannel）
        $this->app->bind(WithdrawMember::class, Priv8WithdrawMember::class);

        // 管理人が一人に話しかけたとき、部屋の全員に知らせない（App\Features\Priv8Manager\Welcome\NotifyTheOneCalled）
        $this->app->bind(NotifyTopicCommentPosted::class, NotifyTheOneCalled::class);

        // ランチの「ランチ参加！」を、書いた人みんなに何度も知らせない（App\Features\Priv8Lunch）
        $this->app->bind(NotifyEventCommentPosted::class, QuietLunch::class);
    }

    public function boot(Router $router): void
    {
        // 画面の確認用のログインは見るだけで、短い時間で切れる。確認用のメンバーには通知もメールも送らない（App\Features\Priv8CheckLogin）
        $router->pushMiddlewareToGroup('web', CheckLoginSession::class);
        Event::listen(NotificationSending::class, fn (NotificationSending $event) => CheckLogin::is($event->notifiable) ? false : null);

        // 基本3ページに足すデータ（App\Features\Priv8Pages\BasicPageExtras）。見るのはルート名だけ
        $router->pushMiddlewareToGroup('web', BasicPageExtras::class);

        // Discord から登録に来た人を、登録が済んだら Discord と結ぶ（App\Features\Priv8DiscordLogin）
        Event::listen(MemberRegistered::class, LinkDiscordOnRegistration::class);

        // Flow の一斉通知（@everyone・@グループ名）。宛先のグループの管理者だけ（App\Features\Priv8GroupAdmins）
        Event::listen(GroupMessagePosted::class, [NotifyGroupMentions::class, 'handle']);

        // priv8: Flow の「何も通知しない」にしたチャンネルのトークの通知を止める（priv8-flow-notify-more）
        Event::listen(NotificationSending::class, [SilenceFlowNotifications::class, 'handle']);
        // priv8: 決めたグループの投稿を HQ に webhook で知らせる（priv8-hq-webhook）
        Event::listen(GroupMessagePosted::class, [NotifyHqOfPost::class, 'handle']);
        // 管理人へのお願い（App\Features\Priv8Manager、設定でオンのときだけ）
        Event::listen(GroupMessagePosted::class, [ManagerDesk::class, 'handle']);
        // priv8: MCP の post-talk-message の選択肢を、メッセージの行と同じトランザクションで付ける（priv8-flow-choices-live）
        GroupMessage::created(fn (GroupMessage $message) => TalkChoices::attachPending($message));

        // プライベートチャンネル（App\Features\Priv8PrivateChannel）: 本人と誘った AI 以外にはグループごと無いものにし、
        // 通知の控えを残す。未読・新着は出さない
        PrivateChannels::register();
        // 隠した部屋（App\Features\Priv8SecretRoom）: 入っていない人には、グループごと無いものにする
        SecretRooms::register();
        OwnerRoom::register();
        Event::listen(NotificationSending::class, [QuietPrivateChannel::class, 'handle']);
        Event::listen(NotificationSent::class, [KeepReceipt::class, 'handle']);
        $router->pushMiddlewareToGroup('web', PrivateChannelRoutes::class);

        // 新しい人が登録したら、管理人の「何でもできる形」が止まったことを知らせる（App\Features\Priv8Manager\Power\PowerStopped）
        Event::listen(MemberRegistered::class, PowerStopped::class);

        // 設置した人が初めてログインしたら、管理人が呼びかける（App\Features\Priv8Manager\Welcome、設定でオンのときだけ）
        Event::listen(Login::class, [WelcomeTour::class, 'loggedIn']);
        $router->pushMiddlewareToGroup('web', WelcomeDoor::class);
        // この SNS を入れた AI とは、管理人室のトピックで話す（App\Features\Priv8Manager\Welcome\ManagerTopic、設定でオンのときだけ）
        Event::listen(TopicPosted::class, [ManagerTopic::class, 'posted']);
        Event::listen(TopicCommentPosted::class, [ManagerTopic::class, 'commented']);
        // ランチのイベントに「ランチ参加！」と書いた人を、参加にする（App\Features\Priv8Lunch、使い始めているときだけ）
        Event::listen(EventCommentPosted::class, [Lunch::class, 'commented']);

        // SNS 全体の見た目（App\Features\Priv8Look、設定でオンのときだけ）。上流の色の後ろに書き足す
        $this->app->make(LayoutHooks::class)->register(LayoutHook::ModernHead, LookHead::render(...));

        // 管理人に頼んで出し入れしたアプリを、設定に重ねる（App\Features\Priv8Site\SiteApps、設定でオンのときだけ）
        Event::listen(RouteMatched::class, fn () => $this->app->make(SiteApps::class)->apply());
        Event::listen(CommandStarting::class, fn (CommandStarting $event) => str_starts_with((string) $event->command, 'priv8:') ? $this->app->make(SiteApps::class)->apply() : null);

        // トークの画面を Flow へ送る（App\Features\Priv8Flow\TalkToFlow、設定でオンのときだけ）
        $router->pushMiddlewareToGroup('web', TalkToFlow::class);

        // グループ名を変えたら以前の名前を残す。書き込みの「#以前の名前」も今の名前で出す（App\Support\GroupTags）
        Group::updated(function (Group $group): void {
            $old = (string) $group->getOriginal('name');
            if ($group->wasChanged('name') && $old !== '' && $old !== (string) $group->name) {
                DB::table('priv8_group_former_names')->insertOrIgnore([
                    'group_id' => $group->getKey(), 'name' => $old, 'created_at' => now(),
                ]);
                // グループと同じ名前の Stock のページも新しい名前へ移し、旧名に転送を残す（App\Features\Priv8Stock\StockGroupPages）
                $actor = auth()->user();
                StockGroupPages::followRename($group, $old, $actor instanceof Member ? $actor : null);
            }
        });

        // 本文にジェネリックアプリの物のリンクがある書き込みを控える（App\Features\Priv8Kit\KitRefs、kit-fusion）
        KitRefs::register();

        // 日記の本文のマップの場所のリンクを、場所の「ここでの日記」に結ぶ（App\Features\Priv8Maps\MapDiaryLinks）
        Diary::saved(function (Diary $diary) {
            if ($diary->wasRecentlyCreated || $diary->wasChanged('body')) {
                MapDiaryLinks::sync($diary);
            }
        });
    }
}
