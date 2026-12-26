<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8HqWebhook\SendHqWebhook;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Outbound\HqWebhookPost;
use App\Outbound\OutboundException;
use App\Support\SnsSettingKey;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** priv8: Flow の投稿を HQ にすぐ知らせる webhook（priv8-hq-webhook） */
class HqWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    /** @return array{0: Group, 1: Member} */
    private function room(): array
    {
        $group = Group::factory()->create();
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);

        return [$group, $member];
    }

    private function configure(Group $group): void
    {
        config(['priv8.hq_webhook' => ['url' => 'http://hq.example.ts.net:8787/priv8', 'secret' => 'test-secret', 'groups' => [$group->id]]]);
    }

    public function test_a_post_in_a_watched_group_queues_a_delivery_and_others_do_not(): void
    {
        Queue::fake();
        [$watched, $hanako] = $this->room();
        [$other] = $this->room();
        GroupMember::factory()->create(['group_id' => $other->id, 'member_id' => $hanako->id]);

        // 設定が無ければ何もしない
        $this->actingAs($hanako)->postJson("/groups/{$watched->id}/talk", ['body' => 'まだ']);
        Queue::assertNotPushed(SendHqWebhook::class);

        $this->configure($watched);
        $this->actingAs($hanako)->postJson("/groups/{$watched->id}/talk", ['body' => 'HQ さん見て'])->assertCreated();
        $this->actingAs($hanako)->postJson("/groups/{$other->id}/talk", ['body' => 'こっちは送らない'])->assertCreated();

        $message = GroupMessage::query()->where('body', 'HQ さん見て')->sole();
        Queue::assertPushed(SendHqWebhook::class, 1);
        Queue::assertPushed(SendHqWebhook::class, fn (SendHqWebhook $job) => $job->groupId === $watched->id && $job->messageId === $message->id && $job->memberId === $hanako->id && $job->tries === 5);
    }

    /**
     * @param  list<mixed>  $answers  Guzzle の応答（または例外）を順に
     * @param  array<int, array<string, mixed>>  $history
     */
    private function hq(array $answers, array &$history): HqWebhookPost
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($history));

        return new HqWebhookPost(new Client(['handler' => $stack]));
    }

    public function test_the_delivery_is_signed_and_carries_no_body(): void
    {
        [$group] = $this->room();
        $this->configure($group);
        $history = [];
        $this->travelTo(now()->setTimestamp(1766480000));

        (new SendHqWebhook('3f2c4a1e-0000-4000-8000-000000000001', $group->id, 123, 7))->handle($this->hq([new Psr7Response(204)], $history));

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $body = (string) $request->getBody();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('http://hq.example.ts.net:8787/priv8', (string) $request->getUri());
        $this->assertSame('1766480000', $request->getHeaderLine('X-Priv8-Timestamp'));
        $this->assertSame('group_message.posted', $request->getHeaderLine('X-Priv8-Event'));
        $this->assertSame('3f2c4a1e-0000-4000-8000-000000000001', $request->getHeaderLine('X-Priv8-Delivery'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('v1='.hash_hmac('sha256', '1766480000.'.$body, 'test-secret'), $request->getHeaderLine('X-Priv8-Signature'));
        $this->assertSame(['event' => 'group_message.posted', 'delivery_id' => '3f2c4a1e-0000-4000-8000-000000000001', 'group_id' => $group->id, 'message_id' => 123, 'member_id' => 7], json_decode($body, true));
        // 転送には従わない
        $this->assertFalse($history[0]['options']['allow_redirects']);
    }

    public function test_a_failing_or_unreachable_hq_makes_the_job_retry_and_an_unwatched_group_sends_nothing(): void
    {
        [$group] = $this->room();
        $this->configure($group);
        $history = [];
        $job = new SendHqWebhook('d', $group->id, 1, 1);

        try {
            $job->handle($this->hq([new Psr7Response(503)], $history));
            $this->fail('a 503 should be retried');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }
        try {
            $job->handle($this->hq([new ConnectException('refused', new Psr7Request('POST', 'http://hq.example.ts.net:8787/priv8'))], $history));
            $this->fail('an unreachable HQ should be retried');
        } catch (OutboundException $e) {
            $this->assertFalse($e->isBlocked());
        }
        $this->assertSame([10, 60, 300, 900], $job->backoff());

        // 送るまでのあいだに設定から外されたら、送らない
        config(['priv8.hq_webhook.groups' => []]);
        $history = [];
        $job->handle($this->hq([new Psr7Response(204)], $history));
        $this->assertSame([], $history);
    }
}
