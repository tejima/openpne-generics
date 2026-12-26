<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * priv8: Wiki のウォッチリスト（App\Features\Priv8Wiki\WikiWatches、priv8-wiki-features の (2)）。
 * MediaWiki と同じく題で持つ（まだ無いページもウォッチできる）。ページとノートは組なので、ノートの題ではなくページの題で持つ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('priv8_wiki_watches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('title', 255);
            $table->timestamp('created_at')->nullable();

            $table->unique(['member_id', 'title']);
            $table->index('title');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('priv8_wiki_watches');
    }
};
