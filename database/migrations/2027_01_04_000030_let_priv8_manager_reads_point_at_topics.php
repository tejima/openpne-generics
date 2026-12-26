<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 管理人室のトピックとコメントに書かれた頼みも、順番待ちに入れる（manager-local、App\Features\Priv8Manager\Welcome\ManagerTopic）。
 * トピックへの頼みは topic_id（コメントなら topic_comment_id も）を持ち、message_id は空。消されることがあるので、どれも外部キーにしない
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_manager_reads', function (Blueprint $table) {
            $table->unsignedBigInteger('message_id')->nullable()->change();
            $table->unsignedBigInteger('topic_id')->nullable()->index();
            $table->unsignedBigInteger('topic_comment_id')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('priv8_manager_reads')->whereNull('message_id')->delete();
        Schema::table('priv8_manager_reads', function (Blueprint $table) {
            $table->dropIndex(['topic_id']);
            $table->dropColumn(['topic_id', 'topic_comment_id']);
            $table->unsignedBigInteger('message_id')->nullable(false)->change();
        });
    }
};
