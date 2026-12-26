<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 地図の上の付箋と返信（map-sticky-notes、2026-12-09）。「ここに水場がほしい」を地図の好きな所に貼って話す。
 * マップを見られる人なら貼れて、返信でき、済んだら解決にする。オブジェクトや履歴とは別に持つ（話し合いなので）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_map_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('priv8_maps')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->text('body');
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->index('map_id');
            $table->index('member_id');
            $table->index('resolved_by');
        });

        Schema::create('priv8_map_note_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('note_id')->constrained('priv8_map_notes')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index('note_id');
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_map_note_replies');
        Schema::dropIfExists('priv8_map_notes');
    }
};
