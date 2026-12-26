<?php

namespace App\Features\Priv8Pages;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormAccess;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSources;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Stock\StockAccess;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Tickets\TicketAccess;
use App\Features\Priv8Tickets\TicketEvent;
use App\Features\Profile\ProfileAccess;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * priv8: グループ・メンバー・トップのページに並べる、ジェネリックアプリの物（kit-fusion-pages、2026-12-25）。
 *
 * グループとメンバーの物は GET /kit/things と同じもの（KitSources）。ページを開いたあとに届いて下のボタンが
 * 動くことのないよう、問い合わせずにページのデータに入れる。設定 PRIV8_KIT_FUSION がオフなら null で、画面は変わらない。
 */
final class PageThings
{
    /** トップに並べる「最近動いたもの」の数 */
    public const RECENT = 6;

    /** トップの「答える・買う」を探す数（1つのアプリにつき） */
    private const SCAN = 20;

    /** @return list<array<string, mixed>>|null */
    public static function ofGroup(Member $viewer, Group $group): ?array
    {
        return config('priv8.kit_fusion') ? self::arrange(KitSources::ofGroup($viewer, $group)) : null;
    }

    /** @return list<array<string, mixed>>|null */
    public static function byMember(Member $viewer, Member $member): ?array
    {
        return config('priv8.kit_fusion') && ProfileAccess::canView($viewer, $member)
            ? self::arrange(KitSources::byMember($viewer, $member)) : null;
    }

    /**
     * トップ: 見る人がまだ答えて・買っていないものと、最近動いたマップ・Stock のページ
     *
     * @return array{todo: list<array<string, mixed>>, recent: list<array<string, mixed>>}|null
     */
    public static function forTop(Member $viewer): ?array
    {
        return config('priv8.kit_fusion') ? ['todo' => self::todo($viewer), 'recent' => self::recent($viewer)] : null;
    }

    /**
     * 見る人が次にすることのあるものを先に、終わったものを後に。同じ中ではアプリの順のまま
     *
     * @param  list<KitCard>  $cards
     * @return list<array<string, mixed>>
     */
    private static function arrange(array $cards): array
    {
        return collect($cards)
            ->sortBy(fn (KitCard $c): int => match (true) {
                $c->action['primary'] ?? false => 0,
                $c->status === 'closed' => 2,
                default => 1,
            })
            ->map(fn (KitCard $c): array => $c->toArray())->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private static function todo(Member $viewer): array
    {
        $ids = [
            // 締め切りの近い順、締め切りの無いものは新しい順で後に
            'form' => fn (): array => FormAccess::addressedTo($viewer)->where('status', Form::STATUS_OPEN)
                ->where(fn (Builder $q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', now()))
                ->whereNotIn('id', FormResponse::query()->where('member_id', $viewer->getKey())->select('form_id'))
                ->orderByRaw('case when closes_at is null then 1 else 0 end')->orderBy('closes_at')->orderByDesc('id')
                ->limit(self::SCAN)->pluck('id')->all(),
            // 開催の近い順
            'ticket' => fn (): array => TicketAccess::listed($viewer)->where('status', TicketEvent::STATUS_OPEN)
                ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->orderByRaw('case when starts_at is null then 1 else 0 end')->orderBy('starts_at')->orderByDesc('id')
                ->limit(self::SCAN)->pluck('id')->all(),
        ];
        $out = [];
        foreach (array_intersect_key(KitSources::enabled(), $ids) as $kind => $source) {
            $found = array_map(intval(...), $ids[$kind]());
            $cards = $source->cards($viewer, $found);
            foreach ($found as $id) {
                if ($cards[$id]->action['primary'] ?? false) {
                    $out[] = $cards[$id]->toArray();
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function recent(Member $viewer): array
    {
        $rows = [
            'map' => fn () => MapAccess::visible($viewer)->orderByDesc('updated_at')->orderByDesc('id')
                ->limit(self::RECENT)->pluck('updated_at', 'id'),
            // 名前を変えたページの、転送だけの古いページは除く
            'stock' => fn () => StockAccess::readable($viewer)->orderByDesc('updated_at')->orderByDesc('id')
                ->limit(self::RECENT * 2)->get(['id', 'content', 'updated_at'])
                ->reject(fn (StockPage $p): bool => StockTitle::redirectTarget((string) $p->content) !== null)->pluck('updated_at', 'id'),
        ];
        $sources = array_intersect_key(KitSources::enabled(), $rows);
        $found = collect();
        foreach (array_keys($sources) as $kind) {
            foreach ($rows[$kind]() as $id => $at) {
                $found->push(['kind' => $kind, 'id' => (int) $id, 'at' => $at?->getTimestamp() ?? 0]);
            }
        }
        $found = $found->sortByDesc('at')->take(self::RECENT)->values();
        $cards = $found->groupBy('kind')
            ->map(fn ($some, string $kind): array => $sources[$kind]->cards($viewer, $some->pluck('id')->all()));

        return $found->map(fn (array $r): ?array => ($cards[$r['kind']][$r['id']] ?? null)?->toArray())->filter()->values()->all();
    }
}
