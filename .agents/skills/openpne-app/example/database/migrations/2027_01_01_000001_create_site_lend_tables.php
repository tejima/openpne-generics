<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* かしかり（App\Site\Lend、/lend）: 貸せる物と、借りたい人 */
return new class extends Migration
{
    public function up(): void
    {
        // 途中で止まった更新を、もう一度流せるようにする
        if (! Schema::hasTable('site_lend_items')) {
            Schema::create('site_lend_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->index()->constrained('members')->cascadeOnDelete();
                // members・friends・group・private（App\Features\Priv8Kit\KitAudience）
                $table->string('audience', 16);
                $table->foreignId('group_id')->nullable()->index()->constrained('groups')->nullOnDelete();
                $table->string('title', 100);
                $table->text('description')->nullable();
                $table->foreignId('borrower_id')->nullable()->index()->constrained('members')->nullOnDelete();
                $table->dateTime('lent_at')->nullable();
                $table->datetimes();
            });
        }
        if (! Schema::hasTable('site_lend_requests')) {
            Schema::create('site_lend_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('item_id')->constrained('site_lend_items')->cascadeOnDelete();
                $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
                $table->datetimes();
                $table->unique(['item_id', 'member_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_lend_requests');
        Schema::dropIfExists('site_lend_items');
    }
};
