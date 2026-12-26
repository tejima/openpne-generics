<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Nav\LinkMarkdown;
use App\Features\Priv8Nav\LinkPage;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8Stock\StockPage;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: ナビのリンク集（App\Features\Priv8Nav\NavMenu）と、それを書く画面（/priv8/links/nav-links）。 */
class NavMenuTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/priv8/links/nav-links';

    protected function setUp(): void
    {
        parent::setUp();
        // チケットの入口（NavMenu::withTickets）は TicketsTest が確かめる
        config(['priv8.group_tags' => true, 'priv8.stock' => true, 'priv8.tickets' => false]);
        NavMenu::forget();
    }

    private function admin(): Member
    {
        return Member::factory()->create(['admin_granted_at' => now()]);
    }

    private function write(string $markdown): void
    {
        $this->actingAs($this->admin())->post(self::URL, ['version' => NavMenu::page()->version ?? 1, 'body' => $markdown])
            ->assertRedirect(self::URL)->assertSessionHasNoErrors();
    }

    public function test_only_administrators_open_and_save_the_page(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
        $member = Member::factory()->create();
        $this->actingAs($member)->get(self::URL)->assertNotFound();
        $this->actingAs($member)->post(self::URL, ['version' => 1, 'body' => 'x'])->assertNotFound();
        $this->assertSame(0, LinkPage::query()->count());

        $this->actingAs($this->admin())->get(self::URL)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('priv8/link-page')
            ->where('pageKey', 'nav-links')
            ->where('body', fn (string $body) => str_contains($body, '- #お知らせ'))
            ->has('report.problems'));
        $this->actingAs($this->admin())->get('/priv8/links/other')->assertNotFound();
        $this->assertSame(1, LinkPage::query()->count());
    }

    public function test_names_become_links_and_problems_stay_out_of_the_nav(): void
    {
        $camp = Group::factory()->create(['name' => 'キャンプと山歩き']);
        $member = Member::factory()->create();
        StockPage::query()->create(['title' => '搬入の手引き', 'scope' => 'members', 'content' => 'x']);
        $typed = "> 説明の段落は読み飛ばす\n\n- #搬入の手引き\n\n## 🏕️ アウトドア\n\n- #キャンプと山歩き\n- [持ち物](/wiki/持ち物)\n- [元のページ](/docs/12)\n- [外](https://elsewhere.example/)\n- #ない_名前";
        $this->write($typed);

        $this->actingAs($member)->get('/forms')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('priv8NavMenu', [
                ['title' => 'リンク集', 'icon' => '🔗', 'links' => [['label' => '搬入の手引き', 'url' => '/stock/%E6%90%AC%E5%85%A5%E3%81%AE%E6%89%8B%E5%BC%95%E3%81%8D', 'external' => false]]],
                ['title' => 'アウトドア', 'icon' => '🏕️', 'links' => [
                    ['label' => 'キャンプと山歩き', 'url' => "/g{$camp->id}", 'external' => false],
                    // 名前を変える前の URL は、いまの URL で出す
                    ['label' => '持ち物', 'url' => '/stock/%E6%8C%81%E3%81%A1%E7%89%A9', 'external' => false],
                ]],
            ]));

        $this->actingAs($this->admin())->get(self::URL)->assertInertia(fn (AssertableInertia $p) => $p
            ->where('report.count', 3)
            ->where('report.problems', fn ($problems) => collect(['サイトの外', '#ない_名前', '/docs'])
                ->every(fn (string $word) => collect($problems)->contains(fn ($s) => str_contains($s, $word))))
            // 打ったままの形で戻る
            ->where('body', fn (string $body) => str_contains($body, '- #ない_名前') && str_contains($body, '- #キャンプと山歩き') && str_contains($body, '[元のページ](/docs/12)')));
    }

    public function test_saving_the_page_changes_the_nav_and_a_stale_save_is_refused(): void
    {
        Group::factory()->create(['name' => 'お知らせ']);
        $member = Member::factory()->create();
        $nav = fn (): array => $this->actingAs($member)->get('/forms')->viewData('page')['props']['priv8NavMenu'];
        $this->assertSame([], $nav());

        $first = NavMenu::page()->version ?? 1;
        $this->assertSame('お知らせ', $nav()[0]['links'][0]['label']);

        $this->write('');
        $this->assertSame([], $nav());

        $this->actingAs($this->admin())->post(self::URL, ['version' => $first, 'body' => '- #お知らせ'])->assertSessionHasErrors('body');
        $this->assertSame([], $nav());
    }

    public function test_a_page_left_in_the_old_trash_comes_back_and_other_old_pages_are_untouched(): void
    {
        $old = DB::table('priv8_docs')->insertGetId(['title' => '元のページ', 'scope' => 'members', 'content' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        NavMenu::page();
        DB::table('priv8_docs')->where('system_key', 'nav-links')->update(['deleted_at' => now()]);

        $this->write('- [地図](/map)');

        $this->assertNull(DB::table('priv8_docs')->where('system_key', 'nav-links')->value('deleted_at'));
        $this->assertSame('{}', DB::table('priv8_docs')->where('id', $old)->value('content'));
        $this->assertNull(LinkPage::query()->find($old));
    }

    public function test_limits_are_reported(): void
    {
        $lines = implode("\n", array_map(fn ($i) => "- [l{$i}](/map/{$i})", range(1, NavMenu::MAX_LINKS + 2)));
        $parsed = NavMenu::parse(LinkMarkdown::toDoc("## A\n\n{$lines}"));
        $this->assertCount(NavMenu::MAX_LINKS, $parsed['categories'][0]['entries']);
        $this->assertNotEmpty($parsed['problems']);

        $headings = implode("\n\n", array_map(fn ($i) => "## c{$i}\n\n- [x](/x)", range(1, NavMenu::MAX_CATEGORIES + 1)));
        $parsed = NavMenu::parse(LinkMarkdown::toDoc($headings));
        $this->assertCount(NavMenu::MAX_CATEGORIES, $parsed['categories']);
        $this->assertStringContainsString('c'.(NavMenu::MAX_CATEGORIES + 1), $parsed['problems'][0]);
    }
}
