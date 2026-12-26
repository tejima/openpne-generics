<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 仕組みが作るページ（グループの議事録）の目印。同じ日のページを二重に作らないために、
 * 「minutes:{group}」（議事録の木の根）・「minutes:{group}:{日付}」（その日のページ）を入れる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_docs', function (Blueprint $table) {
            $table->string('system_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_docs', function (Blueprint $table) {
            $table->dropUnique(['system_key']);
            $table->dropColumn('system_key');
        });
    }
};
