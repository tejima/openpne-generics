<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 時間の枠の「その回だけ」の変更（flow-slot-event-controls）。早始まり・早切り上げ。
 * occurrence_start は予定どおりの開始（どの回かの目印）、starts_at・ends_at はその回の実際の時刻。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_slot_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('slot_id')->constrained('priv8_flow_slots')->cascadeOnDelete();
            $table->dateTime('occurrence_start');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->timestamps();
            $table->unique(['slot_id', 'occurrence_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_slot_overrides');
    }
};
