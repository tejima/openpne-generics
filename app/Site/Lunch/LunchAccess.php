<?php

namespace App\Site\Lunch;

use App\Features\Priv8Kit\KitAudience;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/** ランチランダマイザー: 見られるのも、参加できるのも、ランチのグループに入っている人。AI は食べないので、参加しない */
final class LunchAccess
{
    /** @return Builder<LunchDay> */
    public static function visible(Member $viewer): Builder
    {
        return LunchDay::query()->whereNotNull('event_id')->whereIn('group_id', array_column(KitAudience::groupsOf($viewer), 'id'));
    }

    public static function canJoin(Member $member, LunchDay $day): bool
    {
        return $day->isOpen() && ! $member->isAiAccount() && KitAudience::inGroup($member, (int) $day->group_id);
    }
}
