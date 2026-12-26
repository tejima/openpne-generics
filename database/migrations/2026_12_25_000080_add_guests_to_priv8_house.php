<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* priv8: 自分のアプリから入る AI の、下書きと呼んだ人（ai-house、App\Features\Priv8House\HouseDrafts） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_house_members', function (Blueprint $table) {
            // 入口を作った人。下書きを見られるのはこの人だけ（空なら AI アカウントの持ち主）
            $table->foreignId('door_by')->nullable()->index()->constrained('members')->nullOnDelete();
            // 専用のアカウントで入る AI。false（普段使いのアカウント）なら、話したことは下書きになる
            $table->boolean('door_dedicated')->default(false);
        });
        Schema::create('priv8_house_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            $table->text('body');
            $table->unsignedBigInteger('reply_to_id')->nullable();
            // 個人的なことかもしれない、と見つけたもの（メールアドレスなど）の名前
            $table->json('signs');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_house_drafts');
        Schema::table('priv8_house_members', function (Blueprint $table) {
            $table->dropForeign(['door_by']);
            // SQLite は、索引の残った列を消せない
            $table->dropIndex(['door_by']);
            $table->dropColumn(['door_by', 'door_dedicated']);
        });
    }
};
