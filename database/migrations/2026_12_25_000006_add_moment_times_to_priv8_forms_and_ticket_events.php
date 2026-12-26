<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 節目を会話に流す（App\Features\Priv8Kit\KitMoments、kit-moments）ための時刻。
 * priv8_forms.closed_at: 手で受け付けを終えた時（始め直したら空）。priv8_ticket_events.opened_at: 初めて販売中にした時。
 * これより前に終えた・始めたものは空のままで、節目に出ない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->dateTime('closed_at')->nullable();
        });
        Schema::table('priv8_ticket_events', function (Blueprint $table) {
            $table->dateTime('opened_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('priv8_forms', function (Blueprint $table) {
            $table->dropColumn('closed_at');
        });
        Schema::table('priv8_ticket_events', function (Blueprint $table) {
            $table->dropColumn('opened_at');
        });
    }
};
