<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Wiki の画像（[[ファイル:名前.jpg]]）。MediaWiki と同じく、ファイルはファイル名で引く。中身は上流の files
 * （FileUploader が保存）に置き、ここはファイル名と files の行を結ぶだけ。説明は Wiki のページ「ファイル:名前」に書く。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_wiki_files', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255)->unique();
            $table->integer('file_id'); // files.id が INT なので、foreignId（BIGINT）では MySQL・MariaDB で外部キーを張れない
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->index('file_id');
            $table->index('uploaded_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_wiki_files');
    }
};
