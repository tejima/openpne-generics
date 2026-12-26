<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: サーバーの中の管理人（AI 管理人）がコマンドで行ったグループの操作の記録（App\Features\Priv8AiManager、
 * 2026-12-23）。誰の頼みで（requested_by）、誰が（actor: ai-manager・cli など）、どこで受けた頼みを（via）、
 * いつ・何をして・どうなったか（outcome: done・unchanged・refused、detail に前と後）を残す。断ったものも残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_group_operations', function (Blueprint $table) {
            $table->id();
            $table->string('operation', 20);
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->string('group_name');
            $table->foreignId('target_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('members')->nullOnDelete();
            $table->string('actor', 40);
            $table->string('via')->nullable();
            $table->string('outcome', 12);
            $table->text('message');
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['group_id', 'id']);
            $table->index('target_member_id');
            $table->index('requested_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_group_operations');
    }
};
