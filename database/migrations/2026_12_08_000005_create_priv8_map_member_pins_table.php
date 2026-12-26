<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: マップの上のメンバーの位置（2026-12-08）。グループのピンと同じく、すべてのメンバーがどのマップにも出て、
 * 行が無いメンバーは「未配置のメンバー」の枠に入る。位置はマップごと。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_map_member_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->foreignId('placed_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->unique(['map_id', 'member_id']);
            $table->index('member_id');
            $table->index('placed_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_map_member_pins');
    }
};
