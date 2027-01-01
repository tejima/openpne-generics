<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* アンケート: 電話などで聞いた人の分を、作った人が代わりに入れたときの、その人の名前（章 day5）。member_id は空 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('priv8_form_responses', 'proxy_name')) {
            Schema::table('priv8_form_responses', function (Blueprint $table) {
                $table->string('proxy_name', 50)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('priv8_form_responses', function (Blueprint $table) {
            $table->dropColumn('proxy_name');
        });
    }
};
