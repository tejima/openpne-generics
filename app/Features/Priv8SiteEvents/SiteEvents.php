<?php

namespace App\Features\Priv8SiteEvents;

use App\Models\Group;

/**
 * priv8: イベントは SNS 全体のものだけにする（2026-12-16）。上流のイベントはグループに属するので、
 * 全員が入るイベント用のグループを一つ決め（config priv8.site_events_group）、イベントはそこでだけ作れるようにする。
 * ほかのグループの画面からはイベントの入口を消す。設定が空なら上流のまま（どのグループでも作れる）。
 */
class SiteEvents
{
    public static function groupId(): ?int
    {
        $id = (int) config('priv8.site_events_group');

        return $id > 0 ? $id : null;
    }

    /** このグループでイベントを扱うか */
    public static function allows(Group|int $group): bool
    {
        $id = self::groupId();

        return $id === null || $id === (int) ($group instanceof Group ? $group->getKey() : $group);
    }
}
