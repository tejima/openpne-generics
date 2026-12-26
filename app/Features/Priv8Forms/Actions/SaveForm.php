<?php

namespace App\Features\Priv8Forms\Actions;

use App\Features\Priv8Forms\Form;
use Illuminate\Support\Facades\DB;

/**
 * priv8: アンケートの自動保存の一回分。送られた version が今の version と違えば書かずに null を返す
 * （ほかの画面が先に保存した）。合っていれば書き、version を一つ進める。
 */
class SaveForm
{
    /** @param  array<string, mixed>  $changes */
    public function __invoke(Form $form, int $version, array $changes): ?Form
    {
        return DB::transaction(function () use ($form, $version, $changes) {
            $fresh = Form::query()->lockForUpdate()->findOrFail($form->id);
            if ($fresh->version !== $version) {
                return null;
            }
            $fresh->update($changes + ['version' => $fresh->version + 1]);

            return $fresh;
        });
    }
}
