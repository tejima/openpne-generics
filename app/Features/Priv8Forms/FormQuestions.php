<?php

namespace App\Features\Priv8Forms;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: アンケートの質問の形。画面から届いた並びを、ここで決めた形に揃えて保存する。
 *
 * 一つの質問は {id, type, title, description, required, options, other, min, max, minLabel, maxLabel}。
 * - short（記述・短い）、paragraph（記述・長い）、date（日付）
 * - choice（ラジオ）、checkbox（チェックボックス）、dropdown（プルダウン）: options、choice と checkbox は other（「その他」）
 * - scale（均等目盛り）: min（0 か 1）〜 max（2〜10）、両端のラベル
 * - section（見出し）: 答える欄のない区切り
 */
class FormQuestions
{
    public const TYPES = ['short', 'paragraph', 'choice', 'checkbox', 'dropdown', 'scale', 'date', 'section'];

    public const CHOICE_TYPES = ['choice', 'checkbox', 'dropdown'];

    public const MAX_QUESTIONS = 100;

    public const MAX_OPTIONS = 50;

    /**
     * @param  mixed  $input  画面から届いた並び
     * @return list<array<string, mixed>>
     */
    public static function normalize(mixed $input): array
    {
        if (! is_array($input)) {
            throw ValidationException::withMessages(['questions' => '質問の形が正しくありません']);
        }
        if (count($input) > self::MAX_QUESTIONS) {
            throw ValidationException::withMessages(['questions' => '質問は'.self::MAX_QUESTIONS.'個までです']);
        }

        $seen = [];
        $out = [];
        foreach (array_values($input) as $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(['questions' => '質問の形が正しくありません']);
            }
            $id = (string) ($raw['id'] ?? '');
            $type = (string) ($raw['type'] ?? '');
            if (preg_match('/^[A-Za-z0-9_-]{1,24}$/', $id) !== 1 || isset($seen[$id]) || ! in_array($type, self::TYPES, true)) {
                throw ValidationException::withMessages(['questions' => '質問の形が正しくありません']);
            }
            $seen[$id] = true;

            $q = [
                'id' => $id,
                'type' => $type,
                'title' => self::text($raw['title'] ?? '', 300),
                'description' => self::text($raw['description'] ?? '', 2000),
                'required' => $type !== 'section' && (bool) ($raw['required'] ?? false),
            ];
            if (in_array($type, self::CHOICE_TYPES, true)) {
                $options = [];
                foreach (array_slice(is_array($raw['options'] ?? null) ? $raw['options'] : [], 0, self::MAX_OPTIONS) as $option) {
                    $label = self::text($option, 200);
                    // 空の選択肢と、同じ文の選択肢は一つにする（回答は文で持つので）
                    if ($label !== '' && ! in_array($label, $options, true)) {
                        $options[] = $label;
                    }
                }
                $q['options'] = $options;
                $q['other'] = $type !== 'dropdown' && (bool) ($raw['other'] ?? false);
            }
            if ($type === 'scale') {
                $q['min'] = (int) ($raw['min'] ?? 1) === 0 ? 0 : 1;
                $q['max'] = max(2, min(10, (int) ($raw['max'] ?? 5)));
                $q['minLabel'] = self::text($raw['minLabel'] ?? '', 50);
                $q['maxLabel'] = self::text($raw['maxLabel'] ?? '', 50);
            }
            $out[] = $q;
        }

        return $out;
    }

    /** 答える欄のある質問か。 */
    public static function answerable(array $question): bool
    {
        return ($question['type'] ?? '') !== 'section';
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(Str::trim((string) $value), 0, $max) : '';
    }
}
