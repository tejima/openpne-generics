<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** priv8: 「SNS で話す」の行き先（kit-to-sns、App\Features\Priv8Kit\KitPlaces） */
class KitPlacesTest extends TestCase
{
    use RefreshDatabase;

    private Member $hanako;

    private Member $taro;

    private Group $camp;

    private Group $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.kit_fusion' => true, 'priv8.forms' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        Member::factory()->create();
        [$this->hanako, $this->taro] = Member::factory()->count(2)->create();
        $this->camp = Group::factory()->create(['name' => 'センターキャンプ']);
        $this->kitchen = Group::factory()->create(['name' => 'キッチン']);
        foreach ([$this->camp, $this->kitchen] as $group) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->hanako->id]);
        }
    }

    /** @param  array<string, mixed>  $over */
    private function form(array $over = []): string
    {
        return '/forms/'.Form::query()->create($over + [
            'owner_id' => $this->hanako->id, 'scope' => Form::SCOPE_MEMBERS, 'title' => '持ち物アンケート',
            'questions' => [['id' => 'a', 'type' => 'short', 'title' => '持ち物', 'description' => '', 'required' => true]],
            'status' => Form::STATUS_OPEN,
        ])->id;
    }

    private function places(Member $viewer, string $href): TestResponse
    {
        return $this->actingAs($viewer)->getJson('/kit/places?'.http_build_query(['href' => $href]));
    }

    public function test_it_offers_the_channels_the_viewer_may_write_in_latest_first(): void
    {
        $notice = Group::factory()->create(['name' => 'お知らせ', 'topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        GroupMember::factory()->create(['group_id' => $notice->id, 'member_id' => $this->hanako->id, 'role' => GroupRole::Member]);
        Group::factory()->create(['name' => '入っていない']);
        GroupMessage::query()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id, 'body' => 'こんにちは']);
        $href = $this->form();

        $this->places($this->hanako, $href)->assertOk()
            ->assertJsonPath('channels.*.name', ['センターキャンプ', 'キッチン'])
            ->assertJsonPath('diary', true)->assertJsonPath('groupOnly', null);
        $this->places($this->taro, $href)->assertOk()->assertJsonPath('channels', []);

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->places($this->hanako, $href)->assertOk()->assertJsonPath('channels', []);
    }

    public function test_a_thing_of_one_group_is_talked_about_only_there(): void
    {
        $href = $this->form(['scope' => Form::SCOPE_GROUP, 'group_id' => $this->kitchen->id]);

        $this->places($this->hanako, $href)->assertOk()
            ->assertJsonPath('channels.*.name', ['キッチン'])->assertJsonPath('groupOnly', 'キッチン');
        // 見られない人には、物があることも言わない
        $this->places($this->taro, $href)->assertNotFound();
        $this->places($this->hanako, '/forms/999')->assertNotFound();
    }

    public function test_the_private_channel_is_not_offered(): void
    {
        config(['priv8.private_channel' => true]);
        $this->actingAs($this->hanako);
        $this->assertNotNull(PrivateChannels::ensure($this->hanako));

        $this->places($this->hanako, $this->form())->assertOk()->assertJsonCount(2, 'channels');
    }

    public function test_it_is_off_by_default_and_for_members_only(): void
    {
        $href = $this->form();
        $this->getJson('/kit/places?href='.$href)->assertUnauthorized();
        config(['priv8.kit_fusion' => false]);
        $this->places($this->hanako, $href)->assertNotFound();
    }
}
