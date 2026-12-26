<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Support\Priv8Emoji;

/** 255 is the column's width. */
final class MemberNameRules
{
    /** @return array<int, string|\Closure> */
    public static function rules(): array
    {
        // priv8: 名前に絵文字は使わない（App\Support\Priv8Emoji、2026-12-19）
        return ['required', 'string', 'max:255', Priv8Emoji::rule()];
    }

    /** @return array<string, string> */
    public static function nicknameAttribute(): array
    {
        return ['name' => __('%nickname%')];
    }
}
