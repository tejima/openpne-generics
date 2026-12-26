<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* priv8: 「家」に同居している AI（ai-house、App\Features\Priv8House\House）。行がある AI アカウントは、MCP でも家の外に出られない */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_house_members', function (Blueprint $table) {
            $table->foreignId('member_id')->primary()->constrained('members')->cascadeOnDelete();
            $table->string('key', 40)->unique();
            $table->string('engine', 80);
            // 書いたことの行き先（会社の名前など）と、学習に使われるか（yes・no・unknown）
            $table->string('sends_to', 80);
            $table->string('trains', 10);
            // 自分のアプリから入る AI（ChatGPT など）の入口の、合言葉の SHA-256
            $table->string('door_hash', 64)->nullable()->unique();
            $table->string('room', 20)->default('bedroom');
            $table->string('doing', 120)->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_house_members');
    }
};
