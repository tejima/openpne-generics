<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Blueprint\Blueprint;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** 見取り図（章 day3）: 紹介文を渡すと案が描かれ、オーナーが選んで、ひと押しで建つ */
class BlueprintTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = "みずおと井戸の会は、村に井戸を贈る会です。\n活動報告会は 2027 年 1 月 24 日（日）14 時から。";

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'priv8.blueprint' => true, 'priv8.manager_look' => true, 'priv8.secret_room' => true, 'priv8.manager_ask' => true, 'priv8.basic_pages' => true]);
        $this->owner = Member::factory()->create(['admin_granted_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function draw(?array $items = null, ?Member $by = null): array
    {
        Artisan::call('priv8:kit:make', ['kind' => 'blueprint', 'spec' => json_encode(['title' => '井戸の会', 'source' => self::SOURCE, 'missing' => ['会費'], 'items' => $items ?? [
            ['kind' => 'event', 'group' => 'お知らせ', 'title' => '活動報告会', 'date' => '2027-01-24', 'time' => '14:00', 'place' => '市民センター', 'from' => '活動報告会は 2027年1月24日'],
            ['kind' => 'topic', 'group' => 'お知らせ', 'title' => 'ようこそ', 'content' => '村に井戸を贈る会です。', 'from' => '会員は千人です'],
            ['kind' => 'group', 'name' => 'お知らせ', 'everyone' => true, 'from' => null],
            ['kind' => 'group', 'name' => '事務局', 'secret' => true, 'from' => null],
            ['kind' => 'name', 'value' => 'みずおと井戸の会', 'from' => 'みずおと井戸の会'],
            ['kind' => 'name', 'value' => '二つめの名前'],
            ['kind' => 'event', 'group' => 'お知らせ', 'title' => '日にちの無い会', 'date' => '来月'],
            ['kind' => 'rocket'],
        ]], JSON_UNESCAPED_UNICODE), '--by' => (string) ($by ?? $this->owner)->id, '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(trim(Artisan::output()), true)['results'][0];
    }

    public function test_drawing_makes_nothing_and_says_where_each_part_came_from(): void
    {
        $result = $this->draw();
        $blueprint = Blueprint::query()->sole();

        $this->assertSame('done', $result['outcome']);
        $this->assertStringContainsString('/blueprint/'.$blueprint->id, $result['message']);
        $this->assertSame(0, Group::query()->count());
        // 建てる順に並び、形の崩れたものと二つめの名前は無い
        $this->assertSame(['name', 'group', 'group', 'topic', 'event'], array_column($blueprint->items, 'kind'));
        // 紹介文に無い「もとの文」は、もとの文として見せない
        $this->assertSame(['みずおと井戸の会', null, null, null, '活動報告会は 2027年1月24日'], array_column($blueprint->items, 'from'));
        $this->actingAs($this->owner)->get($blueprint->url())->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->component('blueprint/show')->has('blueprint.items', 5)->where('blueprint.missing', ['会費']));
    }

    public function test_a_number_or_promise_the_text_does_not_have_is_pointed_out(): void
    {
        $this->draw([
            ['kind' => 'stock', 'title' => '約束', 'content' => "２０２７年1月24日（日）14時から。\n見回りは月1回、4日前まで。どなたでも、誰でも。"],
            ['kind' => 'stock', 'title' => '予定', 'content' => '活動報告会は 1 月 24 日です。'],
        ]);
        $items = Blueprint::query()->sole()->items;
        $this->assertSame(['月1回', '4日', 'どなたでも', '誰でも'], $items[0]['odd']);
        $this->assertArrayNotHasKey('odd', $items[1]);
    }

    public function test_only_what_the_owner_chose_is_built_and_never_twice(): void
    {
        $this->draw();
        $blueprint = Blueprint::query()->sole();
        $this->actingAs($this->owner)->post($blueprint->url(), ['items' => [0, 1, 4]])->assertRedirect($blueprint->url());

        $this->assertSame('みずおと井戸の会', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
        $group = Group::query()->sole();
        $this->assertSame(['お知らせ', true], [$group->name, (bool) $group->is_default]);
        $event = GroupEvent::query()->sole();
        $this->assertSame(['活動報告会', '2027-01-24', '市民センター'], [$event->name, $event->open_date->format('Y-m-d'), $event->area]);
        $this->assertSame(0, GroupTopic::query()->count());
        $this->assertSame('/events/'.$event->id, $blueprint->refresh()->items[4]['result']['url']);

        $this->post($blueprint->url(), ['items' => [0, 1, 3, 4]])->assertRedirect();
        $this->assertSame([1, 1, 1], [Group::query()->count(), GroupEvent::query()->count(), GroupTopic::query()->count()]);
        $this->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('notices.items.0.title', 'ようこそ')->where('notices.events.0.name', '活動報告会'));
    }

    public function test_what_the_owner_puts_off_is_remembered_and_can_be_made_later(): void
    {
        $this->draw();
        $blueprint = Blueprint::query()->sole();
        $this->actingAs($this->owner)->post($blueprint->url(), ['items' => [], 'later' => [0, 1]])->assertRedirect();
        $this->assertSame([true, true, false], array_column(array_slice($blueprint->refresh()->items, 0, 3), 'later'));
        $this->assertSame([0, null], [Group::query()->count(), $blueprint->built_at]);

        $this->post($blueprint->url(), ['items' => [1], 'later' => []])->assertRedirect();
        $this->assertSame([true, false], array_column(array_slice($blueprint->refresh()->items, 0, 2), 'later'));
        $this->assertSame('お知らせ', Group::query()->sole()->name);
        $this->post($blueprint->url(), ['items' => [99]])->assertSessionHasErrors('items.0');
    }

    public function test_a_room_for_a_few_is_hidden_from_the_rest(): void
    {
        $this->draw();
        $this->actingAs($this->owner)->post(Blueprint::query()->sole()->url(), ['items' => [2]]);
        $this->assertSame(1, SecretRooms::revealing(fn (): int => Group::query()->count()));
        $this->assertTrue(SecretRooms::is(SecretRooms::revealing(fn (): int => (int) Group::query()->sole()->id)));
        // 隠した部屋を作れない SNS では、だれでも入れる部屋にせず、案から外す
        config(['priv8.secret_room' => false]);
        $this->assertStringContainsString('中身 4 つ', $this->draw()['message']);
    }

    public function test_a_part_that_cannot_be_built_says_why_and_the_rest_stands(): void
    {
        $this->draw();
        $blueprint = Blueprint::query()->sole();
        $this->actingAs($this->owner)->post($blueprint->url(), ['items' => [0, 3]])->assertRedirect();
        $items = $blueprint->refresh()->items;
        $this->assertTrue($items[0]['result']['ok']);
        $this->assertFalse($items[3]['result']['ok']);
        $this->assertStringContainsString('お知らせ', $items[3]['result']['note']);
    }

    public function test_nobody_but_the_owner_sees_or_builds_it(): void
    {
        $member = Member::factory()->create();
        $this->assertSame('refused', $this->draw(by: $member)['outcome']);
        $this->assertSame('refused', $this->draw([['kind' => 'rocket']])['outcome']);
        $this->draw();
        $url = Blueprint::query()->sole()->url();
        $this->get($url)->assertRedirect();
        $this->actingAs($member)->get($url)->assertNotFound();
        $this->post($url, ['items' => [0]])->assertNotFound();
        $this->actingAs(Member::factory()->create(['admin_granted_at' => now()]))->get($url)->assertNotFound();
        config(['priv8.blueprint' => false]);
        $this->actingAs($this->owner)->get($url)->assertNotFound();
        $this->assertSame('refused', $this->draw()['outcome']);
    }

    public function test_the_manager_is_asked_to_draw_only_for_a_long_text_and_the_link_is_never_lost(): void
    {
        $run = fn (string $mode, array $in): string => Process::input((string) json_encode($in))->run([PHP_BINARY, base_path('.agents/skills/openpne-local/scripts/responder.php'), $mode])->output();
        $c = ['owner_id' => 1, 'ai_id' => 2, 'member_id' => 1, 'member_name' => 'オーナー', 'kind' => 'room', 'ai_name' => '管理人', 'body' => str_repeat(self::SOURCE, 3), 'before' => [], 'url' => 'http://localhost', 'blueprint' => true];
        $this->assertStringContainsString('"kind": "blueprint"', $run('prompt', $c));
        $this->assertStringNotContainsString('"kind": "blueprint"', $run('prompt', ['body' => 'こんにちは'] + $c));
        $this->assertStringNotContainsString('"kind": "blueprint"', $run('prompt', ['blueprint' => false] + $c));

        // 呼び名だけを決めて終わらず、紹介文を貼ってもらうよう誘う
        $named = ['answer' => (string) json_encode(['reply' => '了解です、変えました。', 'settings' => ['owner_name' => '事務局長'], 'groups' => []])];
        $said = fn (array $c): string => (string) base64_decode((string) preg_replace('/.*^reply\t(\S+).*/ms', '$1', $run('actions', ['context' => $c] + $named)));
        $this->assertStringContainsString('紹介文があれば、丸ごと', $said(['asks_name' => true] + $c));
        $this->assertSame('了解です、変えました。', $said(['asks_name' => false] + $c));
        $this->assertSame('了解です、変えました。', $said(['asks_name' => true, 'blueprint' => false] + $c));

        // もとの文は、AI に書き写させず、書き込みから付ける
        $args = explode("\0", $run('group-args', ['op' => ['op' => 'make', 'kind' => 'blueprint', 'spec' => ['title' => '会', 'items' => []]], 'context' => $c]));
        $this->assertSame($c['body'], json_decode((string) end($args), true)['source']);

        // 描いただけなのに、名前や色を先に変えない。変えたとも言わせない
        $answer = (string) json_encode(['reply' => '', 'settings' => ['sns_name' => '井戸の会'], 'groups' => [['op' => 'create', 'name' => '部屋'], ['op' => 'make', 'kind' => 'blueprint', 'spec' => ['title' => '会', 'items' => []]]]]);
        $did = $run('actions', ['context' => $c, 'answer' => $answer]);
        $this->assertSame([1, 0], [substr_count($did, "group\t"), substr_count($did, "setting\t")]);
        $this->assertStringContainsString('見取り図を描いただけ', $run('followup', ['context' => $c, 'answer' => $answer, 'done' => '', 'failed' => '']));

        $final = $run('final', ['reply' => '', 'answer' => '{"reply": "見取り図を描きました！"}', 'done' => '- 描きました。 http://localhost/blueprint/3', 'failed' => '']);
        $this->assertStringContainsString('http://localhost/blueprint/3', $final);
    }
}
