<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 終わった時間の枠の1回分（巻、flow-slot-archive、App\Features\Priv8Flow\SlotVolumes）。
 * 予定をあとで直しても消しても、開いた事実として残す。だから slot_id に外部キーは付けない。
 * scheduled_at は予定どおりの開始（どの回かの目印）、starts_at・ends_at は実際の時刻、art は終わったときの挿絵。
 * priv8_flow_slots.kept_until は、その枠をどこまで保存したか。ここまでに終わった回は、予定からは計算し直さない。
 * priv8_flow_slots.trial は「試し」で足した枠。残さない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_slot_volumes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->unsignedBigInteger('slot_id');
            $table->dateTime('scheduled_at');
            $table->string('title', 80);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('art', 255)->nullable();
            $table->timestamps();
            $table->unique(['slot_id', 'scheduled_at']);
            $table->index(['group_id', 'starts_at']);
        });
        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->dateTime('kept_until')->nullable();
            $table->boolean('trial')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->dropColumn(['kept_until', 'trial']);
        });
        Schema::dropIfExists('priv8_flow_slot_volumes');
    }
};
