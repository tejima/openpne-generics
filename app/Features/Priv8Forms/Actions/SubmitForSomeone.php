<?php

namespace App\Features\Priv8Forms\Actions;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 電話などで聞いた人の分を、作った人が代わりに入れる（章 day5）。本人の回答とは別の 1 件で、だれが入れたかが分かるように名前を残す。
 * 同じ名前でもう一度入れたら、書き直す。
 */
class SubmitForSomeone
{
    /** @param  array{answers: array<string, mixed>, other: array<string, string>}  $clean */
    public function __invoke(Form $form, string $name, array $clean): void
    {
        DB::transaction(function () use ($form, $name, $clean): void {
            $fresh = Form::query()->lockForUpdate()->findOrFail($form->id);
            $existing = FormResponse::query()->where('form_id', $form->id)->whereNotNull('proxy_name')->get()->first(fn (FormResponse $r): bool => $r->proxy_name === $name);
            if ($existing !== null) {
                $existing->update(['answers' => $clean]);
            } elseif ($fresh->isFull()) {
                throw ValidationException::withMessages(['form' => '定員に達したため、受け付けを終えました']);
            } else {
                FormResponse::query()->create(['form_id' => $form->id, 'proxy_name' => $name, 'answers' => $clean]);
            }
        });
    }
}
