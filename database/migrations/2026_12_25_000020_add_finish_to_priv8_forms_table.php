<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: アンケートの「送ったあとに出す文」と「先着の人数」（form-after-submit、設定 PRIV8_FORM_FINISH）。
 * 定員に達したかは列に持たず、回答の数から毎回決める（回答を消す・人数を増やすと、また受け付ける）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->text('thanks')->nullable();
            $table->unsignedInteger('response_limit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->dropColumn(['thanks', 'response_limit']);
        });
    }
};
