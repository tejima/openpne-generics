<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Wiki（App\Features\Priv8Wiki、/wiki、2026-12-12）。MediaWiki に寄せた、SNS 全体で1つの Wiki。
 * ページは題（MediaWiki と同じく空白と _ を同じに扱い、空白で持つ）で引き、本文はウィキテキスト。
 * 版（revisions）は保存のたびに1行で、ページは最新の版の本文を写して持つ（検索と表示のため）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_wiki_pages', function (Blueprint $table) {
            $table->id();
            $table->string('title', 255)->unique();
            // public（ログインしていない人も読める）・members（SNS の参加者だけ）
            $table->string('scope', 16)->default('members');
            $table->longText('content');
            $table->unsignedBigInteger('latest_revision_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();

            $table->index('created_by');
        });

        Schema::create('priv8_wiki_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('page_id')->constrained('priv8_wiki_pages')->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->longText('content');
            $table->string('summary', 500)->default('');
            $table->unsignedInteger('size')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['page_id', 'id']);
            $table->index('created_at');
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_wiki_revisions');
        Schema::dropIfExists('priv8_wiki_pages');
    }
};
