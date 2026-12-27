<?php

namespace App\Features\Priv8Circulars;

use App\Features\Priv8Kit\KitAudience;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** priv8: 回覧を回す・「見ました」・まだの人にもう一度知らせる */
final class Circulars
{
    /** もう一度知らせるまでの間（同じ人を何度も鳴らさない） */
    public const REMIND_AFTER_HOURS = 20;

    private const CHUNK = 500;

    /** 回す。相手はいまのメンバー（回す人・AI のアカウント・ログインを止められた人を除く） */
    public static function send(Member $owner, string $title, string $body, ?Group $group): Circular
    {
        $circular = DB::transaction(function () use ($owner, $title, $body, $group): Circular {
            $circular = Circular::query()->create(['owner_id' => $owner->getKey(), 'group_id' => $group?->getKey(), 'title' => $title, 'body' => $body]);
            Member::query()
                ->whereNull('owner_member_id')->where('is_login_rejected', false)->whereKeyNot($owner->getKey())
                ->when($group !== null, fn ($q) => $q->whereIn('id', KitAudience::memberIds((int) $group?->getKey())))
                ->select('id')
                ->chunkById(self::CHUNK, fn ($members) => CircularRecipient::query()->insert(
                    $members->map(fn (Member $m): array => ['circular_id' => $circular->id, 'member_id' => $m->getKey()])->all()));

            return $circular;
        });
        DB::afterCommit(fn () => self::notify($circular, CircularNotice::SENT));

        return $circular;
    }

    /** 押したのが初めてなら true */
    public static function seen(Member $member, Circular $circular): bool
    {
        return $circular->recipients()->where('member_id', $member->getKey())->whereNull('seen_at')->update(['seen_at' => now()]) === 1;
    }

    public static function canRemind(Circular $circular): bool
    {
        return $circular->reminded_at === null || $circular->reminded_at->lt(now()->subHours(self::REMIND_AFTER_HOURS));
    }

    /** まだの人に、もう一度知らせる。間が空いていなければ false */
    public static function remind(Circular $circular): bool
    {
        // 2 つの画面で同時に押しても、知らせるのは 1 回
        $claimed = Circular::query()->whereKey($circular->id)
            ->where(fn (Builder $q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<', now()->subHours(self::REMIND_AFTER_HOURS)))
            ->update(['reminded_at' => now()]);
        if ($claimed === 1) {
            self::notify($circular, CircularNotice::REMINDER);
        }

        return $claimed === 1;
    }

    /** いま「見ました」を待っている回覧の数（トップの印） */
    public static function waitingFor(Member $member): int
    {
        return CircularRecipient::query()->where('member_id', $member->getKey())->waiting()->count();
    }

    private static function notify(Circular $circular, string $type): void
    {
        $circular->recipients()->waiting()->with('member')->chunkById(self::CHUNK, fn ($recipients) => Notification::send(
            $recipients->pluck('member')->filter(), new CircularNotice($circular, $type)));
    }
}
