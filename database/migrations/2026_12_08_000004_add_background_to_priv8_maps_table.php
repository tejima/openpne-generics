<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: マップの背景を、OpenStreetMap か一枚の大きな画像（会場図・組織図など）から選ぶ（2026-12-08）。
 * 画像は上流のファイル（持ち主の種類 priv8MapBackground、id はマップ）に持ち、ここには選んだ背景だけを置く。
 * 画像の上の位置は、長い辺を 100 にした座標（左上が原点、[x, -y]）で、オブジェクトと同じ GeoJSON の形に入れる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_maps', function (Blueprint $table) {
            // osm／image
            $table->string('background', 16)->default('osm')->after('zoom');
        });
    }

    public function down(): void
    {
        Schema::table('priv8_maps', function (Blueprint $table) {
            $table->dropColumn('background');
        });
    }
};
