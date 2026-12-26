<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: グループ・メンバー・トップのページに並べる物（kit-fusion-pages、App\Features\Priv8Pages\PageThings） */
class PageThingsTest extends TestCase
{
    use RefreshDatabase;

    private Member $hanako;

    private Member $taro;

    private Group $camp;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true, 'priv8.kit_fusion' => true,
            'priv8.forms' => true, 'priv8.maps' => true, 'priv8.stock' => true, 'priv8.tickets' => true,
        ]);
        Member::factory()->create();
        [$this->hanako, $this->taro] = Member::factory()->count(2)->create();
        $this->camp = Group::factory()->create(['name' => 'センターキャンプ']);
        GroupMember::factory()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id]);
    }

    /** @param  array<string, mixed>  $over */
    private function form(array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $this->hanako->id, 'scope' => Form::SCOPE_MEMBERS, 'title' => '持ち物アンケート',
            'questions' => [['id' => 'a', 'type' => 'short', 'title' => '持ち物', 'description' => '', 'required' => true]],
            'status' => Form::STATUS_OPEN,
        ]);
    }

    /** @param  array<string, mixed>  $over */
    private function map(array $over = []): Map
    {
        return Map::query()->create($over + [
            'owner_id' => $this->hanako->id, 'title' => '2027map', 'scope' => Map::SCOPE_MEMBERS, 'edit_scope' => Map::EDIT_OWNER,
            'center_lat' => 36.5, 'center_lng' => 138.5, 'zoom' => 18, 'background' => Map::BACKGROUND_OSM,
        ]);
    }

    private function stock(string $title, string $content = '本文'): StockPage
    {
        return StockPage::query()->create(['title' => $title, 'scope' => StockPage::SCOPE_MEMBERS, 'content' => $content, 'created_by' => $this->hanako->id]);
    }

    /** @param  array<string, mixed>  $over */
    private function event(array $over = []): TicketEvent
    {
        return TicketEvent::query()->create($over + [
            'owner_id' => $this->hanako->id, 'audience' => TicketEvent::AUDIENCE_MEMBERS, 'title' => 'まつり 2027', 'venue' => '湖畔',
            'status' => TicketEvent::STATUS_OPEN, 'max_per_member' => 2,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function props(Member $viewer, string $url): ?array
    {
        return $this->actingAs($viewer)->get($url)->assertOk()->viewData('page')['props'];
    }

    /**
     * @param  list<array<string, mixed>>  $things
     * @return list<string>
     */
    private function titles(array $things): array
    {
        return array_column($things, 'title');
    }

    public function test_switched_off_the_pages_carry_nothing(): void
    {
        config(['priv8.kit_fusion' => false]);
        $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $group = $this->props($this->hanako, "/g{$this->camp->id}");
        $this->assertNull($group['priv8Page']['things']);
        $this->assertSame(1, $group['priv8Page']['forms']['total']);
        $this->assertNull($this->props($this->taro, "/m{$this->hanako->id}")['priv8Page']['things']);
        $this->assertNull($this->props($this->taro, '/')['things']);
    }

    public function test_a_group_page_lists_its_things_with_what_to_do_first_and_only_to_those_who_may_see_them(): void
    {
        GroupMember::factory()->create(['group_id' => $this->camp->id, 'member_id' => $this->taro->id]);
        $inCamp = ['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id];
        $this->form($inCamp + ['title' => '終わった', 'status' => Form::STATUS_CLOSED]);
        $this->form($inCamp + ['title' => '下書き', 'status' => Form::STATUS_DRAFT]);
        $this->map(['title' => 'キャンプの地図', 'scope' => Map::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $this->event(['title' => '前夜祭', 'group_id' => $this->camp->id, 'audience' => TicketEvent::AUDIENCE_GROUP]);

        $this->assertSame(['前夜祭', 'キャンプの地図', '終わった'], $this->titles($this->props($this->taro, "/g{$this->camp->id}")['priv8Page']['things']));

        $outsider = Member::factory()->create();
        $this->assertSame([], $this->props($outsider, "/g{$this->camp->id}")['priv8Page']['things']);
    }

    public function test_a_member_page_lists_what_they_made(): void
    {
        $this->form(['title' => 'みんなへ']);
        $this->form(['title' => 'キャンプだけ', 'scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $this->form(['title' => '太郎の', 'owner_id' => $this->taro->id]);

        $this->assertSame(['みんなへ'], $this->titles($this->props($this->taro, "/m{$this->hanako->id}")['priv8Page']['things']));
        $this->assertEqualsCanonicalizing(['みんなへ', 'キャンプだけ'], $this->titles($this->props($this->hanako, '/home')['priv8Page']['things']));
    }

    public function test_the_top_lists_what_waits_for_the_viewer(): void
    {
        $this->form(['title' => '締め切りなし']);
        $this->form(['title' => 'あさって', 'closes_at' => now()->addDays(2)]);
        $this->form(['title' => 'あした', 'closes_at' => now()->addDay()]);
        $this->form(['title' => '過ぎた', 'closes_at' => now()->subDay()]);
        $this->form(['title' => 'キャンプだけ', 'scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $this->form(['title' => '自分の', 'owner_id' => $this->taro->id]);
        $done = $this->form(['title' => '答えた']);
        FormResponse::query()->create(['form_id' => $done->id, 'member_id' => $this->taro->id, 'answers' => ['a' => 'テント']]);
        $this->event(['title' => 'まつり 2027']);
        $this->event(['title' => '終わったイベント', 'ends_at' => now()->subDay()]);

        $this->assertSame(['あした', 'あさって', '締め切りなし', 'まつり 2027'], $this->titles($this->props($this->taro, '/')['things']['todo']));

        config(['priv8.forms' => false]);
        $this->assertSame(['まつり 2027'], $this->titles($this->props($this->taro, '/')['things']['todo']));
    }

    public function test_the_top_lists_recently_moved_maps_and_pages_newest_first(): void
    {
        $this->travelTo('2026-12-20 10:00:00');
        $this->map(['title' => '会場の地図']);
        $this->map(['title' => 'キャンプの地図', 'scope' => Map::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $this->travelTo('2026-12-21 10:00:00');
        $this->stock('水', '水の話');
        $this->stock('古い名前', '#REDIRECT [[水]]');

        $this->assertSame(['水', '会場の地図'], $this->titles($this->props($this->taro, '/')['things']['recent']));
        $this->assertSame(['水', 'キャンプの地図', '会場の地図'], $this->titles($this->props($this->hanako, '/')['things']['recent']));
    }
}
