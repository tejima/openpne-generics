<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/**
 * priv8: 時間の枠の挿絵（flow-slot-illustration、App\Features\Priv8Flow\SlotArt）。
 * 出どころは同梱の絵・上げた画像・挿絵のサーバー（設定 PRIV8_SLOT_ART_SERVER があるときだけ）。
 */
class FlowSlotArtTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.slot_art_server' => null]);
        Storage::fake('local');
    }

    /** @return array{Group, Member, Member, Member, int} グループ・管理者・メンバー・入っていない人・枠の id */
    private function slot(string $art = 'meeting'): array
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        [$admin, $member, $outsider] = Member::factory()->count(3)->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->id, 'member_id' => $admin->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots", [
            'title' => '定例ミーティング', 'starts_at' => now()->subMinutes(5)->toIso8601String(), 'minutes' => 60, 'recurrence' => 'weekly', 'art' => $art,
        ])->assertOk();

        return [$group, $admin, $member, $outsider, (int) DB::table('priv8_flow_slots')->value('id')];
    }

    public function test_a_bundled_picture_rides_on_every_occurrence(): void
    {
        [$group, $admin, $member] = $this->slot();

        $this->actingAs($member)->getJson("/flow/{$group->id}/slots")->assertOk()
            ->assertJsonPath('slots.0.artSource', 'bundled')
            ->assertJsonPath('slots.0.artUrl', '/priv8/slot-art/meeting.svg')
            ->assertJsonPath('occurrences.0.artUrl', '/priv8/slot-art/meeting.svg')
            ->assertJsonPath('artServer', false)
            ->assertJsonCount(6, 'arts');
        $this->assertFileExists(public_path('priv8/slot-art/meeting.svg'));
    }

    public function test_an_admin_switches_uploads_and_removes_the_picture_and_members_cannot(): void
    {
        [$group, $admin, $member, $outsider, $id] = $this->slot();

        $this->actingAs($member)->postJson("/flow/{$group->id}/slots/{$id}/art", ['art' => 'camp'])->assertForbidden();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/art", ['art' => 'camp'])->assertOk()
            ->assertJsonPath('slots.0.artUrl', '/priv8/slot-art/camp.svg');

        // 画像を上げる（SVG は受け付けない）
        $this->actingAs($admin)->post("/flow/{$group->id}/slots/{$id}/art", ['image' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($admin)->post("/flow/{$group->id}/slots/{$id}/art", ['image' => UploadedFile::fake()->image('art.png', 600, 200)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('slots.0.artSource', 'upload');
        $url = DB::table('priv8_flow_slots')->value('art');
        $this->assertStringStartsWith('upload:', $url);
        $path = 'priv8-slot-art/'.substr($url, 7);
        Storage::disk('local')->assertExists($path);

        // 見られる人だけが画像を開ける
        $this->actingAs($member)->get("/flow/{$group->id}/slots/{$id}/art")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($outsider)->get("/flow/{$group->id}/slots/{$id}/art")->assertNotFound();

        // 外すと、上げた画像も消える
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/art", ['art' => 'none'])->assertOk()->assertJsonPath('slots.0.artUrl', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_art_server_is_used_only_when_configured_and_gets_only_the_title_and_kind(): void
    {
        [$group, $admin, , , $id] = $this->slot();
        $this->resolvesTo('art.example.test', ['93.184.216.34']);
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());

        // 設定が無ければ頼まない
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/art", ['server' => true, 'kind' => 'meeting'])->assertNotFound();
        $this->assertSame([], $this->outboundRequests);

        config(['priv8.slot_art_server' => 'https://art.example.test/']);
        $this->queueBinary(UploadedFile::fake()->image('a.png', 600, 200)->getContent(), 'image/png');
        $this->actingAs($admin)->getJson("/flow/{$group->id}/slots")->assertJsonPath('artServer', true);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/art", ['server' => true, 'kind' => 'meeting'])->assertOk()
            ->assertJsonPath('slots.0.artSource', 'server');
        $this->assertCount(1, $this->outboundRequests);
        $uri = $this->outboundRequests[0]->getUri();
        $this->assertSame('/v1/illustrations', $uri->getPath());
        parse_str($uri->getQuery(), $query);
        // 送るのは題名と種類（と絵の形・言語）だけ
        $this->assertSame(['title' => '定例ミーティング', 'kind' => 'meeting', 'aspect' => '3:1', 'locale' => app()->getLocale()], $query);
        $this->actingAs($admin)->get("/flow/{$group->id}/slots/{$id}/art")->assertOk();

        // 画像でない答えは失敗として扱い、今の絵はそのまま
        $before = DB::table('priv8_flow_slots')->value('art');
        $this->queueJson(['error' => 1]);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/slots/{$id}/art", ['server' => true])->assertStatus(502);
        $this->assertSame($before, DB::table('priv8_flow_slots')->value('art'));
    }
}
