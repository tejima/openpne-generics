<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Kit\KitMentionNotification;
use App\Features\Priv8Manager\Site\AppChanges;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8Stock\StockPage;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Wiki を Stock と呼び変えた（2026-12-26）。前の名前で残っているものが、そのまま使えること。 */
class StockRenameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.stock' => true]);
    }

    public function test_old_addresses_go_to_the_new_ones_with_everything_after_them(): void
    {
        $this->get('/wiki')->assertStatus(301)->assertRedirect('/stock');
        $this->get('/wiki/%E6%B0%B4_%E3%81%A8%E7%81%AB?action=history&limit=5')->assertStatus(301)->assertRedirect('/stock/%E6%B0%B4_%E3%81%A8%E7%81%AB?action=history&limit=5');
        $this->get('/wiki/a/b')->assertRedirect('/stock/a/b');
        $this->get('/wiki-file/a.png')->assertStatus(301)->assertRedirect('/stock-file/a.png');
        $this->get('/wiki-api/suggest?q=x')->assertRedirect('/stock-api/suggest?q=x');
        $this->get('/wikipedia')->assertNotFound();
        // 開いたままの画面からの保存は、中身ごと新しい URL へ
        $this->actingAs(Member::factory()->create())->post('/wiki/x', ['content' => 'x'])->assertStatus(308)->assertRedirect('/stock/x');
    }

    public function test_an_old_link_opens_the_page(): void
    {
        StockPage::query()->create(['title' => '当番表', 'scope' => 'members', 'content' => '緑の札']);

        $this->actingAs(Member::factory()->create())->followingRedirects()->get('/wiki/'.rawurlencode('当番表'))->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('stock/page')->where('page.title', '当番表'));
    }

    public function test_the_marks_left_in_the_records_are_renamed_and_come_back(): void
    {
        $migration = require database_path('migrations/2027_01_04_000020_rename_priv8_wiki_to_stock.php');
        $row = ['source_kind' => 'diary', 'source_id' => 1, 'target_id' => 1, 'written_at' => now()];
        DB::table('priv8_kit_refs')->insert([$row + ['target_kind' => 'wiki'], $row + ['target_kind' => 'map']]);
        DB::table('priv8_site_values')->insert(['name' => 'app.wiki', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();
        $this->assertSame(['stock', 'map'], DB::table('priv8_kit_refs')->orderBy('id')->pluck('target_kind')->all());
        $this->assertSame(['app.stock' => 'false'], DB::table('priv8_site_values')->pluck('value', 'name')->all());

        $migration->down();
        $this->assertSame(['wiki', 'map'], DB::table('priv8_kit_refs')->orderBy('id')->pluck('target_kind')->all());
        $this->assertSame(['app.wiki'], DB::table('priv8_site_values')->pluck('name')->all());
    }

    public function test_the_manager_takes_back_an_app_change_made_under_the_old_name(): void
    {
        config(['priv8.manager_apps' => true, 'priv8.nav_hidden' => []]);
        app(SiteApps::class)->put('stock', false);
        $this->assertFalse(config('priv8.stock'));

        $this->assertNull(app(AppChanges::class)->undo(['kind' => 'app', 'value' => 'Wiki', 'app' => 'wiki', 'on' => false, 'from' => null]));
        $this->assertTrue(config('priv8.stock'));
        $this->assertNull(app(SiteValues::class)->get('app.stock'));
        // 呼び慣れた名前で頼まれても分かる
        $this->assertSame('stock', AppChanges::read('Wiki を外して')['app'] ?? null);
        $this->assertSame('Stock', AppChanges::read('ストックを入れて')['value'] ?? null);
    }

    public function test_an_old_notification_reads_stock_and_the_old_setting_name_still_works(): void
    {
        $this->assertSame('Stock', KitMentionNotification::appLabel('wiki'));

        $keep = [$_ENV['PRIV8_WIKI'] ?? null, $_SERVER['PRIV8_WIKI'] ?? null];
        $_ENV['PRIV8_WIKI'] = $_SERVER['PRIV8_WIKI'] = 'false';
        try {
            $this->assertFalse((require base_path('config/priv8.php'))['stock']);
        } finally {
            [$_ENV['PRIV8_WIKI'], $_SERVER['PRIV8_WIKI']] = $keep;
            if ($keep === [null, null]) {
                unset($_ENV['PRIV8_WIKI'], $_SERVER['PRIV8_WIKI']);
            }
        }
    }
}
