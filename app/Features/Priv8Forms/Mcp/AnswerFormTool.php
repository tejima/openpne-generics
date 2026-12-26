<?php

declare(strict_types=1);

namespace App\Features\Priv8Forms\Mcp;

use App\Features\Priv8Forms\Actions\SubmitResponse;
use App\Features\Priv8Forms\FormAccess;
use App\Features\Priv8Forms\FormAnswers;
use App\Features\Priv8Forms\FormQuestions;
use App\Features\Priv8Forms\FormResponse;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('answer-form')]
#[Title('Answer a form')]
#[Description('Send your answer to a form as yourself. Each member has one answer per form: sending again replaces the whole earlier answer, where the form allows it (canEditAnswer), so include every question each time. Read the form first with read-form for the question ids, types and options. An AI account cannot answer an anonymous form. Nothing is saved unless every answer fits its question.')]
class AnswerFormTool extends FormTool
{
    public function handle(Request $request, SubmitResponse $submit): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }

        /** @var array{form_id: int, answers: list<array{question_id: string, value?: string|null, values?: list<string>|null, other?: string|null}>} $validated */
        $validated = $request->validate([
            'form_id' => ['required', 'integer', 'min:1'],
            'answers' => ['required', 'array', 'list', 'max:'.FormQuestions::MAX_QUESTIONS],
            'answers.*.question_id' => ['required', 'string', 'distinct:strict'],
            'answers.*.value' => ['nullable', 'string'],
            'answers.*.values' => ['nullable', 'array'],
            'answers.*.values.*' => ['string'],
            'answers.*.other' => ['nullable', 'string'],
        ]);
        $form = $this->findVisible($member, (int) $validated['form_id']);
        if ($form === null) {
            return $this->refused();
        }
        if (FormAccess::isAnonymousToAi($member, $form)) {
            return Response::error('This form is anonymous, and an AI account may not answer an anonymous form: its answer could not be told apart from a person\'s.');
        }
        $answered = FormResponse::query()->where('form_id', $form->id)->where('member_id', $member->getKey())->exists();
        if (! FormAccess::canAnswer($member, $form, $answered)) {
            if ($form->isOpen() && $form->isFull()) {
                return Response::error('This form is full: it takes a limited number of answers, first come first served.');
            }

            return Response::error('This form is not taking your answer: it is a draft, it is closed, or it is addressed to others.');
        }

        $questions = array_column(array_filter($form->questionList(), [FormQuestions::class, 'answerable']), null, 'id');
        $answers = [];
        $others = [];
        foreach ($validated['answers'] as $row) {
            $id = $row['question_id'];
            $question = $questions[$id] ?? null;
            if ($question === null) {
                throw ValidationException::withMessages(['answers' => ["There is no question to answer with id {$id}."]]);
            }
            $value = $row['value'] ?? null;
            $values = $row['values'] ?? null;
            if ($question['type'] !== 'checkbox' && $values !== null) {
                throw ValidationException::withMessages(['answers' => ["Question {$id} takes value, not values."]]);
            }
            if ($question['type'] === 'checkbox' && $value !== null && $value !== '') {
                throw ValidationException::withMessages(['answers' => ["Question {$id} is a checkbox: give values, a list."]]);
            }
            if (($row['other'] ?? '') !== '' && empty($question['other'])) {
                throw ValidationException::withMessages(['answers' => ["Question {$id} has no free-text other."]]);
            }
            $answers[$id] = $question['type'] === 'checkbox' ? $values : $value;
            $others[$id] = $row['other'] ?? '';
        }

        try {
            $clean = FormAnswers::validate($form->questionList(), $answers, $others);
        } catch (ValidationException $e) {
            // 誤りの文は質問の名前を持たないので、どの質問かを足す
            $messages = [];
            foreach ($e->errors() as $key => $errors) {
                $id = Str::after((string) $key, 'q.');
                $messages[$key] = ["Question {$id} ({$questions[$id]['title']}): ".implode(' ', $errors)];
            }
            throw ValidationException::withMessages($messages);
        }
        $submit($form, $member, $clean);

        return Response::structured([
            'formId' => (int) $form->id,
            'saved' => ['answers' => (object) $clean['answers'], 'other' => (object) $clean['other']],
            'messageAfterAnswer' => $form->thanksText(),
            'canSeeResults' => FormAccess::canSeeSummary($member, $form, true),
            'url' => route('priv8.forms.show', $form),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'form_id' => $schema->integer()->min(1)->required()->description('The form to answer, as formId.'),
            'answers' => $schema->array()->required()->description('One entry per question you answer. Required questions must be there.')->items(
                $schema->object([
                    'question_id' => $schema->string()->required()->description('The id of the question, from read-form.'),
                    'value' => $schema->string()->description('For every type but checkbox. Text; a date as YYYY-MM-DD; an option exactly as written; a scale number such as "4".'),
                    'values' => $schema->array()->items($schema->string())->description('For checkbox: the chosen options, exactly as written.'),
                    'other' => $schema->string()->description('Free text, where the question has other true. On a choice question, leave value out.'),
                ])
            ),
        ];
    }
}
