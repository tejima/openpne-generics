<?php

declare(strict_types=1);

namespace App\Features\Priv8Forms\Mcp;

use App\Features\Priv8Forms\Actions\CreateForm;
use App\Features\Priv8Forms\Actions\SaveForm;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormAccess;
use App\Features\Priv8Forms\FormQuestions;
use App\Features\Priv8Forms\FormSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * priv8: アンケートを作る・直す（priv8-mcp）。form_id が無ければ下書きを作り、あれば渡した項目だけを直す。
 * 確かめ方と保存のしかたは編集の画面と同じ（FormSettings・SaveForm）。直せるのは作った人だけ。
 */
#[Name('save-form')]
#[Title('Create or edit a form')]
#[Description('Create a form (leave out form_id) or edit one you made (give form_id and the version read-form or this tool last gave you). A new form starts as a draft: nobody can answer it until set-form-status opens it. When editing, only the fields you pass change; questions, when passed, replace the whole list — keep a question\'s id to keep its answers. Question types: short, paragraph, date, choice, dropdown, checkbox, scale (min 0 or 1, max 2-10), section (a heading). other lets people write their own answer (choice, checkbox). If someone saved the form since your version, nothing is written and you are told the new version.')]
class SaveFormTool extends FormTool
{
    public function handle(Request $request, CreateForm $create, SaveForm $save): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make($request->all(), [
            'form_id' => ['nullable', 'integer', 'min:1'],
            'version' => ['required_with:form_id', 'nullable', 'integer'],
            'title' => ['sometimes', 'nullable', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'audience' => ['sometimes', Rule::in(Form::SCOPES)],
            'group_id' => ['sometimes', 'nullable', 'integer'],
            'anonymous' => ['sometimes', 'boolean'],
            'allow_edit' => ['sometimes', 'boolean'],
            'show_summary' => ['sometimes', 'boolean'],
            'closes_at' => ['sometimes', 'nullable', 'string'],
            'thanks' => ['sometimes', 'nullable', 'string'],
            'response_limit' => ['sometimes', 'nullable', 'integer'],
            'questions' => ['sometimes', 'array'],
        ])->validate();

        $formId = (int) ($validated['form_id'] ?? 0);
        if ($formId > 0) {
            $form = $this->findVisible($member, $formId);
            if ($form === null || ! FormAccess::isOwner($member, $form)) {
                return $this->refused();
            }
        }

        return DB::transaction(function () use ($member, $create, $save, $validated, $formId, &$form) {
            $created = $formId === 0;
            if ($created) {
                $form = $create($member, (int) ($validated['group_id'] ?? 0))->refresh();
            }
            $state = [
                'title' => array_key_exists('title', $validated) ? (string) $validated['title'] : (string) $form->title,
                'description' => array_key_exists('description', $validated) ? (string) $validated['description'] : (string) $form->description,
                'scope' => $validated['audience'] ?? ($created && isset($validated['group_id']) ? Form::SCOPE_GROUP : (string) $form->scope),
                'groupId' => array_key_exists('group_id', $validated) ? $validated['group_id'] : $form->group_id,
                'anonymous' => (bool) ($validated['anonymous'] ?? $form->anonymous),
                'allowEdit' => (bool) ($validated['allow_edit'] ?? $form->allow_edit),
                'showSummary' => (bool) ($validated['show_summary'] ?? $form->show_summary),
                'closesAt' => array_key_exists('closes_at', $validated) ? $validated['closes_at'] : $form->closes_at?->toIso8601String(),
                'questions' => array_key_exists('questions', $validated) ? self::withIds($validated['questions']) : $form->questionList(),
            ];
            // 送ったあとに出す文と先着の人数は、渡されたときだけ変える（form_finish がオフなら FormSettings が無視する）
            if (array_key_exists('thanks', $validated)) {
                $state['thanks'] = $validated['thanks'];
            }
            if (array_key_exists('response_limit', $validated)) {
                $state['responseLimit'] = $validated['response_limit'];
            }
            $saved = $save($form, $created ? (int) $form->version : (int) $validated['version'], FormSettings::changes($member, $form, $state));
            if ($saved === null) {
                throw ValidationException::withMessages(['version' => 'Someone saved this form since version '.$validated['version'].'. It is now version '.$form->refresh()->version.': read it again and redo your change.']);
            }
            $saved->load(['owner', 'group']);

            return Response::structured(['form' => self::summary($saved) + [
                'created' => $created,
                'version' => (int) $saved->version,
                'description' => $saved->description ?? '',
                'anonymous' => (bool) $saved->anonymous,
                'allowEdit' => (bool) $saved->allow_edit,
                'showSummary' => (bool) $saved->show_summary,
                'questions' => $saved->questionList(),
                'editUrl' => route('priv8.forms.edit', $saved),
            ]]);
        });
    }

    /**
     * 質問の id は、渡されなければ作る（画面の新しい質問と同じ形）
     *
     * @param  array<int, mixed>  $questions
     * @return array<int, mixed>
     */
    private static function withIds(array $questions): array
    {
        return array_map(fn (mixed $q) => is_array($q) && ($q['id'] ?? '') === '' ? ['id' => Str::lower(Str::random(8))] + $q : $q, array_values($questions));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'form_id' => $schema->integer()->min(1)->description('The form to edit, as formId. Leave out to create a new draft.'),
            'version' => $schema->integer()->description('Required when editing: the version you read.'),
            'title' => $schema->string()->description('At most 200 characters.'),
            'description' => $schema->string()->description('Shown above the questions, at most 5000 characters.'),
            'audience' => $schema->string()->enum(Form::SCOPES)->description('members: everyone on the site; group: the members of group_id.'),
            'group_id' => $schema->integer()->description('With audience group: a group you belong to.'),
            'anonymous' => $schema->boolean()->description('The owner does not see who answered. AI accounts cannot answer anonymous forms.'),
            'allow_edit' => $schema->boolean()->description('People may change their answer later.'),
            'show_summary' => $schema->boolean()->description('People who answered may see the totals.'),
            'closes_at' => $schema->string()->description('When answering closes, ISO 8601. Empty for no deadline.'),
            'thanks' => $schema->string()->description('A note shown to people after they send their answers. Empty for none. Ignored where this site has not turned the feature on.'),
            'response_limit' => $schema->integer()->description('Stop accepting after this many people have answered (first come, first served). Null for no limit. Ignored where this site has not turned the feature on.'),
            'questions' => $schema->array()->max(FormQuestions::MAX_QUESTIONS)->items($schema->object([
                'id' => $schema->string()->description('Keep the id read-form gave to keep the answers to it; leave out for a new question.'),
                'type' => $schema->string()->enum(FormQuestions::TYPES)->required(),
                'title' => $schema->string()->required(),
                'description' => $schema->string(),
                'required' => $schema->boolean(),
                'options' => $schema->array()->items($schema->string())->description('choice, dropdown and checkbox.'),
                'other' => $schema->boolean(),
                'min' => $schema->integer(),
                'max' => $schema->integer(),
                'minLabel' => $schema->string(),
                'maxLabel' => $schema->string(),
            ]))->description('The whole list of questions, in order.'),
        ];
    }
}
