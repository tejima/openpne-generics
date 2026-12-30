<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* priv8: 見取り図（App\Features\Priv8Blueprint、/blueprint）: 紹介文から AI が描いた SNS の形の案と、建てた結果 */
return new class extends Migration
{
    public function up(): void
    {
        // 途中で止まった更新を、もう一度流せるようにする
        if (! Schema::hasTable('priv8_blueprints')) {
            Schema::create('priv8_blueprints', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->index()->constrained('members')->cascadeOnDelete();
                $table->string('title', 200);
                $table->text('source');
                $table->mediumText('items');
                $table->text('missing');
                $table->dateTime('built_at')->nullable();
                $table->datetimes();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_blueprints');
    }
};
