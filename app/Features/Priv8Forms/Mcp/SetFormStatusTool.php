<?php

declare(strict_types=1);

namespace App\Features\Priv8Forms\Mcp;

use App\Features\Priv8Forms\Actions\SetFormStatus;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** priv8: アンケートの受け付けを始める・締める（priv8-mcp、画面と同じ SetFormStatus）。できるのは作った人だけ。 */
#[Name('set-form-status')]
#[Title('Open or close a form')]
#[Description('Start taking answers to a form you made (open), or stop (closed). The first time a form opens, the people it is for are notified. A form needs at least one question to answer before it can open.')]
class SetFormStatusTool extends FormTool
{
    public function handle(Request $request, SetFormStatus $setStatus): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make($request->only(['form_id', 'status']), [
            'form_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in([Form::STATUS_OPEN, Form::STATUS_CLOSED])],
        ])->validate();
        $form = $this->findVisible($member, (int) $validated['form_id']);
        if ($form === null || ! FormAccess::isOwner($member, $form)) {
            return $this->refused();
        }

        return Response::structured(['form' => self::summary($setStatus($form, (string) $validated['status']))]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'form_id' => $schema->integer()->min(1)->required()->description('A form you made, as formId.'),
            'status' => $schema->string()->enum([Form::STATUS_OPEN, Form::STATUS_CLOSED])->required(),
        ];
    }
}
