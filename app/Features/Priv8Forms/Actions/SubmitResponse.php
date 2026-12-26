<?php

namespace App\Features\Priv8Forms\Actions;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * priv8: 一人の回答を記録する。同じ人の二回目は書き直し（作った人が許していなければ断る）。
 * アンケートの行を先に押さえて一人ずつ数えるので、同時に送られても先着の人数を超えない。
 */
class SubmitResponse
{
    /** @param  array{answers: array<string, mixed>, other: array<string, string>}  $clean */
    public function __invoke(Form $form, Member $member, array $clean): void
    {
        DB::transaction(function () use ($form, $member, $clean) {
            $fresh = Form::query()->lockForUpdate()->findOrFail($form->id);
            $existing = FormResponse::query()->where('form_id', $form->id)->where('member_id', $member->getKey())->lockForUpdate()->first();
            if ($existing !== null && ! $fresh->allow_edit) {
                throw ValidationException::withMessages(['form' => 'もう回答しています']);
            }
            if ($existing !== null) {
                $existing->update(['answers' => $clean]);
            } else {
                if ($fresh->isFull()) {
                    throw ValidationException::withMessages(['form' => '定員に達したため、受け付けを終えました']);
                }
                FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $member->getKey(), 'answers' => $clean]);
            }
        });
    }
}
