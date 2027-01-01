<?php

namespace App\Features\Priv8Forms;

use App\Features\Priv8MemberNames\MemberNames;
use Illuminate\Support\Collection;

/**
 * priv8: 回答の集計（質問ごと）と、一人ずつの回答・CSV。
 */
class FormSummary
{
    /** 記述の答えを並べる上限（集計の画面）。 */
    public const TEXT_LIMIT = 300;

    /**
     * @param  Collection<int, FormResponse>  $responses
     * @return list<array<string, mixed>>
     */
    public static function summarize(Form $form, Collection $responses): array
    {
        $out = [];
        foreach ($form->questionList() as $q) {
            if (! FormQuestions::answerable($q)) {
                continue;
            }
            $id = (string) $q['id'];
            $values = $responses->map(fn (FormResponse $r) => $r->values()[$id] ?? null);
            $others = $responses->map(fn (FormResponse $r) => $r->others()[$id] ?? null)->filter(fn ($o) => is_string($o) && $o !== '')->values();
            $answered = $responses->filter(fn (FormResponse $r) => array_key_exists($id, $r->values()) || array_key_exists($id, $r->others()))->count();
            $row = ['id' => $id, 'type' => $q['type'], 'title' => $q['title'], 'answered' => $answered];

            switch ($q['type']) {
                case 'choice':
                case 'dropdown':
                case 'checkbox':
                    $counts = array_fill_keys((array) $q['options'], 0);
                    foreach ($values as $v) {
                        foreach ((array) $v as $label) {
                            if (is_string($label) && array_key_exists($label, $counts)) {
                                $counts[$label]++;
                            }
                        }
                    }
                    $row['counts'] = array_map(fn (string $label) => ['label' => $label, 'count' => $counts[$label]], array_keys($counts));
                    $row['otherCount'] = $others->count();
                    $row['others'] = $others->take(self::TEXT_LIMIT)->all();
                    break;
                case 'scale':
                    $nums = $values->filter(fn ($v) => is_int($v));
                    $row['counts'] = array_map(fn (int $n) => ['label' => (string) $n, 'count' => $nums->filter(fn ($v) => $v === $n)->count()], range((int) $q['min'], (int) $q['max']));
                    $row['average'] = $nums->isEmpty() ? null : round((float) $nums->avg(), 2);
                    $row['minLabel'] = $q['minLabel'] ?? '';
                    $row['maxLabel'] = $q['maxLabel'] ?? '';
                    break;
                default:
                    $row['texts'] = $values->filter(fn ($v) => is_string($v) && $v !== '')->take(self::TEXT_LIMIT)->values()->all();
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 一人ずつの回答（作った人だけが見る）。匿名なら名前を出さない。
     *
     * @param  Collection<int, FormResponse>  $responses
     * @return list<array<string, mixed>>
     */
    public static function individual(Form $form, Collection $responses): array
    {
        return $responses->values()->map(fn (FormResponse $r, int $i) => [
            'id' => $r->id,
            'number' => $i + 1,
            'member' => ! $form->anonymous && $r->member ? MemberNames::ref($r->member) : null,
            'proxyName' => $r->proxy_name,
            'submittedAt' => $r->updated_at?->toIso8601String(),
            'answers' => (object) $r->values(),
            'other' => (object) $r->others(),
        ])->all();
    }

    /**
     * CSV（Excel で開けるよう BOM 付き UTF-8）。
     *
     * @param  Collection<int, FormResponse>  $responses
     */
    public static function csv(Form $form, Collection $responses): string
    {
        $questions = array_values(array_filter($form->questionList(), [FormQuestions::class, 'answerable']));
        $head = ['回答日時'];
        if (! $form->anonymous) {
            $head[] = '回答者';
        }
        foreach ($questions as $q) {
            $head[] = self::cell($q['title'] === '' ? '（無題の質問）' : $q['title']);
        }

        $lines = [self::row($head)];
        foreach ($responses as $r) {
            $line = [$r->updated_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s') ?? ''];
            if (! $form->anonymous) {
                $line[] = self::cell($r->member->name ?? ($r->proxy_name === null ? '（退会したメンバー）' : $r->proxy_name.'（幹事が記入）'));
            }
            foreach ($questions as $q) {
                $parts = array_map('strval', (array) ($r->values()[$q['id']] ?? []));
                $other = $r->others()[$q['id']] ?? null;
                if (is_string($other) && $other !== '') {
                    $parts[] = "その他: {$other}";
                }
                $line[] = self::cell(implode(', ', $parts));
            }
            $lines[] = self::row($line);
        }

        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    /**
     * RFC 4180 の一行（, " 改行を含むセルは " で囲み、" は二つにする）。
     *
     * @param  list<string>  $cells
     */
    private static function row(array $cells): string
    {
        return implode(',', array_map(
            fn (string $c) => preg_match('/[",\r\n]/', $c) === 1 ? '"'.str_replace('"', '""', $c).'"' : $c,
            $cells,
        ));
    }

    /** 表計算ソフトで式として読まれないよう、= + - @ で始まるセルの頭に ' を付ける。 */
    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
