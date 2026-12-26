<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 当番（flow-shifts）。役目・枠への役目と人数・申し込み・催促の印、と最小形の監査ログ。
 * 新しい箱は作らず、時間の枠（priv8_flow_slots）に役目と人数を足す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_rotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->string('title', 80);
            $table->text('description')->nullable();
            // build（設営）・event（本番）・strike（撤収）・null（なし）
            $table->string('phase', 16)->nullable();
            $table->boolean('needs_approval')->default(false);
            $table->foreignId('steward_member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            // 足りない順に並べるときの重み（1・3・6）
            $table->unsignedTinyInteger('weight')->default(1);
            $table->timestamps();
            $table->index(['group_id', 'id']);
        });

        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->foreignId('rota_id')->nullable()->index()->constrained('priv8_flow_rotas')->nullOnDelete();
            $table->unsignedSmallInteger('min_people')->nullable();
            $table->unsignedSmallInteger('max_people')->nullable();
        });

        Schema::create('priv8_flow_shift_signups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('slot_id')->constrained('priv8_flow_slots')->cascadeOnDelete();
            // その回の予定どおりの開始（早始まりでも変わらない回の目印）
            $table->dateTime('occurrence_start');
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            // pending・confirmed・declined・no_show・refused
            $table->string('status', 16);
            $table->foreignId('assigned_by')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->timestamps();
            $table->unique(['slot_id', 'occurrence_start', 'member_id'], 'priv8_flow_shift_signups_once'); // 既定の名前は、MySQL の上限の 64 文字を超える
            $table->index(['member_id', 'status']);
        });

        Schema::create('priv8_flow_shift_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('slot_id')->constrained('priv8_flow_slots')->cascadeOnDelete();
            $table->dateTime('occurrence_start');
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            // confirmed（明日の当番）・short（足りない）
            $table->string('kind', 16);
            $table->timestamp('created_at')->nullable();
            $table->unique(['slot_id', 'occurrence_start', 'member_id', 'kind'], 'priv8_flow_shift_reminders_once');
        });

        Schema::create('priv8_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('action', 40);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->foreignId('target_member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_audit_logs');
        Schema::dropIfExists('priv8_flow_shift_reminders');
        Schema::dropIfExists('priv8_flow_shift_signups');
        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->dropForeign(['rota_id']);
            $table->dropIndex(['rota_id']);
            $table->dropColumn(['rota_id', 'min_people', 'max_people']);
        });
        Schema::dropIfExists('priv8_flow_rotas');
    }
};
