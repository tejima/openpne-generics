<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Collection;

/**
 * priv8: 入っているグループの、トーク（Flow のチャンネル）の未読。数え方は上流の JoinedTalkRooms のままなので、
 * トークの画面やナビの未読と食い違わない。
 */
final class UnreadChannels
{
    /** @return Collection<int, array{id: int, unread: int, mentions: int, muted: bool}> 未読もメンションも無いものは入れない */
    public static function of(Member $member, bool $withMentions = false): Collection
    {
        $rooms = app(JoinedTalkRooms::class);
        $groups = $rooms->ordered($member)->get();
        $unread = $rooms->unread($member, $groups->toBase(), $withMentions);

        return $groups->toBase()->map(fn (Group $g): array => [
            'id' => (int) $g->id,
            'unread' => (int) ($unread[(int) $g->id]['count'] ?? 0),
            'mentions' => (int) ($unread[(int) $g->id]['mentions'] ?? 0),
            'muted' => (bool) TalkNotifyLevel::tryFrom((string) $g->talk_notify_level)?->isQuiet(),
        ])->filter(fn (array $room): bool => $room['unread'] > 0 || $room['mentions'] > 0)->values();
    }

    /** @return array<int, int>|object グループの id → 未読の数。静かにしているものは入れない。無ければ空のオブジェクト（JSON で {} になる） */
    public static function counts(Member $member): array|object
    {
        $counts = self::of($member)->where('muted', false)->pluck('unread', 'id')->all();

        return $counts === [] ? (object) [] : $counts;
    }
}
