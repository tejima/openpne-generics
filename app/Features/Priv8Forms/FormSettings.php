<?php

namespace App\Features\Priv8Forms;

use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * priv8: 編集の画面の状態（題・説明・対象・設定・質問）を確かめて、保存する列の形にする（画面の自動保存と MCP の save-form）。
 */
final class FormSettings
{
    /** 先着の人数の上限 */
    public const LIMIT_MAX = 100000;

    /**
     * @param  array<string, mixed>  $state  編集の画面の形（title・description・scope・groupId・anonymous・allowEdit・showSummary・closesAt・
     *                                       thanks・responseLimit・questions）。thanks・responseLimit は form_finish がオンのときだけ効き、無ければ変えない
     * @return array<string, mixed>
     */
    public static function changes(Member $member, Form $form, array $state): array
    {
        $settings = validator($state, [
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'scope' => ['required', Rule::in(Form::SCOPES)],
            'groupId' => ['nullable', 'integer'],
            'anonymous' => ['boolean'],
            'allowEdit' => ['boolean'],
            'showSummary' => ['boolean'],
            'closesAt' => ['nullable', 'date'],
            'thanks' => ['nullable', 'string', 'max:2000'],
            'responseLimit' => ['nullable', 'integer', 'min:1', 'max:'.self::LIMIT_MAX],
        ])->validate();
        $groupId = $settings['scope'] === Form::SCOPE_GROUP ? (int) ($settings['groupId'] ?? 0) : 0;
        if ($settings['scope'] === Form::SCOPE_GROUP
            && $groupId !== (int) $form->group_id
            && ! GroupMember::query()->where('group_id', $groupId)->where('member_id', $member->getKey())->exists()) {
            throw ValidationException::withMessages(['groupId' => '参加しているグループを選んでください']);
        }

        return [
            'title' => Str::trim((string) ($settings['title'] ?? '')),
            'description' => Str::trim((string) ($settings['description'] ?? '')) ?: null,
            'scope' => $settings['scope'],
            'group_id' => $groupId > 0 ? $groupId : null,
            'anonymous' => (bool) ($settings['anonymous'] ?? false),
            'allow_edit' => (bool) ($settings['allowEdit'] ?? true),
            'show_summary' => (bool) ($settings['showSummary'] ?? false),
            'closes_at' => isset($settings['closesAt']) && $settings['closesAt'] !== '' ? Carbon::parse($settings['closesAt']) : null,
            'questions' => FormQuestions::normalize($state['questions'] ?? null),
        ] + self::finishChanges($settings);
    }

    /**
     * 送ったあとに出す文と先着の人数（form-after-submit）。設定がオフなら何も変えない。
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function finishChanges(array $settings): array
    {
        if (! config('priv8.form_finish')) {
            return [];
        }
        $changes = [];
        if (array_key_exists('thanks', $settings)) {
            $changes['thanks'] = Str::trim((string) $settings['thanks']) ?: null;
        }
        if (array_key_exists('responseLimit', $settings)) {
            $changes['response_limit'] = $settings['responseLimit'] !== null ? (int) $settings['responseLimit'] : null;
        }

        return $changes;
    }
}
