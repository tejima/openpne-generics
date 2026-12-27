<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 隠した部屋（App\Features\Priv8SecretRoom\SecretRooms、secret-room）。ここに載ったグループは、入っている人以外には無いものとして扱う。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_secret_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_secret_rooms');
    }
};
