<?php

namespace App\Features\Priv8Nav;

/**
 * priv8: 管理者だけが見て書く、リンク集。中身はナビやトップページに出る。
 */
final class LinkPages
{
    /** @var array<string, class-string<NavMenu>> */
    public const BY_KEY = [NavMenu::SYSTEM_KEY => NavMenu::class, TopLinks::SYSTEM_KEY => TopLinks::class];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::BY_KEY);
    }

    /** @return class-string<NavMenu>|null */
    public static function for(?string $systemKey): ?string
    {
        return $systemKey === null ? null : (self::BY_KEY[$systemKey] ?? null);
    }
}
