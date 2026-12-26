<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: アンケートの通知（App\Features\Priv8Forms\FormNotices、form-sns-notify）を一度ずつにするための印。
 * published_notified_at: 公開を知らせた時（一度だけ）。reminded_at: 締め切り前の催促を送った時（一度だけ）。
 * responses_notified_at: 作った人に回答のまとめを送った時（これより後の回答を次のまとめで数える）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->timestamp('published_notified_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('responses_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->dropColumn(['published_notified_at', 'reminded_at', 'responses_notified_at']);
        });
    }
};
