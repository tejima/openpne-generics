<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Circulars\Circulars;
use App\Features\Priv8Flow\FlowLayout;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8Nav\LinkPage;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8Nav\TopLinks;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: SNS のトップページ（/、App\Features\Priv8Pages\TopController）と SNSリンク集（TopLinks）。 */
class TopPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true, 'priv8.tickets' => false]); // チケットの入口は TicketsTest
    }

    private function write(string $class, string $markdown): void
    {
        $page = $class::page();
        $page->update(['content' => LinkPage::encode($markdown)]);
        $class::forget();
    }

    public function test_the_top_shows_up_to_36_members_every_group_and_the_owners_links(): void
    {
        $me = Member::factory()->create();
        Member::factory()->count(40)->create();
        $hanako = Member::factory()->create(['name' => '案内役の花子']);
        $groups = Group::factory()->count(8)->create();
        $camp = Group::factory()->create(['name' => 'キャンプ']);
        GroupMember::factory()->create(['group_id' => $camp->id, 'member_id' => $me->id]);
        $this->onTop(...$groups->all(), ...[$camp]);
        $this->write(TopLinks::class, "## 🏕️ 遊び\n\n- #キャンプ @案内役の花子 @いない人");

        $this->actingAs($me)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('priv8/top')
            ->has('members', 36)
            ->where('memberCount', 42)
            ->has('groups', $groups->count() + 1)
            ->where('joinedGroupIds', [$camp->id])
            ->where('links', [[
                'title' => '遊び',
                'icon' => '🏕️',
                'links' => [
                    ['label' => 'キャンプ', 'url' => "/g{$camp->id}", 'external' => false],
                    ['label' => '@案内役の花子', 'url' => "/m{$hanako->id}", 'external' => false],
                ],
            ]])
            // 管理者でなければ書き換えの入口はない
            ->where('linksEditUrl', null));
    }

    public function test_the_site_notice_is_shown_and_classic_keeps_its_own_home(): void
    {
        $me = Member::factory()->create();
        $this->actingAs($me)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->component('priv8/top')->where('siteNotice', null));

        $this->setSnsSetting(SnsSettingKey::HomeNotice, '**金曜**はお休みです');
        $this->actingAs($me)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('siteNotice.bodyHtml', fn (string $html) => str_contains($html, '<strong>金曜</strong>')));

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);
        $this->actingAs($me)->get('/')->assertOk()->assertViewIs('home.index');
    }

    public function test_the_groups_are_grouped_by_the_flow_categories(): void
    {
        $me = Member::factory()->create();
        [$a, $b, $c, $loose] = Group::factory()->count(4)->create()->all();
        $this->onTop($a, $b, $c, $loose);
        FlowLayout::save([
            'uncategorized' => [$loose->id],
            'categories' => [
                ['id' => null, 'name' => 'Main', 'groupIds' => [$b->id, $a->id]],
                ['id' => null, 'name' => 'Projects', 'groupIds' => [$c->id]],
                ['id' => null, 'name' => '空', 'groupIds' => []],
            ],
        ]);

        $this->actingAs($me)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groupSections', [
                ['name' => '', 'ids' => [$loose->id]],
                ['name' => 'Main', 'ids' => [$b->id, $a->id]],
                ['name' => 'Projects', 'ids' => [$c->id]],
            ]));
    }

    public function test_only_administrators_see_and_edit_the_links_page_and_it_reports_problems(): void
    {
        $admin = Member::factory()->administrator()->create();
        $this->write(TopLinks::class, '- @いない人');

        $this->actingAs($admin)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('linksEditUrl', '/priv8/links/top-links'));
        $this->actingAs($admin)->get('/priv8/links/top-links')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('place', 'トップページ')
            ->where('report.problems', ['「@いない人」という名前のメンバーが見つかりません']));
        $this->actingAs(Member::factory()->create())->get('/priv8/links/top-links')->assertNotFound();
    }

    public function test_the_side_menu_links_take_members_too(): void
    {
        $taro = Member::factory()->create(['name' => '太郎']);
        $this->write(NavMenu::class, "## 人\n\n- @太郎");

        $this->assertSame(
            [['title' => '人', 'icon' => null, 'links' => [['label' => '@太郎', 'url' => "/m{$taro->id}", 'external' => false]]]],
            NavMenu::categories($taro),
        );
    }

    public function test_switched_off_or_signed_out_the_top_is_upstreams(): void
    {
        $this->get('/')->assertRedirect();
        config(['priv8.basic_pages' => false]);
        $this->actingAs(Member::factory()->create())->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('home/issue'));
    }

    /** priv8: SNS 全員のグループ（Everyone）のお知らせ。最近のトピックと、これからのイベントだけ（2026-12-18） */
    public function test_the_top_shows_the_everyone_notices(): void
    {
        $me = Member::factory()->create();
        $everyone = Group::factory()->create(['name' => 'Everyone']);
        GroupMember::factory()->create(['group_id' => $everyone->id, 'member_id' => $me->id]);
        $everyone->forceFill(['is_default' => true])->save();
        GroupTopic::factory()->create(['group_id' => $everyone->id, 'name' => '新年会のお知らせ']);
        GroupEvent::factory()->create(['group_id' => $everyone->id, 'name' => '作業日', 'open_date' => now()->addDays(3)]);
        GroupEvent::factory()->create(['group_id' => $everyone->id, 'name' => '終わった会', 'open_date' => now()->subDays(3)]);

        $this->actingAs($me)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('notices.more', "/groups/{$everyone->id}/topics")
            ->has('notices.items', 1)
            ->where('notices.items.0.title', '新年会のお知らせ')
            ->has('notices.events', 1)
            ->where('notices.events.0.name', '作業日'));
    }

    /** 回覧と、全員が入るほかのグループのトピックも、1 つの一覧に新しい順で並ぶ。まだ見ていない回覧は先頭（2026-12-28） */
    public function test_circulars_and_the_topics_of_every_group_for_all_share_one_list(): void
    {
        config(['priv8.circulars' => true]);
        $me = Member::factory()->create();
        $admin = Member::factory()->create(['admin_granted_at' => now()]);
        foreach (['Everyone' => 3, 'お知らせ' => 1] as $name => $days) {
            $group = Group::factory()->create(['name' => $name, 'is_default' => true]);
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);
            GroupTopic::factory()->create(['group_id' => $group->id, 'name' => $name.'の話', 'bumped_at' => now()->subDays($days)]);
        }
        GroupTopic::factory()->create(['name' => 'ふつうのグループの話']);
        $this->travel(-5)->days();
        $circular = Circulars::send($admin, '断水', '本文', null);
        $this->travelBack();

        $titles = function () use ($me): array {
            $items = [];
            $this->actingAs($me)->get('/')->assertOk()->assertInertia(function (AssertableInertia $p) use (&$items): void {
                $items = $p->toArray()['props']['notices']['items'];
            });

            return array_column($items, 'title');
        };
        $this->assertSame(['断水', 'お知らせの話', 'Everyoneの話'], $titles());
        Circulars::seen($me, $circular);
        $this->assertSame(['お知らせの話', 'Everyoneの話', '断水'], $titles());
    }

    /** priv8: トップには「トップに出す」を選んだグループだけ。一覧に出さないグループは選んであっても出さない（2026-12-19） */
    public function test_only_groups_chosen_for_the_top_show_there(): void
    {
        $me = Member::factory()->create();
        [$chosen, $other, $unlisted] = Group::factory()->count(3)->create()->all();
        $this->onTop($chosen, $unlisted);
        GroupFlags::set($unlisted->id, ['unlisted' => true]);

        $this->actingAs($me)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->has('groups', 1)
            ->where('groups.0.id', $chosen->id)
            // 見出しの数は、トップに選んだ数ではなく、一覧に出しているグループの数（chosen と other）
            ->where('groupCount', 2));
    }

    private function onTop(Group ...$groups): void
    {
        foreach ($groups as $g) {
            GroupFlags::set($g->id, ['on_top' => true]);
        }
    }
}
