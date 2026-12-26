<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 管理人へのお願い（manager-ask、設定 PRIV8_MANAGER_ASK）。何を変えると見せ、だれの OK で変え、元に戻したか。
 * changes は変えるもの（変えたあとは、変える前の値も持つ）。メッセージは消されることがあるので外部キーにしない
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_manager_asks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('manager_id')->index()->constrained('members')->cascadeOnDelete();
            $table->foreignId('requester_id')->index()->constrained('members')->cascadeOnDelete();
            $table->unsignedBigInteger('request_message_id')->nullable();
            $table->unsignedBigInteger('proposal_message_id')->nullable()->index();
            $table->unsignedBigInteger('result_message_id')->nullable()->index();
            $table->string('status', 20);
            $table->foreignId('decided_by')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->json('changes');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_manager_asks');
    }
};
