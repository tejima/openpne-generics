<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * priv8: グループの以前の名前（App\Support\GroupTags）。書き込みの中の「#以前の名前」も、そのグループへのリンクにして
 * 今の名前で出す（2026-12-18: グループ名を変えたら、投稿済みの文章のハッシュタグも連動させる）。本文は書き換えない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_group_former_names', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->string('name', 255);
            $table->timestamp('created_at')->nullable();

            $table->unique(['group_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_group_former_names');
    }
};
