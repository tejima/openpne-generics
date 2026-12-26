<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 管理人が自分では読めない頼みを、サーバーの外の Claude に読んでもらう順番待ち（manager-reader、App\Features\Priv8Manager\Reader）。
 * 本文は持たず、メッセージの番号だけ。メッセージは消されることがあるので外部キーにしない
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_manager_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('manager_id')->index()->constrained('members')->cascadeOnDelete();
            $table->foreignId('requester_id')->index()->constrained('members')->cascadeOnDelete();
            $table->unsignedBigInteger('message_id');
            $table->string('status', 20)->index();
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_manager_reads');
    }
};
