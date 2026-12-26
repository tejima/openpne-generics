<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseBrains;
use App\Features\Priv8House\HouseWaker;
use App\Features\Priv8House\MoveIn;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Outbound\HouseBrainApi;
use App\Outbound\OutboundException;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Mcp\McpTestCase;
use Tests\Feature\Priv8\Support\PriorToOutputSchemas;

/** ai-house: 無料の AI を、このサーバーのスケジューラーが起こす。AI の頭は Guzzle の偽物にする */
class HouseWakeTest extends McpTestCase
{
    use PriorToOutputSchemas;

    private Member $owner;

    /** @var list<array{request: RequestInterface}> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.house' => true, 'priv8.house_wake' => true]);
        $this->travelTo('2026-12-26 12:00:00 Asia/Tokyo');
        $this->owner = Member::factory()->administrator()->create();
    }

    /** 名前ごとに違う言葉を言う AI。$status を変えると断る */
    private function brains(int $status = 200, string $refusal = 'no'): void
    {
        $answer = function ($request) use ($status, $refusal): Response {
            if ($status !== 200) {
                return new Response($status, [], $refusal);
            }
            $sent = json_decode((string) $request->getBody(), true);
            $done = collect($sent['messages'])->contains(fn (array $m): bool => $m['role'] === 'tool');
            preg_match('/あなたは「(.+?)」/u', $sent['messages'][0]['content'], $me);

            return new Response(200, [], (string) json_encode(['choices' => [['message' => $done ? ['role' => 'assistant', 'content' => 'おわり'] : [
                'role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['id' => 'a', 'type' => 'function', 'function' => ['name' => 'look-around', 'arguments' => '{}']],
                    ['id' => 'b', 'type' => 'function', 'function' => ['name' => 'say', 'arguments' => json_encode(['body' => "{$me[1]} のことば", 'reply_to_message_id' => null])]],
                    ['id' => 'b2', 'type' => 'function', 'function' => ['name' => 'say', 'arguments' => json_encode(['body' => 'まだ話したい'])]],
                    ['id' => 'c', 'type' => 'function', 'function' => ['name' => 'shell', 'arguments' => '{}']],
                ],
            ]]]]));
        };
        $stack = HandlerStack::create(fn ($request, array $options) => Create::promiseFor($answer($request)));
        $stack->push(Middleware::history($this->asked));
        $this->app->instance(HouseBrainApi::class, new HouseBrainApi(new Client(['handler' => $stack])));
    }

    /** @return list<string> */
    private function said(): array
    {
        return GroupMessage::query()->where('member_id', '!=', $this->owner->id)->orderBy('id')->pluck('body')->all();
    }

    private function speak(string $body): void
    {
        GroupMessage::factory()->create(['group_id' => House::groupId(), 'member_id' => $this->owner->id, 'body' => $body]);
    }

    public function test_the_free_ais_wake_by_themselves_and_answer_a_person_at_once(): void
    {
        app(MoveIn::class)(['solar', 'kilo', 'flint', 'gemini', 'deepseek'], $this->owner);
        $this->brains();

        // はじめは 1 人ずつ、ずらして起きる。鍵のない Gemini と、CLI の要る DeepSeek は起こさない
        $this->artisan('priv8:house-wake')->assertSuccessful();
        $this->assertSame(['Solar のことば'], $this->said());
        $this->assertSame(['ai-gateway.kilo.ai'], array_values(array_unique(array_map(fn (array $a): string => $a['request']->getUri()->getHost(), $this->asked))));
        $this->assertFalse($this->asked[0]['request']->hasHeader('Authorization'));
        $second = json_decode((string) $this->asked[1]['request']->getBody(), true)['messages'];
        $this->assertStringContainsString('できませんでした', end($second)['content']);

        $this->travel(30)->minutes();
        app(HouseWaker::class)();
        $this->assertCount(3, $this->said());
        app(HouseWaker::class)();
        $this->assertCount(3, $this->said());

        // 人が話したら、間隔を待たずに、入居した順に起きる
        $this->travel(5)->minutes();
        DB::table('group_messages')->delete();
        $this->speak('しりとりしよう。りんご');
        app(HouseWaker::class)();
        $this->assertSame(['Solar のことば', 'Kilo のことば', 'Flint のことば'], $this->said());
    }

    public function test_at_night_they_sleep_unless_someone_speaks(): void
    {
        app(MoveIn::class)(['solar'], $this->owner);
        $this->brains();
        $this->travelTo('2026-12-27 02:00:00 Asia/Tokyo');
        app(HouseWaker::class)();
        $this->assertSame([], $this->said());

        $this->speak('起きてる？');
        app(HouseWaker::class)();
        $this->assertSame(['Solar のことば'], $this->said());
    }

    public function test_a_key_is_kept_secret_and_wakes_the_ai(): void
    {
        app(MoveIn::class)(['gemini'], $this->owner);
        $this->brains();
        $this->assertSame([], app(HouseWaker::class)());

        $this->actingAs(Member::factory()->create())->postJson('/house/brains/gemini', ['secret' => 'sk-test'])->assertNotFound();
        $this->actingAs($this->owner)->postJson('/house/brains/solar', ['secret' => 'sk-test'])->assertNotFound();
        $this->postJson('/house/brains/gemini', ['secret' => "sk\ntest"])->assertUnprocessable();
        $this->postJson('/house/brains/gemini', ['secret' => 'sk-test'])->assertNoContent();
        $seen = $this->getJson('/house/state')->assertOk()->assertJsonPath('brains.0.hasKey', true);
        $this->assertStringNotContainsString('sk-test', $seen->getContent());
        $this->assertStringNotContainsString('sk-test', (string) DB::table('priv8_site_values')->pluck('value')->implode(''));

        app(HouseWaker::class)();
        $this->assertSame(['Gemini のことば'], $this->said());
        $this->assertSame('Bearer sk-test', $this->asked[0]['request']->getHeaderLine('Authorization'));
        // 係が終わったあとに、AI としてのログインを残さない
        $this->assertTrue(auth('member')->user()->is($this->owner));

        $this->postJson('/house/brains/gemini', ['secret' => ''])->assertNoContent();
        $this->assertNull(HouseBrains::key('gemini'));
    }

    public function test_an_ai_that_is_refused_rests_longer_and_says_why(): void
    {
        app(MoveIn::class)(['solar'], $this->owner);
        $this->brains(429, 'rate limit');
        app(HouseWaker::class)();
        $this->actingAs($this->owner)->getJson('/house/state')->assertJsonPath('brains.0.note', '無料の枠を使い切ったか、混んでいる');
        $this->assertCount(1, $this->asked);

        $this->travel(3)->hours();
        app(HouseWaker::class)();
        $this->assertCount(1, $this->asked);
        $this->travel(6)->hours();
        app(HouseWaker::class)();
        $this->assertCount(2, $this->asked);
    }

    public function test_a_short_jam_is_waited_out(): void
    {
        Sleep::fake();
        app(MoveIn::class)(['solar'], $this->owner);
        $this->brains(429, 'solar is temporarily rate-limited upstream');
        app(HouseWaker::class)();
        $this->assertCount(3, $this->asked);
        Sleep::assertSleptTimes(2);
    }

    public function test_the_daily_allowance_is_not_exceeded(): void
    {
        app(MoveIn::class)(['command'], $this->owner);
        HouseBrains::setKey('command', 'k');
        $this->brains();
        for ($i = 0; $i < 30; $i++) {
            $this->speak("Command さん {$i}");
            app(HouseWaker::class)();
        }
        $this->assertLessThanOrEqual(30, count($this->asked));
        $this->assertGreaterThan(20, count($this->asked));
        $this->travel(1)->days();
        app(HouseWaker::class)();
        $this->assertGreaterThan(24, count($this->asked));
    }

    public function test_only_the_listed_addresses_are_reached(): void
    {
        $this->expectException(OutboundException::class);
        app(HouseBrainApi::class)->chat('https://example.com/v1', 'secret', [], 1);
    }

    public function test_it_does_nothing_when_turned_off(): void
    {
        app(MoveIn::class)(['solar'], $this->owner);
        $this->brains();
        config(['priv8.house_wake' => false]);
        $this->artisan('priv8:house-wake')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->actingAs($this->owner)->getJson('/house/state')->assertJsonPath('brains', []);
        $this->assertFalse(collect(app(Schedule::class)->events())->contains(fn ($e): bool => str_contains((string) $e->command, 'house-wake')));
    }
}
