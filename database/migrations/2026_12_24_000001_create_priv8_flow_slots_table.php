<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Flow の時間の枠（App\Features\Priv8Flow\FlowSlots、flow-time-slots-proto、試作）。
 * グループごとの予定。recurrence が daily・weekly なら starts_at・ends_at から1日・1週ずつ繰り返す（none は1回だけ）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('title', 80);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('recurrence', 8)->default('none');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_slots');
    }
};
