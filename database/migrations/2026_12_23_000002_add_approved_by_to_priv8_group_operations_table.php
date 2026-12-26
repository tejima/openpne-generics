<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: オーナー以外のメンバーの頼みは、オーナーの OK を待ってから行う（App\Features\Priv8AiManager、2026-12-23）。
 * そのとき OK を出した人を残す（requested_by は頼んだ人のまま）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_group_operations', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->after('requested_by')->constrained('members')->nullOnDelete();
            $table->index('approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('priv8_group_operations', function (Blueprint $table) {
            // MySQL は外部キーが使う索引を、SQLite は索引の残った列を消せないので、外部キー、索引、列の順に消す
            $table->dropForeign(['approved_by']);
            $table->dropIndex(['approved_by']);
            $table->dropColumn('approved_by');
        });
    }
};
