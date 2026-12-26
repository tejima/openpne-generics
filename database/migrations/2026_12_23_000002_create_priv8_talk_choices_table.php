<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: トークのメッセージに付ける選択肢のボタン（App\Features\Priv8Flow\TalkChoices、priv8-flow-choices）。
 * 1つのメッセージに1組。答えは1つで、決まったら閉じる。答えそのものは、選択肢を本文にした返信として投稿される。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_talk_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_message_id')->unique()->constrained('group_messages')->cascadeOnDelete();
            // 選択肢の文字（2〜5個）
            $table->json('options');
            // 押せる人。null はそのルームのメンバー（問いを出した人を除く）
            $table->json('allowed_member_ids')->nullable();
            // 上流のトークの画面でも選択肢が読めるように本文の末尾に足した文字。Flow はボタンで出すので、ここを本文から外す
            $table->text('body_suffix')->nullable();
            $table->unsignedTinyInteger('answer_index')->nullable();
            $table->foreignId('answered_by')->nullable()->index()->constrained('members')->nullOnDelete();
            // 答えとして投稿された返信（消されることがあるので外部キーにしない）
            $table->unsignedBigInteger('answer_message_id')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_talk_choices');
    }
};
