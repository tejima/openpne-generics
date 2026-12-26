<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: /flow のチャンネル（グループ）の並びとカテゴリー（App\Features\Priv8Flow\FlowLayout）。
 * Discord と同じく全員共通で、管理者が決める。どこにも置いていないグループは行を持たない。
 * 上流のグループのカテゴリー（group_categories）はグループを作るときの分類なので流用しない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_flow_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('priv8_flow_channels', function (Blueprint $table) {
            $table->foreignId('group_id')->primary()->constrained('groups')->cascadeOnDelete();
            // カテゴリーを消したら、そのチャンネルはカテゴリーの外（null）に出る
            $table->foreignId('category_id')->nullable()->constrained('priv8_flow_categories')->nullOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            // 外部キーの列はどれも、その列で始まる索引を持つ（ForeignKeyIndexCoverageTest）
            $table->index(['category_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_flow_channels');
        Schema::dropIfExists('priv8_flow_categories');
    }
};
