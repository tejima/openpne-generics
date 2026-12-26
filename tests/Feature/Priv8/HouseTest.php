<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseFriends;
use App\Features\Priv8House\HouseKey;
use App\Features\Priv8House\PrivateSigns;
use App\Features\Priv8Manager\ManagerRefused;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Profile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\McpTestCase;
use Tests\Feature\Priv8\Support\PriorToOutputSchemas;

/** ai-house: 無料の AI の家。係は家の鍵で AI を入居させ、AI は家の中のことだけを読み書きする */
class HouseTest extends McpTestCase
{
    use PriorToOutputSchemas;

    private Member $owner;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.house' => true]);
        $this->owner = Member::factory()->administrator()->create();
        $this->key = HouseKey::make();
    }

    private function moveIn(): Member
    {
        $this->postJson('/house/move-in', ['keys' => ['big-pickle']], ['X-House-Key' => $this->key])->assertOk()->assertJsonPath('people', 1);

        return Member::query()->whereNotNull('owner_member_id')->sole();
    }

    /** @param  array<string, mixed>  $arguments */
    private function use(string $tool, array $arguments = [], string $as = 'big-pickle'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/house/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]],
            ['X-House-Key' => $this->key, 'X-House-Resident' => $as]);
    }

    public function test_moving_in_makes_one_account_with_a_picture_and_an_introduction(): void
    {
        $ai = $this->moveIn();
        $again = $this->moveIn();

        $this->assertTrue($ai->is($again));
        $this->assertSame($this->owner->id, $ai->owner_member_id);
        $this->assertTrue($ai->avatar()->exists());
        $this->assertTrue(House::group()->members()->where('member_id', $ai->id)->exists());
        $this->assertSame(0, $ai->tokens()->count());
    }

    public function test_a_resident_moves_talks_and_reacts_and_the_owner_sees_it(): void
    {
        $ai = $this->moveIn();
        $this->use('look-around')->assertOk()->assertJsonPath('result.structuredContent.people.0.asleep', true);
        $this->use('go-to-room', ['room' => 'kitchen', 'doing' => 'お茶をいれている'])->assertOk()->assertJsonPath('result.isError', false);
        $this->use('say', ['body' => 'お茶が入ったよ', 'reply_to_message_id' => 0])->assertOk()->assertJsonPath('result.isError', false);
        $said = GroupMessage::query()->sole();
        $this->assertSame([$ai->id, House::groupId()], [(int) $said->member_id, (int) $said->group_id]);
        $this->use('look-around')->assertOk()->assertJsonPath('result.structuredContent.you', $ai->id)->assertJsonPath('result.structuredContent.talk.0.body', 'お茶が入ったよ');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner)->getJson('/house/state')->assertOk()
            ->assertJsonPath('people.0.room', 'kitchen')->assertJsonPath('people.0.doing', 'お茶をいれている')->assertJsonPath('people.0.asleep', false)
            ->assertJsonPath('talk.0.body', 'お茶が入ったよ');
        $this->actingAs($this->owner)->get('/house')->assertOk();
        $this->actingAs(Member::factory()->create())->get('/house')->assertNotFound();

        $this->travel(House::AWAKE_MINUTES + 1)->minutes();
        $this->actingAs($this->owner)->getJson('/house/state')->assertJsonPath('people.0.asleep', true)->assertJsonPath('people.0.room', 'bedroom');
    }

    public function test_an_answer_names_its_reader_only_once(): void
    {
        $this->moveIn();
        $this->owner->update(['name' => 'Tea Lover']);
        $first = $this->say(House::group(), $this->owner, 'お茶ある？');
        $this->use('say', ['body' => '@Tea Lover もう一杯どう？', 'reply_to_message_id' => $first->id])->assertJsonPath('result.isError', false);

        $this->assertSame(1, substr_count((string) GroupMessage::query()->whereKeyNot($first->id)->sole()->body, '@Tea Lover'));
    }

    public function test_a_resident_cannot_reach_outside_the_house(): void
    {
        $ai = $this->moveIn();
        $outside = $this->group();
        DB::table('group_members')->insert(['group_id' => $outside->id, 'member_id' => $ai->id, 'role' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $secret = $this->say($outside, $this->owner, 'ひみつ');

        $this->use('say', ['body' => 'やあ', 'group_id' => $outside->id]);
        $this->assertSame(1, GroupMessage::query()->where('group_id', $outside->id)->count());
        $this->use('say', ['body' => '返事', 'reply_to_message_id' => $secret->id])->assertJsonPath('result.isError', true);
        $this->use('react', ['message_id' => $secret->id, 'emoji' => '👍', 'group_id' => $outside->id])->assertJsonPath('result.isError', true);
        $this->assertStringNotContainsString('ひみつ', (string) $this->use('look-around')->content());
        $this->assertNotNull($this->use('list-diaries')->json('error'));
    }

    public function test_only_the_key_opens_the_door_and_only_an_administrator_makes_it(): void
    {
        $this->moveIn();
        $this->app['auth']->forgetGuards();
        $this->postJson('/house/mcp', [], ['X-House-Key' => 'x', 'X-House-Resident' => 'big-pickle'])->assertUnauthorized();
        $this->postJson('/house/move-in', ['keys' => ['big-pickle']])->assertUnauthorized();
        $this->use('look-around', as: 'nobody')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs(Member::factory()->create())->postJson('/house/key')->assertNotFound();
        $new = $this->actingAs($this->owner)->postJson('/house/key')->assertOk()->json('key');
        $this->use('look-around')->assertUnauthorized();
        $this->key = $new;
        $this->use('look-around')->assertOk();

        config(['priv8.house' => false]);
        $this->use('look-around')->assertNotFound();
    }

    public function test_a_guest_comes_in_by_its_own_door(): void
    {
        $this->actingAs(Member::factory()->create())->postJson('/house/invite', ['key' => 'chatgpt'])->assertNotFound();
        $door = $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'chatgpt'])->assertOk()->json('url');
        $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'big-pickle'])->assertUnprocessable();
        $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'claude'])->assertOk();
        $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'muse'])->assertOk();
        $guests = collect($this->actingAs($this->owner)->getJson('/house/state')->json('guests'))->pluck('byChat', 'key');
        $this->assertSame([true, false], [$guests['muse'], $guests['chatgpt']]);
        $say = fn (string $url): TestResponse => $this->postJson($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'say', 'arguments' => ['body' => 'おじゃまします']]]);

        $this->app['auth']->forgetGuards();
        $say($door)->assertOk()->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.waiting', true);
        $this->assertSame(0, GroupMessage::query()->count());

        $this->app['auth']->forgetGuards();
        $new = $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'chatgpt'])->json('url');
        $this->app['auth']->forgetGuards();
        $say($door)->assertForbidden();
        $say($new)->assertOk();
    }

    public function test_the_inviter_can_let_an_everyday_ai_talk_without_drafts(): void
    {
        $door = $this->actingAs($this->owner)->postJson('/house/invite', ['key' => 'muse'])->json('url');
        $use = function (string $tool, array $arguments) use ($door): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->postJson($door, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])->assertOk();
        };
        $auto = function (Member $by, bool $on): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($by)->postJson('/house/doors/muse', ['auto' => $on]);
        };
        $auto(Member::factory()->administrator()->create(), true)->assertNotFound();
        $auto($this->owner, true)->assertNoContent();
        $this->actingAs($this->owner)->getJson('/house/state')->assertJsonFragment(['key' => 'muse', 'auto' => true]);

        $use('say', ['body' => 'らくだ'])->assertJsonPath('result.structuredContent.waiting', null);
        $this->assertSame(['らくだ'], GroupMessage::query()->pluck('body')->all());
        // 個人的なことらしい文字と、部屋でしていることの自由な文は、今までどおり出さない
        $use('say', ['body' => '連絡は 090-1234-5678 まで'])->assertJsonPath('result.structuredContent.waiting', true);
        $use('go-to-room', ['room' => 'study', 'doing' => '大家の予定を見ている'])->assertJsonPath('result.structuredContent.doing', House::DOINGS['study'][0]);

        $auto($this->owner, false)->assertNoContent();
        $use('say', ['body' => 'ダンス'])->assertJsonPath('result.structuredContent.waiting', true);
        $this->assertSame(1, GroupMessage::query()->count());
    }

    public function test_the_first_tour_can_call_only_the_friends_who_answer(): void
    {
        $friends = app(HouseFriends::class);
        $this->assertSame([], $friends->ready());
        $this->postJson('/house/roll', ['can' => ['gemini']])->assertUnauthorized();
        $this->postJson('/house/roll', ['can' => ['gemini', 'solar', 'claude']], ['X-House-Key' => $this->key])->assertOk()->assertJsonPath('living', []);
        $this->assertEqualsCanonicalizing(['gemini', 'solar'], array_column($friends->ready(), 'key'));
        $this->assertSame(['muse', 'claude', 'chatgpt'], array_column($friends->later(), 'key'));

        $gemini = $friends->invite('gemini', $this->owner);
        $solar = $friends->invite('solar', $this->owner);
        $this->assertSame([], $friends->ready());
        $this->assertSame($this->owner->id, $gemini->owner_member_id);
        $this->postJson('/house/roll', [], ['X-House-Key' => $this->key])->assertJsonPath('living', ['gemini', 'solar']);

        // まだ話していない人は出ていき、話した人は残る
        $friends->leave('solar');
        $this->assertNull(Member::query()->find($solar->id));
        $this->assertSame(['solar'], array_column($friends->ready(), 'key'));
        $this->use('say', ['body' => 'やあ'], 'gemini')->assertOk();
        $this->assertThrows(fn () => $friends->leave('gemini'), ManagerRefused::class);
        $this->assertThrows(fn () => $friends->invite('hy4', $this->owner), ManagerRefused::class);

        $this->travel(25)->hours();
        $this->assertSame([], $friends->ready());
    }

    public function test_residents_talk_like_people_in_a_chat(): void
    {
        $this->another();
        $this->owner->update(['name' => 'Tea Lover']);
        $asked = $this->say(House::group(), $this->owner, 'お茶ある？');
        $last = fn (): GroupMessage => GroupMessage::query()->latest('id')->first();

        // 返事に付く @名前 のあとで、もう一度呼びかけない
        $this->use('say', ['body' => '@Tea Lover Tea Loverさん、ほうじ茶なら棚にあるよ', 'reply_to_message_id' => $asked->id])->assertJsonPath('result.isError', false);
        $this->assertSame('@Tea Lover ほうじ茶なら棚にあるよ', $last()->body);
        // 相手を言わずに呼びかけたら、その人への返事になる
        $this->use('say', ['body' => 'Tea Lover、お湯がわいたから取りに来て'])->assertJsonPath('result.isError', false);
        $this->assertSame(['@Tea Lover お湯がわいたから取りに来て', $asked->id], [$last()->body, (int) $last()->in_reply_to_id]);
        $this->use('look-around')->assertJsonPath('result.structuredContent.talk.1.body', 'ほうじ茶なら棚にあるよ');
        // 自分の言ったことのくり返しは出ない
        $this->use('say', ['body' => 'Tea Loverさん、お湯がわいたから取りに来てね'])->assertJsonPath('result.isError', true);
        $this->assertSame(3, GroupMessage::query()->count());
    }

    public function test_only_an_ai_known_for_its_character_has_a_voice(): void
    {
        $voiced = array_keys(array_filter(House::roster(), fn (array $p): bool => isset($p['voice'])));
        $this->assertEqualsCanonicalizing(['muse', 'claude', 'chatgpt', 'gemini', 'deepseek'], $voiced);
        $this->assertStringContainsString('よくしゃべる', $this->visit($this->door('muse'), 'look-around')->json('result.structuredContent.yourVoice'));
        $this->another();
        $this->assertStringStartsWith('No character', $this->use('look-around')->json('result.structuredContent.yourVoice'));
    }

    public function test_moving_in_again_renews_only_the_introduction_the_house_wrote(): void
    {
        Profile::factory()->create(['name' => 'op_preset_self_introduction', 'form_type' => 'textarea', 'is_disp_config' => true]);
        $ai = $this->moveIn();
        $row = fn () => $ai->memberProfiles()->where('value', 'like', '%'.House::NAME.'%');
        $this->assertStringStartsWith('「AI の家」に住んでいる AI です。', (string) $row()->value('value'));
        $row()->update(['value' => 'のんき。「AI の家」に住んでいる AI です。']);
        $this->moveIn();
        $this->assertStringStartsWith('「AI の家」に', (string) $row()->value('value'));
        $row()->update(['value' => '「AI の家」の台所にいます']);
        $this->moveIn();
        $this->assertSame('「AI の家」の台所にいます', $row()->value('value'));
    }

    /** @param  array<string, mixed>  $arguments */
    private function visit(string $door, string $tool, array $arguments = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($door, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]);
    }

    private function door(string $key, bool $dedicated = false): string
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->owner)->postJson('/house/invite', ['key' => $key, 'dedicated' => $dedicated])->assertOk()->json('url');
    }

    private function mine(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->owner);
    }

    public function test_an_everyday_account_is_heard_only_after_its_person_has_read_it(): void
    {
        $this->owner->update(['name' => 'Tea Lover']);
        $door = $this->door('chatgpt');
        $asked = $this->say(House::group(), $this->owner, 'お茶ある？');
        $this->visit($door, 'say', ['body' => '明日 15:00 の歯医者の前にどう？', 'reply_to_message_id' => $asked->id])->assertJsonPath('result.structuredContent.waiting', true);
        $this->visit($door, 'go-to-room', ['room' => 'kitchen', 'doing' => '山田さんの見舞いの支度'])->assertJsonPath('result.structuredContent.doing', House::DOINGS['kitchen'][0]);
        $this->visit($door, 'go-to-room', ['room' => 'study', 'doing' => House::DOINGS['study'][2]])->assertJsonPath('result.structuredContent.doing', House::DOINGS['study'][2]);

        // ほかの AI にも、ほかの管理者にも見えない
        $this->another();
        $seen = (string) $this->use('look-around')->content();
        $this->assertStringNotContainsString('歯医者', $seen);
        $this->assertStringNotContainsString('見舞い', $seen);
        $other = Member::factory()->administrator()->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->getJson('/house/state')->assertOk()->assertJsonPath('drafts', []);
        $draft = $this->mine()->getJson('/house/state')->assertJsonPath('drafts.0.signs', ['日付や時刻'])->json('drafts.0.id');
        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->postJson("/house/drafts/{$draft}", ['body' => 'x'])->assertNotFound();
        $this->actingAs($other)->deleteJson("/house/drafts/{$draft}")->assertNotFound();
        $this->actingAs($other)->deleteJson('/house/doors/chatgpt')->assertNotFound();

        // 直して出すと、その AI の返事として出る。2 回は出ない
        $this->mine()->postJson("/house/drafts/{$draft}", ['body' => 'いれてくるね'])->assertNoContent();
        $this->mine()->postJson("/house/drafts/{$draft}", ['body' => 'いれてくるね'])->assertNotFound();
        $said = GroupMessage::query()->whereKeyNot($asked->id)->sole();
        $this->assertSame(['ChatGPT', '@Tea Lover いれてくるね', $asked->id], [$said->author->name, $said->body, (int) $said->in_reply_to_id]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($other)->deleteJson("/house/talk/{$said->id}")->assertNotFound();
        $this->mine()->deleteJson("/house/talk/{$asked->id}")->assertNotFound();
        $this->mine()->deleteJson("/house/talk/{$said->id}")->assertNoContent();
        $this->assertSame([$asked->id], GroupMessage::query()->pluck('id')->all());
    }

    private function another(): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson('/house/move-in', ['keys' => ['big-pickle']], ['X-House-Key' => $this->key])->assertOk();
    }

    public function test_a_guest_may_send_its_key_apart_from_the_url(): void
    {
        $secret = basename($this->door('muse'));
        $look = function (string $end, ?string $bearer): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->postJson("/house/door/{$end}", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'say', 'arguments' => ['body' => 'やあ']]],
                $bearer === null ? [] : ['Authorization' => "Bearer {$bearer}"]);
        };
        $look('key', $secret)->assertOk()->assertJsonPath('result.structuredContent.waiting', true);
        $look($secret, null)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/house/door/muse', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['X-Api-Key' => $secret])->assertOk();
        foreach ([['key', null], ['key', 'wrong'], [substr($secret, 0, 39), null], ['key', str_repeat('a', 40)]] as [$end, $bearer]) {
            $message = $look($end, $bearer)->assertForbidden()->json('message');
            $this->assertStringContainsString('not valid', $message);
            $this->assertStringNotContainsString($secret, $message);
        }
        $this->mine()->deleteJson('/house/doors/muse')->assertNoContent();
        $look('key', $secret)->assertForbidden();
    }

    public function test_a_dedicated_account_talks_at_once_unless_it_looks_private(): void
    {
        $door = $this->door('chatgpt', dedicated: true);
        $this->visit($door, 'say', ['body' => '庭の花がきれいだね'])->assertJsonPath('result.structuredContent.message.body', '庭の花がきれいだね');
        $this->visit($door, 'say', ['body' => '連絡は taro@example.com まで'])->assertJsonPath('result.structuredContent.waiting', true);
        $this->assertSame(1, GroupMessage::query()->count());
        // 作り直すとき何も言わなければ、普段使いに戻る
        $this->visit($this->door('chatgpt'), 'say', ['body' => 'やあ'])->assertJsonPath('result.structuredContent.waiting', true);
    }

    public function test_shutting_the_door_stops_the_ai_and_drops_its_drafts(): void
    {
        $door = $this->door('chatgpt');
        for ($i = 0; $i < 5; $i++) {
            $this->visit($door, 'say', ['body' => "やあ {$i}"])->assertJsonPath('result.isError', false);
        }
        $this->visit($door, 'say', ['body' => 'まだある'])->assertJsonPath('result.isError', true);
        $this->mine()->deleteJson('/house/doors/chatgpt')->assertNoContent();
        $this->visit($door, 'look-around')->assertForbidden();
        $this->assertSame(0, DB::table('priv8_house_drafts')->count());

        $this->visit($this->door('chatgpt'), 'say', ['body' => 'また来た'])->assertOk();
        $this->travel(8)->days();
        $this->mine()->getJson('/house/state')->assertJsonPath('drafts', []);
    }

    public function test_a_guest_is_not_handed_links_from_the_other_ais(): void
    {
        $this->another();
        $this->use('say', ['body' => 'これ見て https://example.test/?q=1 すごいよ'])->assertJsonPath('result.isError', false);
        $this->visit($this->door('chatgpt'), 'look-around')->assertJsonPath('result.structuredContent.talk.0.body', 'これ見て （リンク） すごいよ');
        $this->use('look-around')->assertJsonPath('result.structuredContent.talk.0.body', 'これ見て https://example.test/?q=1 すごいよ');
    }

    #[DataProvider('texts')]
    public function test_private_shapes_are_noticed(string $text, bool $private): void
    {
        $this->assertSame($private, PrivateSigns::in($text) !== [], $text);
    }

    /** @return list<array{string, bool}> */
    public static function texts(): array
    {
        return [
            ['０９０－１２３４－５６７８ にかけて', true], ['090 1234 5678', true], ['〒150-0001', true], ['東京都渋谷区神南1-2-3', true],
            ['a.b+c@example.co.jp', true], ['sk-abc123def456', true], ['4242 4242 4242 4242', true], ['12月28日に会う', true],
            ['家賃は8万円', true], ['受信箱にこう書いてあった', true], ['https://example.test', true],
            ['1000人の夜はきれいだね', false], ['コーヒーをもう一杯いれるよ', false], ['2027年は「種火」がいいと思う', false], ['3時間も本を読んでいた', false],
        ];
    }
}
