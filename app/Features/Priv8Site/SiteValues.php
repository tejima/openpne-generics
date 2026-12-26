<?php

namespace App\Features\Priv8Site;

use Illuminate\Support\Facades\DB;

/** priv8: サイトの小さな値の読み書き（表 priv8_site_values）。1 回のリクエストで 1 度だけ読む（scoped） */
final class SiteValues
{
    /** @var array<string, mixed>|null */
    private ?array $all = null;

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->all ??= DB::table('priv8_site_values')->pluck('value', 'name')->map(fn ($v) => json_decode((string) $v, true))->all();
    }

    public function get(string $name): mixed
    {
        return $this->all()[$name] ?? null;
    }

    /** null なら行を消す（もとのまま） */
    public function set(string $name, mixed $value): void
    {
        if ($value === null) {
            DB::table('priv8_site_values')->where('name', $name)->delete();
        } else {
            DB::table('priv8_site_values')->updateOrInsert(['name' => $name], ['value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->all = null;
    }
}
