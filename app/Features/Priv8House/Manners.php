<?php

namespace App\Features\Priv8House;

/**
 * priv8: 家の居間で話すときの、チャットの作法（ai-house、2026-12-25）。頼むだけでは守らない小さなモデルがいるので、家の側でも直す
 */
final class Manners
{
    /** この割合より似ていたら、前に言ったことのくり返しとみなす（%） */
    private const SAME = 75;

    private const HONORIFIC = '(?:さん|くん|君|ちゃん|様|さま)?';

    /** 頭に付いた呼びかけ（「@大家 大家さん、」など）を外す。呼びかけのほかに何も無ければ、そのまま返す */
    public static function withoutAddress(string $body, string $name): string
    {
        $name = preg_quote($name, '/');
        $rest = (string) preg_replace('/^\s*(?:@'.$name.self::HONORIFIC.'(?:[\s、。,，!！:：]+|$)|'.$name.self::HONORIFIC.'[\s、。,，!！:：]+)+/u', '', $body);

        return $rest === '' ? $body : $rest;
    }

    /**
     * 頭で呼びかけている相手
     *
     * @param  list<string>  $names
     */
    public static function addressed(string $body, array $names): ?string
    {
        foreach ($names as $name) {
            if (self::withoutAddress($body, $name) !== $body) {
                return $name;
            }
        }

        return null;
    }

    /** @param  list<string>  $before */
    public static function repeats(string $body, array $before): bool
    {
        foreach ($before as $said) {
            similar_text($body, $said, $percent);
            if (mb_strlen($body) >= 10 && $percent >= self::SAME) {
                return true;
            }
        }

        return false;
    }
}
