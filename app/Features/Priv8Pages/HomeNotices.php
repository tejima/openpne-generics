<?php

namespace App\Features\Priv8Pages;

use App\Features\Group\GroupMembership;
use App\Features\Priv8Circulars\Circular;
use App\Features\Priv8Circulars\CircularAccess;
use App\Features\Priv8Circulars\CircularRecipient;
use App\Features\Priv8Manager\ManagerRoom;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Collection;

/**
 * priv8: SNS のトップページのお知らせ（2026-12-18。2026-12-28）。
 *
 * 全員が自動で入るグループ（管理人室は除く）のトピックとこれからのイベント、それに自分に見える回覧を、1 つの一覧に新しい順で並べる。
 * まだ見ていない回覧は、流れて消えないよう先頭に置く。
 */
final class HomeNotices
{
    public const LIMIT = 6;

    private const EVENTS = 3;

    /** @return array{more: string|null, items: list<array<string, mixed>>, events: list<array<string, mixed>>}|null 出すものが無ければ null */
    public static function for(Member $viewer): ?array
    {
        $groups = Feature::Group->enabled()
            ? Group::query()->where('is_default', true)->orderBy('id')->get()
                ->reject(fn (Group $g): bool => ManagerRoom::is($g))
                // 全員が入るはずのグループでも、入っていなければ出さない（あとから固定にした、など）
                ->filter(fn (Group $g): bool => GroupMembership::isMember($g, $viewer))->values()
            : collect();
        $items = self::topics($groups)->concat(self::circulars($viewer))
            ->sortBy([['waiting', 'desc'], ['at', 'desc']])->take(self::LIMIT)->values()->all();
        $events = self::events($groups);

        return $items === [] && $events === [] ? null : [
            // 出どころのグループが 1 つなら、そのトピックの一覧へ
            'more' => match (true) {
                ! Feature::GroupTopic->enabled() || $groups->isEmpty() => CircularAccess::enabled() ? '/circulars' : null,
                $groups->count() === 1 => '/groups/'.$groups[0]->id.'/topics',
                default => route('group.topics.recent', absolute: false),
            },
            'items' => $items,
            'events' => $events,
        ];
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return Collection<int, array<string, mixed>>
     */
    private static function topics(Collection $groups): Collection
    {
        if (! Feature::GroupTopic->enabled() || $groups->isEmpty()) {
            return collect();
        }

        return GroupTopic::query()->whereIn('group_id', $groups->modelKeys())->withCount('comments')
            ->orderByDesc('bumped_at')->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (GroupTopic $t): array => [
                'kind' => 'topic',
                'href' => '/topics/'.$t->id,
                'title' => (string) $t->name,
                'comments' => (int) $t->getAttribute('comments_count'),
                'at' => $t->bumped_at?->utc()->toIso8601String(),
                'waiting' => false,
            ])->toBase();
    }

    /** @return Collection<int, array<string, mixed>> */
    private static function circulars(Member $viewer): Collection
    {
        if (! CircularAccess::enabled()) {
            return collect();
        }
        $unseen = CircularRecipient::query()->where('member_id', $viewer->getKey())->waiting()->orderByDesc('circular_id')
            ->limit(self::LIMIT)->pluck('circular_id')->all();
        $recent = CircularAccess::visible($viewer)->orderByDesc('id')->limit(self::LIMIT)->pluck('id')->all();

        return CircularAccess::visible($viewer)->whereIn('id', [...$unseen, ...$recent])->get()
            ->map(fn (Circular $c): array => [
                'kind' => 'circular',
                'href' => $c->url(),
                'title' => $c->title,
                'comments' => 0,
                'at' => $c->created_at->utc()->toIso8601String(),
                'waiting' => in_array($c->id, $unseen),
            ])->toBase();
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return list<array<string, mixed>>
     */
    private static function events(Collection $groups): array
    {
        if (! Feature::GroupEvent->enabled() || $groups->isEmpty()) {
            return [];
        }

        return GroupEvent::query()->whereIn('group_id', $groups->modelKeys())->whereDate('open_date', '>=', today())
            ->orderBy('open_date')->orderBy('id')->limit(self::EVENTS)->get()
            ->map(fn (GroupEvent $e): array => [
                'id' => (int) $e->id,
                'name' => (string) $e->name,
                'date' => $e->open_date instanceof \DateTimeInterface ? $e->open_date->format('Y-m-d') : (string) $e->open_date,
            ])->values()->all();
    }
}
