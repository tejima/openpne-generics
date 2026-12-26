<?php

namespace App\Features\Priv8Forms\Actions;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormNotices;
use App\Features\Priv8Forms\FormQuestions;
use Illuminate\Validation\ValidationException;

/**
 * priv8: アンケートの受け付けを始める・締める（画面と MCP の set-form-status）。version は進めない
 * （状態は編集の画面の自動保存とは別に持つ）。
 */
class SetFormStatus
{
    public function __invoke(Form $form, string $status): Form
    {
        if ($status === Form::STATUS_OPEN) {
            $count = count(array_filter($form->questionList(), [FormQuestions::class, 'answerable']));
            if ($count === 0) {
                throw ValidationException::withMessages(['status' => '答える質問を一つ以上置いてください']);
            }
        }
        $changes = ['status' => $status];
        // 締め切りを過ぎたまま受け付けを始め直したら、締め切りの日時を外す
        if ($status === Form::STATUS_OPEN && $form->closes_at !== null && ! $form->closes_at->isFuture()) {
            $changes['closes_at'] = null;
        }
        $form->update($changes);
        // 初めて受け付けを始めたら、対象の人に知らせる（一度だけ、form-sns-notify）
        if ($status === Form::STATUS_OPEN) {
            FormNotices::published($form);
        }

        return $form;
    }
}
