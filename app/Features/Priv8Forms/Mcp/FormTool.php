<?php

declare(strict_types=1);

namespace App\Features\Priv8Forms\Mcp;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormAccess;
use App\Features\Priv8Kit\Mcp\KitTool;
use App\Models\Member;

/** priv8: アンケートを MCP から使う道具の土台（kit-mcp）。 */
abstract class FormTool extends KitTool
{
    protected const FEATURE = 'forms';

    protected const REFUSED = 'No such form — or it is not yours to read.';

    protected function findVisible(Member $member, int $id): ?Form
    {
        $form = Form::query()->with(['owner', 'group'])->find($id);

        return $form !== null && FormAccess::canView($member, $form) ? $form : null;
    }

    /** @return array<string, mixed> */
    protected static function summary(Form $form): array
    {
        return [
            'formId' => (int) $form->id,
            'title' => (string) $form->title,
            'status' => $form->displayStatus(),
            'audience' => (string) $form->scope,
            'groupId' => $form->group !== null ? (int) $form->group->id : null,
            'groupName' => $form->group?->name,
            'owner' => self::person($form->owner),
            'closesAt' => $form->closes_at?->toIso8601String(),
            'url' => route('priv8.forms.show', $form),
        ];
    }
}
