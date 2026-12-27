<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* priv8: 回覧板（App\Features\Priv8Circulars、/circulars）: 回した知らせと、だれに回して、だれが「見ました」を押したか */
return new class extends Migration
{
    public function up(): void
    {
        // 途中で止まった更新を、もう一度流せるようにする
        if (! Schema::hasTable('priv8_circulars')) {
            Schema::create('priv8_circulars', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->nullable()->index()->constrained('members')->nullOnDelete();
                // null はメンバー全員。グループが消えたら、全員に見せずに一緒に消す
                $table->foreignId('group_id')->nullable()->index()->constrained('groups')->cascadeOnDelete();
                $table->string('title', 200);
                $table->text('body');
                $table->dateTime('reminded_at')->nullable();
                $table->datetimes();
            });
        }
        if (! Schema::hasTable('priv8_circular_recipients')) {
            Schema::create('priv8_circular_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('circular_id')->constrained('priv8_circulars')->cascadeOnDelete();
                $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
                $table->dateTime('seen_at')->nullable();
                $table->unique(['circular_id', 'member_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_circular_recipients');
        Schema::dropIfExists('priv8_circulars');
    }
};
