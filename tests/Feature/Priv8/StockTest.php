<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Stock\StockBlocks;
use App\Features\Priv8Stock\StockDiff;
use App\Features\Priv8Stock\StockFile;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockRefs;
use App\Features\Priv8Stock\StockRenderer;
use App\Features\Priv8Stock\StockTitle;
use App\Models\File;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Stock（App\Features\Priv8Stock、/stock）。 */
class StockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.stock' => true]);
    }

    private function save(Member $member, string $title, string $content, array $over = []): TestResponse
    {
        $page = StockPage::query()->where('title', StockTitle::normalize($title))->first();

        return $this->actingAs($member)->post(StockTitle::url($title), $over + [
            'content' => $content,
            'summary' => '',
            'baseRevisionId' => $page?->latest_revision_id,
        ]);
    }

    public function test_the_switch_off_answers_404_and_stock_goes_to_the_main_page(): void
    {
        $this->get('/stock')->assertRedirect(StockTitle::url('メインページ'));
        config(['priv8.stock' => false]);
        $this->get('/stock')->assertNotFound();
    }

    public function test_titles_are_normalized_like_mediawiki(): void
    {
        $this->assertSame('Foo bar', StockTitle::normalize('foo_bar'));
        $this->assertSame('テンプレート:Hello', StockTitle::normalize('Template: hello'));
        $this->assertSame('/stock/Foo_bar', StockTitle::url('Foo bar'));
        $this->assertFalse(StockTitle::isValid('a[b]'));
        $this->assertFalse(StockTitle::isValid(''));
    }

    public function test_a_member_creates_edits_and_sees_history_and_diff(): void
    {
        $member = Member::factory()->create();

        $this->save($member, '湖畔の会場', "== 行き方 ==\n電車で行く", ['summary' => '新規作成'])->assertRedirect('/stock/'.rawurlencode('湖畔の会場'));
        $page = StockPage::query()->where('title', '湖畔の会場')->firstOrFail();
        $this->assertSame(StockPage::SCOPE_MEMBERS, $page->scope);

        $this->save($member, '湖畔の会場', "== 行き方 ==\n車で行く", ['summary' => '車に直した']);
        $page->refresh();
        $this->assertSame(2, $page->revisions()->count());

        $this->actingAs($member)->get(StockTitle::url('湖畔の会場'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/page')
                ->where('page.title', '湖畔の会場')
                ->where('toc.0.text', '行き方')
                ->where('lastEdited.summary', '車に直した'));

        $this->actingAs($member)->get(StockTitle::url('湖畔の会場').'?action=history')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/history')
                ->has('revisions', 2)
                ->where('revisions.0.summary', '車に直した')
                ->where('revisions.0.isLatest', true)
                ->where('revisions.1.isFirst', true));

        $first = $page->revisions()->orderBy('id')->value('id');
        $this->actingAs($member)->get(StockTitle::url('湖畔の会場').'?diff=cur&oldid='.$first)->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/diff')
                ->where('old.id', $first)
                ->where('new.isLatest', true)
                ->where('rows.2.type', 'change')
                ->where('rows.2.left', '<del>電</del>車で行く')
                ->where('rows.2.right', '車で行く'));
    }

    public function test_saving_the_same_text_makes_no_revision_and_a_stale_base_is_a_conflict(): void
    {
        $a = Member::factory()->create();
        $b = Member::factory()->create();
        $this->save($a, 'ページ', '一');
        $page = StockPage::query()->where('title', 'ページ')->firstOrFail();
        $base = $page->latest_revision_id;

        $this->save($a, 'ページ', '一');
        $this->assertSame(1, $page->revisions()->count());

        $this->save($b, 'ページ', '二');
        $this->actingAs($a)->post(StockTitle::url('ページ'), ['content' => '三', 'baseRevisionId' => $base])
            ->assertSessionHasErrors('conflict');
        $this->assertSame('二', $page->refresh()->content);
    }

    public function test_reverting_opens_the_editor_with_the_old_revision(): void
    {
        $member = Member::factory()->create();
        $this->save($member, 'ページ', '古い');
        $this->save($member, 'ページ', '新しい');
        $old = StockPage::query()->where('title', 'ページ')->firstOrFail()->revisions()->orderBy('id')->value('id');

        $this->actingAs($member)->get(StockTitle::url('ページ').'?action=edit&oldid='.$old)->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/edit')
                ->where('content', '古い')
                ->where('summary', '版 '.$old.' に戻す'));
    }

    public function test_guests_read_only_public_pages_and_cannot_edit(): void
    {
        $member = Member::factory()->create();
        $this->save($member, '公開', '外の人も読める', ['scope' => StockPage::SCOPE_PUBLIC]);
        $this->save($member, '内輪', '参加者だけ');
        $this->app['auth']->forgetGuards(); // ここからはログインしていない人

        $this->get(StockTitle::url('公開'))->assertOk();
        $this->get(StockTitle::url('内輪'))->assertForbidden()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/missing')->where('reason', 'login'));
        $this->get(StockTitle::url('公開').'?action=edit')->assertRedirect(route('login'));
        $this->post(StockTitle::url('公開'), ['content' => '荒らし'])->assertRedirect(route('login'));

        // 検索にも参加者だけのページは出ない
        $this->get(StockTitle::url('特別:検索').'?search=読め&fulltext=1')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('results', 1)->where('results.0.title', '公開'));
    }

    public function test_a_missing_page_is_404_and_the_editor_opens_for_a_red_link(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member)->get(StockTitle::url('まだ無い'))->assertNotFound()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/missing')->where('reason', 'none'));
        $this->actingAs($member)->get(StockTitle::url('まだ無い').'?action=edit&redlink=1')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/edit')->where('page.exists', false)->where('redlink', true));
        $this->save($member, 'まだ無い', '   ')->assertSessionHasErrors('content');
    }

    public function test_search_goes_to_an_exact_title(): void
    {
        $member = Member::factory()->create();
        $this->save($member, '発電機', 'ホンダ');
        $this->actingAs($member)->get(StockTitle::url('特別:検索').'?search=発電機')->assertRedirect(StockTitle::url('発電機'));
        $this->actingAs($member)->get(StockTitle::url('特別:検索').'?search=ホン')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/search')->where('results.0.title', '発電機'));
    }

    public function test_rendering_red_links_templates_footnotes_and_sns_links(): void
    {
        $member = Member::factory()->create(['name' => '大家']);
        $group = Group::factory()->create(['name' => '設営']);
        StockPage::query()->create(['title' => 'ある', 'scope' => 'members', 'content' => 'x']);
        StockPage::query()->create(['title' => 'テンプレート:挨拶', 'scope' => 'members', 'content' => 'こんにちは、{{{1|名無し}}}さん']);

        $wt = "== 見出し ==\n[[ある]] [[ない]] {{挨拶|みんな}} [[利用者:{$member->id}|@昔の名前]] [[グループ:{$group->id}|#設営]]\n本文<ref>出典</ref>";
        $out = (new StockRenderer)->render('テスト', $wt, true);

        $this->assertStringContainsString('href="/stock/%E3%81%82%E3%82%8B"', $out['html']);
        $this->assertStringContainsString('class="new"', $out['html']);
        $this->assertStringContainsString('こんにちは、みんなさん', $out['html']);
        $this->assertStringContainsString('href="'.route('priv8.member.short', ['member' => $member->id], false).'"', $out['html']);
        $this->assertStringContainsString('@大家', $out['html']);
        $this->assertStringContainsString('href="/g'.$group->id.'"', $out['html']);
        $this->assertStringContainsString('id="cite_note-1"', $out['html']);
        $this->assertStringNotContainsString('data-parsoid', $out['html']);
        $this->assertSame([['level' => 2, 'id' => '見出し', 'text' => '見出し']], $out['toc']);

        // ログインしていない人には、参加者だけのテンプレートを展開しない
        $guest = (new StockRenderer)->render('テスト', '{{挨拶}}', false);
        $this->assertStringNotContainsString('こんにちは', $guest['html']);
    }

    public function test_refs_share_a_number_by_name(): void
    {
        $out = StockRefs::apply('a<ref name="x">一</ref> b<ref name="x" /> c<ref>二</ref>');
        $this->assertSame(2, substr_count($out, '<li id="cite_note-'));
        $this->assertStringContainsString('cite_ref-1-2', $out);
    }

    public function test_diff_marks_changed_lines_with_context(): void
    {
        $rows = StockDiff::rows("a\nb\nc\nd\ne\nf\ng", "a\nb\nc\nD\ne\nf\ng\nh");
        $types = array_column($rows, 'type');
        $this->assertSame('header', $types[0]);
        $this->assertContains('change', $types);
        $this->assertContains('add', $types);
        $this->assertNotContains('a', array_column($rows, 'left'));
    }

    public function test_redirects_categories_and_magic_words_like_mediawiki(): void
    {
        $member = Member::factory()->create();
        StockPage::query()->create(['title' => '古い名前', 'scope' => 'members', 'content' => '#REDIRECT [[新しい名前#行き方]]']);
        StockPage::query()->create(['title' => '新しい名前', 'scope' => 'members', 'content' => "{{PAGENAME}}/Handbook\n[[Category:会場]]\n[[カテゴリ:隠し]]"]);
        StockPage::query()->create(['title' => 'カテゴリ:隠し', 'scope' => 'members', 'content' => '__HIDDENCAT__']);

        $this->actingAs($member)->get(StockTitle::url('古い名前'))->assertRedirect(StockTitle::url('新しい名前').'#行き方');
        $this->actingAs($member)->get(StockTitle::url('古い名前').'?redirect=no')->assertOk();

        $out = (new StockRenderer)->render('新しい名前', StockPage::query()->where('title', '新しい名前')->value('content'), true);
        $this->assertStringContainsString('新しい名前/Handbook', $out['html']);
        $this->assertSame(['会場'], array_column($out['categories'], 'name'));
        $this->assertStringNotContainsString('HIDDENCAT', (new StockRenderer)->render('カテゴリ:隠し', '__HIDDENCAT__', true)['html']);

        // カテゴリのページが無くても、入っているページの一覧を出す
        $this->actingAs($member)->get(StockTitle::url('カテゴリ:会場'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/page')->where('categoryMembers.0.title', '新しい名前'));
    }

    public function test_dpl_lists_pages_and_wikipedia_links_go_out(): void
    {
        foreach (['2026 Meeting', '2025 Meeting', 'Access'] as $t) {
            StockPage::query()->create(['title' => $t, 'scope' => 'members', 'content' => 'x']);
        }
        $out = (new StockRenderer)->render('一覧', "<dpl>\nnamespace=0\ntitlematch = 2026%\n</dpl>\n[[Wikipedia:バーニングマン|BM]]", true);

        $this->assertStringContainsString('2026 Meeting', $out['html']);
        $this->assertStringNotContainsString('2025 Meeting', $out['html']);
        $this->assertStringContainsString('https://ja.wikipedia.org/wiki/', $out['html']);
    }

    public function test_images_render_from_stock_files(): void
    {
        $file = File::query()->create(['name' => str_repeat('a', 40), 'type' => 'image/png', 'original_filename' => 'Map.png', 'byte_size' => 100, 'width' => 800, 'height' => 400]);
        StockFile::query()->create(['name' => 'Map.png', 'file_id' => $file->id]);

        $out = (new StockRenderer)->render('地図', "[[File:Map.png|thumb|200px|会場の地図]]\n[[ファイル:無い.png]]", true);

        $this->assertStringContainsString('src="/stock-file/Map.png"', $out['html']);
        $this->assertStringContainsString('width="200"', $out['html']);
        $this->assertStringContainsString('mw-file-thumb', $out['html']);
        $this->assertStringContainsString('会場の地図', $out['html']);
        $this->assertStringContainsString('mw-file-missing', $out['html']);
    }

    public function test_japanese_image_options_work_like_mediawiki_ja(): void
    {
        $file = File::query()->create(['name' => str_repeat('b', 40), 'type' => 'image/png', 'original_filename' => 'Ticket.png', 'byte_size' => 100, 'width' => 800, 'height' => 400]);
        StockFile::query()->create(['name' => 'Ticket.png', 'file_id' => $file->id]);

        // 大きさを書かないサムネイルは 300px（取り込み元と同じ）、「サムネイル」は説明文ではなく枠の指定
        $plain = (new StockRenderer)->render('券', '[[ファイル:Ticket.png|サムネイル]]', true)['html'];
        $this->assertStringContainsString('mw-file-thumb', $plain);
        $this->assertStringContainsString('width="300"', $plain);
        $this->assertStringNotContainsString('alt="サムネイル"', $plain);

        $left = (new StockRenderer)->render('券', '[[ファイル:Ticket.png|サムネイル|左|150ピクセル|代替文=券の絵|会場で見せる]]', true)['html'];
        $this->assertStringContainsString('mw-halign-left', $left);
        $this->assertStringContainsString('width="150"', $left);
        $this->assertStringContainsString('alt="券の絵"', $left);
        $this->assertStringContainsString('<figcaption>会場で見せる</figcaption>', $left);

        $center = (new StockRenderer)->render('券', '[[File:Ticket.png|thumb|center|upright=0.5]]', true)['html'];
        $this->assertStringContainsString('mw-halign-center', $center);
        $this->assertStringContainsString('width="150"', $center);
    }

    public function test_blocks_join_back_to_the_exact_source(): void
    {
        $src = "\n== 見出し==\n本文の'''太字'''と[[リンク|名前]]<ref>出典</ref>\n二行目\n\n* 一\n** 二\n\n: 字下げ\n{| class=\"wikitable\"\n| a\n|}\n{{箱\n| x = 1\n}}\n 整形済み\n[[Category:会場]]";
        $split = StockBlocks::split($src);

        $this->assertSame($src, $split['prefix'].implode('', array_column($split['blocks'], 'src')));
        $this->assertSame(['heading', 'paragraph', 'list', 'indent', 'table', 'raw', 'raw', 'raw'], array_column($split['blocks'], 'kind'));
    }

    public function test_the_edit_model_wraps_what_cannot_be_typed(): void
    {
        $member = Member::factory()->create();
        StockPage::query()->create(['title' => 'リンク', 'scope' => 'members', 'content' => 'x']);
        $content = "== 見出し ==\n本文の'''太字'''と[[リンク|名前]]<ref>出典</ref>\n\n{| class=\"wikitable\"\n! 名前 !! 場所\n|-\n| [[リンク]] || 会場\n|}\n\n{| class=\"wikitable\"\n| colspan=\"2\" | 結合\n|}\n";
        $this->save($member, '会場', $content);

        $model = $this->actingAs($member)->getJson('/stock-api/edit?title='.rawurlencode('会場'))->assertOk()->json();

        // 1つのセルが1行の表は見たまま書ける（2026-12-19）。結合したセルのある表も書ける（2026-12-23）
        $this->assertSame(['text', 'text', 'text', 'text'], array_column($model['blocks'], 'kind'));
        $this->assertSame(rtrim($content), $model['prefix'].implode('', array_column($model['blocks'], 'src')));
        $this->assertStringContainsString('data-block="1"', $model['blocks'][1]['html']);
        $this->assertStringContainsString('data-stock-atom="" data-src="<ref>出典</ref>"', $model['blocks'][1]['html']);
        $this->assertStringContainsString('<b>太字</b>', $model['blocks'][1]['html']);
        $this->assertStringContainsString('<table', $model['blocks'][2]['html']);
        $this->assertStringContainsString('data-block="2"', $model['blocks'][2]['html']);
        $this->assertStringContainsString('data-stock-attrs="class=&quot;wikitable&quot;"', $model['blocks'][2]['html']);
        $this->assertStringContainsString('<table', $model['blocks'][3]['html']);

        // 表見出しの付いた表も見たまま書ける。表見出しは属性に移す。書式付きの表見出しは書けない箱
        $this->save($member, '予定', "{| class=\"wikitable\"\n|+ 2027年の予定\n! 日\n|-\n| 10/7\n|}\n\n{|\n|+ style=\"x\" | 見出し\n| a\n|}\n");
        $plan = $this->actingAs($member)->getJson('/stock-api/edit?title='.rawurlencode('予定'))->assertOk()->json();
        $this->assertSame(['text', 'raw'], array_column($plan['blocks'], 'kind'));
        $this->assertStringContainsString('data-stock-caption="2027年の予定"', $plan['blocks'][0]['html']);
        $this->assertStringNotContainsString('<caption', $plan['blocks'][0]['html']);
        $this->assertStringContainsString('cite_note-1', $model['tail']);

        // ゲストには出さない
        $this->app['auth']->forgetGuards();
        $this->getJson('/stock-api/edit?title='.rawurlencode('会場'))->assertUnauthorized();
    }

    public function test_tables_with_cell_styles_spans_and_continued_lines_stay_tables(): void
    {
        $member = Member::factory()->create();
        $styled = "{| class=\"wikitable\"\n!目的\n! align=\"right\" |量\n|-\n|'''範囲'''\n| align=\"right\" style=\"color:red\" |'''10 g'''\n|}";
        $continued = "{| class=\"wikitable\"\n!区分\n!アイテム\n|-\n|安全\n|救急箱\n※医薬品の提供はなし\n|-\n|時間\n|\n【木】12:00\n\n【金】10:00\n|}";
        $spans = "{| class=\"wikitable\"\n!日\n!始\n!終\n|-\n| rowspan=\"2\" |5日\n| colspan=\"2\" |終日\n|-\n|9:00\n|10:00\n|}";
        $uneven = "{| class=\"wikitable\"\n!a\n!b\n|-\n| colspan=\"3\" |c\n|}";
        $listInCell = "{| class=\"wikitable\"\n!a\n|-\n|説明:\n\n* 一\n* 二\n|}";
        $this->save($member, '表', implode("\n\n", [$styled, $continued, $spans, $uneven, $listInCell])."\n");

        $model = $this->actingAs($member)->getJson('/stock-api/edit?title='.rawurlencode('表'))->assertOk()->json();

        $this->assertSame(['text', 'text', 'text', 'raw', 'raw'], array_column($model['blocks'], 'kind'));
        // セルの書式は元の字のまま各セルに持たせる。結合はエディターの colspan・rowspan に任せ、書式からは外す
        $this->assertStringContainsString('data-stock-attrs="align=&quot;right&quot;"', $model['blocks'][0]['html']);
        $this->assertStringContainsString('data-stock-attrs="align=&quot;right&quot; style=&quot;color:red&quot;"', $model['blocks'][0]['html']);
        $this->assertStringContainsString('colspan="2"', $model['blocks'][2]['html']);
        $this->assertStringNotContainsString('data-stock-attrs="colspan', $model['blocks'][2]['html']);
        // 続きの行は段落としてセルに入る
        $this->assertStringContainsString('<p>※医薬品の提供はなし</p>', $model['blocks'][1]['html']);
        // 行ごとの元のソース（触っていない行はこのまま書き戻す）
        $this->assertStringContainsString('data-stock-src="|安全
|救急箱
※医薬品の提供はなし"', $model['blocks'][1]['html']);
        $this->assertSame(['!区分
!アイテム', '|安全
|救急箱
※医薬品の提供はなし', '|時間
|
【木】12:00

【金】10:00'], StockBlocks::tableRowSources($continued));

        $this->assertSame(['align="right"', 'align="right" style="color:red"'], array_values(array_filter(StockBlocks::tableCellAttrs($styled))));
        $this->assertSame(6, StockBlocks::tableCells($continued));
        $this->assertSame(0, StockBlocks::tableCells($uneven));
        $this->assertSame(0, StockBlocks::tableCells("{| class=\"wikitable\"\n|-\n| ただの字 | 字\n|}"));
    }

    public function test_a_pasted_image_becomes_a_stock_file_without_questions(): void
    {
        $member = Member::factory()->create();

        $first = $this->actingAs($member)->post('/stock-api/upload', ['file' => UploadedFile::fake()->image('image.png', 640, 400)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertMatchesRegularExpression('/^画像 \d{4}-\d{2}-\d{2} \d{6}\.png$/u', $first['name']);
        $this->assertSame(640, $first['width']);
        $this->get($first['url'])->assertOk()->assertHeader('Content-Type', 'image/png');

        $a = $this->actingAs($member)->post('/stock-api/upload', ['file' => UploadedFile::fake()->image('会場の地図.png', 40, 30)], ['Accept' => 'application/json'])->json('name');
        $b = $this->actingAs($member)->post('/stock-api/upload', ['file' => UploadedFile::fake()->image('会場の地図.png', 40, 30)], ['Accept' => 'application/json'])->json('name');
        $this->assertSame(['会場の地図.png', '会場の地図 (2).png'], [$a, $b]);
        $this->assertSame((int) $member->id, (int) StockFile::query()->where('name', $a)->value('uploaded_by'));
    }

    public function test_what_links_here_lists_pages_linking_or_using_the_template(): void
    {
        $member = Member::factory()->create();
        foreach (['テンプレート:Outdated' => '古い', 'Center Camp' => 'x', 'A' => '{{Outdated|2025}} 本文', 'B' => '[[Center_Camp|センター]] へ', 'C' => 'Outdated と書いただけ', 'D' => '{{ Template:Outdated }}'] as $title => $content) {
            StockPage::query()->create(['title' => $title, 'scope' => 'members', 'content' => $content]);
        }

        $this->actingAs($member)->get(StockTitle::url('特別:リンク元/Template:Outdated'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('stock/links-here')->where('target', 'テンプレート:Outdated')
                ->where('results', [['title' => 'A', 'url' => StockTitle::url('A')], ['title' => 'D', 'url' => StockTitle::url('D')]]));
        $this->actingAs($member)->get(StockTitle::url('特別:リンク元').'?target=Center_Camp')->assertOk()
            ->assertInertia(fn ($p) => $p->where('results.0.title', 'B')->has('results', 1));
    }

    public function test_recent_changes_lists_readable_edits_newest_first(): void
    {
        $member = Member::factory()->create();
        $this->save($member, 'Center Camp', '一版目');
        $this->save($member, 'Center Camp', '二版目です', ['summary' => '追記']);
        $this->save($member, '公開', '外の人も読める', ['scope' => StockPage::SCOPE_PUBLIC]);

        $this->actingAs($member)->get(StockTitle::url('特別:最近の更新'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('stock/recent-changes')->where('days', 7)->has('changes', 3)
                ->where('changes.0.title', '公開')->where('changes.0.isNew', true)
                ->where('changes.1.title', 'Center Camp')->where('changes.1.summary', '追記')->where('changes.1.isNew', false)
                ->where('changes.1.sizeDiff', strlen('二版目です') - strlen('一版目')));

        auth()->logout();
        $this->get(StockTitle::url('特別:最近の更新'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('changes', 1)->where('changes.0.title', '公開'));
    }

    public function test_moving_a_page_keeps_its_history_and_leaves_a_redirect(): void
    {
        $member = Member::factory()->create();
        $this->save($member, 'Centre Camp', '本文');
        $this->save($member, 'Center Camp', 'もうある');

        $this->actingAs($member)->get(StockTitle::url('特別:移動/Centre_Camp'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('stock/move')->where('from', 'Centre Camp'));
        $this->actingAs($member)->post('/stock-api/move', ['from' => 'Centre Camp', 'to' => 'Center Camp'])->assertSessionHasErrors('to');
        $this->actingAs($member)->post('/stock-api/move', ['from' => 'Centre Camp', 'to' => 'Center Camp HQ', 'reason' => '綴り', 'leaveRedirect' => true])
            ->assertRedirect(StockTitle::url('Center Camp HQ'));

        $moved = StockPage::query()->where('title', 'Center Camp HQ')->firstOrFail();
        $this->assertSame('本文', $moved->content);
        $this->assertSame(2, $moved->revisions()->count());
        $this->assertStringContainsString('「Centre Camp」を「Center Camp HQ」へ移動：綴り', $moved->revisions()->latest('id')->value('summary'));
        $this->assertSame('#REDIRECT [[Center Camp HQ]]', StockPage::query()->where('title', 'Centre Camp')->value('content'));
        $this->get(StockTitle::url('Centre Camp'))->assertRedirect();

        $this->actingAs($member)->post('/stock-api/move', ['from' => 'Center Camp HQ', 'to' => 'Center Camp 2', 'leaveRedirect' => false])->assertRedirect();
        $this->assertFalse(StockPage::query()->where('title', 'Center Camp HQ')->exists());
    }
}
