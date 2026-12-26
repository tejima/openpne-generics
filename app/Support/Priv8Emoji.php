<?php

namespace App\Support;

use IntlChar;

/**
 * priv8: 名前に使えない絵文字（2026-12-19）。メンバー・グループ・カテゴリーの名前には絵文字を使わず、絵文字はグループの
 * アイコン・バッジだけで表す（App\Features\Priv8MemberNames）。
 *
 * 絵文字として表示される文字だけを数える：ふだんから絵文字で出る文字（🔥・🇯🇵 など）と、絵文字の形の指定（U+FE0F）や
 * キーキャップ（U+20E3）・肌の色が付いたもの（🛡️・1️⃣ など）。★・♪・©・™ のように文字として出る記号は通す。
 */
class Priv8Emoji
{
    /** ICU の UCHAR_EMOJI と UCHAR_EMOJI_PRESENTATION（IntlChar に名前の付いた定数が無い） */
    private const EMOJI = 57;

    private const EMOJI_PRESENTATION = 58;

    public static function has(string $text): bool
    {
        // 絵文字の性質は IntlChar で見る。preg の \p{Emoji_Presentation} は、古い PCRE（10.40 より前。AlmaLinux 8 など）では使えない
        foreach (mb_str_split($text) as $char) {
            if ($char === "\u{FE0F}" || $char === "\u{20E3}" || IntlChar::hasBinaryProperty($char, self::EMOJI_PRESENTATION)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 先頭の絵文字（☀ のように文字としても出るものも含む）と、残り。絵文字で始まらなければ null
     *
     * @return array{string, string}|null
     */
    public static function leading(string $text): ?array
    {
        $first = mb_substr($text, 0, 1);
        if (strlen($first) < 2 || preg_match('/[\x{1F1E6}-\x{1F1FF}]/u', $first) === 1 || ! IntlChar::hasBinaryProperty($first, self::EMOJI)
            || preg_match('/^(.\x{FE0F}?)\s*(.+)$/u', $text, $m) !== 1) {
            return null;
        }

        return [$m[1], $m[2]];
    }

    /** 絵文字を取り除き、余った空白を詰める。全部が絵文字なら空になる */
    public static function strip(string $text): string
    {
        $kept = array_filter(preg_split('/(\X)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [], fn (string $c) => ! self::has($c));

        return trim((string) preg_replace('/\s+/u', ' ', implode('', $kept)));
    }

    /**
     * 検査の規則（Validator の配列にそのまま入れる）。$current（いまの名前）と同じなら通す。決まりの前から絵文字の入っている
     * 名前があっても、説明や並び順など、ほかのところは直せるようにするため。
     */
    public static function rule(?string $current = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($current): void {
            if (is_string($value) && $value !== $current && self::has($value)) {
                $fail('名前に絵文字は使えません。');
            }
        };
    }
}
