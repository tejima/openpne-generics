<?php

namespace App\Features\Priv8Tickets;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Collection;

/** priv8: チケットのイベントを SNS に出す口（kit-fusion）。だれが買ったかは、買った本人の「自分のチケット」だけに出す */
final class TicketKitSource implements KitSource
{
    public function kind(): string
    {
        return 'ticket';
    }

    public function enabled(): bool
    {
        return (bool) config('priv8.tickets');
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'tickets');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build($viewer, TicketEvent::query()->with('group')->findMany($ids));
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return $this->listed($viewer, 'group_id', (int) $group->getKey());
    }

    public function byMember(Member $viewer, Member $member): array
    {
        return $this->listed($viewer, 'owner_id', (int) $member->getKey());
    }

    /** @return list<KitCard> 販売中を先に、新しい順 */
    private function listed(Member $viewer, string $column, int $id): array
    {
        $events = TicketAccess::listed($viewer)->with('group')->where($column, $id)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(50)->get()
            ->sortBy(fn (TicketEvent $e) => $e->isSelling() ? 0 : 1)->values();

        return array_slice(array_values($this->build($viewer, $events)), 0, self::LIMIT);
    }

    /**
     * @param  Collection<int, TicketEvent>  $events
     * @return array<int, KitCard>
     */
    private function build(Member $viewer, Collection $events): array
    {
        $events = $events->filter(fn (TicketEvent $e): bool => TicketAccess::canView($viewer, $e));
        $holding = Ticket::query()->where('member_id', $viewer->getKey())->where('status', Ticket::STATUS_VALID)
            ->whereIn('event_id', $events->pluck('id'))->selectRaw('event_id, count(*) as n')->groupBy('event_id')->pluck('n', 'event_id');

        return $events->mapWithKeys(function (TicketEvent $event) use ($viewer, $holding): array {
            $status = $event->displayStatus();
            $mine = (int) ($holding[$event->id] ?? 0);

            return [(int) $event->id => new KitCard(
                kind: 'ticket',
                id: (int) $event->id,
                href: '/tickets/'.$event->id,
                title: (string) $event->title,
                line: KitCard::line([
                    $event->starts_at === null ? null : KitCard::time($event->starts_at),
                    $event->venue,
                    match ($status) {
                        TicketEvent::STATUS_DRAFT => '下書き',
                        TicketEvent::STATUS_CLOSED => '販売は終わりました',
                        default => null,
                    },
                ]),
                action: match (true) {
                    $mine > 0 => ['label' => "チケット {$mine}枚", 'primary' => false],
                    TicketAccess::canBuy($viewer, $event) => ['label' => '見る', 'primary' => true],
                    default => null,
                },
                status: $status,
                group: $event->audience === TicketEvent::AUDIENCE_GROUP ? $event->group : null,
            )];
        })->all();
    }
}
