<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Flow のプライベートチャンネル（App\Features\Priv8PrivateChannel\PrivateChannels、flow-private-channel）。
 * priv8_private_channels: 誰のチャンネルがどのグループか（1人に1つ）。ここに載ったグループは、メンバー以外には無いものとして扱う。
 * priv8_private_channel_receipts: 通知の控えとして置いた書き込み。source_key は同じ相手先の控えを続けて積まないための印。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_private_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained('members')->cascadeOnDelete();
            $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
            $table->timestamps();
        });
        Schema::create('priv8_private_channel_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_message_id')->unique()->constrained('group_messages')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('label', 500);
            $table->string('url', 500)->nullable();
            $table->string('source_key', 64)->nullable();
            $table->timestamps();
            $table->index(['member_id', 'source_key', 'created_at'], 'priv8_private_receipts_source_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_private_channel_receipts');
        Schema::dropIfExists('priv8_private_channels');
    }
};
