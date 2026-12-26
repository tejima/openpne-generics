<?php

namespace App\Features\Priv8Kit;

use App\Database\StoredTime;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormAccess;
use App\Features\Priv8Forms\FormQuestions;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Forms\FormSummary;
use App\Features\Priv8Tickets\TicketEvent;
use App\Features\Priv8Tickets\TicketType;
use App\LinkCard\InternalCardTarget;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * priv8 SNS ツールキット: 物の節目を Flow の会話に 1 行で挟む（2026-12-25、kit-moments。設定 PRIV8_KIT_MOMENTS）。
 *
 * - 流すのは 2 つだけ: アンケートが締め切られた（回答が 1 件以上あるもの）、チケットの販売が始まった
 * - 出す所: その物がグループの物ならそのチャンネル。全員に見える物は、加えて、節目の前にリンクが貼られていたチャンネル
 * - 書き込みではない。未読にも通知にもならず、保存もしない。毎回いまの物から組み立てるので、締め切りを延ばす・消すと行も消える
 * - 見せるのは、見る人がその物を見られるときだけ（KitSource のカードと同じ）
 */
final class KitMoments
{
    /** 1 つのアプリについて遡る数 */
    private const LIMIT = 100;

    public static function enabled(): bool
    {
        return (bool) config('priv8.kit_fusion') && (bool) config('priv8.kit_moments');
    }

    /** @return list<array{key: string, kind: string, at: string, href: string, title: string, text: string, detail: string|null, action: string}> 古い順 */
    public static function of(Group $group, Member $viewer, CarbonImmutable $now): array
    {
        $sources = KitSources::enabled();
        $out = [
            ...(isset($sources['form']) ? self::forms($group, $viewer, $now, $sources['form']) : []),
            ...(isset($sources['ticket']) ? self::tickets($group, $viewer, $now, $sources['ticket']) : []),
        ];
        // 同じ時刻なら作った順（form-9 のあとに form-10）
        usort($out, fn (array $a, array $b): int => ($a['at'] <=> $b['at']) ?: strnatcmp($a['key'], $b['key']));

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function forms(Group $group, Member $viewer, CarbonImmutable $now, KitSource $source): array
    {
        $talked = self::talked($group, 'form');
        $forms = Form::query()
            ->where('status', '!=', Form::STATUS_DRAFT)
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('scope', Form::SCOPE_GROUP)->where('group_id', $group->getKey()))
                ->orWhere(fn (Builder $q) => $q->where('scope', Form::SCOPE_MEMBERS)->whereIn('id', array_keys($talked))))
            ->where(fn (Builder $q) => $q->where('closes_at', '<=', $now)
                ->orWhere(fn (Builder $q) => $q->where('status', Form::STATUS_CLOSED)->whereNotNull('closed_at')))
            ->whereHas('responses')
            ->withCount('responses')
            ->orderByDesc('id')->limit(self::LIMIT)->get();
        $cards = $source->cards($viewer, $forms->modelKeys());

        $out = [];
        foreach ($forms as $form) {
            $times = array_filter([
                $form->closes_at?->lte($now) ? $form->closes_at : null,
                $form->status === Form::STATUS_CLOSED ? $form->closed_at : null,
            ]);
            $at = CarbonImmutable::instance(min($times));
            $card = $cards[(int) $form->id] ?? null;
            if ($card === null || ($form->scope !== Form::SCOPE_GROUP && $at->lt($talked[(int) $form->id]))) {
                continue;
            }
            $results = FormAccess::canSeeSummary($viewer, $form, false);
            $out[] = self::row($card, $at, "「{$card->title}」が締め切られました", ($results ? self::winner($form, $at) : null) ?? "回答 {$form->responses_count}件",
                $results ? '結果を見る' : '見る', $results ? '#results' : '');
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function tickets(Group $group, Member $viewer, CarbonImmutable $now, KitSource $source): array
    {
        $talked = self::talked($group, 'ticket');
        $events = TicketEvent::query()
            ->where('status', '!=', TicketEvent::STATUS_DRAFT)
            ->whereNotNull('opened_at')
            ->where(fn (Builder $q) => $q->where('group_id', $group->getKey())
                ->orWhere(fn (Builder $q) => $q->where('audience', TicketEvent::AUDIENCE_MEMBERS)->whereIn('id', array_keys($talked))))
            ->with('types')
            ->orderByDesc('id')->limit(self::LIMIT)->get();
        $cards = $source->cards($viewer, $events->modelKeys());

        $out = [];
        foreach ($events as $event) {
            $types = $event->types->reject(fn (TicketType $t): bool => $t->hidden);
            $card = $cards[(int) $event->id] ?? null;
            if ($card === null || $types->isEmpty()) {
                continue;
            }
            // いちばん早く売り始める券種と、販売中にした時の、遅いほう
            $opened = CarbonImmutable::instance($event->opened_at);
            $first = $types->map(fn (TicketType $t): CarbonImmutable => $t->sales_starts_at === null ? $opened : CarbonImmutable::instance($t->sales_starts_at))->min();
            $at = $first->max($opened);
            $own = (int) $event->group_id === (int) $group->getKey();
            if ($at->gt($now) || (! $own && $at->lt($talked[(int) $event->id]))) {
                continue;
            }
            $out[] = self::row($card, $at, "「{$card->title}」のチケットの販売が始まりました", KitCard::line([
                $event->starts_at === null ? null : '開催 '.KitCard::time($event->starts_at),
                $event->venue,
            ]), '見る');
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function row(KitCard $card, CarbonImmutable $at, string $text, ?string $detail, string $action, string $anchor = ''): array
    {
        return [
            'key' => $card->kind.'-'.$card->id, 'kind' => $card->kind, 'at' => $at->utc()->toIso8601String(),
            'href' => $card->href.$anchor, 'title' => $card->title, 'text' => $text, 'detail' => $detail, 'action' => $action,
        ];
    }

    /**
     * このチャンネルの書き込みにリンクのある物と、最初に貼られた時
     *
     * @return array<int, CarbonImmutable>
     */
    private static function talked(Group $group, string $kind): array
    {
        return DB::table('priv8_kit_refs')
            ->join('group_messages', 'group_messages.id', '=', 'priv8_kit_refs.source_id')
            ->where('priv8_kit_refs.source_kind', InternalCardTarget::TalkMessage->value)
            ->where('priv8_kit_refs.target_kind', $kind)
            ->where('group_messages.group_id', $group->getKey())
            ->groupBy('priv8_kit_refs.target_id')
            ->selectRaw('priv8_kit_refs.target_id as id, min(priv8_kit_refs.written_at) as at')
            ->pluck('at', 'id')
            ->map(fn (string $at): CarbonImmutable => StoredTime::parse($at))
            ->all();
    }

    /** 選ぶ質問ひとつだけのアンケートなら、いちばん多かった答え。締め切ったあとは変わらないので控えておく */
    private static function winner(Form $form, CarbonImmutable $at): ?string
    {
        $questions = array_values(array_filter($form->questionList(), [FormQuestions::class, 'answerable']));
        if (count($questions) !== 1 || ! in_array($questions[0]['type'], ['choice', 'dropdown', 'checkbox'], true)) {
            return null;
        }
        $key = "priv8.kit.moment.form.{$form->id}.{$at->getTimestamp()}.{$form->version}.{$form->responses_count}";

        return Cache::remember($key, 86_400, function () use ($form): string {
            $counts = FormSummary::summarize($form, FormResponse::query()->where('form_id', $form->id)->get())[0]['counts'];
            $most = max(array_column($counts, 'count'));
            $top = array_column(array_filter($counts, fn (array $c): bool => $c['count'] === $most), 'label');

            // 三つ以上が並んだときと、選択肢の外の答えだけのときは、一行では言えない
            return $most === 0 || count($top) > 2 ? '' : '「'.implode('」と「', $top).'」が'.(count($top) === 2 ? '同数' : '最多')."（{$form->responses_count}件中 {$most}票）";
        }) ?: null;
    }
}
