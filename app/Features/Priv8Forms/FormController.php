<?php

namespace App\Features\Priv8Forms;

use App\Features\Priv8Forms\Actions\CreateForm;
use App\Features\Priv8Forms\Actions\SaveForm;
use App\Features\Priv8Forms\Actions\SetFormStatus;
use App\Features\Priv8Forms\Actions\SubmitForSomeone;
use App\Features\Priv8Forms\Actions\SubmitResponse;
use App\Features\Priv8MemberNames\MemberNames;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: アンケート（/forms、2026-12-08）。SNS の枠の外の専用の画面で、作る人は質問を並べて
 * 受け付けを始め、対象の人（メンバー全員かグループ）は一人一回答える（設定で書き直せる）。
 * 編集の画面は手を止めると保存する（Stock と同じ DocSaver、version を突き合わせて 409）。
 */
class FormController extends Controller
{
    private const LIST_LIMIT = 200;

    public function index(Request $request): InertiaResponse
    {
        $member = $this->member($request);
        $group = $request->integer('group');

        $mine = Form::query()->where('owner_id', $member->getKey())->with('group:id,name')->withCount('responses');
        $addressed = FormAccess::addressedTo($member)->with(['group:id,name', 'owner.avatar.file'])->withCount('responses');
        $filter = null;
        if ($group > 0) {
            $mine->where('scope', Form::SCOPE_GROUP)->where('group_id', $group);
            $addressed->where('scope', Form::SCOPE_GROUP)->where('group_id', $group);
            $filter = ['id' => $group, 'name' => (string) Group::query()->whereKey($group)->value('name')];
        }
        $addressed = $addressed->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIST_LIMIT)->get();
        $answered = FormResponse::query()->where('member_id', $member->getKey())->whereIn('form_id', $addressed->pluck('id'))->pluck('form_id')->map(fn ($id) => (int) $id)->all();

        return Inertia::render('forms/index', [
            'mine' => $mine->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (Form $f) => $this->row($f) + ['responseCount' => (int) $f->responses_count])->values()->all(),
            'addressed' => $addressed->map(fn (Form $f) => $this->row($f) + [
                'owner' => $f->owner ? MemberNames::ref($f->owner) : null,
                'answered' => in_array((int) $f->id, $answered, true),
            ])->values()->all(),
            'filter' => $filter,
        ]);
    }

    public function store(Request $request, CreateForm $create): RedirectResponse
    {
        $data = $request->validate(['groupId' => ['nullable', 'integer']]);
        $form = $create($this->member($request), (int) ($data['groupId'] ?? 0));

        return redirect("/forms/{$form->id}/edit");
    }

    /** 答える画面。作った人は下書きでも見られる（プレビュー）。 */
    public function show(Request $request, Form $form): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::canView($member, $form), 404);
        $mine = FormResponse::query()->where('form_id', $form->id)->where('member_id', $member->getKey())->first();

        return Inertia::render('forms/show', [
            'form' => $this->publicForm($form),
            'myResponse' => $mine ? [
                'answers' => (object) $mine->values(),
                'other' => (object) $mine->others(),
                'submittedAt' => $mine->updated_at?->toIso8601String(),
            ] : null,
            'canAnswer' => FormAccess::canAnswer($member, $form, $mine !== null) && ($mine === null || $form->allow_edit),
            'isOwner' => FormAccess::isOwner($member, $form),
            'isAudience' => FormAccess::isAudience($member, $form),
            'canSeeSummary' => FormAccess::canSeeSummary($member, $form, $mine !== null),
            'sent' => $request->boolean('sent'),
            // 答えた人にだけ渡す（答える前に中身が見えないように）
            'thanks' => $mine !== null ? $form->thanksText() : null,
        ]);
    }

    public function respond(Request $request, Form $form, SubmitResponse $submit): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::canView($member, $form), 404);
        $answered = FormResponse::query()->where('form_id', $form->id)->where('member_id', $member->getKey())->exists();
        if (! FormAccess::canAnswer($member, $form, $answered)) {
            throw ValidationException::withMessages(['form' => match (true) {
                $form->status === Form::STATUS_DRAFT => 'まだ受け付けを始めていません（プレビューです）',
                $form->isOpen() && $form->isFull() => '定員に達したため、受け付けを終えました',
                default => 'このアンケートは受け付けていません',
            }]);
        }

        $clean = FormAnswers::validate($form->questionList(), $request->input('answers'), $request->input('other'));

        $submit($form, $member, $clean);

        return redirect("/forms/{$form->id}?sent=1");
    }

    /** 電話などで聞いた人の分を入れる画面。作った人だけ。匿名のアンケートでは、名前を残せないので使えない */
    public function someone(Request $request, Form $form): InertiaResponse
    {
        $this->canFillIn($request, $form);

        return Inertia::render('forms/show', [
            'form' => $this->publicForm($form),
            'myResponse' => null,
            'canAnswer' => ! $form->isFull(),
            'isOwner' => true,
            'isAudience' => true,
            'canSeeSummary' => false,
            'sent' => $request->boolean('sent'),
            'thanks' => null,
            'someone' => FormResponse::query()->where('form_id', $form->id)->whereNotNull('proxy_name')->orderBy('id')->pluck('proxy_name')->all(),
        ]);
    }

    public function respondForSomeone(Request $request, Form $form, SubmitForSomeone $submit): RedirectResponse
    {
        $this->canFillIn($request, $form);
        $name = $request->validate(['name' => ['required', 'string', 'max:50']], [], ['name' => '名前'])['name'];
        $submit($form, $name, FormAnswers::validate($form->questionList(), $request->input('answers'), $request->input('other')));

        return redirect("/forms/{$form->id}/someone?sent=1");
    }

    private function canFillIn(Request $request, Form $form): void
    {
        abort_unless(FormAccess::isOwner($this->member($request), $form) && ! $form->anonymous && $form->isOpen(), 404);
    }

    public function edit(Request $request, Form $form): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $groupIds = FormAccess::groupIdsOf($member);

        return Inertia::render('forms/edit', [
            'form' => $this->editorForm($form),
            'groups' => Group::query()->whereIn('id', $groupIds === [] ? [0] : $groupIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Group $g) => ['id' => (int) $g->id, 'name' => $g->name])->values()->all(),
            'responseCount' => $form->responses()->count(),
            'finishOn' => (bool) config('priv8.form_finish'),
            'tab' => in_array($request->query('tab'), ['questions', 'responses', 'settings'], true) ? $request->query('tab') : 'questions',
        ]);
    }

    /** 手を止めると届く。content は編集の画面の状態を丸ごと JSON にしたもの（DocSaver の形に合わせる）。 */
    public function save(Request $request, Form $form, SaveForm $save): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'content' => ['required', 'string', 'max:500000'],
        ]);
        $state = json_decode($data['content'], true);
        if (! is_array($state)) {
            throw ValidationException::withMessages(['content' => '形が正しくありません']);
        }
        $saved = $save($form, (int) $data['version'], FormSettings::changes($member, $form, $state));

        if ($saved === null) {
            return response()->json(['form' => $this->editorForm($form->refresh())], 409);
        }

        return response()->json(['version' => $saved->version, 'status' => $saved->displayStatus()]);
    }

    public function status(Request $request, Form $form, SetFormStatus $setStatus): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $data = $request->validate(['status' => ['required', Rule::in([Form::STATUS_OPEN, Form::STATUS_CLOSED])]]);
        $setStatus($form, $data['status']);

        return redirect(SameOriginReferer::or($request, route('priv8.forms.edit', $form)));
    }

    public function destroy(Request $request, Form $form): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $form->delete();

        return redirect('/forms');
    }

    /** 同じ質問で新しい下書きを作る（回答は写さない）。 */
    public function copy(Request $request, Form $form): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $copy = $form->replicate(['status', 'version', 'closes_at']);
        $copy->title = mb_substr(($form->title === '' ? '無題のアンケート' : $form->title).' のコピー', 0, 200);
        $copy->status = Form::STATUS_DRAFT;
        $copy->version = 1;
        $copy->save();

        return redirect("/forms/{$copy->id}/edit");
    }

    /** 本文に貼ったリンクのカード（FormLinkCard、form-sns-card）。見られないアンケートは 404 */
    public function card(Request $request, Form $form): JsonResponse
    {
        $card = FormLinkCard::for($this->member($request), $form);
        abort_if($card === null, 404);

        return response()->json(['card' => $card]);
    }

    /** 集計（と、作った人には一人ずつの回答）。 */
    public function results(Request $request, Form $form): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::canView($member, $form), 404);
        $owner = FormAccess::isOwner($member, $form);
        $answered = FormResponse::query()->where('form_id', $form->id)->where('member_id', $member->getKey())->exists();
        abort_unless(FormAccess::canSeeSummary($member, $form, $answered), 404);

        $responses = $this->responsesOf($form, $owner && ! $form->anonymous);

        return response()->json([
            'total' => $responses->count(),
            'summary' => FormSummary::summarize($form, $responses),
            'responses' => $owner ? FormSummary::individual($form, $responses) : null,
        ]);
    }

    public function csv(Request $request, Form $form): Response
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $name = preg_replace('/[\\\\\/:*?"<>|\r\n]+/u', '_', $form->title === '' ? 'form' : $form->title);

        return response(FormSummary::csv($form, $this->responsesOf($form, ! $form->anonymous)), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"form-{$form->id}.csv\"; filename*=UTF-8''".rawurlencode("{$name}.csv"),
        ]);
    }

    public function destroyResponse(Request $request, Form $form, int $response): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(FormAccess::isOwner($member, $form), 404);
        $deleted = FormResponse::query()->where('form_id', $form->id)->whereKey($response)->delete();
        abort_if($deleted === 0, 404);

        return response()->json(['ok' => true]);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    /** @return Collection<int, FormResponse> */
    private function responsesOf(Form $form, bool $withMembers): Collection
    {
        $query = FormResponse::query()->where('form_id', $form->id)->orderBy('created_at')->orderBy('id');
        if ($withMembers) {
            $query->with('member.avatar.file');
        }

        return $query->get();
    }

    /** @return array<string, mixed> */
    private function row(Form $form): array
    {
        return [
            'id' => (int) $form->id,
            'title' => $form->title,
            'status' => $form->displayStatus(),
            'scope' => $form->scope,
            'group' => $form->group ? ['id' => (int) $form->group->id, 'name' => $form->group->name] : null,
            'closesAt' => $form->closes_at?->toIso8601String(),
            'updatedAt' => $form->updated_at?->toIso8601String(),
        ];
    }

    /** 答える人に見せる形（設定のうち答えるのに要るものだけ）。 */
    private function publicForm(Form $form): array
    {
        $form->loadMissing(['group:id,name', 'owner.avatar.file']);

        return $this->row($form) + [
            'description' => $form->description ?? '',
            'questions' => $form->questionList(),
            'anonymous' => $form->anonymous,
            'allowEdit' => $form->allow_edit,
            'responseLimit' => $form->responseLimit(),
            'placesLeft' => $form->placesLeft(),
            'owner' => $form->owner ? MemberNames::ref($form->owner) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function editorForm(Form $form): array
    {
        return $this->publicForm($form) + [
            'groupId' => $form->group_id !== null ? (int) $form->group_id : null,
            'showSummary' => $form->show_summary,
            'thanks' => $form->thanksText() ?? '',
            // 定員に達しているかを除いた受付の状態（画面が、いまの人数と合わせて見せる）
            'isOpen' => $form->isOpen(),
            'version' => $form->version,
        ];
    }
}
