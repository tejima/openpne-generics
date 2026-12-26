<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * priv8: グループの表示の属性（App\Features\Priv8GroupFlags、2026-12-19）。行が無ければ既定値
 * （一覧に出す・トップに出さない・プロフィールの一覧に出す・バッジにしない）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_group_flags', function (Blueprint $table) {
            $table->foreignId('group_id')->primary()->constrained('groups')->cascadeOnDelete();
            // SNS 上のグループの一覧（検索・トップ）に出さない
            $table->boolean('unlisted')->default(false);
            // SNS のトップに出す（自動ではなく、選んだものだけ）
            $table->boolean('on_top')->default(false);
            // メンバーのプロフィールのグループの一覧に出す
            $table->boolean('on_profile')->default(true);
            // メンバーのプロフィールに、グループの絵文字をバッジとして出す
            $table->boolean('as_badge')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_group_flags');
    }
};
