<?php

namespace App\Features\Priv8Manager\Reader;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Welcome\WelcomeTour;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: この SNS を入れた AI が、管理人室で話す（manager-local、2026-12-26）。設定 priv8.manager_local（既定オフ）。
 *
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
        $message = GroupMessage::query()->find($read->message_id);
        if ($message !== null && $read->group !== null && $read->manager !== null) {
            ($this->post)($read->manager, $read->group, self::body($body), inReplyTo: $message);
        }
        $read->update(['status' => ManagerRead::DONE]);
    }

    /** 返事をせずに閉じる */
    public function done(int $id): void
    {
        $this->taken($id)->update(['status' => ManagerRead::DONE]);
    }

    /** 管理人室で、その人にメンションして話しかける */
    public function call(Member $member, string $body): void
    {
        $manager = app(ManagerDesk::class)->manager();
        $room = self::enabled() ? app(ManagerRoom::class)->ensure($member) : null;
        if ($room === null || $manager === null) {
            throw new ManagerRefused('管理人室がありません。');
        }
        ($this->post)($manager, $room, '@'.$member->name.' '.self::body($body), [['member_id' => (int) $member->getKey(), 'offset' => 0, 'length' => mb_strlen('@'.$member->name)]]);
    }

    /** @return array<string, mixed>|null */
    private function message(ManagerRead $read): ?array
    {
        $message = GroupMessage::query()->find($read->message_id);
        if ($message === null || $read->group === null || $read->requester === null) {
            $read->update(['status' => ManagerRead::FAILED]);

            return null;
        }

        return ['kind' => 'room', 'id' => (int) $read->getKey(), 'message_id' => (int) $message->getKey(),
            'member_id' => (int) $read->requester->getKey(), 'member_name' => $read->requester->name, 'body' => (string) $message->body,
            'before' => $this->before($read->group, (int) $message->getKey()), 'guide' => WelcomeTour::diaryGuide($read->requester)];
    }

    /** 設置したオーナーの、最初の日記（1 度だけ）。管理人は日記には書かず、管理人室で応える @return array<string, mixed>|null */
    private function diary(): ?array
    {
        $diary = app(WelcomeTour::class)->takeDiary();
        $room = $diary === null ? null : app(ManagerRoom::class)->ensure($diary->member);

        return $diary === null || $room === null ? null : ['kind' => 'diary', 'id' => (int) $diary->getKey(), 'member_id' => (int) $diary->member_id, 'member_name' => $diary->member->name,
            'title' => (string) $diary->title, 'body' => mb_substr((string) $diary->body, 0, 4000), 'before' => $this->before($room, PHP_INT_MAX), 'guide' => null];
    }

    /** @return list<array{by: string, member_id: int|null, body: string}> */
    private function before(Group $room, int $id): array
    {
        return GroupMessage::query()->with('author')->where('group_id', $room->getKey())->where('id', '<', $id)->orderByDesc('id')->limit(self::BEFORE)->get()->reverse()
            ->map(fn (GroupMessage $m): array => ['by' => (string) $m->author?->name, 'member_id' => $m->member_id === null ? null : (int) $m->member_id, 'body' => mb_substr((string) $m->body, 0, 1500)])->values()->all();
    }

    private function giveUpOld(): void
    {
        ManagerRead::query()->where(fn ($q) => $q->where('status', ManagerRead::TAKEN)->where('taken_at', '<', now()->subMinutes(self::ANSWER_MINUTES)))
            ->orWhere(fn ($q) => $q->where('status', ManagerRead::WAITING)->where('created_at', '<', now()->subHours(self::KEEP_HOURS)))->get()
            ->each(function (ManagerRead $read): void {
                $read->update(['status' => ManagerRead::FAILED]);
                $message = GroupMessage::query()->find($read->message_id);
                if ($message !== null && $read->group !== null && $read->manager !== null) {
                    ($this->post)($read->manager, $read->group, 'すみません、返事ができないまま時間がたってしまいました。まだ必要なら、もう一度書いてください。', inReplyTo: $message);
                }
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
