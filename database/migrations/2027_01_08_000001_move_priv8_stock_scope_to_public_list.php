<?php

use App\Features\Priv8Stock\StockPublicList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * priv8: Stock の公開を、ページごとの scope から「公開ページの一覧」に移す（stock-public-list、2026-12-27）。
 * 公開していたページがあれば、一覧のページを作って載せる。scope は読まなくなるので members にそろえる
 * （コードだけ前の版に戻したときに、一覧から外したページがまた公開にならないように）。
 */
return new class extends Migration
{
    public function up(): void
    {
        $titles = DB::table('priv8_wiki_pages')->where('scope', 'public')->where('title', '!=', StockPublicList::TITLE)->orderBy('title')->pluck('title')->all();
        // 同じ名前のページを先に書いていたときは触らない。載っていないページは非公開になる
        if ($titles !== [] && ! DB::table('priv8_wiki_pages')->where('title', StockPublicList::TITLE)->exists()) {
            $content = "ここに載っているページだけが、ログインしていない人にも読めます。行を消すと非公開に戻ります。\n\n公開になるのは、箇条書きの行の先頭にあるページだけです（説明の文の中のリンクは数えません）。\n\n"
                .implode("\n", array_map(fn (string $t): string => '* [['.(preg_match('/^(?:カテゴリ|ファイル):/u', $t) === 1 ? ':' : '').$t.']]', $titles));
            $now = now()->utc();
            $page = DB::table('priv8_wiki_pages')->insertGetId(['title' => StockPublicList::TITLE, 'scope' => 'members', 'content' => $content, 'created_at' => $now, 'updated_at' => $now]);
            $revision = DB::table('priv8_wiki_revisions')->insertGetId(['page_id' => $page, 'content' => $content, 'summary' => '公開していたページを載せた', 'size' => strlen($content), 'created_at' => $now]);
            DB::table('priv8_wiki_pages')->where('id', $page)->update(['latest_revision_id' => $revision]);
        }
        DB::table('priv8_wiki_pages')->where('scope', 'public')->update(['scope' => 'members']);
    }

    public function down(): void {}
};
