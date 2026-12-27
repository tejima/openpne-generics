<?php

namespace App\Features\Priv8Kit;

use App\Features\Priv8Circulars\CircularKitSource;
use App\Features\Priv8Forms\FormKitSource;
use App\Features\Priv8Maps\MapKitSource;
use App\Features\Priv8Stock\StockKitSource;
use App\Features\Priv8Tickets\TicketKitSource;
use App\Models\Group;
use App\Models\Member;
use App\Site\Apps;

/** priv8 SNS ツールキット: 物を出すアプリの一覧（KitSource） */
final class KitSources
{
    /** 一覧に並べる順。このサイトだけのアプリ（App\Site\Apps）は、この後ろに続く */
    public const ALL = [
        FormKitSource::class,
        TicketKitSource::class,
        MapKitSource::class,
        StockKitSource::class,
        CircularKitSource::class,
    ];

    /** @return array<string, KitSource> 種類 → 設定がオンのアプリ */
    public static function enabled(): array
    {
        return array_filter(self::all(), fn (KitSource $s): bool => $s->enabled());
    }

    /** @return array<string, KitSource> */
    public static function all(): array
    {
        $out = [];
        foreach ([...self::ALL, ...Apps::KIT_SOURCES] as $class) {
            $source = app($class);
            $out[$source->kind()] = $source;
        }

        return $out;
    }

    /**
     * リンクの指す物。自分のサイトのものでない・どのアプリの物でもなければ null
     *
     * @param  array<string, KitSource>  $sources
     * @return array{0: string, 1: int}|null [種類, id]
     */
    public static function targetOf(string $href, array $sources): ?array
    {
        $path = self::path($href);
        if ($path === null) {
            return null;
        }
        foreach ($sources as $kind => $source) {
            $id = $source->idOf($path);
            if ($id !== null) {
                return [$kind, $id];
            }
        }

        return null;
    }

    /**
     * リンクの束のカード。鍵は渡した文字列そのまま、見られない物・無い物は null
     *
     * @param  list<string>  $hrefs
     * @return array<string, KitCard|null>
     */
    public static function cards(Member $viewer, array $hrefs): array
    {
        $sources = self::enabled();
        $out = array_fill_keys($hrefs, null);
        $ids = [];
        foreach ($hrefs as $href) {
            $target = self::targetOf($href, $sources);
            if ($target !== null) {
                $ids[$target[0]][$target[1]][] = $href;
            }
        }
        foreach ($ids as $kind => $byId) {
            foreach ($sources[$kind]->cards($viewer, array_keys($byId)) as $id => $card) {
                foreach ($byId[$id] ?? [] as $href) {
                    $out[$href] = $card;
                }
            }
        }

        return $out;
    }

    /** @return list<KitCard> */
    public static function ofGroup(Member $viewer, Group $group): array
    {
        return array_merge(...array_values(array_map(fn (KitSource $s): array => $s->ofGroup($viewer, $group), self::enabled())));
    }

    /** @return list<KitCard> */
    public static function byMember(Member $viewer, Member $member): array
    {
        return array_merge(...array_values(array_map(fn (KitSource $s): array => $s->byMember($viewer, $member), self::enabled())));
    }

    /** パス「/forms/3」の形なら、その数字 */
    public static function numberIn(string $path, string $prefix): ?int
    {
        return preg_match('~^/'.$prefix.'/([1-9]\d{0,17})/?$~D', $path, $m) === 1 ? (int) $m[1] : null;
    }

    /** 自分のサイトのリンクの、復号したパス（? と # は落とす） */
    private static function path(string $href): ?string
    {
        $parts = parse_url($href);
        if ($parts === false || ! isset($parts['path'])) {
            return null;
        }
        if (isset($parts['host']) || isset($parts['scheme'])) {
            $self = parse_url((string) config('app.url'));
            if (! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || strtolower($parts['host'] ?? '') !== strtolower($self['host'] ?? '')
                || ($parts['port'] ?? null) !== ($self['port'] ?? null)) {
                return null;
            }
        }
        $path = rawurldecode($parts['path']);

        return str_starts_with($path, '/') && mb_check_encoding($path, 'UTF-8') ? $path : null;
    }
}
