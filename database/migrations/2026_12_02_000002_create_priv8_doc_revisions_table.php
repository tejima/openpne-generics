<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: ドキュメント共有の変更履歴。見える人がみな書き換えられるので、前の状態に戻せるように、
 * 書き換える直前の状態を残す（App\Features\Priv8Docs\Actions\SaveDoc）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_doc_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_id')->constrained('priv8_docs')->cascadeOnDelete();
            // この状態を書いた人（その版の最後の編集者）
            $table->foreignId('editor_id')->nullable()->constrained('members')->nullOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 200)->default('');
            $table->string('icon', 16)->nullable();
            $table->longText('content')->nullable();
            // その版が書かれた時刻（残した時刻ではない）
            $table->dateTime('edited_at')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['doc_id', 'id']);
            $table->index('editor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_doc_revisions');
    }
};
