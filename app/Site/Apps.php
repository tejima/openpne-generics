<?php

declare(strict_types=1);

namespace App\Site;

use App\Features\Priv8Kit\KitSource;
use App\Site\Seats\SeatKitSource;

/**
 * このサイトだけのアプリ（運営者が AI に頼んで足したもの）の登録先。作り方は .agents/skills/openpne-app。
 *
 * OpenPNE Generics の側は、この先このファイルの中身を変えない。サイトの側で書き足しても、更新のときにぶつからない。
 * いっしょに書くのは、ルート（routes/site.php）と、ナビ・カードの名前とアイコン（resources/js/site/apps.ts）。
 */
final class Apps
{
    /**
     * アプリの物を SNS に出す口。kind は site- で始め、16 字まで（例: site-lend）
     *
     * @var list<class-string<KitSource>>
     */
    public const KIT_SOURCES = [SeatKitSource::class];

    /**
     * 足した表の、時刻の列（例: 'site_lend_items' => ['created_at', 'updated_at']）
     *
     * @var array<string, list<string>>
     */
    public const INSTANT_COLUMNS = [
        'site_seat_rooms' => ['created_at', 'updated_at'],
        'site_seats' => ['created_at', 'updated_at'],
        'site_seat_hints' => ['created_at', 'updated_at'],
    ];
}
