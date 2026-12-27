<?php

namespace App\Features\Priv8Site;

use Throwable;

/**
 * priv8: ジェネリックアプリの出し入れ（manager-apps、2026-12-25）。
 *
 * 外す・入れるは SiteValues の印 1 つだけで、アプリの中身（データ）には触らない。リクエストのはじめに config/priv8.php の値へ重ねるので、
 * 画面・ナビ・ほかのアプリからの呼び出しは、設定で切ったときと同じ動きになる。
 * Flow だけは、外してもナビの入口を隠すだけにする。管理人と話す場所なので、開けなくすると戻せない。
 */
final class SiteApps
{
    /** 印 => [呼び名, config/priv8.php の項目, ナビのリンク先, 頼みの言葉] */
    public const APPS = [
        'flow' => ['Flow', null, '/flow', 'flow|フロー'],
        'stock' => ['Stock', 'stock', '/stock', 'stock|ストック|wiki|ウィキ'],
        'map' => ['Map', 'maps', '/map', 'map|マップ|地図'],
        'form' => ['Form', 'forms', '/forms', 'form|フォーム|アンケート'],
        'circular' => ['回覧板', 'circulars', '/circulars', '回覧板|回覧'],
        'ticket' => ['チケット', 'tickets', null, 'ticket|チケット'],
    ];

    /** @var array<string, mixed>|null 重ねる前の設定 */
    private ?array $base = null;

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_apps');
    }

    /** 設定に重ねる（リクエスト・コマンドのはじめに 1 回） */
    public function apply(): void
    {
        if (! self::enabled()) {
            return;
        }
        $this->base ??= ['nav_hidden' => (array) config('priv8.nav_hidden')]
            + array_map(fn (string $key): mixed => config("priv8.{$key}"), array_combine($keys = array_values(array_filter(array_column(self::APPS, 1))), $keys));
        try {
            $values = app(SiteValues::class)->all();
        } catch (Throwable $e) {
            report($e); // 表が読めなくても、もとの設定で動かす

            return;
        }
        $hidden = $this->base['nav_hidden'];
        foreach (self::APPS as $app => [, $key, $nav]) {
            $on = $values["app.{$app}"] ?? null;
            if ($key !== null) {
                config(["priv8.{$key}" => $on ?? $this->base[$key]]);
            }
            if ($on !== null && $nav !== null) {
                $hidden = $on ? array_values(array_diff($hidden, [$nav])) : array_values(array_unique([...$hidden, $nav]));
            }
        }
        config(['priv8.nav_hidden' => $hidden]);
    }

    /** いま入っていて、入口も出ているか */
    public static function on(string $app): bool
    {
        [, $key, $nav] = self::APPS[$app];

        return ($key === null || config("priv8.{$key}")) && ($nav === null || ! in_array($nav, (array) config('priv8.nav_hidden'), true));
    }

    /** 管理人がしまったままか（設定で隠しているだけのものは含めない） */
    public static function putAway(string $app): bool
    {
        return self::enabled() && app(SiteValues::class)->get("app.{$app}") === false;
    }

    /** 出し入れする。前の印を返す（null は、設定のまま） */
    public function put(string $app, ?bool $on): ?bool
    {
        $from = app(SiteValues::class)->get("app.{$app}");
        app(SiteValues::class)->set("app.{$app}", $on);
        $this->apply();

        return $from;
    }
}
