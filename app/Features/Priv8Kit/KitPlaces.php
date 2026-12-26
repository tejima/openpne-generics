<?php

namespace App\Features\Priv8Kit;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\ViewerRelations;

/**
 * priv8 SNS ツールキット: 「SNS で話す」の行き先（2026-12-25、kit-to-sns）。見る人が書ける Flow のチャンネルを、最近話した順に。
 * グループのメンバーだけに見える物は、そのグループだけ（ほかで話しても、相手は物を開けない）。プライベートチャンネルは
 * ほかの人と話す場所ではないので出さない。
 */
final class KitPlaces
{
    /** @return list<array{id: int, name: string, emoji: string|null, imageUrl: string|null}> */
    public static function channels(Member $viewer, KitCard $card): array
    {
        if (! Feature::GroupTalk->enabled()) {
            return [];
        }
        $groups = app(JoinedTalkRooms::class)->ordered($viewer)
            ->when($card->group !== null, fn ($q) => $q->where('groups.id', $card->group?->getKey()))
            ->get();
        $ids = $groups->map(fn (Group $g): int => (int) $g->getKey())->all();
        app(ViewerRelations::class)->warmRoles($viewer, $ids);
        $icons = GroupIcon::many($ids);

        return $groups
            ->filter(fn (Group $g): bool => ! PrivateChannels::isPrivate((int) $g->getKey()) && GroupTalkAccess::canPost($g, $viewer))
            ->map(fn (Group $g): array => [
                'id' => (int) $g->getKey(),
                'name' => (string) $g->name,
                'emoji' => $icons[(int) $g->getKey()] ?? null,
                'imageUrl' => $g->image?->thumbnailUrl(120, 120, square: true),
            ])->values()->all();
    }
}
