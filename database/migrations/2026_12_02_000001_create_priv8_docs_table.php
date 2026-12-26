<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: ドキュメント共有（App\Features\Priv8Docs）のページ。閲覧と編集を分けないので、
 * 見えるページはそのまま書き換えられる。公開範囲は木の根（root_id が null の行）だけが持ち、
 * 子ページは根に従う。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_docs', function (Blueprint $table) {
            $table->id();
            // 根のページは null。子ページは自分の木の根を指す（公開範囲を一度で引くため）
            $table->foreignId('root_id')->nullable()->constrained('priv8_docs')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('priv8_docs')->cascadeOnDelete();
            // 作った人が退会しても、グループやメンバー全員で書いてきた木は残す（自分だけのページは
            // だれにも見えなくなる）
            $table->foreignId('owner_id')->nullable()->constrained('members')->nullOnDelete();
            // private（作った人だけ）／group（そのグループのメンバー）／members（ログインしたメンバー全員）
            $table->string('scope', 16)->default('private');
            $table->foreignId('group_id')->nullable()->constrained('groups')->nullOnDelete();
            $table->string('title', 200)->default('');
            $table->string('icon', 16)->nullable();
            // Tiptap（ProseMirror）の JSON。表示もエディタが行い、HTML としては保存しない
            $table->longText('content')->nullable();
            // 自動保存の衝突の検出に使う。保存のたびに 1 つ進む
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('last_edited_by')->nullable()->constrained('members')->nullOnDelete();
            $table->dateTime('last_edited_at')->nullable();
            $table->timestamps();

            // 外部キーの列はどれも、その列で始まる索引を持つ（ForeignKeyIndexCoverageTest）
            $table->index(['root_id', 'parent_id', 'position']);
            $table->index(['parent_id', 'position']);
            $table->index('owner_id');
            $table->index(['group_id', 'scope']);
            $table->index('last_edited_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_docs');
    }
};
