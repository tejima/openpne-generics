<?php

namespace App\Features\Priv8Forms;

use App\Features\Priv8Kit\KitCard;
use App\Features\Priv8Kit\KitSource;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** priv8: アンケートを SNS に出す口（kit-fusion） */
final class FormKitSource implements KitSource
{
    public function kind(): string
    {
        return 'form';
    }

    public function enabled(): bool
    {
        return (bool) config('priv8.forms');
    }

    public function idOf(string $path): ?int
    {
        return KitSources::numberIn($path, 'forms');
    }

    public function cards(Member $viewer, array $ids): array
    {
        return $this->build($viewer, Form::query()->with('group')->withCount('responses')->findMany($ids));
    }

    public function ofGroup(Member $viewer, Group $group): array
    {
        return $this->listed($viewer, Form::query()->where('scope', Form::SCOPE_GROUP)->where('group_id', $group->getKey()));
    }

    public function byMember(Member $viewer, Member $member): array
    {
        return $this->listed($viewer, Form::query()->where('owner_id', $member->getKey()));
    }

    /**
     * 受付中を先に、新しい順
     *
     * @param  Builder<Form>  $query
     * @return list<KitCard>
     */
    private function listed(Member $viewer, $query): array
    {
        $forms = $query->with('group')->withCount('responses')->where('status', '!=', Form::STATUS_DRAFT)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(50)->get()
            ->sortBy(fn (Form $f) => $f->isAccepting() ? 0 : 1)->values();

        return array_slice(array_values($this->build($viewer, $forms)), 0, self::LIMIT);
    }

    /**
     * @param  Collection<int, Form>  $forms
     * @return array<int, KitCard>
     */
    private function build(Member $viewer, Collection $forms): array
    {
        $forms = $forms->filter(fn (Form $f): bool => FormAccess::canView($viewer, $f));
        $ids = $forms->pluck('id')->all();
        $answered = FormResponse::query()->whereIn('form_id', $ids)->where('member_id', $viewer->getKey())->pluck('form_id')->flip();

        return $forms->mapWithKeys(function (Form $form) use ($viewer, $answered): array {
            $status = $form->displayStatus();
            $done = $answered->has($form->id);

            return [(int) $form->id => new KitCard(
                kind: 'form',
                id: (int) $form->id,
                href: '/forms/'.$form->id,
                title: $form->title !== '' ? $form->title : '無題のアンケート',
                line: KitCard::line([
                    match (true) {
                        $status === Form::STATUS_DRAFT => '下書き',
                        $form->isOpen() && $form->isFull() => '定員に達しました',
                        $status === Form::STATUS_CLOSED => '締め切りました',
                        $form->closes_at !== null => KitCard::time($form->closes_at).' まで',
                        default => null,
                    },
                    // 先着のあいだは、残りの人数を見せる
                    $form->isAccepting() && $form->placesLeft() !== null
                        ? '先着 '.$form->responseLimit().'人（あと '.$form->placesLeft().'人）'
                        : '回答 '.(int) $form->getAttribute('responses_count').'件',
                ]),
                action: match (true) {
                    FormAccess::isOwner($viewer, $form) => ['label' => '作ったアンケート', 'primary' => false],
                    $done => ['label' => '回答済み', 'primary' => false],
                    FormAccess::canAnswer($viewer, $form) => ['label' => '答える', 'primary' => true],
                    default => null,
                },
                status: $status,
                group: $form->scope === Form::SCOPE_GROUP ? $form->group : null,
            )];
        })->all();
    }
}
