<?php

use App\Features\Priv8Kit\KitRefs;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: SNS の書き込みと、本文にリンクのあるジェネリックアプリの物の結び付き（App\Features\Priv8Kit\KitRefs、kit-fusion）。
 * 物の画面に「これに触れている会話」を出すための控えで、書いた・直した・消したときに作り直す。いまある書き込みの分もここで作る。
 * どちらも種類がいくつもあるので外部キーは張らず、読むときに今あるもの・読めるものだけに絞る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_kit_refs', function (Blueprint $table) {
            $table->id();
            // diary・topic・event・timeline・talk（App\LinkCard\InternalCardTarget）
            $table->string('source_kind', 16);
            $table->unsignedBigInteger('source_id');
            // form・map・wiki・ticket・doc（App\Features\Priv8Kit\KitSource::kind）
            $table->string('target_kind', 16);
            $table->unsignedBigInteger('target_id');
            // 書き込みの日時（新しい順に並べるため）
            $table->dateTime('written_at');

            // 同じ組が2つ入っても、読むときに一つにまとめる（KitRefs::to）
            $table->index(['source_kind', 'source_id'], 'priv8_kit_refs_source_index');
            $table->index(['target_kind', 'target_id', 'written_at'], 'priv8_kit_refs_target_index');
        });

        KitRefs::syncAll();
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_kit_refs');
    }
};
