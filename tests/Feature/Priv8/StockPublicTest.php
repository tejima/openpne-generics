<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicFiles;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Stock は原則非公開で、「公開ページの一覧」に載せたページだけが外に出る（stock-public-tape・stock-public-list）。 */
class StockPublicTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.stock' => true]);
        $this->member = Member::factory()->create(['name' => '花子']);
    }

    private function save(string $title, string $content): StockPage
    {
        $this->submit($title, $content)->assertSessionHasNoErrors();

        return $this->page($title);
    }

    /** @param list<string> $confirm */
    private function submit(string $title, string $content, array $confirm = []): TestResponse
    {
        $page = StockPage::query()->where('title', $title)->first();

        return $this->actingAs($this->member)->post(StockTitle::url($title), ['content' => $content, 'summary' => '', 'baseRevisionId' => $page?->latest_revision_id, 'confirmPublish' => $confirm]);
    }

    private function page(string $title): StockPage
    {
        return StockPage::query()->where('title', $title)->firstOrFail();
    }

    private function publish(string $title, bool $public = true): void
    {
        $this->actingAs($this->member)->post('/stock-api/publish', ['title' => $title, 'public' => $public])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function guestReads(string $title): bool
    {
        $this->asGuest();

        return $this->get(StockTitle::url($title))->status() === 200;
    }

    private function upload(string $name): string
    {
        return $this->actingAs($this->member)->post('/stock-api/upload', ['file' => UploadedFile::fake()->image($name, 40, 30)], ['Accept' => 'application/json'])->assertOk()->json('url');
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    public function test_a_page_is_private_until_it_is_on_the_list_and_private_again_after(): void
    {
        $this->save('会場', '内輪の下書き');
        $this->assertFalse($this->guestReads('会場'));

        $this->publish('会場');
        $this->assertTrue($this->guestReads('会場'));
        $this->assertStringContainsString("\n* [[会場]]", $this->page(StockPublicList::TITLE)->content);
        $this->assertSame('「会場」を外部に公開', $this->page(StockPublicList::TITLE)->latestRevision?->summary);
        $this->actingAs($this->member)->get(StockTitle::url('会場'))->assertInertia(fn (AssertableInertia $p) => $p->where('page.scope', 'public'));

        $this->publish('会場', false);
        $this->assertFalse($this->guestReads('会場'));
        $this->assertSame([], StockPublicList::pages());
    }

    public function test_only_the_first_link_of_a_list_item_counts(): void
    {
        $this->assertSame(['会場 案内', 'B', 'カテゴリ:行事', 'ノート:C'], StockPublicList::titles(implode("\n", [
            '説明の [[メモ1]]', '* [[会場_案内|案内]]（担当は [[メモ2]]）', '** [[b#見出し]]', '* 先に字 [[メモ3]]', '* <s>[[メモ4]]</s>', '# [[メモ5]]',
            '* [[:カテゴリ:行事]]', '* [[カテゴリ:メモ6]]', '* [[ファイル:メモ7.png]]', '* [[トーク:C]]', '* [[特別:検索]]', '* [['.StockPublicList::TITLE.']]',
            '<!--', '* [[メモ8]]', '-->', '<nowiki>', '* [[メモ9]]', '</nowiki>', '<!-- 閉じていない', '* [[メモ10]]',
        ])));
    }

    public function test_the_list_itself_never_goes_out(): void
    {
        $this->save('会場', '案内');
        $this->publish('会場');
        $this->submit(StockPublicList::TITLE, '* [['.StockPublicList::TITLE."]]\n* [[会場]]")->assertSessionHasNoErrors();

        $this->assertFalse($this->guestReads(StockPublicList::TITLE));
        $this->actingAs($this->member)->post('/stock-api/publish', ['title' => StockPublicList::TITLE, 'public' => true])->assertStatus(422);
        $this->asGuest();
        $this->post('/stock-api/publish', ['title' => '会場', 'public' => false])->assertRedirect(route('login'));
        $this->assertTrue($this->guestReads('会場'));
    }

    public function test_writing_or_reverting_the_list_asks_before_publishing_more(): void
    {
        $this->save('会場', '案内');
        $this->save('内輪', 'メモ');
        $this->publish('会場');
        $old = $this->page(StockPublicList::TITLE)->content;

        $this->submit(StockPublicList::TITLE, $old."\n* [[内輪]]")->assertSessionHasErrors(['publish', 'publishTitles' => '内輪']);
        $this->submit(StockPublicList::TITLE, $old."\n* [[内輪]]", ['会場'])->assertSessionHasErrors('publish');
        $this->assertFalse($this->guestReads('内輪'));
        $this->submit(StockPublicList::TITLE, $old."\n* [[内輪]]", ['内輪'])->assertSessionHasNoErrors();
        $this->assertTrue($this->guestReads('内輪'));

        // 公開をやめるのは確かめない。そのあと前の版に戻すのは、また公開することなので確かめる
        $this->submit(StockPublicList::TITLE, '空')->assertSessionHasNoErrors();
        $this->assertFalse($this->guestReads('会場'));
        $this->submit(StockPublicList::TITLE, $old)->assertSessionHasErrors(['publishTitles' => '会場']);
        $this->assertFalse($this->guestReads('会場'));
    }

    public function test_a_new_page_under_a_listed_name_stays_private(): void
    {
        $this->submit(StockPublicList::TITLE, "説明\n* [[まだ無い]]\n* [[これも無い]]")->assertSessionHasNoErrors();

        $this->save('まだ無い', '書いたばかり');
        $this->assertFalse($this->guestReads('まだ無い'));

        $this->save('内輪', 'メモ');
        $this->actingAs($this->member)->post('/stock-api/move', ['from' => '内輪', 'to' => 'これも無い', 'leaveRedirect' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->guestReads('これも無い'));
        $this->assertSame('説明', $this->page(StockPublicList::TITLE)->content);
    }

    public function test_renaming_a_public_page_keeps_it_public_under_the_new_name_only(): void
    {
        $this->save('会場', '案内');
        $this->publish('会場');
        $this->actingAs($this->member)->post('/stock-api/move', ['from' => '会場', 'to' => '新会場', 'leaveRedirect' => true])->assertSessionHasNoErrors();

        $this->assertSame(['新会場'], array_values(StockPublicList::pages()));
        $this->asGuest();
        $this->get(StockTitle::url('会場'))->assertRedirect(StockTitle::url('新会場'));

        // 旧名に別のことを書いても、外には出ない
        $this->save('会場', '内輪の話');
        $this->assertFalse($this->guestReads('会場'));
    }

    public function test_the_list_cannot_be_renamed_or_replaced(): void
    {
        $this->save('会場', '案内');
        $this->save('内輪', '* [[会場]]');
        $this->actingAs($this->member)->post('/stock-api/move', ['from' => '内輪', 'to' => StockPublicList::TITLE])->assertSessionHasErrors('to');
        $this->publish('会場');
        $this->actingAs($this->member)->post('/stock-api/move', ['from' => StockPublicList::TITLE, 'to' => '別の名前'])->assertSessionHasErrors('to');
        $this->assertTrue($this->guestReads('会場'));
    }

    public function test_pages_public_before_the_list_are_carried_over(): void
    {
        $this->save('会場', '案内');
        $this->save('内輪', 'メモ');
        DB::table('priv8_wiki_pages')->where('title', '会場')->update(['scope' => 'public']);
        $this->assertFalse($this->guestReads('会場'));

        (require database_path('migrations/2027_01_08_000001_move_priv8_stock_scope_to_public_list.php'))->up();

        $this->assertTrue($this->guestReads('会場'));
        $this->assertFalse($this->guestReads('内輪'));
        $this->assertFalse(DB::table('priv8_wiki_pages')->where('scope', 'public')->exists());
        $this->actingAs($this->member)->get(StockTitle::url(StockPublicList::TITLE))->assertOk();
    }

    public function test_what_was_written_before_publishing_and_who_wrote_it_stay_inside(): void
    {
        $old = $this->save('会場', '内輪の電話番号')->latest_revision_id;
        $this->save('会場', "会場の案内\n\n[[利用者:{$this->member->id}|@担当]] まで");
        $this->publish('会場');
        $url = StockTitle::url('会場');

        $this->actingAs($this->member)->get($url)->assertInertia(fn (AssertableInertia $p) => $p->where('lastEdited.member.id', $this->member->id));

        $this->asGuest();
        $this->get($url)->assertOk()->assertDontSee('花子')
            ->assertInertia(fn (AssertableInertia $p) => $p->where('lastEdited.member', null)
                ->where('html', fn (string $html) => str_contains($html, '@担当') && ! str_contains($html, 'href=')));
        foreach (["?oldid={$old}", '?action=history', '?diff=cur&oldid='.$old] as $query) {
            $this->get($url.$query)->assertRedirect(route('login'));
        }
    }

    public function test_guests_get_only_the_images_public_pages_use(): void
    {
        $inside = $this->upload('内輪の 写真.png');
        $outside = $this->upload('会場の 地図.png');
        $this->save('内輪', '[[ファイル:内輪の 写真.png]]');
        $this->save('案内', '[[ファイル:会場の_地図.png|thumb|地図]]');
        $this->publish('案内');

        $this->assertStringContainsString('private', (string) $this->actingAs($this->member)->get($inside)->assertOk()->headers->get('Cache-Control'));

        $this->asGuest();
        $this->get($inside)->assertNotFound();
        $this->get(StockTitle::url('ファイル:内輪の 写真.png'))->assertNotFound();
        $this->get($outside)->assertOk();

        $this->save('案内', '画像は外した');
        $this->publish('案内');
        $this->asGuest();
        $this->get($outside)->assertNotFound();
    }

    public function test_a_name_inside_another_name_does_not_count(): void
    {
        StockPage::query()->create(['title' => '公開', 'content' => "[[File:data.png|thumb]]\n{{枠|画像=Map.png}}\nmemo.png の話"]);
        $this->publish('公開');

        $this->assertTrue(StockPublicFiles::isPublic('Data.png'));
        $this->assertTrue(StockPublicFiles::isPublic('Map.png'));
        $this->assertFalse(StockPublicFiles::isPublic('A.png'));
        $this->assertFalse(StockPublicFiles::isPublic('Memo.png'));
    }

    public function test_members_see_which_search_results_are_public(): void
    {
        $this->save('案内', '目印の語');
        $this->publish('案内');
        $this->save('内輪', '目印の語');

        $this->actingAs($this->member)->get(StockTitle::url('特別:検索').'?search=目印&fulltext=1')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('results', 2)
                ->where('results', fn ($r) => collect($r)->pluck('scope', 'title')->all() == ['案内' => 'public', '内輪' => 'members']));
    }
}
