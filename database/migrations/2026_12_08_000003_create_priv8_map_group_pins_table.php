<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: マップの上のグループのピン（App\Features\Priv8Maps、2026-12-08）。どのマップにもすべての
 * グループが出て、行のあるグループは地図の上、行の無いグループは「未配置のグループ」の枠に入る。
 * 位置はマップごと（年ごとの会場で、同じキャンプを別の場所に置ける）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_map_group_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->foreignId('placed_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->unique(['map_id', 'group_id']);
            $table->index('group_id');
            $table->index('placed_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_map_group_pins');
    }
};
