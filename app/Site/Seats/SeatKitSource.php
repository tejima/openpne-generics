<?php

namespace App\Site\Seats;

use App\Features\Priv8Kit\KitAudience;
use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;

/** 座席表を SNS のカードに出す口 */
final class SeatKitSource implements KitSource
{
    public function kind(): string
    {
        return 'site-seats';
    }

    public function enabled(): bool
    {
        return true;
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'seats');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return SeatAccess::visible($viewer)->whereIntegerInRaw('id', $ids)->with(['group', 'seats'])->get()
            ->mapWithKeys(fn (SeatRoom $room): array => [(int) $room->id => $this->card($viewer, $room)])->all();
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return array_values(SeatAccess::visible($viewer)->where('group_id', $group->getKey())->with(['group', 'seats'])->orderBy('id')->limit(12)->get()
            ->map(fn (SeatRoom $room): KitCard => $this->card($viewer, $room))->all());
    }

    /** 教室は、だれか一人の物ではない */
    public function byMember(Member $viewer, Member $member): array
    {
        return [];
    }

    private function card(Member $viewer, SeatRoom $room): KitCard
    {
        $inGroup = Seats::inGroup($room);
        $blocked = Seats::blocked($viewer);
        $here = $room->seats->filter(fn (Seat $seat): bool => Seats::shows($seat, $inGroup, $blocked))->count();
        $sitting = $room->seats->contains(fn (Seat $seat): bool => (int) $seat->member_id === (int) $viewer->getKey());

        return new KitCard(
            kind: $this->kind(),
            id: (int) $room->id,
            href: '/seats/'.$room->id,
            title: $room->title.'の座席表',
            line: $room->seats->isEmpty() ? 'これから名前を並べます' : "{$here} 人が来ています ・ あと ".($room->seats->count() - $here).' 人',
            action: $room->seats->isEmpty() || $sitting || ! KitAudience::inGroup($viewer, (int) $room->group_id) ? null : ['label' => '自分の席に座る', 'primary' => true],
            status: 'open',
            group: $room->group,
        );
    }
}
