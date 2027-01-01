<?php

namespace App\Features\Priv8Manager\Reader;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\Priv8Lunch\Lunch;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\OwnerRoom;
use App\Features\Priv8Manager\Welcome\ManagerTopic;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Site\Seats\SeatRoom;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: この SNS を入れた AI が、管理人室で話す（manager-local、2026-12-26）。設定 priv8.manager_local（既定オフ）。
 *
 * 話すのは管理人室のトピック（ManagerTopic）。オーナーが Flow を出したあとは、Flow の管理人室に書かれたことにもそこで答える。
 * 同じ PC の見張り役（.agents/skills/openpne-local の openpne-ai watch）が priv8:manager:room で頼みを取りに来て、答えを渡す。
 * ManagerReader と違い、AI は画面の操作も DB も読めない。ここから渡すのは管理人室の会話だけで、変えるのは見張り役の決まったコマンド。
 */
class LocalReader
{
    private const ALIVE = 'priv8:manager-local:alive';

    /** 見張り役が考えている間（返事が続くこともある）も、止まったとはみなさない分数 */
    private const ALIVE_MINUTES = 10;

    /** 渡した頼みの答えを待つ分数。過ぎたら謝って閉じる */
    private const ANSWER_MINUTES = 20;

    private const KEEP_HOURS = 24;

    private const BEFORE = 12;

    public function __construct(private readonly CreateGroupMessage $post) {}

    /** 何でもできる形（manager_power）のサイトは ManagerReader が受けるので、使わない */
    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_local') && ! config('priv8.manager_power') && ManagerRoom::enabled();
    }

    public static function alive(): bool
    {
        return self::enabled() && Cache::has(self::ALIVE);
    }

    /**
     * 見張り役が来た。次の頼みを渡す（無ければ null）
     *
     * @return array<string, mixed>|null
     */
    public function next(): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        Cache::put(self::ALIVE, true, now()->addMinutes(self::ALIVE_MINUTES));
        $this->giveUpOld();
        $read = DB::transaction(function (): ?ManagerRead {
            $read = ManagerRead::query()->where('status', ManagerRead::WAITING)->orderBy('id')->lockForUpdate()->first();
            $read?->update(['status' => ManagerRead::TAKEN, 'taken_at' => now()]);

            return $read;
        });

        return $read === null ? $this->diary() : $this->message($read);
    }

    /** 頼みへの返事 */
    public function reply(int $id, string $body): void
    {
        $read = $this->taken($id);
        $this->answer($read, self::body($body));
        $read->update(['status' => ManagerRead::DONE]);
    }

    /** 返事をせずに閉じる */
    public function done(int $id): void
    {
        $this->taken($id)->update(['status' => ManagerRead::DONE]);
    }

    /** 管理人室のトピックで、その人にメンションして話しかける */
    public function call(Member $member, string $body): void
    {
        app(ManagerTopic::class)->call($member, self::body($body));
    }

    /** 書かれた場所（管理人室のトピック。Flow を出したあとは、その会話でも）に返す。もう消されていたら何もしない */
    private function answer(ManagerRead $read, string $body): void
    {
        if ($read->group === null || $read->manager === null || $read->requester === null) {
            return;
        }
        if ($read->topic_id !== null) {
            $topic = GroupTopic::query()->find($read->topic_id);
            if ($topic !== null) {
                app(ManagerTopic::class)->reply($topic, $read->requester, $body);
            }

            return;
        }
        $message = GroupMessage::query()->find($read->message_id);
        if ($message !== null) {
            ($this->post)($read->manager, $read->group, $body, inReplyTo: $message);
        }
    }

    /** @return array<string, mixed>|null */
    private function message(ManagerRead $read): ?array
    {
        $topic = $read->topic_id === null ? null : GroupTopic::query()->find($read->topic_id);
        $written = match (true) {
            $read->topic_id === null => GroupMessage::query()->find($read->message_id),
            $read->topic_comment_id === null => $topic,
            default => GroupTopicComment::query()->find($read->topic_comment_id),
        };
        if ($written === null || $read->group === null || $read->requester === null) {
            $read->update(['status' => ManagerRead::FAILED]);

            return null;
        }
        $id = (int) $written->getKey();

        return ['kind' => 'room', 'id' => (int) $read->getKey(), 'via' => match (true) {
            $written instanceof GroupTopic => 'topic:'.$id,
            $written instanceof GroupTopicComment => 'topic-comment:'.$id,
            default => 'talk:'.$id,
        }, 'member_id' => (int) $read->requester->getKey(), 'member_name' => $read->requester->name, 'asks_name' => ManagerTopic::asks($read->requester), ...self::place((int) $read->group->getKey()),
            'body' => $written instanceof GroupTopic ? $written->name."\n".$written->body : (string) $written->body,
            'before' => match (true) {
                $written instanceof GroupMessage => $this->before($read->group, $id),
                $written instanceof GroupTopicComment && $topic !== null => $this->comments($topic, $id),
                default => [],
            }, 'guide' => $topic !== null && self::diaryAdvised($topic, (int) $read->manager_id) ? null : ManagerTopic::diaryGuide($read->requester)];
    }

    /** @return array{private: bool, secret_rooms: bool, lunch: array<string, mixed>|null, seats: list<string>, owner_room: string|null} 話している所が、入っている人にしか見えないか。隠した部屋を作れるか。オーナーの部屋で話すトピック */
    private static function place(int $groupId): array
    {
        $topic = ManagerTopic::topic();
        $inside = $topic !== null && (int) $topic->group_id === OwnerRoom::id();

        return ['private' => SecretRooms::is($groupId), 'secret_rooms' => SecretRooms::enabled(), 'lunch' => app(Lunch::class)->settings(), 'seats' => SeatRoom::query()->orderBy('id')->limit(5)->pluck('title')->all(), 'owner_room' => $inside ? route('group.topics.show', $topic) : null];
    }

    /** 最初の日記をもう勧めたか。before は最近の分だけなので、ここで全部を見る（勧めるのは一度だけ） */
    private static function diaryAdvised(GroupTopic $topic, int $manager): bool
    {
        return GroupTopicComment::query()->where('group_topic_id', $topic->getKey())->where('member_id', $manager)->pluck('body')
            ->contains(fn ($body): bool => str_contains((string) $body, '/diary/new'));
    }

    /** 設置したオーナーの、最初の日記（1 度だけ）。管理人は日記には書かず、管理人室で応える @return array<string, mixed>|null */
    private function diary(): ?array
    {
        $diary = ManagerTopic::takeDiary();
        $topic = ManagerTopic::topic();

        return $diary === null ? null : ['kind' => 'diary', 'id' => (int) $diary->getKey(), 'via' => 'diary:'.$diary->getKey(), 'member_id' => (int) $diary->member_id, 'member_name' => $diary->member->name, ...self::place((int) $topic?->group_id),
            'title' => (string) $diary->title, 'body' => mb_substr((string) $diary->body, 0, 4000), 'before' => $topic === null ? [] : $this->comments($topic, PHP_INT_MAX), 'guide' => null];
    }

    /** @return list<array{by: string, member_id: int|null, body: string}> トピックの本文と、その番号より前のコメント */
    private function comments(GroupTopic $topic, int $id): array
    {
        $comments = GroupTopicComment::query()->with('member')->where('group_topic_id', $topic->getKey())->where('id', '<', $id)->orderByDesc('id')->limit(self::BEFORE)->get()->reverse();

        return array_map(self::line(...), [$topic, ...$comments->all()]);
    }

    /** @return list<array{by: string, member_id: int|null, body: string}> */
    private function before(Group $room, int $id): array
    {
        return GroupMessage::query()->with('author')->where('group_id', $room->getKey())->where('id', '<', $id)->orderByDesc('id')->limit(self::BEFORE)->get()->reverse()
            ->map(self::line(...))->values()->all();
    }

    /** @return array{by: string, member_id: int|null, body: string} */
    private static function line(GroupMessage|GroupTopic|GroupTopicComment $said): array
    {
        $by = $said instanceof GroupMessage ? $said->author : $said->member;

        return ['by' => (string) $by?->name, 'member_id' => $said->member_id === null ? null : (int) $said->member_id, 'body' => mb_substr((string) $said->body, 0, 1500)];
    }

    private function giveUpOld(): void
    {
        ManagerRead::query()->where(fn ($q) => $q->where('status', ManagerRead::TAKEN)->where('taken_at', '<', now()->subMinutes(self::ANSWER_MINUTES)))
            ->orWhere(fn ($q) => $q->where('status', ManagerRead::WAITING)->where('created_at', '<', now()->subHours(self::KEEP_HOURS)))->get()
            ->each(function (ManagerRead $read): void {
                $read->update(['status' => ManagerRead::FAILED]);
                $this->answer($read, 'すみません、返事ができないまま時間がたってしまいました。まだ必要なら、もう一度書いてください。');
            });
    }

    /** @throws ManagerRefused */
    private function taken(int $id): ManagerRead
    {
        return ManagerRead::query()->where('status', ManagerRead::TAKEN)->find($id) ?? throw new ManagerRefused('その頼みは、もう終わっています。');
    }

    /** @throws ManagerRefused */
    private static function body(string $body): string
    {
        $body = mb_substr(Str::trim(str_replace("\r\n", "\n", $body)), 0, 4000);

        return $body === '' ? throw new ManagerRefused('本文がありません。') : $body;
    }
}
