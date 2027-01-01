<?php

namespace App\Site\Seats;

use App\Features\Block\BlockLookup;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Site\SiteValues;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 座席表（/seats、章 day5）: 卒業のときの名前で席を並べ、SNS に来た人が自分の席に座っていく。空いている席は、まだ見つかっていない人。
 *
 * 名前は幹事が画面で貼る。管理人（AI）との会話には書かない。AI の会社に、SNS に来ていない人の名前を渡さないため。
 */
final class Seats
{
    public const MAX = 300;

    /** 使い始めた印（SiteValues） */
    public const VALUE = 'site-seats';

    /**
     * 教室を用意する（管理人が、オーナーの OK をもらってから）。同じ名前のグループがあればそこに、無ければ全員が入るグループを作る
     *
     * @throws ManagerRefused
     */
    public function open(OperationContext $context, string $title): SeatRoom
    {
        $owner = $context->requestedBy;
        $group = Group::query()->where('name', $title)->first();
        if ($group === null) {
            $made = app(GroupOperator::class)->create($context, $title, $owner, '座席表のある、みんなの教室です。', everyone: true)[0];
            $group = $made->ok() ? Group::query()->findOrFail($made->groupId) : throw new ManagerRefused($made->message);
        }
        if (! SeatAccess::canOpen($owner, $group)) {
            throw new ManagerRefused("「{$group->name}」に座席表を置けるのは、そのグループの管理者だけです。");
        }

        app(SiteValues::class)->set(self::VALUE, true);

        return SeatRoom::query()->firstOrCreate(['group_id' => $group->getKey(), 'title' => $title], ['owner_id' => $owner->getKey()]);
    }

    /** 1 行に 1 人。「1. 」や「・」は外し、もうある名前は足さない。足した人数を返す */
    public function addNames(SeatRoom $room, string $lines): int
    {
        $names = [];
        foreach (preg_split('/\R/u', $lines) ?: [] as $line) {
            $name = Str::trim((string) preg_replace('/^[\s　]*(?:\d{1,3}[.)．、\s　]+|[・\-*●]\s*)/u', '', $line));
            if ($name !== '') {
                $names[mb_substr($name, 0, 50)] = true;
            }
        }

        return DB::transaction(function () use ($room, $names): int {
            SeatRoom::query()->lockForUpdate()->findOrFail($room->id);
            $there = $room->seats()->pluck('name')->all();
            $new = array_slice(array_values(array_diff(array_map(strval(...), array_keys($names)), $there)), 0, max(0, self::MAX - count($there)));
            foreach ($new as $name) {
                $room->seats()->create(['name' => $name]);
            }

            return count($new);
        });
    }

    /** 座る。もう別の席にいたら、移る。先に座った人がいれば false */
    public function sit(Member $member, Seat $seat): bool
    {
        return DB::transaction(function () use ($member, $seat): bool {
            $room = SeatRoom::query()->lockForUpdate()->findOrFail($seat->room_id);
            $seat->refresh();
            // グループを抜けた人の席は、空いている
            if ($seat->member_id !== null && isset(self::inGroup($room)[(int) $seat->member_id])) {
                return (int) $seat->member_id === (int) $member->getKey();
            }
            Seat::query()->where(['room_id' => $seat->room_id, 'member_id' => $member->getKey()])->update(['member_id' => null]);
            $seat->update(['member_id' => $member->getKey()]);
            $seat->hints()->delete();

            return true;
        });
    }

    /**
     * 見る人に、座っていると見せてよい席か。グループを抜けた人の席と、ブロックの間柄の人の席は、空いている席と同じに見せる
     *
     * @param  array<int, true>  $inGroup
     * @param  array<int, true>  $blocked
     */
    public static function shows(Seat $seat, array $inGroup, array $blocked): bool
    {
        return $seat->member_id !== null && isset($inGroup[(int) $seat->member_id]) && ! isset($blocked[(int) $seat->member_id]);
    }

    /** @return array<int, true> そのグループの人 */
    public static function inGroup(SeatRoom $room): array
    {
        return KitAudience::memberIds((int) $room->group_id)->pluck('member_id')->mapWithKeys(fn ($id): array => [(int) $id => true])->all();
    }

    /** @return array<int, true> */
    public static function blocked(Member $viewer): array
    {
        return array_fill_keys(array_map(intval(...), BlockLookup::idsBlockedBetween($viewer)), true);
    }
}
