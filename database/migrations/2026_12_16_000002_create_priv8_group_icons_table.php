<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// priv8: グループのアイコンの絵文字（1文字）。App\Features\Priv8GroupIcon\GroupIcon
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_group_icons', function (Blueprint $table) {
            $table->foreignId('group_id')->primary()->constrained('groups')->cascadeOnDelete();
            $table->string('emoji', 32);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_group_icons');
    }
};
