<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Discord でのログイン（App\Features\Priv8DiscordLogin）。Discord のアカウントとメンバーを1対1で結ぶ。
 * メンバーを消すと結びつきも消える。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_discord_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained('members')->cascadeOnDelete();
            $table->string('discord_user_id', 32)->unique();
            $table->string('discord_username', 100)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_discord_accounts');
    }
};
