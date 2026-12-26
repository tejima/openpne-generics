<?php

namespace App\Features\Priv8Forms;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: 回答を質問に照らして確かめ、保存する形に揃える。
 *
 * 届く形: answers[質問ID] は、記述・日付・プルダウン・ラジオなら文、チェックボックスなら文の並び、
 * 目盛りなら数。other[質問ID] は「その他」に書いた文（ラジオで「その他」を選んだときは answers を空にする）。
 * 誤りは質問ごとに `q.{質問ID}` のキーで返す。
 */
class FormAnswers
{
    public const SHORT_MAX = 500;

    public const PARAGRAPH_MAX = 5000;

    /**
     * @param  list<array<string, mixed>>  $questions
     * @return array{answers: array<string, mixed>, other: array<string, string>}
     */
    public static function validate(array $questions, mixed $answers, mixed $others): array
    {
        $answers = is_array($answers) ? $answers : [];
        $others = is_array($others) ? $others : [];
        $outAnswers = [];
        $outOthers = [];
        $errors = [];

        foreach ($questions as $q) {
            if (! FormQuestions::answerable($q)) {
                continue;
            }
            $id = (string) $q['id'];
            $raw = $answers[$id] ?? null;
            $other = ! empty($q['other']) && is_scalar($others[$id] ?? null) ? Str::trim((string) $others[$id]) : '';
            $options = (array) ($q['options'] ?? []);

            try {
                $value = match ($q['type']) {
                    'short' => self::string($raw, self::SHORT_MAX, false),
                    'paragraph' => self::string($raw, self::PARAGRAPH_MAX, true),
                    'date' => self::date($raw),
                    'choice', 'dropdown' => self::one($raw, $options),
                    'checkbox' => self::many($raw, $options),
                    'scale' => self::scale($raw, (int) $q['min'], (int) $q['max']),
                    default => null,
                };
            } catch (\InvalidArgumentException $e) {
                $errors["q.{$id}"] = $e->getMessage();

                continue;
            }
            if (mb_strlen($other) > self::SHORT_MAX) {
                $errors["q.{$id}"] = '「その他」は'.self::SHORT_MAX.'文字までです';

                continue;
            }
            // ラジオは一つだけ: 「その他」を書いたら選択肢は選ばない
            if ($q['type'] === 'choice' && $value !== null && $other !== '') {
                $errors["q.{$id}"] = '一つだけ選んでください';

                continue;
            }

            $empty = ($value === null || $value === '' || $value === []) && $other === '';
            if ($empty) {
                if (! empty($q['required'])) {
                    $errors["q.{$id}"] = 'この質問は回答が必要です';
                }

                continue;
            }
            if ($value !== null && $value !== '' && $value !== []) {
                $outAnswers[$id] = $value;
            }
            if ($other !== '') {
                $outOthers[$id] = $other;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['answers' => $outAnswers, 'other' => $outOthers];
    }

    private static function string(mixed $raw, int $max, bool $multiline): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_scalar($raw)) {
            throw new \InvalidArgumentException('答えの形が正しくありません');
        }
        $text = Str::trim(str_replace("\r\n", "\n", (string) $raw));
        if (! $multiline) {
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        }
        if (mb_strlen($text) > $max) {
            throw new \InvalidArgumentException("{$max}文字までです");
        }

        return $text === '' ? null : $text;
    }

    private static function date(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            throw new \InvalidArgumentException('日付の形が正しくありません');
        }
        [$y, $m, $d] = array_map('intval', explode('-', $raw));
        if (! checkdate($m, $d, $y)) {
            throw new \InvalidArgumentException('日付の形が正しくありません');
        }

        return $raw;
    }

    /** @param  list<string>  $options */
    private static function one(mixed $raw, array $options): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw) || ! in_array($raw, $options, true)) {
            throw new \InvalidArgumentException('選択肢から選んでください');
        }

        return $raw;
    }

    /**
     * @param  list<string>  $options
     * @return list<string>
     */
    private static function many(mixed $raw, array $options): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_array($raw)) {
            throw new \InvalidArgumentException('選択肢から選んでください');
        }
        $picked = [];
        foreach ($raw as $value) {
            if (! is_string($value) || ! in_array($value, $options, true)) {
                throw new \InvalidArgumentException('選択肢から選んでください');
            }
            $picked[$value] = true;
        }

        // 選択肢の並びの順に揃える
        return array_values(array_filter($options, fn (string $o) => isset($picked[$o])));
    }

    private static function scale(mixed $raw, int $min, int $max): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_numeric($raw) || (int) $raw != $raw || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException("{$min}〜{$max}から選んでください");
        }

        return (int) $raw;
    }
}
