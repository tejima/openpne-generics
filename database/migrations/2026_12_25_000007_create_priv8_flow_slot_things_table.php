<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: イベント（時間の枠の1回）にまとめた物（App\Features\Priv8Flow\SlotThings、flow-event-things）。
 * 回は、残した巻（priv8_flow_slot_volumes）と同じく slot_id と scheduled_at（予定どおりの開始）で指す。枠を消しても残した巻には残すので、
 * slot_id に外部キーは付けない。物は種類がいくつもあるので外部キーを張らず、読むときに今あるもの・見られるものだけに絞る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_slot_things', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->unsignedBigInteger('slot_id');
            $table->dateTime('scheduled_at');
            // form・map・wiki・ticket・doc（App\Features\Priv8Kit\KitSource::kind）
            $table->string('kind', 16);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();
            $table->unique(['slot_id', 'scheduled_at', 'kind', 'target_id'], 'priv8_flow_slot_things_unique');
            $table->index('group_id');
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_slot_things');
    }
};
