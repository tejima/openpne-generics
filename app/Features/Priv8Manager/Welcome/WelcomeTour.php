<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Diary\DiaryAccess;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8Flow\TalkChoice;
use App\Features\Priv8Flow\TalkChoices;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Look\LookWords;
use App\Features\Priv8Manager\ManagerAsk;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Features\Priv8Manager\Site\AppChanges;
use App\Features\Priv8Manager\Site\PictureChanges;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Str;
use Throwable;

/**
 * priv8: 最初の案内（manager-welcome、2026-12-25）。設定 priv8.manager_welcome（既定オフ）。
 *
 * 設置した人が初めてログインすると、管理人室で管理人が呼びかけ、1 度に 1 つだけ聞く。答えはボタンで選べ、選ぶたびに SNS が目の前で変わる。
 * どこでも飛ばせて、変えたものはどれも元に戻せる。ここはサーバーだけで動く（設置した直後は、管理人の AI がまだつながっていないことがある）。
 * 自由な言葉で答えたときは、AI がいれば AI が読み（ManagerReader）、いなければ、名前を聞いた所でだけ、そのまま名前として使う。
 */
final class WelcomeTour
{
    private const VALUE = 'manager-welcome';

    /** 数える歩み（「1／4」）。はじめの挨拶と、最後の飾る絵は数えない */
    private const STEPS = ['look', 'name', 'tools', 'room', 'manager', 'friends'];

    private const DIARY_ONLY = 'いまは日記だけでいい';

    private const STAY = 'いまのままでいい';

    private const STOP = '案内はここまででいい';

    private const DRAW = '部屋に飾る絵を描いて';

    private const ONE_BY_ONE = 'ひとりずつ会ってみる';

    private const CALL = '呼ぶ';

    private const NEXT = '次の AI に会う';

    private const ENOUGH = 'これくらいでいい';

    public function __construct(private readonly CreateGroupMessage $post) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_welcome') && ManagerRoom::enabled();
    }

    /** 設置した人が 1 人だけいて、だれもまだ何も書いていない */
    public static function fresh(): bool
    {
        return self::enabled() && self::state() === null
            && Member::query()->whereNull('owner_member_id')->where('email', '!=', CheckLogin::EMAIL)->count() === 1
            && GroupMessage::query()->whereNotIn('member_id', Member::query()->whereNotNull('owner_member_id')->select('id'))->doesntExist();
    }

    /** 設置した人が、初めてログインした */
    public static function loggedIn(Login $event): void
    {
        if ($event->user instanceof Member) {
            app(self::class)->greet($event->user);
        }
    }

    /**
     * 設置した直後の支度（priv8:manager:room start、2026-12-26）。アプリを全部しまい、管理人室でオーナーを呼んでおく。もう使い始めた SNS では何もしない。
     * $words は、自由な言葉を読む AI がいるか。
     * 前の版で設置した SNS（管理人が日記を書いている）と、アプリを出し入れしたことがある SNS では、アプリに触らない
     */
    public function open(Member $owner, bool $words = true): bool
    {
        if (! SiteAdmin::is($owner) || ! self::fresh()) {
            return false;
        }
        $values = app(SiteValues::class)->all();
        if (SiteApps::enabled() && array_filter(array_keys($values), fn (string $k): bool => str_starts_with($k, 'app.')) === []
            && Diary::query()->whereIn('member_id', Member::query()->whereNotNull('owner_member_id')->select('id'))->doesntExist()) {
            foreach (array_keys(SiteApps::APPS) as $app) {
                app(SiteApps::class)->put($app, false);
            }
        }

        return $this->begin($owner, door: true, words: $words) !== null;
    }

    /** できたばかりの SNS のオーナーなら、呼びかける */
    public function greet(Member $owner): void
    {
        try {
            if (SiteAdmin::is($owner) && self::fresh()) {
                $this->begin($owner, door: true);
            }
        } catch (Throwable $e) {
            report($e); // 呼びかけに失敗しても、ログインは止めない
        }
    }

    /** 案内を始める（途中なら、はじめから）。SNS の管理者だけ */
    public function begin(Member $owner, bool $door = false, ?bool $words = null): ?Group
    {
        if (! self::enabled() || ! SiteAdmin::is($owner)) {
            return null;
        }
        $room = app(ManagerRoom::class)->ensure($owner);
        if ($room === null) {
            return null;
        }
        $state = ['owner' => (int) $owner->getKey(), 'step' => 'purpose', 'question' => self::state()['question'] ?? null, 'purpose' => 'any', 'look' => null, 'seen' => [], 'made' => [], 'door' => $door,
            'bare' => self::bare(), 'diary' => self::state()['diary'] ?? ($door ? 'wait' : null)];
        // まだ日記しか出ていない SNS では、短く「どんな SNS にしますか」から始める（2026-12-26）
        $lead = $state['bare']
            ? "いま出ているのは、日記だけです。ほかの道具は、必要になったら出します。\n\nどんな SNS にしますか。".($words ?? LocalReader::alive() ? 'ボタンで選んでも、あなたの言葉で書いてもかまいません。' : 'ボタンで選んでください。')
            : "ここは、あなたの部屋です。まだ、がらんとしています。私がひとつずつ聞くので、ボタンで選んでください。選ぶたびに、目の前で変わっていきます。気に入らなければ、あとからどれも戻せます。\n\nまず、どんな部屋にしたいですか。";
        $this->question($room, $state, "、いらっしゃいませ。この SNS の管理人です。\n\n{$lead}", [...array_values(WelcomeWords::PURPOSES), self::STOP], call: $owner);

        return $room;
    }

    /** 自分から呼びかけたオーナーを、まだ管理人室へ通していなければ、その番号（1 度だけ） */
    public function firstVisit(Member $member): ?int
    {
        $state = self::state();
        if (! ($state['door'] ?? false) || ! self::guiding($member)) {
            return null;
        }
        self::remember(['door' => false] + $state);

        return $state['step'] === 'purpose' ? ManagerRoom::id() : null;
    }

    /** 案内の途中のオーナーか */
    public static function guiding(?Member $member): bool
    {
        $state = self::state();

        return $member !== null && $state !== null && $state['step'] !== 'done' && $state['owner'] === (int) $member->getKey();
    }

    /** 案内の質問への答えなら、ここで受けて true */
    public function takes(Group $room, GroupMessage $message, Member $author, bool $answered): bool
    {
        if (! self::guiding($author) || ! ManagerRoom::is($room)) {
            return false;
        }
        $state = self::state();
        if ($answered) {
            if ((int) $message->in_reply_to_id !== $state['question']) {
                return false;
            }
            $this->chosen($room, $state, $message, $author, (string) $message->body);

            return true;
        }

        if (ManagerReader::alive()) {
            return false;
        }
        if ($this->written($room, $state, $message, $author, Str::trim((string) $message->body))) {
            return true;
        }
        if (LocalReader::alive()) {
            // 自分の言葉で話し始めたら、ボタンの案内はここまでにして、あとは AI が会話で続ける
            $this->closeQuestion($state);
            self::remember(['step' => 'done'] + $state);
        }

        return false;
    }

    /** 案内の途中で、「こう変えます」に答えが出た（見た目の試着と、AI が読んだ答え） */
    public function decided(Group $room, ManagerAsk $ask): void
    {
        $state = self::state();
        if ($state === null || $state['step'] === 'done' || $state['owner'] !== (int) $ask->requester_id || ! ManagerRoom::is($room)) {
            return;
        }
        $change = collect($ask->changes)->first(fn (array $c): bool => self::stepOf($c) === $state['step']);
        if ($change === null) {
            return;
        }
        if ($ask->status === ManagerAsk::APPLIED) {
            $this->next($room, $this->made($state, $change));
        } elseif ($ask->status === ManagerAsk::DECLINED && $state['step'] === 'look') {
            $this->lookQuestion($room, $state);
        }
    }

    /** AI が自由な言葉を読むときに渡す、案内のいまの様子 @return list<string> */
    public static function context(Member $requester, GroupMessage $message): array
    {
        $state = self::state();
        if ($state === null || $state['owner'] !== (int) $requester->getKey()) {
            return [];
        }
        if (($state['draw'] ?? null) === (int) $message->getKey()) {
            return ['設置したばかりのオーナーへの、最初の案内の仕上げ。ログインページの画像（place は login）にする絵を 1 枚描く。いまの見た目（look）の色に合わせ、この SNS の名前「'.self::siteName().'」から思い浮かぶ、部屋に飾りたくなる絵にする。聞き返さない'];
        }
        $wants = ['purpose' => 'どんな場所にしたいか', 'look' => 'SNS の色と背景（kind は look）', 'name' => 'SNS の名前（do は setting、key は sns_name）', 'room' => '最初のグループ（kind は create）', 'manager' => '管理人自身の呼び名（do は rename、id は manager.id）'];

        return ! isset($wants[$state['step']]) ? [] : ['いまは、設置したばかりのオーナーを一歩ずつ案内している途中で、聞いているのは「'.$wants[$state['step']].'」。その答えなら、その形の changes を 1 つだけ出す。'
            .'「やる」が押されると、次の質問は自動で出るので、あなたは次のことを聞かない。迷っているなら、オーナーの言葉から考えた案を 1 つ出す。ほかの話なら、いつもどおり答える'];
    }

    /** まだ最初の日記を書いていないオーナーに勧める、書く画面の URL */
    public static function diaryGuide(Member $member): ?string
    {
        $state = self::state();

        return ($state['diary'] ?? null) === 'wait' && $state['owner'] === (int) $member->getKey() && self::ownDiary($state) === null ? route('diary.new') : null;
    }

    /** オーナーが最初の日記を書いていたら、1 度だけ渡す。管理人に見えない公開範囲のものは読まない */
    public function takeDiary(): ?Diary
    {
        $state = self::state();
        $diary = ($state['diary'] ?? null) === 'wait' ? self::ownDiary($state) : null;
        if ($diary === null) {
            return null;
        }
        $this->closeQuestion($state);
        self::remember(['diary' => (int) $diary->getKey(), 'step' => 'done'] + $state);

        return DiaryAccess::canView(app(ManagerDesk::class)->manager(), $diary) ? $diary : null;
    }

    private static function ownDiary(array $state): ?Diary
    {
        return Diary::query()->with('member')->where('member_id', $state['owner'])->orderBy('id')->first();
    }

    /** アプリを全部しまってあるか */
    private static function bare(): bool
    {
        return SiteApps::enabled() && array_filter(array_keys(SiteApps::APPS), SiteApps::on(...)) === [];
    }

    private static function stepOf(array $change): ?string
    {
        return match (true) {
            $change['kind'] === 'look' => 'look',
            $change['kind'] === 'create' => 'room',
            $change['kind'] === 'app' => 'tools',
            $change['kind'] !== 'power' => null,
            ($change['do']['type'] ?? null) === 'rename' && (int) $change['do']['id'] === (int) app(ManagerDesk::class)->manager()?->getKey() => 'manager',
            ($change['do']['key'] ?? null) === SnsSettingKey::SnsName->value => 'name',
            default => null,
        };
    }

    private function chosen(Group $room, array $state, GroupMessage $answer, Member $owner, string $text): void
    {
        if ($text === self::STOP) {
            $this->finish($room, $state);

            return;
        }
        if ($state['step'] === 'purpose') {
            $this->next($room, ['purpose' => array_search($text, WelcomeWords::PURPOSES, true) ?: 'any'] + $state);

            return;
        }
        if ($state['step'] === 'sign') {
            $manager = app(ManagerDesk::class)->manager();
            if ($text === self::DRAW && ManagerReader::alive() && $manager !== null) {
                $state['draw'] = (int) $answer->getKey();
                $this->finish($room, $state, 'いま描いています。できたら、ここに見せます。');
                app(ManagerReader::class)->ask($room, $answer, $owner, $manager);
            } else {
                $this->finish($room, $state);
            }

            return;
        }
        if ($state['step'] === 'friends') {
            $this->friendsChosen($room, $state, $answer, $owner, $text);

            return;
        }
        if ($text === self::STAY || $text === self::DIARY_ONLY) {
            $this->next($room, $state);

            return;
        }
        $this->use($room, $state, $answer, $owner, $text);
    }

    /** ボタンでなく、言葉で答えた（AI がいないとき） */
    private function written(Group $room, array $state, GroupMessage $message, Member $owner, string $text): bool
    {
        if (preg_match('/^[@＠]/u', $text) === 1) {
            return false;
        }
        $look = $state['step'] === 'look' ? LookWords::read($text, Look::currentSpec()) : null;
        if ($look !== null) {
            $this->tryOn($room, $state, $message, $owner, $look);

            return true;
        }
        $name = preg_match('/^[「『](.+)[」』]$/u', $text, $m) === 1 ? $m[1] : $text;
        if (! in_array($state['step'], ['name', 'room', 'manager'], true) || $name === '' || mb_strlen($name) > 30 || preg_match('/[\n。？?、]|(して|ください|たい|かな|です|ます)$/u', $name) === 1) {
            return false; // 名前には見えない
        }
        $this->use($room, $state, $message, $owner, $name);

        return true;
    }

    /** 選んだ・書いたものを、その場で使う */
    private function use(Group $room, array $state, GroupMessage $answer, Member $owner, string $text): void
    {
        $manager = app(ManagerDesk::class)->manager();
        if ($manager === null) {
            return;
        }
        if ($state['step'] === 'look') {
            $look = LookWords::read($text.'っぽくして', null);
            $look === null ? $this->next($room, $state) : $this->tryOn($room, $state, $answer, $owner, $look);

            return;
        }
        $was = $state['step'] === 'name' ? self::siteName() : $manager->name;
        [$change, $done] = match ($state['step']) {
            'name' => [self::own("SNS の名前：{$was} → {$text}", ['type' => 'setting', 'key' => SnsSettingKey::SnsName->value], 'value', $text, $was), "表札を「{$text}」に掛け替えました。"],
            'room' => [['kind' => 'create', 'value' => $text], "「{$text}」のテーブルを置きました。"],
            'tools' => [AppChanges::change($tool = (string) array_search($text, WelcomeWords::TOOLS, true), true) + ['welcome' => true], SiteApps::APPS[$tool][0].' を出しました。メニューから開けます。'],
            default => [self::own("管理人の呼び名：{$was} → {$text}", ['type' => 'rename', 'id' => (int) $manager->getKey()], 'name', $text, $was), "これからは「{$text}」と呼んでください。"],
        };
        try {
            $made = app(ManagerDesk::class)->carryOut($manager, $room, $owner, [$change], $answer, $done)[0];
        } catch (ManagerRefused $e) {
            ($this->post)($manager, $room, $e->getMessage().' ほかのものを選ぶか、書いてください。', inReplyTo: $answer);
            $this->ask($room, $state);

            return;
        }
        $this->next($room, $this->made($state, $made));
    }

    /** @return array<string, mixed> 案内の中で、SNS の管理者が自分の SNS に対して選んだもの（ManagerPower が動いていなくても使える） */
    private static function own(string $line, array $act, string $key, string $to, string $from): array
    {
        return ['kind' => 'power', 'value' => $line, 'do' => $act + [$key => $to], 'undo' => $act + [$key => $from], 'welcome' => true];
    }

    /** 見た目は、まずオーナーの画面だけ着替える。「これにする」で decided へ来る */
    private function tryOn(Group $room, array $state, GroupMessage $answer, Member $owner, array $look): void
    {
        $manager = app(ManagerDesk::class)->manager();
        if ($manager === null) {
            return;
        }
        $state['seen'][] = $look['value'];
        $this->closeQuestion($state);
        self::remember($state);
        app(ManagerDesk::class)->propose($manager, $room, $owner, [$look], $answer, '模様替えしてみました。別のも見たければ「やめておく」を押してください。');
    }

    /** @return array<string, mixed> */
    private function made(array $state, array $change): array
    {
        if ($change['kind'] === 'look') {
            $state['look'] = $change['value'];
        }
        $state['made'][] = match (self::stepOf($change)) {
            'look' => '見た目：'.$change['value'],
            'room' => '最初のテーブル：'.$change['value'],
            'tools' => '出した道具：'.$change['value'],
            'name' => 'SNS の名前：'.($change['do']['value'] ?? ''),
            default => '管理人の呼び名：'.($change['do']['name'] ?? ''),
        };

        return $state;
    }

    private function next(Group $room, array $state): void
    {
        $order = ['purpose', ...self::STEPS, 'sign', 'done'];
        do {
            $state['step'] = $order[(int) array_search($state['step'], $order, true) + 1];
        } while (! self::offered($state['step'], $state));
        $this->ask($room, $state);
    }

    /** この SNS で出せる歩みか */
    private static function offered(string $step, array $state): bool
    {
        return match ($step) {
            'look' => Look::enabled(),
            'tools' => $state['bare'] ?? false,
            'room' => ! ($state['bare'] ?? false) || SiteApps::on('flow'), // テーブルで話すのは Flow なので、しまってある間は勧めない
            'friends' => (self::friends()?->ready() ?? []) !== [],
            'sign' => PictureChanges::enabled() && ManagerReader::alive(),
            default => true,
        };
    }

    private static function friends(): ?WelcomeFriends
    {
        return app()->bound(WelcomeFriends::class) ? app(WelcomeFriends::class) : null;
    }

    private function friendsQuestion(Group $room, array $state): void
    {
        $ready = self::friends()?->ready() ?? [];
        $names = implode('、', array_column($ready, 'name'));
        $all = '全員呼ぶ（'.count($ready).' 人）';
        $this->question($room, $state, self::count($state).'部屋ができました。友達の AI を呼びますか。いまなら、無料で '.count($ready)." 人呼べます。\n\n{$names}\n\n"
            .'にぎやかなほど、できることも増えます。無料の AI は、読んだ会話を学習に使うことがあります。', count($ready) === 1 ? [$all, 'いまはいい'] : [$all, self::ONE_BY_ONE, 'いまはいい']);
    }

    /** まだ会っていない 1 人を紹介する。いなければ次へ */
    private function introduce(Group $room, array $state): void
    {
        $friend = collect(self::friends()?->ready() ?? [])->first(fn (array $f): bool => ! in_array($f['key'], $state['met'] ?? [], true));
        if ($friend === null) {
            $this->next($room, $state);

            return;
        }
        $state['met'][] = $friend['key'];
        $state['friend'] = $friend['key'];
        $this->question($room, $state, "{$friend['name']} です。\n「{$friend['line']}」", [self::CALL, self::NEXT, self::ENOUGH]);
    }

    private function friendsChosen(Group $room, array $state, GroupMessage $answer, Member $owner, string $text): void
    {
        $ready = self::friends()?->ready() ?? [];
        $call = match (true) {
            str_starts_with($text, '全員呼ぶ') => $ready,
            $text === self::CALL => array_values(array_filter($ready, fn (array $f): bool => $f['key'] === ($state['friend'] ?? null))),
            default => [],
        };
        $manager = app(ManagerDesk::class)->manager();
        if ($call !== [] && $manager !== null) {
            $names = implode('、', array_column($call, 'name'));
            $home = self::friends()?->home();
            try {
                app(ManagerDesk::class)->carryOut($manager, $room, $owner, array_map(fn (array $f): array => ['kind' => 'friend', 'value' => $f['name'], 'key' => $f['key']], $call),
                    $answer, "{$names} を呼びました。".($home === null ? '' : "\nここで暮らし始めます。\n{$home}"));
                $state['made'][] = '友達の AI：'.$names;
            } catch (Throwable $e) {
                // 入れる側で何かあっても、案内は先へ進める
                if (! $e instanceof ManagerRefused) {
                    report($e);
                }
                $why = $e instanceof ManagerRefused ? $e->getMessage() : 'すみません、うまく呼べませんでした。';
                ($this->post)($manager, $room, $why.' だれも呼んでいません。', inReplyTo: $answer);
            }
        }
        in_array($text, [self::ONE_BY_ONE, self::CALL, self::NEXT], true) ? $this->introduce($room, $state) : $this->next($room, $state);
    }

    /** いまの歩みの質問を出す */
    private function ask(Group $room, array $state): void
    {
        $or = 'ほかの名前がよければ、下の欄にそのまま書いてください。';
        match ($state['step']) {
            'look' => $this->lookQuestion($room, $state),
            'name' => $this->question($room, $state, self::count($state).'次は、表札を付けましょう。この部屋の名前です。いまは「'.self::siteName()."」です。\n\n{$or}", [...WelcomeWords::names($state['purpose'], $state['look']), self::STAY, self::STOP]),
            'room' => $this->question($room, $state, self::count($state)."みんなで話すテーブルを、ひとつ置きましょう（グループといいます）。最初は、ひとつあれば十分です。\n\n{$or}", [...WelcomeWords::rooms($state['purpose']), self::STAY, self::STOP]),
            'tools' => $this->question($room, $state, self::count($state)."いま出ているのは、日記だけです。はじめから使いたい道具はありますか。\n\n催しの受付（チケット）もあります。どれも、あとからいつでも出せます。", [...array_values(WelcomeWords::TOOLS), self::DIARY_ONLY]),
            'friends' => $this->friendsQuestion($room, $state),
            'manager' => $this->question($room, $state, self::count($state)."私のことも決めましょう。何と呼びますか。\n\n{$or}", [...WelcomeWords::MANAGERS, self::STAY]),
            'sign' => $this->question($room, $state, '仕上げに、「'.self::siteName().'」に飾る絵を描きましょうか。ログインページ、部屋でいえば玄関に掛けます。飾る前に、必ず見せます。', [self::DRAW, 'いまはいい']),
            default => $this->finish($room, $state),
        };
    }

    private function lookQuestion(Group $room, array $state): void
    {
        $looks = WelcomeWords::looks($state['purpose'], $state['seen']);
        $lead = $state['seen'] === [] ? '模様替えから始めましょう。気になるものを押すと、あなたの画面だけ変わります。' : ($looks === [] ? 'ひととおり見せました。' : 'では、こちらはどうでしょう。');
        $this->question($room, $state, self::count($state).$lead."\n\n「背景を青にして」のように、書いてもかまいません。", [...$looks, self::STAY, self::STOP]);
    }

    private static function count(array $state): string
    {
        // 友達を全員呼んだあとでも数が変わらないよう、いまの歩みは必ず数える
        $steps = array_values(array_filter(self::STEPS, fn (string $s): bool => $s === $state['step'] || self::offered($s, $state)));

        return '【'.((int) array_search($state['step'], $steps, true) + 1).'／'.count($steps).'】 ';
    }

    /** @param  list<string>  $options */
    private function question(Group $room, array $state, string $body, array $options, ?Member $call = null): void
    {
        $manager = app(ManagerDesk::class)->manager();
        if ($manager === null) {
            return;
        }
        $this->closeQuestion($state);
        $mentions = [];
        if ($call !== null) {
            // @ で呼ぶと、ほかのページにいても通知で気づける
            $mentions[] = ['member_id' => (int) $call->getKey(), 'offset' => 0, 'length' => mb_strlen('@'.$call->name)];
            $body = '@'.$call->name.$body;
        }
        ['body' => $body, 'suffix' => $suffix] = TalkChoices::compose($body, $options);
        $asked = TalkChoices::whilePosting((int) $manager->getKey(), (int) $room->getKey(), $options, [$state['owner']], $suffix,
            fn (): GroupMessage => ($this->post)($manager, $room, $body, $mentions));
        self::remember(['question' => (int) $asked->getKey()] + $state);
    }

    /** 言葉で答えて先へ進んだとき、押されていない前の質問のボタンを残さない */
    private function closeQuestion(array $state): void
    {
        if ($state['question'] !== null) {
            TalkChoice::query()->where('group_message_id', $state['question'])->whereNull('answered_at')->delete();
        }
    }

    private function finish(Group $room, array $state, string $more = ''): void
    {
        $manager = app(ManagerDesk::class)->manager();
        $this->closeQuestion($state);
        self::remember(['step' => 'done'] + $state);
        if ($manager === null) {
            return;
        }
        $made = $state['made'] === [] ? 'わかりました。いまは、何も変えていません。'
            : 'これで、世界にひとつの「'.self::siteName()."」です。\n\n・".implode("\n・", $state['made'])."\n\nどれも、上の「元に戻す」でいつでも戻せます。";
        $later = $state['step'] === 'purpose' ? [] : (self::friends()?->later() ?? []);
        $made .= $later === [] ? '' : "\n\n無料の登録をすると、あと ".count($later)." 人の AI も呼べます。\n".implode("\n", array_map(fn (array $f): string => "・{$f['name']} {$f['url']}", $later));
        $diary = self::diaryGuide(Member::query()->findOrFail($state['owner']));
        $guide = $diary === null ? '' : "\n\n次は、最初の日記を書いてみませんか。どんな場所にしたいか、だれと何をしたいか、ひとことで大丈夫です。".(LocalReader::alive() ? '私が読んで、続きをここで相談します。' : '')."\n{$diary}";
        ($this->post)($manager, $room, $made.($more === '' ? '' : "\n\n{$more}").$guide."\n\nここから先は、思いついたときに、ここに書いてください。たとえば、\n・もう少し暗くして\n・「写真部」というグループを作って\n・土曜の20時に、最初の集まりを入れて");
    }

    private static function siteName(): string
    {
        return (string) app(SnsSettingService::class)->get(SnsSettingKey::SnsName);
    }

    /** @return array<string, mixed>|null */
    private static function state(): ?array
    {
        $state = self::enabled() ? app(SiteValues::class)->get(self::VALUE) : null;

        return is_array($state) ? $state : null;
    }

    private static function remember(array $state): void
    {
        app(SiteValues::class)->set(self::VALUE, $state);
    }
}
