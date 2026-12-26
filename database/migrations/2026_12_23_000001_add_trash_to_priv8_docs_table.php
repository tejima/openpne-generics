<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Stock のゴミ箱（priv8-stock-trash）。消したページは30日ここに置き、戻すか完全に消す。
 * deleted_at は Laravel の論理削除（SoftDeletes）。trashed_root_id は、いっしょに消えたページの組（消すと決めたページの id）。
 * 子ページごと消したときは、子にも同じ trashed_root_id を入れ、戻すときは組ごと戻す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_docs', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->index();
            $table->unsignedBigInteger('trashed_root_id')->nullable()->index();
            $table->foreignId('deleted_by')->nullable()->index()->constrained('members')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_docs', function (Blueprint $table) {
            $table->dropForeign(['deleted_by']);
            $table->dropIndex(['deleted_by']);
            $table->dropIndex(['trashed_root_id']);
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['deleted_at', 'trashed_root_id', 'deleted_by']);
        });
    }
};
