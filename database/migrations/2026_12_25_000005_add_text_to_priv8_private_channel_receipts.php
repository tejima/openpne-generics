<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* priv8: 通知の控えに DM の中身も載せる（App\Features\Priv8PrivateChannel\KeepReceipt、flow-private-channel）。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_private_channel_receipts', function (Blueprint $table) {
            $table->text('text')->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('priv8_private_channel_receipts', function (Blueprint $table) {
            $table->dropColumn('text');
        });
    }
};
