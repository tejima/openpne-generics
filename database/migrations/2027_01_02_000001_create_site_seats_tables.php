<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* 座席表（App\Site\Seats、/seats、章 day5）: 教室・席（卒業のときの名前）・「知ってるよ」の印 */
return new class extends Migration
{
    public function up(): void
    {
        // 途中で止まった更新を、もう一度流せるようにする
        if (! Schema::hasTable('site_seat_rooms')) {
            Schema::create('site_seat_rooms', function (Blueprint $table) {
                $table->id();
                // 座席表を見られるのは、このグループの人だけ。グループが無くなれば、座席表も消える
                $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
                $table->foreignId('owner_id')->index()->constrained('members')->cascadeOnDelete();
                $table->string('title', 100);
                $table->datetimes();
            });
        }
        if (! Schema::hasTable('site_seats')) {
            Schema::create('site_seats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('room_id')->constrained('site_seat_rooms')->cascadeOnDelete();
                $table->string('name', 50);
                $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
                $table->datetimes();
                // 1 人は 1 つの席だけ
                $table->unique(['room_id', 'member_id']);
            });
        }
        if (! Schema::hasTable('site_seat_hints')) {
            Schema::create('site_seat_hints', function (Blueprint $table) {
                $table->id();
                $table->foreignId('seat_id')->constrained('site_seats')->cascadeOnDelete();
                $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
                $table->datetimes();
                $table->unique(['seat_id', 'member_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_seat_hints');
        Schema::dropIfExists('site_seats');
        Schema::dropIfExists('site_seat_rooms');
    }
};
