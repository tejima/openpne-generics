<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapImages;
use Illuminate\Support\Facades\DB;

/** priv8: マップを消す。オブジェクト・レイヤー・履歴は外部キーで消え、写真は上流のファイルとして消す。 */
class DeleteMap
{
    public function __invoke(Map $map): void
    {
        DB::transaction(function () use ($map) {
            MapImages::purge($map->features()->pluck('id')->map(fn ($id) => (int) $id)->all());
            MapImages::purgeBackground($map);
            $map->delete();
        });
    }
}
