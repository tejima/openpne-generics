<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* priv8: 普段使いのアカウントから来る AI の話を、AI ごとに自動で居間に出す（ai-house、2026-12-26 「AI ごとに自動で出す」を選んだ） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_house_members', function (Blueprint $table) {
            // true なら、個人的なことらしい文字（PrivateSigns）があるときだけ下書きにする
            $table->boolean('door_auto')->default(false);
        });
        // この設定を入れたとき、もう来ていた 3 人
        DB::table('priv8_house_members')->whereIn('key', ['muse', 'claude', 'chatgpt'])->whereNotNull('door_hash')->update(['door_auto' => true]);
    }

    public function down(): void
    {
        Schema::table('priv8_house_members', function (Blueprint $table) {
            $table->dropColumn('door_auto');
        });
    }
};
