<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* ランチランダマイザー（App\Site\Lunch、/lunch）: その日のくじと、だれがどの組になったか */
return new class extends Migration
{
    public function up(): void
    {
        // 途中で止まった更新を、もう一度流せるようにする
        if (! Schema::hasTable('site_lunch_days')) {
            Schema::create('site_lunch_days', function (Blueprint $table) {
                $table->id();
                $table->string('day', 10)->unique(); // サイトの暦の日付（2027-01-04）
                $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
                $table->foreignId('event_id')->nullable()->index()->constrained('group_events')->nullOnDelete();
                $table->dateTime('closes_at');
                $table->dateTime('drawn_at')->nullable();
                $table->datetimes();
            });
        }
        if (! Schema::hasTable('site_lunch_seats')) {
            Schema::create('site_lunch_seats', function (Blueprint $table) {
                $table->id();
                $table->foreignId('day_id')->constrained('site_lunch_days')->cascadeOnDelete();
                $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
                $table->unsignedTinyInteger('party');
                $table->dateTime('leaves_at');
                $table->unique(['day_id', 'member_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_lunch_seats');
        Schema::dropIfExists('site_lunch_days');
    }
};
