<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 「終わりますか？」への答え（flow-slot-ask-end）。end（終えた）・extend（延長。手で終えるまで続く）・null（まだ答えていない）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_flow_slot_overrides', function (Blueprint $table) {
            $table->string('answer', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_flow_slot_overrides', function (Blueprint $table) {
            $table->dropColumn('answer');
        });
    }
};
