<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Diary\DiaryAccess;
use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\Priv8CheckLogin\CheckLogin;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Features\Priv8Manager\Reader\ManagerRead;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Diary;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use Throwable;

/**
 * priv8: 管理人と話すトピック（manager-local、2026-12-26）。
 *
 * 管理人室（グループ）に「どんな SNS にしますか」というトピックを 1 つ立て、管理人とはそのコメントで話す。Flow の画面は使わない。
 * 管理人室のトピックとコメントに書かれたことは、どれも管理人への頼みとして順番待ち（ManagerRead）に入る。
 * オーナーの部屋（OwnerRoom）があるときは、オーナーとはそこで話し、管理人室にはほかの人と話すトピックを別に立てる。
 */
final class ManagerTopic
{
    /** owner・topic・shared（オーナーの部屋があるとき、みんなの管理人室のトピック）・door（まだ通していない）・diary（wait か、読んだ日記の番号） */
    private const VALUE = 'manager-topic';

    private const FIRST = 'どんな SNS にしますか';

    private const LATER = '管理人への頼みごと';

    private const SHARED = '管理人に聞いてみよう';

    public function __construct(private readonly CreateTopic $create, private readonly CreateTopicComment $comment) {}

    /**
     * 設置した直後の支度（priv8:manager:room start）。まだだれも使っていない SNS なら、アプリを全部しまって「どんな SNS にしますか」と聞いておく。
     * 使い始めている SNS では、アプリに触らず、話す場所だけを用意する。2 度目からは何もしない。
     * $words は、書かれたことを読む AI がいるか。始めたら true
     */
    public function open(Member $owner, bool $words = true): bool
    {
        if (! LocalReader::enabled() || ! SiteAdmin::is($owner)) {
            return false;
        }
        OwnerRoom::rename();
        if (self::topic() !== null) {
            $this->moveIn($owner);

            return false;
        }
        $fresh = self::state() === null && self::fresh();
        if ($fresh) {
            $this->putAppsAway();
        }
        $this->start($owner, $fresh, $words);

        return $fresh;
    }

    /** 管理人とオーナーが話すトピック（オーナーの部屋があればその中、無ければ管理人室）。消されていたら null */
    public static function topic(): ?GroupTopic
    {
        return self::at('topic');
    }

    /** この人が管理人と話すトピック。オーナーの部屋があるとき、ほかの人は管理人室のトピック（まだだれも呼んでいなければ null） */
    public static function topicFor(Member $member): ?GroupTopic
    {
        $topic = self::topic();

        return $topic !== null && ((int) $topic->group_id === ManagerRoom::id() || (int) $member->getKey() === (self::state()['owner'] ?? 0)) ? $topic : self::at('shared');
    }

    /** 書かれたことが管理人への頼みになるグループか */
    public static function listensIn(int $groupId): bool
    {
        return in_array($groupId, array_filter([ManagerRoom::id(), OwnerRoom::id()]), true);
    }

    private static function at(string $key): ?GroupTopic
    {
        $id = self::state()[$key] ?? null;
        $topic = $id === null ? null : GroupTopic::query()->find($id);

        return $topic !== null && self::listensIn((int) $topic->group_id) ? $topic : null;
    }

    /** 管理人が、その人にメンションして話しかける。トピックが消されていたら立て直す @throws ManagerRefused */
    public function call(Member $member, string $body): void
    {
        $room = LocalReader::enabled() ? app(ManagerRoom::class)->ensure($member) : null;
        $owner = $member->owner_member_id === null && SiteAdmin::is($member) ? $member : Member::query()->find(self::state()['owner'] ?? 0);
        $topic = $owner === null ? null : match (true) {
            self::topic() === null && $owner->is($member) => $this->start($owner, false, true),
            default => self::topicFor($member) ?? $this->share($owner),
        };
        if ($room === null || $topic === null) {
            throw new ManagerRefused('管理人室がありません。');
        }
        $this->say($topic, '@'.$member->name.' '.$body);
    }

    /** 頼みへの返事。ほかの人も話しているトピックでは、だれへの返事かを頭に付ける */
    public function reply(GroupTopic $topic, Member $to, string $body): void
    {
        $others = GroupTopicComment::query()->where('group_topic_id', $topic->getKey())->whereNotNull('member_id')
            ->whereNotIn('member_id', [(int) $to->getKey(), (int) app(ManagerDesk::class)->manager()?->getKey()])->exists();
        $this->say($topic, ($others ? '@'.$to->name.' ' : '').$body);
    }

    public static function posted(TopicPosted $event): void
    {
        self::ask($event->topic, null, $event->author);
    }

    public static function commented(TopicCommentPosted $event): void
    {
        self::ask($event->topic, $event->comment, $event->commenter);
    }

    /** 画面に出す管理人の様子: reading（読んでいる）・asleep（止まっていて、頼みが待っている）・idle。管理人と話すトピックでなければ null */
    public static function mood(int $topicId): ?string
    {
        if (! LocalReader::enabled() || GroupTopic::query()->whereKey($topicId)->whereIn('group_id', array_filter([ManagerRoom::id(), OwnerRoom::id()]))->doesntExist()) {
            return null;
        }

        $waiting = ManagerRead::query()->where('topic_id', $topicId)->whereIn('status', [ManagerRead::WAITING, ManagerRead::TAKEN])->exists();

        return $waiting ? (LocalReader::alive() ? 'reading' : 'asleep') : 'idle';
    }

    /** 管理人と話すトピックを、だれが読めるか: owner（オーナーと管理人だけ）・all（メンバー全員）。ほかのトピックなら null。2 つの管理人室は名前が同じなので、画面に出す */
    public static function readers(int $topicId): ?string
    {
        $groupId = LocalReader::enabled() ? (int) GroupTopic::query()->whereKey($topicId)->value('group_id') : 0;

        return $groupId === 0 || OwnerRoom::id() === null || ! self::listensIn($groupId) ? null : ($groupId === OwnerRoom::id() ? 'owner' : 'all');
    }

    /** 呼びかけたオーナーを、まだトピックへ通していなければ、そのトピック（1 度だけ） */
    public static function firstVisit(Member $member): ?GroupTopic
    {
        $state = self::state();
        if (! ($state['door'] ?? false) || $state['owner'] !== (int) $member->getKey()) {
            return null;
        }
        self::remember(['door' => false] + $state);

        return self::topic();
    }

    /** まだ最初の日記を書いていないオーナーに勧める、書く画面の URL */
    public static function diaryGuide(Member $member): ?string
    {
        $state = self::state();

        return ($state['diary'] ?? null) === 'wait' && $state['owner'] === (int) $member->getKey() && self::ownDiary($state) === null ? route('diary.new') : null;
    }

    /** オーナーが最初の日記を書いていたら、1 度だけ渡す。管理人に見えない公開範囲のものは読まない */
    public static function takeDiary(): ?Diary
    {
        $state = self::state();
        $diary = ($state['diary'] ?? null) === 'wait' ? self::ownDiary($state) : null;
        if ($diary === null) {
            return null;
        }
        self::remember(['diary' => (int) $diary->getKey()] + $state);

        return DiaryAccess::canView(app(ManagerDesk::class)->manager(), $diary) ? $diary : null;
    }

    private static function ask(GroupTopic $topic, ?GroupTopicComment $comment, Member $author): void
    {
        try {
            $manager = LocalReader::enabled() && self::listensIn((int) $topic->group_id) && ! $author->isAiAccount() ? app(ManagerDesk::class)->manager() : null;
            $body = (string) $comment?->body;
            if ($manager === null || (preg_match('/^\s*[@＠]/u', $body) === 1 && ! str_starts_with(ltrim(mb_ltrim($body), '@＠'), $manager->name))) {
                return; // 「@ほかの人」で始まるものは、メンバーどうしの話
            }
            ManagerRead::query()->create(['group_id' => $topic->group_id, 'manager_id' => $manager->getKey(), 'requester_id' => $author->getKey(),
                'topic_id' => $topic->getKey(), 'topic_comment_id' => $comment?->getKey(), 'status' => ManagerRead::WAITING]);
        } catch (Throwable $e) {
            report($e); // 頼みの受け付けが落ちても、書き込みは成功している
        }
    }

    /** 設置した人が 1 人だけいて、だれもまだ何も書いていない。前の版の案内が始まっている SNS は、もう使い始めたとみなす */
    private static function fresh(): bool
    {
        $people = Member::query()->whereNull('owner_member_id')->where('email', '!=', CheckLogin::EMAIL)->pluck('id');

        return $people->count() === 1 && app(SiteValues::class)->get('manager-welcome') === null
            && GroupMessage::query()->whereIn('member_id', $people)->doesntExist()
            && GroupTopic::query()->whereIn('member_id', $people)->doesntExist();
    }

    /** アプリを出し入れしたことがある SNS と、前の版で設置した SNS（管理人が日記を書いている）では、触らない */
    private function putAppsAway(): void
    {
        $touched = array_filter(array_keys(app(SiteValues::class)->all()), fn (string $k): bool => str_starts_with($k, 'app.')) !== []
            || Diary::query()->whereIn('member_id', Member::query()->whereNotNull('owner_member_id')->select('id'))->exists();
        if (! SiteApps::enabled() || $touched) {
            return;
        }
        foreach (array_keys(SiteApps::APPS) as $app) {
            app(SiteApps::class)->put($app, false);
        }
    }

    private function start(Member $owner, bool $fresh, bool $words): ?GroupTopic
    {
        $room = app(ManagerRoom::class)->ensure($owner);
        $manager = app(ManagerDesk::class)->manager();
        if ($room === null || $manager === null) {
            return null;
        }
        $room = app(OwnerRoom::class)->ensure($owner, $manager) ?? $room;
        $topic = ($this->create)($manager, $room, new GroupTopicFormData($fresh ? self::FIRST : self::LATER, $fresh ? $this->hello($owner, $words) : self::help($owner)));
        self::remember(['owner' => (int) $owner->getKey(), 'topic' => (int) $topic->getKey(), 'door' => $fresh, 'diary' => self::state()['diary'] ?? ($fresh ? 'wait' : null)] + (self::state() ?? []));

        return $topic;
    }

    private static function help(Member $owner): string
    {
        return "@{$owner->name} 管理人への頼みごとは、このトピックのコメントに書いてください。\n\nたとえば、\n・もう少し暗い色にして\n・「写真部」というグループを作って\n・参加アンケートを作って";
    }

    /** 管理人室に、みんなが管理人と話すトピックを立てる（はじめて、オーナーのほかの人を呼ぶとき） */
    private function share(Member $owner): ?GroupTopic
    {
        $room = app(ManagerRoom::class)->ensure($owner);
        $manager = app(ManagerDesk::class)->manager();
        if ($room === null || $manager === null) {
            return null;
        }
        $topic = ($this->create)($manager, $room, new GroupTopicFormData(self::SHARED, "この SNS の管理人です。分からないことや、ほしいものがあれば、このトピックのコメントに書いてください。\n\nここは、メンバー全員が読めます。"));
        self::remember(['shared' => (int) $topic->getKey()] + (self::state() ?? []));

        return $topic;
    }

    /** 前の版で入れて、全員が読める管理人室で話してきた SNS に、オーナーの部屋を足す（1 度だけ） */
    private function moveIn(Member $owner): void
    {
        $manager = app(ManagerDesk::class)->manager();
        if (! OwnerRoom::enabled() || OwnerRoom::id() !== null || $manager === null || (int) (self::state()['owner'] ?? 0) !== (int) $owner->getKey()) {
            return;
        }
        $before = self::topic();
        $room = app(OwnerRoom::class)->ensure($owner, $manager);
        if ($room === null) {
            return;
        }
        $topic = ($this->create)($manager, $room, new GroupTopicFormData(self::LATER, "@{$owner->name} オーナーと私だけの管理人室を用意しました。ここで話したことは、ほかのメンバーには見えません。\n\nこれからの頼みごとは、このトピックのコメントに書いてください。これまでの管理人室は、みんなが頼みごとをする場所としてそのまま使えます（名前は同じですが、ここには 🗝️ が付いています）。"));
        self::remember(['topic' => (int) $topic->getKey(), 'shared' => $before === null ? null : (int) $before->getKey()] + (self::state() ?? []));
    }

    private function hello(Member $owner, bool $words): string
    {
        $askName = $words && OwnerName::unknown($owner);
        $hello = ($askName ? '@'.$owner->name.' ' : "@{$owner->name}、")."いらっしゃいませ。この SNS の管理人です。\n\nいまは、日記やグループなど、はじめからある機能だけにしてあります。ほかの道具は、必要になったら私が出します。\n\n".($askName ? '' : "どんな SNS にしますか。\n\n");

        $hello .= OwnerRoom::id() === null ? '' : "ここで話すことは、あなたと私にしか見えません。\n\n";

        if ($askName) {
            return $hello."はじめに、2 つ教えてください。下のコメントに、ひとことずつで大丈夫です。\n\n・何とお呼びしましょう。いまは「".OwnerName::FIRST."」と出ていて、あとから来る人にもそう見えます。本名でなくてかまいません\n・だれと、何をする場所にしたいですか。名前も色も、そこから一緒に決めていきましょう";
        }

        return $hello.($words ? 'だれと、何をする場所にしたいか、下のコメントにひとことで書いてください。名前も色も、そこから一緒に決めていきましょう。'
            : 'いまは、私の考える AI がつながっていないので、ここに書かれても返事ができません。私を入れてくれたときの AI の画面で、どんな場所にしたいかを話してください。');
    }

    private function say(GroupTopic $topic, string $body): void
    {
        $manager = app(ManagerDesk::class)->manager() ?? throw new ManagerRefused('管理人がいません。');
        ($this->comment)($manager, $topic, $body);
    }

    private static function ownDiary(array $state): ?Diary
    {
        return Diary::query()->with('member')->where('member_id', $state['owner'])->orderBy('id')->first();
    }

    /** @return array<string, mixed>|null */
    private static function state(): ?array
    {
        $state = LocalReader::enabled() ? app(SiteValues::class)->get(self::VALUE) : null;

        return is_array($state) ? $state : null;
    }

    private static function remember(array $state): void
    {
        app(SiteValues::class)->set(self::VALUE, $state);
    }
}
