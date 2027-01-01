<?php

namespace App\Support;

/**
 * priv8: 一覧を出す前にまとめて読み、1 件ずつ使ったら外す行。リクエストが終われば消える（scoped。Priv8ServiceProvider）。
 * static に置くと、1 つのプロセスが何人もの分に答える動かし方（docs/internals/worker-mode.md）で、読み残しが次の人に古いまま出る。
 */
final class Priv8PreloadedRows
{
    /** @var array<string, array<int, object|null>> */
    private array $rows = [];

    public static function put(string $of, int $id, ?object $row): void
    {
        app(self::class)->rows[$of][$id] = $row;
    }

    /** @param  callable(): ?object  $read  前もって読んでいないとき */
    public static function take(string $of, int $id, callable $read): ?object
    {
        $kept = app(self::class);
        if (! array_key_exists($id, $kept->rows[$of] ?? [])) {
            return $read();
        }
        $row = $kept->rows[$of][$id];
        unset($kept->rows[$of][$id]);

        return $row;
    }
}
