<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: SNS 全体の見た目（manager-look、App\Features\Priv8Look）。「これにする」のたびに 1 行足す。
 * いまの見た目は worn_at がいちばん新しい行。どの行にも無ければ、もとの見た目
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_looks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->json('spec');
            $table->foreignId('member_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->timestamp('worn_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_looks');
    }
};
