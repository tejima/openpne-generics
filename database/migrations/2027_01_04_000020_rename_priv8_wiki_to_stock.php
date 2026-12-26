<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * priv8: Wiki を Stock と呼び変える（2026-12-26）。控えに残っている種類の印だけを直す。ページ・版・画像・ウォッチの表は
 * 名前（priv8_wiki_*）も中身もそのまま。前の版に戻しても、そのまま読める。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('wiki', 'stock');
    }

    public function down(): void
    {
        $this->rename('stock', 'wiki');
    }

    private function rename(string $from, string $to): void
    {
        DB::table('priv8_kit_refs')->where('target_kind', $from)->update(['target_kind' => $to]);
        DB::table('priv8_flow_slot_things')->where('kind', $from)->update(['kind' => $to]);
        DB::table('priv8_site_values')->where('name', "app.{$from}")->update(['name' => "app.{$to}"]);
    }
};
