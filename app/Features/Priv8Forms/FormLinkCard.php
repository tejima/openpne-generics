<?php

namespace App\Features\Priv8Forms;

use App\Models\Member;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * priv8: 本文に貼ったアンケートのリンク（/forms/{id}）のカードと、グループのページの「このグループのアンケート」
 * （form-sns-card、2026-12-23）。
 * 見られないアンケート・無いものは null（画面は「見られないアンケート」とだけ出す）。下書きは作った人にだけ見える。
 */
final class FormLinkCard
{
    public const GROUP_LIMIT = 5;

    /** @return array<string, mixed>|null */
    public static function for(Member $viewer, Form $form): ?array
    {
        if (! FormAccess::canView($viewer, $form)) {
            return null;
        }

        return self::cards($viewer, collect([$form]))[0];
    }

    /**
     * グループのアンケート（見られるもの、受付中を上に、新しい順）。無ければ null
     *
     * @return array{forms: list<array<string, mixed>>, total: int}|null
     */
    public static function forGroup(Member $viewer, int $groupId): ?array
    {
        if (! config('priv8.forms')) {
            return null;
        }
        $query = Form::query()
            ->where('scope', Form::SCOPE_GROUP)
            ->where('group_id', $groupId)
            ->where('status', '!=', Form::STATUS_DRAFT);
        $forms = (clone $query)->withCount('responses')->orderByDesc('updated_at')->orderByDesc('id')->limit(50)->get()
            ->filter(fn (Form $f) => FormAccess::canView($viewer, $f))
            ->sortBy(fn (Form $f) => $f->isAccepting() ? 0 : 1)
            ->values();
        if ($forms->isEmpty()) {
            return null;
        }

        return ['forms' => self::cards($viewer, $forms->take(self::GROUP_LIMIT)), 'total' => $forms->count()];
    }

    /**
     * @param  Collection<int, Form>  $forms
     * @return list<array<string, mixed>>
     */
    private static function cards(Member $viewer, Collection $forms): array
    {
        $ids = $forms->pluck('id')->all();
        EloquentCollection::make($forms->all())->loadCount('responses');
        $answered = FormResponse::query()->whereIn('form_id', $ids)->where('member_id', $viewer->getKey())->pluck('form_id')->map(fn ($id) => (int) $id)->all();

        return $forms->map(fn (Form $form) => self::card($viewer, $form, (int) $form->getAttribute('responses_count'), in_array((int) $form->id, $answered, true)))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function card(Member $viewer, Form $form, int $responses, bool $answered): array
    {
        return [
            'id' => (int) $form->id,
            'title' => $form->title !== '' ? $form->title : '無題のアンケート',
            'status' => $form->displayStatus(),
            'closesAt' => $form->closes_at?->toIso8601String(),
            'responses' => $responses,
            'limit' => $form->responseLimit(),
            'full' => $form->isOpen() && $form->isFull(),
            'answered' => $answered,
            // 答えたあと直せないアンケートは、もう答えられない
            'canAnswer' => FormAccess::canAnswer($viewer, $form, $answered) && (! $answered || $form->allow_edit),
            'mine' => FormAccess::isOwner($viewer, $form),
        ];
    }
}
