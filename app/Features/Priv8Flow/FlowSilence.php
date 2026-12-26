<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Actions\SetTalkNotifyLevel;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: Flow のチャンネルの通知の設定（Discord と同じ3段、priv8-flow-notify-more）。中身は上流のグループごとの通知の設定
 * （TalkNotifyLevel）で、トークの画面で変えたものと同じ。
 * - all: 選んでいない（その人の通知の設定のとおり）
 * - mentions: @メンションだけ（メンションと返信は届く）
 * - nothing: 何も通知しない
 */
class FlowSilence
{
    public const LEVELS = ['all', 'mentions', 'nothing'];

    public static function set(Member $member, Group $group, string $level): void
    {
        app(SetTalkNotifyLevel::class)($member, $group, match ($level) {
            'mentions' => TalkNotifyLevel::Mentions,
            'nothing' => TalkNotifyLevel::None,
            default => null,
        });
    }

    public static function is(int $memberId, int $groupId): bool
    {
        return DB::table('group_members')->where('member_id', $memberId)->where('group_id', $groupId)
            ->where('talk_notify_level', TalkNotifyLevel::None->value)->exists();
    }

    /** @return list<int> 何も通知しないチャンネル */
    public static function groupIds(Member $member): array
    {
        return self::at($member, TalkNotifyLevel::None);
    }

    /** @return list<int> 静かにしているチャンネル（@メンションだけ・何も通知しない） */
    public static function mutedIds(Member $member): array
    {
        return self::at($member, TalkNotifyLevel::Mentions, TalkNotifyLevel::None);
    }

    /** @return list<int> */
    private static function at(Member $member, TalkNotifyLevel ...$levels): array
    {
        return DB::table('group_members')->where('member_id', $member->getKey())
            ->whereIn('talk_notify_level', array_column($levels, 'value'))
            ->pluck('group_id')->map(fn ($id): int => (int) $id)->all();
    }
}
