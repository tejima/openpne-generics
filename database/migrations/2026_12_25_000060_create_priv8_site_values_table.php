<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: 管理人が変えられる、サイトの小さな値（manager-image・manager-apps、App\Features\Priv8Site\SiteValues）。
 * ログインページの画像、アプリの出し入れなど。行が無ければ、もとのまま
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_site_values', function (Blueprint $table) {
            $table->string('name', 60)->primary();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_site_values');
    }
};
