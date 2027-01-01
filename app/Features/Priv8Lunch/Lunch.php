<?php

namespace App\Features\Priv8Lunch;

use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * ランチランダマイザー（/lunch、設定 PRIV8_LUNCH）: 平日 11 時に「ランチに行く人！」と声をかけ、11 時 35 分に締め切り、くじで組と出発の時刻を決めて知らせる。
 *
 * 人が決めると、サイコロを振っても裏を疑われる。だから声をかけるのも発表するのも、専用の AI アカウント「ランチランダマイザー君」。オーナーの名前は出さない。
 * 参加は SNS のイベントそのもの。「ランチ参加！」と書いても、イベントの「参加する」でも、アプリのボタンでもよい。
 * 始める・時刻を変える・やめるは、/lunch の画面（サイトの管理者）からでも、管理人に頼んでもよい。
 * 表と値の名前が site_lunch なのは、公開側の章 day4 で使い始めた SNS の続きを、そのまま引き継ぐため。
 * 時計は tick が進める。5 分ごとのスケジュール・管理人の見張り・画面を開いた人のどれが呼んでも、同じ結果になる。
 */
final class Lunch
{
    private const VALUE = 'site-lunch';

    public const BOT = 'ランチランダマイザー君';

    public const GROUP = 'ランチ';

    private const TIMES = ['call' => '11:00', 'close' => '11:35', 'first' => '12:00'];

    /** 組ごとに出発をずらす分。店の前で並ばないように */
    private const GAP = 15;

    /** くじが覚えている、前のランチの回数 */
    public const REMEMBERS = 10;

    public function __construct(private readonly SiteValues $values) {}

    public static function enabled(): bool
    {
        return (bool) config('priv8.lunch');
    }

    /** @return array{group: int, bot: int, call: string, close: string, first: string}|null 使い始めていない・やめた・設定で切ってあるなら null */
    public function settings(): ?array
    {
        $s = self::enabled() ? $this->saved() : null;

        return $s === null || ($s['stopped'] ?? false) ? null : $s;
    }

    /** @return array{group: int, bot: int, call: string, close: string, first: string, stopped?: bool}|null やめたあとも残る、前の部屋と時刻 */
    public function saved(): ?array
    {
        $s = $this->values->get(self::VALUE);

        return is_array($s) ? $s : null;
    }

    /** 始めるときの画面に入れておく時刻 @return array{call: string, close: string, first: string} */
    public function times(): array
    {
        return array_intersect_key($this->saved() ?? [], self::TIMES) + self::TIMES;
    }

    /** やめる。部屋と、これまでのくじは残る。今日の声かけが始まっていたら、とりやめを知らせる */
    public function stop(): string
    {
        $s = $this->settings();
        if ($s === null) {
            return 'ランチランダマイザーは、いまは動いていません。';
        }
        $this->values->set(self::VALUE, ['stopped' => true] + $s);
        $day = LunchDay::query()->whereNull('drawn_at')->where('day', Carbon::now(config('app.timezone'))->toDateString())->first();
        $day?->update(['drawn_at' => now()]);
        $bot = Member::query()->find($s['bot']);
        if ($day?->event !== null && $bot !== null) {
            app(CreateEventComment::class)($bot, $day->event, '今日のくじは、とりやめになりました。');
        }

        return 'ランチランダマイザーを止めました。もう声はかけません。「'.self::GROUP.'」の部屋と、これまでの書き込みは残っています。';
    }

    /**
     * 使い始める（管理人が、オーナーの OK をもらってから）。もう使っていれば、時刻だけを変える
     *
     * @param  array<string, mixed>  $spec
     *
     * @throws ManagerRefused
     */
    public function setUp(OperationContext $context, array $spec): string
    {
        if (! self::enabled()) {
            throw new ManagerRefused('このサイトでは、ランチランダマイザーを使えません。');
        }
        $before = $this->saved();
        $times = [];
        foreach (self::TIMES as $key => $usual) {
            $time = $spec[$key] ?? $before[$key] ?? $usual;
            $times[$key] = is_string($time) && preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time) === 1 ? str_pad($time, 5, '0', STR_PAD_LEFT) : throw new ManagerRefused('時刻は 11:00 のように決めてください。');
        }
        if ($times['call'] >= $times['close'] || $times['close'] > $times['first']) {
            throw new ManagerRefused('声をかける時刻、締め切り、出発の順になるように決めてください。');
        }
        $owner = $context->requestedBy;
        // 部屋より先に。AI アカウントを作れないサイトで、空の部屋だけが残らないように
        try {
            $bot = Member::query()->find($before['bot'] ?? 0) ?? Member::query()->where('owner_member_id', $owner->getKey())->where('name', self::BOT)->first()
                ?? app(CreateAiAccount::class)($owner, self::BOT);
        } catch (AiAccountActionException) {
            throw new ManagerRefused(self::BOT.'の AI アカウントを作れませんでした。管理画面で、AI アカウントを使えるようになっているか、数の上限に達していないかを見てください。');
        }
        $group = Group::query()->find($before['group'] ?? 0) ?? Group::query()->where('name', self::GROUP)->first();
        $operator = app(GroupOperator::class);
        if ($group === null) {
            $made = $operator->create($context, self::GROUP, $owner, '今日のランチの相手が、くじで決まる部屋です。', everyone: true)[0];
            $group = $made->ok() ? Group::query()->findOrFail($made->groupId) : throw new ManagerRefused($made->message);
        }
        $operator->add($context, $group, $bot);
        $this->values->set(self::VALUE, ['group' => (int) $group->id, 'bot' => (int) $bot->getKey()] + $times);

        return "「{$group->name}」の部屋に、".self::BOT."が来ました。平日の {$times['call']} に「ランチに行く人！」と声をかけ、{$times['close']} に締め切って、くじで組を決めます（最初の組の出発は {$times['first']}）。";
    }

    /**
     * 画面から始める・時刻を変える。途中で断ったら、部屋も AI アカウントも残さない（管理人からは KitMaker がまとめて戻す）
     *
     * @param  array<string, mixed>  $spec
     *
     * @throws ManagerRefused
     */
    public function start(OperationContext $context, array $spec): string
    {
        return DB::transaction(fn (): string => $this->setUp($context, $spec));
    }

    /** 声をかける時刻・締め切りの時刻が来ていたら、する。何度呼んでも 1 日に 1 度だけ */
    public function tick(): void
    {
        $s = $this->settings();
        if ($s === null || Carbon::now(config('app.timezone'))->isWeekend()) {
            return;
        }
        $now = Carbon::now(config('app.timezone'));
        $day = LunchDay::query()->where('day', $now->toDateString())->first();
        $due = $day === null ? $now->between($now->copy()->setTimeFromTimeString($s['call']), $now->copy()->setTimeFromTimeString($s['close'])->subSecond())
            : $day->drawn_at === null && $day->closes_at->lessThanOrEqualTo($now);
        if (! $due) {
            return;
        }
        Cache::lock('site-lunch', 60)->get(function () use ($s, $now): void {
            $day = LunchDay::query()->where('day', $now->toDateString())->first();
            $bot = Member::query()->find($s['bot']);
            $group = Group::query()->find($s['group']);
            if ($bot === null || $group === null) {
                return;
            }
            if ($day === null) {
                $this->call($bot, $group, $now, $s);
            } elseif ($day->drawn_at === null) {
                $this->draw($bot, $day, $now, $s);
            }
        });
    }

    /** @param array{call: string, close: string, first: string} $s */
    private function call(Member $bot, Group $group, Carbon $now, array $s): void
    {
        // 「今日のランチ」の知らせは、新しいイベントの、いつもの知らせに任せる
        DB::transaction(function () use ($bot, $group, $now, $s): void {
            $day = LunchDay::query()->create(['day' => $now->toDateString(), 'group_id' => $group->id, 'closes_at' => $now->copy()->setTimeFromTimeString($s['close'])]);
            $event = app(CreateEvent::class)($bot, $group, new GroupEventFormData(
                name: '今日のランチ '.$now->format('n/j'),
                body: "ランチに行く人！\n\n{$s['close']} までに、下のコメントに「ランチ参加！」と書いてください。だれと行くかは、ぼくがくじで決めます。\n\n".url('/lunch/'.$day->id),
                open_date: $now->toDateString(), open_date_comment: '', area: '', application_deadline: null, capacity: null, open_time: $s['first'],
            ));
            $day->update(['event_id' => $event->id]);
        });
    }

    /** @param array{first: string} $s */
    private function draw(Member $bot, LunchDay $day, Carbon $now, array $s): void
    {
        $event = $day->event;
        $people = $event === null ? [] : $event->participants()->whereNull('owner_member_id')
            ->whereIn('members.id', KitAudience::memberIds((int) $day->group_id))->orderBy('members.id')->get()->keyBy('id');
        if ($event === null || count($people) === 0) {
            // だれも来なかった日は、呼びかけだけが残らないように片付ける
            $day->update(['drawn_at' => $now]);
            if ($event !== null && $event->comments()->doesntExist()) {
                app(DeleteEvent::class)->purge($event);
            }

            return;
        }
        $ids = array_map(intval(...), $people->keys()->all());
        $parties = LunchDraw::parties($ids, $this->past((int) $day->id, $ids), self::apart($people->all()));
        $first = $now->copy()->setTimeFromTimeString($s['first']);
        $lines = [];
        DB::transaction(function () use ($day, $event, $parties, $people, $first, $now, &$lines): void {
            foreach ($parties as $n => $party) {
                $leaves = $first->copy()->addMinutes($n * self::GAP);
                foreach ($party as $id) {
                    LunchSeat::query()->create(['day_id' => $day->id, 'member_id' => $id, 'party' => $n, 'leaves_at' => $leaves]);
                }
                $lines[] = LunchSeat::letter($n).' グループ（'.$leaves->format('H:i')." に出発）\n".implode('、', array_map(fn (int $id): string => $people[$id]->name.'さん', $party));
            }
            $day->update(['drawn_at' => $now]);
            // 締め切ったあとに参加を押しても、組は無いので、満員にしておく
            $event->update(['capacity' => count($people), 'accepts_waiting' => false]);
        });
        app(CreateEventComment::class)($bot, $event, count($people) === 1
            ? "今日は {$people->first()->name}さんだけでした。だれかに声をかけてみてください。"
            : "くじを引きました！\n\n".implode("\n\n", $lines)."\n\nこの顔ぶれで、時間になったら食べに行ってください。いってらっしゃい！");
        foreach ($parties as $n => $party) {
            Notification::send($people->only($party), new LunchNotice($bot, $day,
                '今日のランチは '.LunchSeat::letter($n).' グループ。'.$first->copy()->addMinutes($n * self::GAP)->format('H:i').' に出発です'));
        }
    }

    /**
     * 最近のランチでいっしょだった 2 人。新しいほど重い
     *
     * @param  list<int>  $ids
     * @return array<string, int>
     */
    private function past(int $today, array $ids): array
    {
        $pairs = [];
        $days = LunchDay::query()->where('id', '<', $today)->whereNotNull('drawn_at')->whereHas('seats')->orderByDesc('day')->limit(self::REMEMBERS)->pluck('id')->all();
        foreach ($days as $i => $id) {
            foreach (LunchSeat::query()->where('day_id', $id)->whereIn('member_id', $ids)->get()->groupBy('party') as $seats) {
                $party = $seats->pluck('member_id')->all();
                foreach ($party as $n => $a) {
                    foreach (array_slice($party, $n + 1) as $b) {
                        $pairs[LunchDraw::pair((int) $a, (int) $b)] = ($pairs[LunchDraw::pair((int) $a, (int) $b)] ?? 0) + self::REMEMBERS - $i;
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  array<int, Member>  $people
     * @return list<string>
     */
    private static function apart(array $people): array
    {
        $pairs = [];
        foreach ($people as $id => $member) {
            foreach (array_intersect(BlockLookup::idsBlockedBetween($member), array_keys($people)) as $other) {
                $pairs[] = LunchDraw::pair($id, (int) $other);
            }
        }

        return array_values(array_unique($pairs));
    }

    /** 「ランチ参加！」と書いた人を参加に、「やっぱり行けない」と書いた人を外す */
    public static function commented(EventCommentPosted $posted): void
    {
        $member = $posted->commenter;
        $day = $member->isAiAccount() || app(self::class)->settings() === null ? null : LunchDay::query()->where('event_id', $posted->event->getKey())->first();
        $body = preg_replace('/\s+/u', '', (string) $posted->comment->body);
        $joining = match (true) {
            $day === null => null,
            preg_match('/不参加|(?:参加|行)(?:しない|しません|できない|できません|けない|けません|かない|きません)|やめ|キャンセル|取り消/u', $body) === 1 => false,
            preg_match('/参加|行く|行きます|いきます|いく[！!。]/u', $body) === 1 => true,
            default => null,
        };
        if ($day === null || $joining === null) {
            return;
        }
        try {
            if ($day->isOpen()) {
                app(SetParticipation::class)($member, $posted->event->fresh() ?? $posted->event, $joining);
            } elseif ($joining && ! $day->seats()->where('member_id', $member->getKey())->exists()) {
                $bot = Member::query()->find(app(self::class)->settings()['bot'] ?? 0);
                if ($bot !== null) {
                    app(CreateEventComment::class)($bot, $posted->event, "{$member->name}さん、ごめんなさい、今日のくじはもう引いてしまいました。引き直しはしない決まりなので、また次のランチで！");
                }
            }
        } catch (Throwable $e) {
            report($e); // 受け付けが落ちても、書き込みは残っている
        }
    }

    /** イベントに、本人の言葉として書く。参加の受け付けは commented がする @throws ManagerRefused */
    public function answer(Member $member, LunchDay $day, bool $joining): void
    {
        $event = $day->eventFor($member);
        if ($event === null || ! LunchAccess::canJoin($member, $day)) {
            throw new ManagerRefused('今日のくじは、もう締め切りました。');
        }
        if ($event->isParticipant($member) !== $joining) {
            app(CreateEventComment::class)($member, $event, $joining ? 'ランチ参加！' : 'やっぱり、今日はやめておきます。');
        }
    }
}
