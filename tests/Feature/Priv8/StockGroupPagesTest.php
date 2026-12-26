<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Stock\StockGroupPages;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: グループと同じ名前の Stock のページ（App\Features\Priv8Stock\StockGroupPages、priv8-stock-group-pages）。 */
class StockGroupPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.stock' => true]);
    }

    private function save(Member $member, string $title, string $content): TestResponse
    {
        $page = StockPage::query()->where('title', StockTitle::normalize($title))->first();

        return $this->actingAs($member)->post(StockTitle::url($title), [
            'content' => $content,
            'summary' => '',
            'baseRevisionId' => $page?->latest_revision_id,
        ]);
    }

    public function test_the_special_page_lists_every_group_with_red_and_blue_links(): void
    {
        $member = Member::factory()->create();
        $written = Group::factory()->create(['name' => 'Fire Team']);
        $empty = Group::factory()->create(['name' => 'Center Camp']);
        Group::factory()->create(['name' => '[実験] 仮']);
        $this->get(StockTitle::url('特別:グループのページ'))->assertRedirect(route('login'));
        $this->save($member, 'Fire Team', 'ファイヤーチームのページ')->assertRedirect();

        $this->actingAs($member)->get(StockTitle::url('特別:グループのページ'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('stock/group-pages')
                ->has('groups', 3)
                ->where('groups.0.name', 'Center Camp')
                ->where('groups.0.exists', false)
                ->where('groups.0.url', '/stock/Center_Camp?action=edit&redlink=1')
                ->where('groups.0.groupUrl', '/g'.$empty->id)
                ->where('groups.1.name', 'Fire Team')
                ->where('groups.1.exists', true)
                ->where('groups.1.url', '/stock/Fire_Team')
                // 題に使えない字（[ ]）を含む名前はページを持たない
                ->where('groups.2.url', null));

        $this->actingAs($member)->get(StockTitle::url('Fire Team'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('page.group.id', $written->id)->where('page.group.url', '/g'.$written->id));
        // まだ書かれていない予約のページも、グループのページだとわかる
        $this->actingAs($member)->get(StockTitle::url('Center_Camp'))->assertNotFound()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('page.group.name', 'Center Camp'));
    }

    public function test_another_page_cannot_be_moved_onto_a_group_name(): void
    {
        $member = Member::factory()->create();
        Group::factory()->create(['name' => 'Fire Team']);
        $this->save($member, '火の係', '火の係のメモ');

        $this->actingAs($member)->post(route('priv8.stock.move'), ['from' => '火の係', 'to' => 'fire_Team', 'leaveRedirect' => true])
            ->assertSessionHasErrors('to');
        $this->assertTrue(StockPage::query()->where('title', '火の係')->exists());
        $this->assertFalse(StockPage::query()->where('title', 'Fire Team')->exists());
    }

    public function test_renaming_a_group_moves_its_page_and_leaves_a_redirect_and_deleting_keeps_it(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Fire Team']);
        $this->save($member, 'Fire Team', 'ファイヤーチームのページ');

        $this->actingAs($member);
        $group->update(['name' => 'Fire Crew']);

        $moved = StockPage::query()->where('title', 'Fire Crew')->firstOrFail();
        $this->assertSame('ファイヤーチームのページ', $moved->content);
        $this->assertSame('#REDIRECT [[Fire Crew]]', StockPage::query()->where('title', 'Fire Team')->value('content'));
        $this->assertSame((int) $member->id, (int) $moved->latestRevision->member_id);

        // 新しい名前のページがもうあるときは、どちらも動かさない
        $this->save($member, 'Fire Squad', '別のページ');
        $group->update(['name' => 'Fire Squad']);
        $this->assertSame('ファイヤーチームのページ', StockPage::query()->where('title', 'Fire Crew')->value('content'));
        $this->assertSame('別のページ', StockPage::query()->where('title', 'Fire Squad')->value('content'));

        $group->delete();
        $this->assertTrue(StockPage::query()->where('title', 'Fire Crew')->exists());
    }

    public function test_the_group_page_links_to_the_stock_page(): void
    {
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true]);
        $member = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Center Camp']);

        $this->assertSame(['title' => 'Center Camp', 'url' => '/stock/Center_Camp?action=edit&redlink=1', 'exists' => false], StockGroupPages::linkFor($group));

        $this->actingAs($member)->get('/g'.$group->id)->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Page.stockPage.exists', false)->where('priv8Page.stockPage.title', 'Center Camp'));

        config(['priv8.stock' => false]);
        $this->assertNull(StockGroupPages::linkFor($group));
    }
}
