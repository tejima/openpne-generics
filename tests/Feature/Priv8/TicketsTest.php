<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8Nav\NavMenu;
use App\Features\Priv8Tickets\Actions\ReleaseStaleTicketOrders;
use App\Features\Priv8Tickets\Payjp;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketEvent;
use App\Features\Priv8Tickets\TicketNoticeNotification;
use App\Features\Priv8Tickets\TicketOrder;
use App\Features\Priv8Tickets\TicketPurchasedNotification;
use App\Features\Priv8Tickets\TicketTransfer;
use App\Features\Priv8Tickets\TicketType;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Outbound\OutboundException;
use App\Outbound\PayjpApi;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** priv8: チケット購入（App\Features\Priv8Tickets、/tickets）。Pay.jp は PayjpApi に Guzzle の MockHandler を入れて偽物にする。 */
class TicketsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.tickets' => true, 'priv8.payjp' => ['public_key' => 'pk_test_x', 'secret_key' => 'sk_test_x', 'allow_live' => false]]);
    }

    private function event(array $over = []): TicketEvent
    {
        $event = TicketEvent::query()->create($over + [
            'title' => '湖畔の手づくり祭 2027',
            'status' => TicketEvent::STATUS_OPEN,
            'max_per_member' => 4,
            'agreements' => ['10の原則を読みました'],
        ]);
        $event->types()->create(['name' => '一般', 'price' => 15000, 'capacity' => 2, 'admission' => true, 'sort' => 0]);
        $event->types()->create(['name' => '駐車券', 'price' => 3000, 'capacity' => 10, 'max_per_order' => 1, 'admission' => false, 'sort' => 1]);
        $event->types()->create(['name' => 'Kids', 'price' => 0, 'admission' => true, 'sort' => 2]);

        return $event;
    }

    private function type(TicketEvent $event, string $name): TicketType
    {
        return $event->types()->where('name', $name)->sole();
    }

    /** @var list<array{request: RequestInterface}> Pay.jp に送ったもの */
    private array $sent = [];

    /** Pay.jp を偽物にする。null なら呼ばれたら失敗する（何も送らないことを確かめる） */
    private function fakePayjp(?bool $paid = true, ?array $responses = null): void
    {
        $this->sent = [];
        $responses ??= $paid === null ? [] : array_fill(0, 10, $paid
            ? new Response(200, [], (string) json_encode(['id' => 'ch_test_1', 'paid' => true]))
            : new Response(402, [], (string) json_encode(['error' => ['message' => 'Card declined', 'code' => 'card_declined']])));
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(PayjpApi::class, new PayjpApi(new Client(['handler' => $stack])));
    }

    private function buy(Member $member, TicketEvent $event, array $quantities, array $over = [])
    {
        return $this->actingAs($member)->post("/tickets/{$event->id}/purchase", $over + [
            'quantities' => $quantities,
            'attendeeNames' => [],
            'name' => '大家',
            'email' => 'buyer@example.com',
            'agreed' => [0],
            'token' => 'tok_test',
        ]);
    }

    public function test_a_guest_is_sent_to_the_login_and_the_switch_off_answers_404(): void
    {
        $this->get('/tickets')->assertRedirect();
        config(['priv8.tickets' => false]);
        $this->actingAs(Member::factory()->create())->get('/tickets')->assertNotFound();
    }

    public function test_a_member_buys_with_payjp_and_gets_numbered_tickets(): void
    {
        $this->fakePayjp();
        $member = Member::factory()->create();
        $event = $this->event();
        $general = $this->type($event, '一般');
        $parking = $this->type($event, '駐車券');

        $this->buy($member, $event, [$general->id => 1, $parking->id => 1], ['attendeeNames' => ['大家 花子']])
            ->assertSessionHasNoErrors()->assertRedirect();

        $order = TicketOrder::query()->sole();
        $this->assertSame(TicketOrder::STATUS_PAID, $order->status);
        $this->assertSame(18000, $order->amount);
        $this->assertSame('ch_test_1', $order->payjp_charge_id);
        $tickets = Ticket::query()->orderBy('id')->get();
        $this->assertCount(2, $tickets);
        $this->assertSame([Ticket::STATUS_VALID, Ticket::STATUS_VALID], $tickets->pluck('status')->all());
        $this->assertSame('大家 花子', $tickets[0]->attendee_name);
        $this->assertMatchesRegularExpression('/^T-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $tickets[0]->code);
        $this->assertCount(1, $this->sent);
        $request = $this->sent[0]['request'];
        parse_str((string) $request->getBody(), $form);
        $this->assertSame('https://api.pay.jp/v1/charges', (string) $request->getUri());
        $this->assertSame(['18000', 'tok_test', 'jpy'], [$form['amount'], $form['card'], $form['currency']]);
        $this->assertSame("priv8-ticket-order-{$order->id}", $request->getHeaderLine('Idempotency-Key'));
        $this->assertSame('Basic '.base64_encode('sk_test_x:'), $request->getHeaderLine('Authorization'));

        $this->actingAs($member)->get('/tickets/mine')
            ->assertInertia(fn (AssertableInertia $p) => $p->component('tickets/mine')->has('tickets', 2)->where('tickets.0.event.title', '湖畔の手づくり祭 2027'));
    }

    public function test_a_declined_card_releases_the_stock(): void
    {
        $this->fakePayjp(false);
        $member = Member::factory()->create();
        $event = $this->event();
        $general = $this->type($event, '一般');

        $this->buy($member, $event, [$general->id => 2])->assertSessionHasErrors('card');

        $this->assertSame(TicketOrder::STATUS_FAILED, TicketOrder::query()->sole()->status);
        $this->assertSame(0, $general->takenCount());
    }

    public function test_free_tickets_need_no_card_and_no_payjp(): void
    {
        $this->fakePayjp(null);
        config(['priv8.payjp' => ['public_key' => '', 'secret_key' => '', 'allow_live' => false]]);
        $member = Member::factory()->create();
        $event = $this->event();

        $this->buy($member, $event, [$this->type($event, 'Kids')->id => 2], ['token' => null])->assertSessionHasNoErrors();

        $this->assertSame(TicketOrder::STATUS_PAID, TicketOrder::query()->sole()->status);
        $this->assertSame([], $this->sent);
    }

    public function test_without_keys_a_paid_ticket_is_refused_with_a_notice(): void
    {
        $this->fakePayjp(null);
        config(['priv8.payjp' => ['public_key' => '', 'secret_key' => '', 'allow_live' => false]]);
        $member = Member::factory()->create();
        $event = $this->event();

        $this->actingAs($member)->get("/tickets/{$event->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p->component('tickets/show')->where('payjp.publicKey', null)->where('payjp.disabledReason', fn ($r) => str_contains((string) $r, '鍵')));
        $this->buy($member, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasErrors('card');
        $this->assertSame([], $this->sent);
        $this->assertSame(0, Ticket::query()->where('status', Ticket::STATUS_VALID)->count());
    }

    public function test_live_keys_are_not_used_unless_allowed(): void
    {
        $this->fakePayjp(null);
        config(['priv8.payjp' => ['public_key' => 'pk_live_x', 'secret_key' => 'sk_live_x', 'allow_live' => false]]);
        $member = Member::factory()->create();
        $event = $this->event();

        $this->buy($member, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasErrors('card');
        $this->assertSame([], $this->sent);
    }

    public function test_sold_out_sales_window_and_per_member_limits(): void
    {
        $this->fakePayjp();
        $event = $this->event(['max_per_member' => 3]);
        $general = $this->type($event, '一般');
        $kids = $this->type($event, 'Kids');

        $this->buy(Member::factory()->create(), $event, [$general->id => 3])->assertSessionHasErrors('quantities');
        $this->buy(Member::factory()->create(), $event, [$general->id => 2])->assertSessionHasNoErrors();
        $this->buy(Member::factory()->create(), $event, [$general->id => 1])->assertSessionHasErrors('quantities');
        $this->assertSame(TicketType::SALE_SOLD_OUT, $general->refresh()->saleState());

        $member = Member::factory()->create();
        $this->buy($member, $event, [$kids->id => 3], ['token' => null])->assertSessionHasNoErrors();
        $this->buy($member, $event, [$kids->id => 1], ['token' => null])->assertSessionHasErrors('quantities');

        $kids->update(['sales_ends_at' => now()->subMinute()]);
        $this->buy(Member::factory()->create(), $event, [$kids->id => 1], ['token' => null])->assertSessionHasErrors('quantities');
        $kids->update(['sales_ends_at' => null, 'sales_starts_at' => now()->addDay()]);
        $this->buy(Member::factory()->create(), $event, [$kids->id => 1], ['token' => null])->assertSessionHasErrors('quantities');
    }

    public function test_parking_alone_is_refused_and_agreements_are_required(): void
    {
        $this->fakePayjp();
        $member = Member::factory()->create();
        $event = $this->event();

        $this->buy($member, $event, [$this->type($event, '駐車券')->id => 1])->assertSessionHasErrors('quantities');
        $this->buy($member, $event, [$this->type($event, '一般')->id => 1], ['agreed' => []])->assertSessionHasErrors('agreed');
        $this->assertSame(0, TicketOrder::query()->count());
    }

    public function test_only_members_of_the_group_buy_a_group_only_event_and_drafts_are_hidden(): void
    {
        $this->fakePayjp();
        $group = Group::factory()->create();
        $inside = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $inside->id]);
        $outside = Member::factory()->create();
        $event = $this->event(['group_id' => $group->id, 'audience' => TicketEvent::AUDIENCE_GROUP]);

        $this->actingAs($outside)->get("/tickets/{$event->id}")->assertNotFound();
        $this->buy($outside, $event, [$this->type($event, '一般')->id => 1])->assertNotFound();
        $this->buy($inside, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasNoErrors();

        $draft = $this->event(['status' => TicketEvent::STATUS_DRAFT]);
        $this->actingAs($inside)->get("/tickets/{$draft->id}")->assertNotFound();
    }

    public function test_an_ai_account_cannot_buy(): void
    {
        $this->fakePayjp();
        $owner = Member::factory()->create();
        $ai = Member::factory()->aiAccount($owner)->create();
        $event = $this->event();

        $this->buy($ai, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasErrors('quantities');
    }

    public function test_site_admins_and_group_admins_create_and_manage_events(): void
    {
        $plain = Member::factory()->create();
        $this->actingAs($plain)->post('/tickets/create')->assertForbidden();

        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin)->post('/tickets/create')->assertRedirect();
        $event = TicketEvent::query()->sole();
        $this->assertSame(TicketEvent::STATUS_DRAFT, $event->status);
        $this->assertGreaterThan(3, $event->types()->count());
        $this->actingAs($plain)->get("/tickets/{$event->id}/manage")->assertNotFound();

        $group = Group::factory()->create();
        $leader = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $leader->id, 'role' => GroupRole::Admin]);
        $this->actingAs($leader)->post('/tickets/create', ['groupId' => $group->id])->assertRedirect();
        $groupEvent = TicketEvent::query()->where('group_id', $group->id)->sole();
        $this->actingAs($leader)->get("/tickets/{$groupEvent->id}/manage")
            ->assertInertia(fn (AssertableInertia $p) => $p->component('tickets/manage')->where('event.id', $groupEvent->id));
        $this->actingAs($leader)->get("/tickets/{$event->id}/manage")->assertNotFound();
    }

    public function test_saving_replaces_types_and_hides_sold_ones_instead_of_deleting(): void
    {
        $member = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $kids = $this->type($event, 'Kids');
        $this->buy($member, $event, [$kids->id => 1], ['token' => null])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post("/tickets/{$event->id}/manage", [
            'title' => 'まつり 2027',
            'audience' => 'members',
            'maxPerMember' => 6,
            'startsAt' => '2027-10-07T12:00:00+09:00',
            'agreements' => ['同意1', ''],
            'types' => [['id' => null, 'name' => '早割', 'price' => 12000, 'capacity' => 50, 'admission' => true]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $event->refresh();
        $this->assertSame('まつり 2027', $event->title);
        $this->assertSame(['同意1'], $event->agreementList());
        // 日本時間の 12:00 は、そのままの時刻で読み戻せる（時差の分ずれない）
        $this->assertSame('2027-10-07 12:00', $event->starts_at->timezone('Asia/Tokyo')->format('Y-m-d H:i'));
        $this->assertTrue($kids->refresh()->hidden);
        $this->assertSame(['Kids', '早割'], $event->types()->pluck('name')->sort()->values()->all());

        $this->actingAs($admin)->post("/tickets/{$event->id}/manage", [
            'title' => 'まつり 2027', 'audience' => 'members', 'maxPerMember' => 6,
            'types' => [['name' => '安すぎ', 'price' => 10]],
        ])->assertSessionHasErrors('types.0.price');
    }

    public function test_checkin_marks_a_ticket_once(): void
    {
        $member = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $this->buy($member, $event, [$this->type($event, 'Kids')->id => 1], ['token' => null]);
        $code = Ticket::query()->sole()->code;

        $this->actingAs($admin)->post("/tickets/{$event->id}/checkin", ['code' => strtolower($code)])
            ->assertSessionHas('status');
        $this->actingAs($admin)->post("/tickets/{$event->id}/checkin", ['code' => $code])
            ->assertSessionHas('error');
        $this->actingAs($member)->post("/tickets/{$event->id}/checkin", ['code' => $code])->assertNotFound();
    }

    /** Pay.jp の口（行き先が api.pay.jp に決まっている）は、Payjp からしか使わない */
    public function test_the_payjp_api_seam_is_reachable_only_from_payjp(): void
    {
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace(app_path().'/', '', $file->getPathname());
            if (str_ends_with($relative, '.php') && ! in_array($relative, ['Outbound/PayjpApi.php', 'Features/Priv8Tickets/Payjp.php'], true)
                && str_contains((string) file_get_contents($file->getPathname()), 'PayjpApi')) {
                $offenders[] = $relative;
            }
        }
        $this->assertSame([], $offenders);

        $this->expectException(OutboundException::class);
        (new PayjpApi)->postForm('//evil.example/x', 'sk_test_x', []);
    }

    /** 決済待ちのまま止まった注文を作る（PurchaseTickets の途中で落ちた形） */
    private function stalePending(TicketEvent $event, Member $member, ?\DateTimeInterface $attemptedAt, int $minutesAgo = 31): TicketOrder
    {
        $order = TicketOrder::query()->create(['event_id' => $event->id, 'member_id' => $member->id, 'status' => TicketOrder::STATUS_PENDING,
            'amount' => 15000, 'details' => ['name' => '大家', 'email' => null, 'agreed' => []], 'charge_attempted_at' => $attemptedAt]);
        $order->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        Ticket::query()->create(['order_id' => $order->id, 'event_id' => $event->id, 'ticket_type_id' => $this->type($event, '一般')->id,
            'member_id' => $member->id, 'code' => Ticket::newCode(), 'price' => 15000, 'status' => Ticket::STATUS_RESERVED]);

        return $order;
    }

    public function test_stale_pending_orders_are_released_or_settled_by_asking_payjp(): void
    {
        Notification::fake();
        $event = $this->event();
        $member = Member::factory()->create();
        $neverCharged = $this->stalePending($event, $member, null);
        $young = $this->stalePending($event, $member, null, 5);
        $paid = $this->stalePending($event, $member, now()->subMinutes(31));
        $unpaid = $this->stalePending($event, $member, now()->subMinutes(31));
        $this->fakePayjp(responses: [
            new Response(200, [], (string) json_encode(['data' => [['id' => 'ch_found', 'paid' => true, 'refunded' => false, 'metadata' => ['order_id' => (string) $paid->id]]]])),
            new Response(200, [], (string) json_encode(['data' => [['id' => 'ch_other', 'paid' => true, 'metadata' => ['order_id' => '999']]]])),
        ]);

        $result = app(ReleaseStaleTicketOrders::class)();

        $this->assertSame(['released' => 2, 'settled' => 1, 'deferred' => 0], $result);
        $this->assertSame(TicketOrder::STATUS_FAILED, $neverCharged->refresh()->status);
        $this->assertSame(TicketOrder::STATUS_PENDING, $young->refresh()->status);
        $this->assertSame([TicketOrder::STATUS_PAID, 'ch_found'], [$paid->refresh()->status, $paid->payjp_charge_id]);
        $this->assertSame(Ticket::STATUS_VALID, $paid->tickets()->sole()->status);
        $this->assertSame(TicketOrder::STATUS_FAILED, $unpaid->refresh()->status);
        $this->assertSame(Ticket::STATUS_CANCELED, $unpaid->tickets()->sole()->status);
        // 一般の在庫 2 枚のうち、押さえているのは確定した1枚と、まだ若い注文の1枚
        $this->assertSame(2, $this->type($event, '一般')->takenCount());
        Notification::assertSentTo($member, TicketPurchasedNotification::class, fn ($n) => $n->orderId === $paid->id);
        parse_str((string) $this->sent[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('100', $query['limit']);
    }

    public function test_when_payjp_cannot_be_asked_the_order_waits_for_the_next_run(): void
    {
        $event = $this->event();
        $order = $this->stalePending($event, Member::factory()->create(), now()->subMinutes(40));
        $this->fakePayjp(responses: [new Response(500, [], '{}'), new Response(500, [], '{}')]);

        $this->assertSame(['released' => 0, 'settled' => 0, 'deferred' => 1], app(ReleaseStaleTicketOrders::class)());
        $this->assertSame(TicketOrder::STATUS_PENDING, $order->refresh()->status);
        $this->artisan('priv8:tickets-release-stale')->assertSuccessful();
    }

    public function test_a_purchase_sends_the_confirmation_mail_with_the_numbers(): void
    {
        Notification::fake();
        $this->fakePayjp();
        $member = Member::factory()->create(['email' => 'member@example.com']);
        $event = $this->event(['venue' => '湖畔公園', 'refund_policy' => '1か月前まで払い戻し']);

        $this->buy($member, $event, [$this->type($event, '一般')->id => 1], ['email' => 'other@example.com'])->assertSessionHasNoErrors();

        $order = TicketOrder::query()->sole();
        Notification::assertSentTo($member, TicketPurchasedNotification::class, function (TicketPurchasedNotification $n) use ($member, $order) {
            $mail = $n->toMail($member);
            $body = (string) ($mail->viewData['body'] ?? '');

            return $n->orderId === $order->id
                && str_contains($mail->subject, '湖畔の手づくり祭 2027')
                && str_contains($body, $order->tickets()->sole()->code)
                && str_contains($body, '湖畔公園') && str_contains($body, '¥15,000') && str_contains($body, '/tickets/mine');
        });
        Notification::assertSentOnDemand(TicketPurchasedNotification::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'other@example.com');
        // 失敗した購入ではメールを送らない
        $this->fakePayjp(false);
        $this->buy($member, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasErrors('card');
        Notification::assertSentTimes(TicketPurchasedNotification::class, 2);
    }

    public function test_my_tickets_carry_a_qr_of_the_number(): void
    {
        $member = Member::factory()->create();
        $event = $this->event();
        $this->buy($member, $event, [$this->type($event, 'Kids')->id => 1], ['token' => null]);

        $this->actingAs($member)->get('/tickets/mine')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('tickets.0.qr', fn ($qr) => str_starts_with((string) $qr, 'data:image/svg+xml;base64,')
                && str_contains((string) base64_decode(substr((string) $qr, 26)), '<svg')));
    }

    public function test_the_nav_shows_the_tickets_entry_without_touching_the_upstream_nav(): void
    {
        $member = Member::factory()->create();
        $hasEntry = fn () => collect(NavMenu::categories($member->fresh()))->flatMap(fn ($c) => $c['links'])->contains(fn ($l) => $l['url'] === '/tickets');
        // イベントが無いうちは、ふつうのメンバーには入口を出さない（メンバーのいるサイトで空の入口を見せない）
        $this->assertFalse($hasEntry());
        $this->assertTrue(collect(NavMenu::categories(Member::factory()->administrator()->create()))->flatMap(fn ($c) => $c['links'])->contains(fn ($l) => $l['url'] === '/tickets'));
        $this->event();
        $this->actingAs($member)->get('/tickets')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('priv8NavMenu', fn ($menu) => collect($menu)->flatMap(fn ($c) => $c['links'])->contains(fn ($l) => $l['url'] === '/tickets')));
        config(['priv8.tickets' => false]);
        $this->assertFalse($hasEntry());
    }

    public function test_the_fake_payment_only_works_on_a_local_machine(): void
    {
        config(['priv8.payjp' => ['public_key' => '', 'secret_key' => '', 'allow_live' => false, 'fake' => true]]);
        $this->assertFalse(Payjp::fake());
        $this->assertNull(Payjp::publicKey());
        $this->app['env'] = 'local';
        $this->assertTrue(Payjp::fake());
        $this->assertSame('fake', Payjp::publicKey());
    }

    private function payjpJson(int $status, array $body): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }

    /** 一般 1 枚を Pay.jp（偽物）で買った注文 */
    private function paidOrder(Member $buyer, TicketEvent $event): TicketOrder
    {
        $this->fakePayjp();
        $this->buy($buyer, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasNoErrors();

        return TicketOrder::query()->where('member_id', $buyer->id)->latest('id')->firstOrFail();
    }

    public function test_charges_ask_for_three_d_secure_and_finish_after_the_dialog(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $event = $this->event();
        $this->fakePayjp(responses: [
            $this->payjpJson(200, ['id' => 'ch_tds1', 'paid' => false, 'three_d_secure_status' => 'unverified']),
            $this->payjpJson(200, ['id' => 'ch_tds1', 'paid' => true, 'three_d_secure_status' => 'verified']),
        ]);

        $this->buy($member, $event, [$this->type($event, '一般')->id => 1])->assertSessionHasNoErrors()
            ->assertRedirect("/tickets/{$event->id}?tds=".TicketOrder::query()->sole()->id);

        $order = TicketOrder::query()->sole();
        $this->assertSame([TicketOrder::STATUS_PENDING, 'ch_tds1'], [$order->status, $order->payjp_charge_id]);
        parse_str((string) $this->sent[0]['request']->getBody(), $form);
        $this->assertSame('true', $form['three_d_secure']);
        $this->actingAs($member)->get("/tickets/{$event->id}?tds={$order->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p->where('pendingTds.chargeId', 'ch_tds1'));
        // ほかの人の注文は開けない
        $this->actingAs(Member::factory()->create())->post("/tickets/{$event->id}/orders/{$order->id}/three-d-secure")->assertNotFound();

        $this->actingAs($member)->post("/tickets/{$event->id}/orders/{$order->id}/three-d-secure")->assertRedirect("/tickets/mine?order={$order->id}");

        $this->assertSame(TicketOrder::STATUS_PAID, $order->refresh()->status);
        $this->assertSame('https://api.pay.jp/v1/charges/ch_tds1/tds_finish', (string) $this->sent[1]['request']->getUri());
        Notification::assertSentTo($member, TicketPurchasedNotification::class);
    }

    public function test_giving_up_three_d_secure_releases_the_stock(): void
    {
        $member = Member::factory()->create();
        $event = $this->event();
        $this->fakePayjp(responses: [$this->payjpJson(200, ['id' => 'ch_tds2', 'paid' => false, 'three_d_secure_status' => 'unverified'])]);
        $this->buy($member, $event, [$this->type($event, '一般')->id => 2]);
        $order = TicketOrder::query()->sole();
        $this->assertSame(2, $this->type($event, '一般')->takenCount());

        $this->actingAs($member)->post("/tickets/{$event->id}/orders/{$order->id}/three-d-secure", ['canceled' => true])->assertSessionHasErrors('card');

        $this->assertSame(TicketOrder::STATUS_FAILED, $order->refresh()->status);
        $this->assertSame(0, $this->type($event, '一般')->takenCount());
        $this->assertCount(1, $this->sent);
    }

    public function test_an_admin_refunds_an_order_through_payjp_and_the_stock_returns(): void
    {
        Notification::fake();
        $buyer = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $order = $this->paidOrder($buyer, $event);
        $this->fakePayjp(responses: [$this->payjpJson(200, ['id' => 'ch_test_1', 'refunded' => true, 'amount_refunded' => 15000])]);

        $this->actingAs($buyer)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertNotFound();
        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund", ['reason' => '本人の都合（1か月前）'])
            ->assertSessionHasNoErrors()->assertRedirect("/tickets/{$event->id}/manage");

        $order->refresh();
        $this->assertSame([TicketOrder::STATUS_REFUNDED, '本人の都合（1か月前）', $admin->id], [$order->status, $order->refund_reason, $order->refunded_by]);
        $this->assertSame(Ticket::STATUS_CANCELED, $order->tickets()->sole()->status);
        $this->assertSame(0, $this->type($event, '一般')->takenCount());
        $this->assertSame('https://api.pay.jp/v1/charges/ch_test_1/refund', (string) $this->sent[0]['request']->getUri());
        Notification::assertSentTo($buyer, TicketNoticeNotification::class, fn ($n) => $n->kind === 'refunded' && str_contains(implode("\n", $n->lines), '¥15,000'));
        // 二度目は断る
        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertSessionHasErrors('refund');
    }

    public function test_a_refund_refused_by_payjp_or_a_checked_in_ticket_keeps_the_order(): void
    {
        $buyer = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $order = $this->paidOrder($buyer, $event);
        $this->fakePayjp(responses: [$this->payjpJson(400, ['error' => ['message' => 'Already refunded']])]);

        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertSessionHasErrors('refund');
        $this->assertSame(TicketOrder::STATUS_PAID, $order->refresh()->status);

        $order->tickets()->update(['checked_in_at' => now()]);
        $this->fakePayjp(null);
        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertSessionHasErrors('refund');
        $this->assertSame([], $this->sent);
    }

    public function test_a_free_order_is_canceled_without_payjp(): void
    {
        $buyer = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $this->fakePayjp(null);
        $this->buy($buyer, $event, [$this->type($event, 'Kids')->id => 1], ['token' => null]);
        $order = TicketOrder::query()->sole();

        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertSessionHasNoErrors();
        $this->assertSame(TicketOrder::STATUS_REFUNDED, $order->refresh()->status);
        $this->assertSame([], $this->sent);
    }

    public function test_a_ticket_moves_to_another_member_only_when_they_accept_and_gets_a_new_number(): void
    {
        Notification::fake();
        $giver = Member::factory()->create();
        $taker = Member::factory()->create(['name' => 'うけとり']);
        $event = $this->event();
        $this->paidOrder($giver, $event);
        $ticket = Ticket::query()->sole();
        $oldCode = $ticket->code;

        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $taker->id])->assertSessionHasNoErrors();
        $transfer = TicketTransfer::query()->sole();
        Notification::assertSentTo($taker, TicketNoticeNotification::class, fn ($n) => $n->kind === 'transfer_offered');
        // 二つ目の申し出・他人のチケットは断る
        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => Member::factory()->create()->id])->assertSessionHasErrors('transfer');
        $this->actingAs($taker)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $giver->id])->assertNotFound();
        // 受け取る前は渡す側のまま。受け取る側には申し出が見える
        $this->assertSame($giver->id, $ticket->refresh()->member_id);
        $this->actingAs($taker)->get('/tickets/mine')->assertInertia(fn (AssertableInertia $p) => $p->has('tickets', 0)->where('incoming.0.id', $transfer->id));
        // 渡す側は受け取れない
        $this->actingAs($giver)->post("/tickets/transfers/{$transfer->id}/accept")->assertNotFound();

        $this->actingAs($taker)->post("/tickets/transfers/{$transfer->id}/accept", ['attendeeName' => '受取 花子'])->assertSessionHasNoErrors();

        $ticket->refresh();
        $this->assertSame([$taker->id, '受取 花子'], [$ticket->member_id, $ticket->attendee_name]);
        $this->assertNotSame($oldCode, $ticket->code);
        $this->assertSame(TicketTransfer::STATUS_ACCEPTED, $transfer->refresh()->status);
        Notification::assertSentTo($giver, TicketNoticeNotification::class, fn ($n) => $n->kind === 'transfer_accepted');
        $this->actingAs($giver)->get('/tickets/mine')->assertInertia(fn (AssertableInertia $p) => $p->has('tickets', 0));
        // 前の番号では入れない
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin)->post("/tickets/{$event->id}/checkin", ['code' => $oldCode])->assertSessionHas('error');
    }

    public function test_declining_or_canceling_keeps_the_ticket_and_limits_and_blocks_are_respected(): void
    {
        Notification::fake();
        $giver = Member::factory()->create();
        $taker = Member::factory()->create();
        $event = $this->event(['max_per_member' => 1]);
        $this->paidOrder($giver, $event);
        $ticket = Ticket::query()->sole();

        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $taker->id]);
        $this->actingAs($taker)->post('/tickets/transfers/'.TicketTransfer::query()->sole()->id.'/decline')->assertSessionHasNoErrors();
        $this->assertSame($giver->id, $ticket->refresh()->member_id);
        Notification::assertSentTo($giver, TicketNoticeNotification::class, fn ($n) => $n->kind === 'transfer_declined');

        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $taker->id])->assertSessionHasNoErrors();
        $second = TicketTransfer::query()->where('status', TicketTransfer::STATUS_PENDING)->sole();
        $this->actingAs($giver)->post("/tickets/transfers/{$second->id}/cancel")->assertSessionHasNoErrors();
        $this->actingAs($taker)->post("/tickets/transfers/{$second->id}/accept")->assertSessionHasErrors('transfer');

        // 受け取る人がもう上限まで持っている
        $full = Member::factory()->create();
        $this->buy($full, $event, [$this->type($event, 'Kids')->id => 1], ['token' => null])->assertSessionHasNoErrors();
        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $full->id])->assertSessionHasErrors('transfer');
        // ブロックしている相手・AI アカウント
        DB::table('member_blocks')->insert(['blocker_id' => $giver->id, 'blocked_id' => $taker->id, 'created_at' => now()]);
        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $taker->id])->assertSessionHasErrors('transfer');
        $ai = Member::factory()->aiAccount($giver)->create();
        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $ai->id])->assertSessionHasErrors('transfer');
    }

    public function test_a_refund_cancels_a_pending_transfer_and_the_taker_cannot_accept(): void
    {
        $giver = Member::factory()->create();
        $taker = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $event = $this->event();
        $order = $this->paidOrder($giver, $event);
        $ticket = Ticket::query()->sole();
        $this->actingAs($giver)->post("/tickets/mine/{$ticket->id}/transfer", ['toMemberId' => $taker->id]);
        $this->fakePayjp(responses: [$this->payjpJson(200, ['id' => 'ch_test_1', 'refunded' => true])]);

        $this->actingAs($admin)->post("/tickets/{$event->id}/orders/{$order->id}/refund")->assertSessionHasNoErrors();

        $transfer = TicketTransfer::query()->sole();
        $this->assertSame(TicketTransfer::STATUS_CANCELED, $transfer->status);
        $this->actingAs($taker)->post("/tickets/transfers/{$transfer->id}/accept")->assertSessionHasErrors('transfer');
    }

    public function test_the_top_and_my_page_link_to_tickets(): void
    {
        config(['priv8.basic_pages' => true, 'openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $this->actingAs($member)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('ticketsOn', false));
        $this->actingAs($member)->get('/home')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Page.ticketCount', null));
        $this->event();
        $this->actingAs($member)->get('/')->assertInertia(fn (AssertableInertia $p) => $p->where('ticketsOn', true));
        $this->actingAs($member)->get('/home')->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Page.ticketCount', 0));
    }
}
