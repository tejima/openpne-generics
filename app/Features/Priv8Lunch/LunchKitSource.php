<?php

namespace App\Features\Priv8Lunch;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;

/** ランチランダマイザー: その日のくじを SNS のカードに出す口 */
final class LunchKitSource implements KitSource
{
    public function kind(): string
    {
        return 'lunch';
    }

    public function enabled(): bool
    {
        return app(Lunch::class)->settings() !== null;
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'lunch');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return LunchAccess::visible($viewer)->whereIntegerInRaw('id', $ids)->with(['event', 'group', 'seats'])->get()
            ->mapWithKeys(fn (LunchDay $day): array => [(int) $day->id => $this->card($viewer, $day)])->all();
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return array_values(LunchAccess::visible($viewer)->where('group_id', $group->getKey())->with(['event', 'group', 'seats'])->orderByDesc('day')->limit(1)->get()
            ->map(fn (LunchDay $day): KitCard => $this->card($viewer, $day))->all());
    }

    /** くじは、だれの物でもない */
    public function byMember(Member $viewer, Member $member): array
    {
        return [];
    }

    private function card(Member $viewer, LunchDay $day): KitCard
    {
        $event = $day->eventFor($viewer);
        $joined = $event?->isParticipant($viewer) ?? false;
        $seat = $day->seats->firstWhere('member_id', $viewer->getKey());

        return new KitCard(
            kind: $this->kind(),
            id: (int) $day->id,
            href: '/lunch/'.$day->id,
            title: (string) $event?->name,
            line: match (true) {
                $day->isOpen() => KitCard::time($day->closes_at).' まで',
                $day->drawn_at === null => 'くじを引いています',
                $seat !== null => LunchSeat::letter($seat->party).' グループ ・ '.$seat->leaves_at->copy()->timezone(config('app.timezone'))->format('H:i').' に出発',
                default => '組が決まりました',
            },
            action: match (true) {
                $joined => ['label' => $day->drawn_at === null ? '参加します' : '組を見る', 'primary' => false],
                LunchAccess::canJoin($viewer, $day) => ['label' => 'ランチ参加！', 'primary' => true],
                default => null,
            },
            status: $day->drawn_at === null ? 'open' : 'closed',
            group: $day->group,
        );
    }
}
