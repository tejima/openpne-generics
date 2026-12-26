<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Flow の通知の設定「何も通知しない」（App\Features\Priv8Flow\FlowSilence、priv8-flow-notify-more）。
 * 上流のミュート（is_talk_muted）はメッセージごとの通知だけ止め、メンション・返信・リアクションは貫く。
 * ここに行があるチャンネルは、それも止める。行があるときは上流のミュートも入れておく。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_silenced', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['member_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_silenced');
    }
};
