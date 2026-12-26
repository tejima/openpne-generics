<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: マップごとのピンの大きさ（2026-12-09）。
 * pin_mode は screen（画面で固定）か map（地図・画像に合わせて拡大・縮小）。null なら背景で決める（画像は map、地図は screen）。
 * pin_size は small／medium／large／xlarge。map のときは pin_zoom（基準の倍率）で pin_size の大きさになる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_maps', function (Blueprint $table) {
            $table->string('pin_mode', 16)->nullable()->after('background');
            $table->string('pin_size', 16)->default('medium')->after('pin_mode');
            $table->double('pin_zoom')->nullable()->after('pin_size');
        });
    }

    public function down(): void
    {
        Schema::table('priv8_maps', function (Blueprint $table) {
            $table->dropColumn(['pin_mode', 'pin_size', 'pin_zoom']);
        });
    }
};
