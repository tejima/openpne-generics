<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Kit\KitRefs;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: SNS とジェネリックアプリの融合の土台（kit-fusion、App\Features\Priv8Kit の KitSource・KitRefs） */
class KitFusionTest extends TestCase
{
    use RefreshDatabase;

    private Member $hanako;

    private Member $taro;

    private Group $camp;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost', 'priv8.kit_fusion' => true, 'priv8.forms' => true, 'priv8.maps' => true,
            'priv8.stock' => true, 'priv8.tickets' => true,
        ]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        Member::factory()->create();
        [$this->hanako, $this->taro] = Member::factory()->count(2)->create();
        $this->camp = Group::factory()->create(['name' => 'センターキャンプ', 'topic_read_access' => TopicReadAccess::MembersOnly]);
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

    /**
     * @param  list<string>  $hrefs
     * @return array<string, array<string, mixed>|null>
     */
    private function cards(Member $viewer, array $hrefs): array
    {
        return $this->actingAs($viewer)->getJson('/kit/cards?'.http_build_query(['href' => $hrefs]))->assertOk()->json('cards');
    }

    /** @return list<array<string, mixed>> */
    private function refs(Member $viewer, string $href): array
    {
        return $this->actingAs($viewer)->getJson('/kit/refs?'.http_build_query(['href' => $href]))->assertOk()->json('refs');
    }

    public function test_everything_is_off_by_default(): void
    {
        config(['priv8.kit_fusion' => false]);
        $form = $this->form();
        $this->actingAs($this->taro)->getJson("/kit/cards?href[]=/forms/{$form->id}")->assertNotFound();
        $this->actingAs($this->taro)->getJson("/kit/things?group={$this->camp->id}")->assertNotFound();
        $this->actingAs($this->taro)->getJson("/kit/refs?href=/forms/{$form->id}")->assertNotFound();
        $this->actingAs($this->taro)->get('/forms')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8KitFusion', false));
        config(['priv8.kit_fusion' => true]);
        $this->actingAs($this->taro)->get('/forms')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8KitFusion', true));
    }

    public function test_guests_are_turned_away(): void
    {
        $this->getJson('/kit/cards?href[]=/forms/1')->assertUnauthorized();
        $this->getJson('/kit/refs?href=/forms/1')->assertUnauthorized();
    }

    public function test_one_call_answers_cards_of_every_kind_keyed_by_the_href_as_sent(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 1)->setTime(12, 0));
        $form = $this->form(['closes_at' => '2027-05-03 18:00:00']);
        $map = $this->map();
        $page = $this->stock('持ち物 リスト');
        $event = $this->event(['starts_at' => '2027-08-01 10:00:00']);
        $stockHref = StockTitle::url($page->title);

        $cards = $this->cards($this->taro, ["/forms/{$form->id}", "http://localhost/map/{$map->id}?f=3", $stockHref, "/tickets/{$event->id}"]);

        $this->assertSame(['form', 'map', 'stock', 'ticket'], array_column($cards, 'kind'));
        $this->assertSame('5/3 18:00 まで ・ 回答 0件', $cards["/forms/{$form->id}"]['line']);
        $this->assertSame(['label' => '答える', 'primary' => true], $cards["/forms/{$form->id}"]['action']);
        $this->assertSame('持ち物 リスト', $cards[$stockHref]['title']);
        // 名前を変える前のリンクは同じページ、外した元の Stock（/docs）はカードにならない
        $old = str_replace('/stock/', '/wiki/', $stockHref);
        $this->assertSame([$stockHref, null], [$this->cards($this->taro, [$old])[$old]['href'], $this->cards($this->taro, ['/docs/1'])['/docs/1']]);
        $this->assertSame('8/1 10:00 ・ 湖畔', $cards["/tickets/{$event->id}"]['line']);
        $this->assertSame(['label' => '見る', 'primary' => true], $cards["/tickets/{$event->id}"]['action']);
    }

    public function test_what_the_viewer_may_not_see_and_what_is_not_there_look_the_same(): void
    {
        $form = $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $draft = $this->form(['status' => Form::STATUS_DRAFT]);
        $map = $this->map(['scope' => Map::SCOPE_GROUP, 'group_id' => $this->camp->id]);
        $event = $this->event(['audience' => TicketEvent::AUDIENCE_GROUP, 'group_id' => $this->camp->id]);
        $hrefs = ["/forms/{$form->id}", "/forms/{$draft->id}", "/map/{$map->id}", "/tickets/{$event->id}"];

        foreach ($this->cards($this->hanako, $hrefs) as $card) {
            $this->assertNotNull($card);
        }
        foreach ($this->cards($this->taro, [...$hrefs, '/forms/999', '/tickets/mine', '/stock/まだ無い', "https://example.com/forms/{$form->id}", 'javascript:alert(1)']) as $card) {
            $this->assertNull($card);
        }
        // 見られない物に触れている書き込みがあるかも、言わない
        $this->actingAs($this->taro)->getJson("/kit/refs?href=/forms/{$form->id}")->assertNotFound();

        config(['priv8.forms' => false]);
        $this->assertNull($this->cards($this->hanako, ["/forms/{$form->id}"])["/forms/{$form->id}"]);
    }

    public function test_the_card_tells_the_viewer_what_is_left_to_do(): void
    {
        $form = $this->form();
        $href = "/forms/{$form->id}";
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $this->taro->id, 'answers' => ['a' => '工具']]);

        $this->assertSame(['label' => '回答済み', 'primary' => false], $this->cards($this->taro, [$href])[$href]['action']);
        $this->assertSame(['label' => '作ったアンケート', 'primary' => false], $this->cards($this->hanako, [$href])[$href]['action']);
        $form->update(['status' => Form::STATUS_CLOSED]);
        $other = Member::factory()->create();
        $card = $this->cards($other, [$href])[$href];
        $this->assertNull($card['action']);
        $this->assertSame('締め切りました ・ 回答 1件', $card['line']);
    }

    public function test_a_group_lists_its_things_only_to_those_who_may_see_them(): void
    {
        $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id, 'title' => '終わった', 'status' => Form::STATUS_CLOSED]);
        $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id, 'title' => '受付中']);
        $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id, 'title' => '下書き', 'status' => Form::STATUS_DRAFT]);
        $this->form(['title' => '全員向け']);
        $this->map(['scope' => Map::SCOPE_GROUP, 'group_id' => $this->camp->id, 'title' => 'キャンプの図']);
        $this->event(['group_id' => $this->camp->id]);
        $this->stock('センターキャンプ');

        $titles = fn (Member $m) => array_column($this->actingAs($m)->getJson("/kit/things?group={$this->camp->id}")->assertOk()->json('things'), 'title');

        $this->assertSame(['受付中', '終わった', 'まつり 2027', 'キャンプの図', 'センターキャンプ'], $titles($this->hanako));
        // メンバー全員に売るチケットと Stock は、グループの外の人にも見える
        $this->assertSame(['まつり 2027', 'センターキャンプ'], $titles($this->taro));
        $this->actingAs($this->taro)->getJson('/kit/things?group=99999')->assertNotFound();
        $this->actingAs($this->taro)->getJson('/kit/things')->assertUnprocessable();
    }

    public function test_a_member_lists_what_they_made_but_never_drafts_or_private_pages(): void
    {
        $this->form(['title' => '公開中']);
        $this->form(['title' => '下書き', 'status' => Form::STATUS_DRAFT]);
        $url = "/kit/things?member={$this->hanako->id}";

        $this->assertSame(['公開中'], array_column($this->actingAs($this->taro)->getJson($url)->json('things'), 'title'));
        $this->assertSame(['公開中'], array_column($this->actingAs($this->hanako)->getJson($url)->json('things'), 'title'));

        DB::table('member_blocks')->insert(['blocker_id' => $this->hanako->id, 'blocked_id' => $this->taro->id, 'created_at' => now()]);
        $this->actingAs($this->taro)->getJson($url)->assertNotFound();
    }

    public function test_refs_list_only_the_writings_the_viewer_may_read(): void
    {
        $form = $this->form();
        $link = "http://localhost/forms/{$form->id}";
        $open = Diary::factory()->create(['member_id' => $this->hanako->id, 'title' => '準備の日記', 'body' => "これに答えて {$link} ね", 'visibility' => Visibility::Members]);
        $this->travel(1)->minutes();
        Diary::factory()->create(['member_id' => $this->hanako->id, 'title' => 'ひみつ', 'body' => $link, 'visibility' => Visibility::Private]);
        $this->travel(1)->minutes();
        $topic = GroupTopic::factory()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id, 'name' => '相談', 'body' => $link]);
        $this->travel(1)->minutes();
        $talk = GroupMessage::query()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id, 'body' => "おねがい {$link}"]);

        $all = $this->refs($this->hanako, "/forms/{$form->id}");
        $this->assertSame(['talk', 'topic', 'diary', 'diary'], array_column($all, 'kind'));
        $this->assertSame("/flow/{$this->camp->id}?m={$talk->id}", $all[0]['href']);
        $this->assertSame('おねがい', $all[0]['excerpt']);
        $this->assertSame('センターキャンプ', $all[0]['group']['name']);
        $this->assertSame("/topics/{$topic->id}", $all[1]['href']);
        $this->assertNull($all[1]['excerpt']);

        $seen = $this->refs($this->taro, "/forms/{$form->id}");
        $this->assertSame(['準備の日記'], array_column($seen, 'title'));
        $this->assertSame('これに答えて ね', $seen[0]['excerpt']);
        $this->assertSame($this->hanako->id, $seen[0]['author']['id']);

        // 直してリンクが消えたら・消したら、出なくなる
        $open->update(['body' => 'リンクをやめた']);
        $this->assertSame([], $this->refs($this->taro, "/forms/{$form->id}"));
        $topic->delete();
        $this->assertSame(['talk', 'diary'], array_column($this->refs($this->hanako, "/forms/{$form->id}"), 'kind'));
    }

    public function test_the_excerpt_keeps_japanese_written_right_after_a_link(): void
    {
        $form = $this->form();
        $link = "http://localhost/forms/{$form->id}";
        foreach (["{$link}みんな答えた？", "（{$link}）よろしく", "{$link}. おわり"] as $body) {
            GroupMessage::query()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id, 'body' => $body]);
            $this->travel(1)->minutes();
        }

        $this->assertSame(['. おわり', '（）よろしく', 'みんな答えた？'], array_column($this->refs($this->hanako, "/forms/{$form->id}"), 'excerpt'));
    }

    public function test_a_moved_stock_page_keeps_the_writings_about_it(): void
    {
        $page = $this->stock('持ち物');
        Diary::factory()->create(['member_id' => $this->hanako->id, 'body' => 'http://localhost'.StockTitle::url('持ち物'), 'visibility' => Visibility::Members]);
        $page->update(['title' => '持ち物 2027']);
        $this->stock('持ち物', '#REDIRECT [[持ち物 2027]]');

        $this->assertCount(1, $this->refs($this->taro, StockTitle::url('持ち物 2027')));
        $this->assertSame('持ち物 2027', $this->cards($this->taro, ['/stock/持ち物'])['/stock/持ち物']['title']);
    }

    public function test_the_private_channel_leaves_no_trace(): void
    {
        config(['priv8.private_channel' => true]);
        $form = $this->form();
        $this->actingAs($this->hanako);
        $channel = PrivateChannels::ensure($this->hanako);
        $message = GroupMessage::query()->create(['group_id' => $channel->id, 'member_id' => $this->hanako->id, 'body' => "メモ http://localhost/forms/{$form->id}"]);

        $this->assertSame(0, DB::table('priv8_kit_refs')->count());
        // まとめて作り直すとき（ログインの無い所）も控えない
        KitRefs::syncAll();
        $this->assertSame(0, DB::table('priv8_kit_refs')->count());
        $this->assertNotNull($message->fresh());
    }

    public function test_writings_from_before_are_picked_up_in_bulk(): void
    {
        $form = $this->form();
        Diary::factory()->create(['member_id' => $this->hanako->id, 'body' => "http://localhost/forms/{$form->id} と http://localhost/forms/{$form->id}", 'visibility' => Visibility::Members]);
        DB::table('priv8_kit_refs')->delete();

        KitRefs::syncAll();
        KitRefs::syncAll();
        $this->assertCount(1, $this->refs($this->taro, "/forms/{$form->id}"));
    }
}
