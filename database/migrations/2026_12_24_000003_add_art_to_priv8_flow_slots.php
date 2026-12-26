<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 時間の枠の挿絵（flow-slot-illustration、App\Features\Priv8Flow\SlotArt）。
 * art は「出どころ:名前」。bundled:meeting（同梱の絵）、upload:{ファイル}（上げた画像）、server:{ファイル}（挿絵のサーバーから受け取って保存したもの）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->string('art', 255)->nullable()->after('recurrence');
        });
    }

    public function down(): void
    {
        Schema::table('priv8_flow_slots', function (Blueprint $table) {
            $table->dropColumn('art');
        });
    }
};
