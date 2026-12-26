<?php

use App\Features\Priv8Maps\MapDiaryLinks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 日記とマップの場所の結び付き（map-sns-diary-photos、2026-12-09）。日記の本文にマップの場所のリンク
 * （/map/{id}?f=… ・?pin=group:3）があれば、その日記はその場所の「ここでの日記」になり、写真はマップの「みんなの写真」に出る。
 * 日記を書いた・直した・消したときに作り直す（MapDiaryLinks）。いまある日記の分もここで作る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_map_diary_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('diary_id')->constrained('diaries')->cascadeOnDelete();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            // feature・group・member
            $table->string('target_kind', 16);
            $table->unsignedBigInteger('target_id');

            // 同じ日記の同じ場所は、読むときに一つにまとめる（MapDiaryLinks::parse）ので、一意の索引は置かない
            $table->index(['map_id', 'target_kind', 'target_id']);
            $table->index('diary_id');
            $table->index('map_id');
        });

        MapDiaryLinks::syncAll();
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_map_diary_links');
    }
};
