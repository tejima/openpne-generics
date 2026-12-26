<?php

namespace App\Features\Priv8Tickets;

use App\Features\Priv8MemberNames\MemberNames;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Features\Priv8Tickets\Actions\PurchaseTickets;
use App\Features\Priv8Tickets\Actions\RefundTicketOrder;
use App\Features\Priv8Tickets\Actions\SaveTicketEvent;
use App\Features\Priv8Tickets\Actions\TicketTransfers;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: チケット購入（/tickets、2026-12-23）。イベントのチケットを
 * SNS の中で売る。買えるのは SNS のメンバーだけ。決済は Pay.jp（Payjp）。
 */
class TicketController extends Controller
{
    private const LIST_LIMIT = 100;

    public function index(Request $request): InertiaResponse
    {
        $member = $this->member($request);
        $managedGroups = TicketAccess::managedGroupIds($member);
        $siteAdmin = SiteAdmin::is($member);

        $manageable = TicketEvent::query()->with('group:id,name')
            ->when(! $siteAdmin, fn ($q) => $q->where(fn ($q) => $q->where('owner_id', $member->getKey())
                ->orWhereIn('group_id', $managedGroups === [] ? [0] : $managedGroups)))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIST_LIMIT)->get();

        return Inertia::render('tickets/index', [
            'events' => TicketAccess::listed($member)->with('group:id,name')
                ->orderByRaw('starts_at is null')->orderBy('starts_at')->orderBy('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (TicketEvent $e) => $this->row($e))->values()->all(),
            'manageable' => $manageable->map(fn (TicketEvent $e) => $this->row($e))->values()->all(),
            'myTicketCount' => Ticket::query()->where('member_id', $member->getKey())->where('status', Ticket::STATUS_VALID)->count(),
            'canCreateSite' => $siteAdmin,
            'creatableGroups' => Group::query()->whereIn('id', $managedGroups === [] ? [0] : $managedGroups)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Group $g) => ['id' => (int) $g->id, 'name' => $g->name])->values()->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $member = $this->member($request);
        $data = $request->validate(['groupId' => ['nullable', 'integer']]);
        $groupId = isset($data['groupId']) && (int) $data['groupId'] > 0 ? (int) $data['groupId'] : null;
        abort_unless(TicketAccess::canCreate($member, $groupId), 403);

        $event = TicketEvent::query()->create([
            'owner_id' => $member->getKey(),
            'group_id' => $groupId,
            'audience' => TicketEvent::AUDIENCE_MEMBERS,
            'title' => '',
            'agreements' => TicketDefaults::AGREEMENTS,
            'refund_policy' => TicketDefaults::REFUND_POLICY,
        ]);
        foreach (TicketDefaults::TYPES as $i => $type) {
            $event->types()->create($type + ['sort' => $i]);
        }

        return redirect("/tickets/{$event->id}/manage");
    }

    public function show(Request $request, TicketEvent $event): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canView($member, $event), 404);
        $held = Ticket::query()->where('event_id', $event->id)->where('member_id', $member->getKey())->whereIn('status', Ticket::HOLDING)->count();

        return Inertia::render('tickets/show', [
            'event' => $this->publicEvent($event),
            'types' => $this->typeRows($event, false),
            'heldCount' => $held,
            'canBuy' => TicketAccess::canBuy($member, $event),
            'isBuyer' => TicketAccess::isBuyer($member),
            'isAudience' => TicketAccess::isAudience($member, $event),
            'canManage' => TicketAccess::canManage($member, $event),
            'payjp' => ['publicKey' => Payjp::publicKey(), 'disabledReason' => Payjp::disabledReason()],
            'buyer' => ['name' => MemberNames::plain($member), 'email' => (string) ($member->email ?? '')],
            'pendingTds' => $this->pendingTds($request, $event, $member),
        ]);
    }

    public function purchase(Request $request, TicketEvent $event, PurchaseTickets $purchase): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canView($member, $event), 404);
        if (! TicketAccess::canBuy($member, $event)) {
            throw ValidationException::withMessages(['quantities' => match (true) {
                ! TicketAccess::isBuyer($member) => 'このアカウントではチケットを買えません',
                ! TicketAccess::isAudience($member, $event) => 'このチケットはグループのメンバーだけが買えます',
                default => 'いまは販売していません',
            }]);
        }
        $data = $request->validate([
            'quantities' => ['required', 'array'],
            'quantities.*' => ['integer', 'min:0', 'max:50'],
            'attendeeNames' => ['array'],
            'attendeeNames.*' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:200'],
            'agreed' => ['array'],
            'agreed.*' => ['integer'],
            'token' => ['nullable', 'string', 'max:100'],
        ]);
        $agreements = $event->agreementList();
        $agreed = array_map('intval', $data['agreed'] ?? []);
        foreach (array_keys($agreements) as $i) {
            if (! in_array($i, $agreed, true)) {
                throw ValidationException::withMessages(['agreed' => 'すべての項目に同意してください']);
            }
        }

        $order = $purchase(
            $event,
            $member,
            array_map('intval', $data['quantities']),
            array_values(array_map(fn ($n) => (string) $n, $data['attendeeNames'] ?? [])),
            ['name' => Str::trim($data['name']), 'email' => $data['email'] ?? null, 'agreed' => $agreements],
            $data['token'] ?? null,
        );

        if ($order->status === TicketOrder::STATUS_PENDING) {
            // 3D セキュアの本人認証を待つ。イベントの画面に戻り、画面が認証のウィンドウを開く
            return redirect("/tickets/{$event->id}?tds={$order->id}");
        }

        return redirect("/tickets/mine?order={$order->id}");
    }

    /** 3D セキュアの認証のウィンドウが閉じたら届く（canceled: やめた・失敗した）。 */
    public function threeDSecure(Request $request, TicketEvent $event, TicketOrder $order, PurchaseTickets $purchase): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless((int) $order->event_id === (int) $event->id && (int) $order->member_id === (int) $member->getKey(), 404);
        $order = $purchase->finishThreeDSecure($order, $request->boolean('canceled'));
        if ($order->status !== TicketOrder::STATUS_PAID) {
            throw ValidationException::withMessages(['card' => '購入を確かめられませんでした。自分のチケットを確かめてください']);
        }

        return redirect("/tickets/mine?order={$order->id}");
    }

    /** 管理者が注文を取り消して払い戻す。 */
    public function refund(Request $request, TicketEvent $event, TicketOrder $order, RefundTicketOrder $refund): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event) && (int) $order->event_id === (int) $event->id, 404);
        $reason = Str::trim((string) ($request->validate(['reason' => ['nullable', 'string', 'max:200']])['reason'] ?? ''));
        $refund($order, $member, $reason);

        return redirect("/tickets/{$event->id}/manage")->with('status', "注文 {$order->id} を取り消して払い戻しました");
    }

    public function offerTransfer(Request $request, Ticket $ticket, TicketTransfers $transfers): RedirectResponse
    {
        $member = $this->member($request);
        $data = $request->validate(['toMemberId' => ['required', 'integer']]);
        $to = Member::query()->find((int) $data['toMemberId']);
        if ($to === null) {
            throw ValidationException::withMessages(['transfer' => 'そのメンバーが見つかりません']);
        }
        $transfers->offer($ticket, $member, $to);

        return redirect('/tickets/mine')->with('status', MemberNames::plain($to).' さんに譲渡を申し出ました。受け取られるまでは、このチケットはあなたのまま使えます');
    }

    public function cancelTransfer(Request $request, TicketTransfer $transfer, TicketTransfers $transfers): RedirectResponse
    {
        $transfers->cancel($transfer, $this->member($request));

        return redirect('/tickets/mine')->with('status', '譲渡の申し出を取り消しました');
    }

    public function acceptTransfer(Request $request, TicketTransfer $transfer, TicketTransfers $transfers): RedirectResponse
    {
        $data = $request->validate(['attendeeName' => ['nullable', 'string', 'max:100']]);
        $ticket = $transfers->accept($transfer, $this->member($request), (string) ($data['attendeeName'] ?? ''));

        return redirect('/tickets/mine')->with('status', "チケットを受け取りました（番号 {$ticket->code}）");
    }

    public function declineTransfer(Request $request, TicketTransfer $transfer, TicketTransfers $transfers): RedirectResponse
    {
        $transfers->decline($transfer, $this->member($request));

        return redirect('/tickets/mine')->with('status', '受け取りを断りました');
    }

    public function mine(Request $request): InertiaResponse
    {
        $member = $this->member($request);
        $tickets = Ticket::query()->where('member_id', $member->getKey())->where('status', Ticket::STATUS_VALID)
            ->with(['event', 'type'])->orderByDesc('order_id')->orderBy('id')->limit(200)->get();

        return Inertia::render('tickets/mine', [
            'tickets' => $tickets->map(fn (Ticket $t) => [
                'id' => (int) $t->id,
                'code' => $t->code,
                'qr' => TicketQr::dataUrl($t->code),
                'attendeeName' => $t->attendee_name,
                'price' => $t->price,
                'type' => $t->type?->name,
                'admission' => (bool) $t->type?->admission,
                'checkedInAt' => $t->checked_in_at?->toIso8601String(),
                'event' => $t->event ? ['id' => (int) $t->event->id, 'title' => $t->event->title, 'startsAt' => $t->event->starts_at?->toIso8601String(), 'venue' => $t->event->venue] : null,
                'orderId' => (int) $t->order_id,
            ])->values()->all(),
            'justOrdered' => $request->integer('order') ?: null,
            'outgoing' => TicketTransfer::query()->where('from_member_id', $member->getKey())->where('status', TicketTransfer::STATUS_PENDING)
                ->with('to.avatar.file')->get()
                ->mapWithKeys(fn (TicketTransfer $t) => [(int) $t->ticket_id => ['id' => (int) $t->id, 'to' => $t->to ? MemberNames::ref($t->to) : null]])->all() ?: (object) [],
            'incoming' => TicketTransfer::query()->where('to_member_id', $member->getKey())->where('status', TicketTransfer::STATUS_PENDING)
                ->with(['from.avatar.file', 'ticket.event', 'ticket.type'])->orderBy('id')->get()
                ->filter(fn (TicketTransfer $t) => $t->ticket !== null && $t->ticket->status === Ticket::STATUS_VALID)
                ->map(fn (TicketTransfer $t) => [
                    'id' => (int) $t->id,
                    'from' => $t->from ? MemberNames::ref($t->from) : null,
                    'type' => $t->ticket->type?->name,
                    'admission' => (bool) $t->ticket->type?->admission,
                    'event' => $t->ticket->event ? ['id' => (int) $t->ticket->event->id, 'title' => $t->ticket->event->title, 'startsAt' => $t->ticket->event->starts_at?->toIso8601String()] : null,
                ])->values()->all(),
            'me' => MemberNames::plain($member),
        ]);
    }

    public function manage(Request $request, TicketEvent $event): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        $orders = TicketOrder::query()->where('event_id', $event->id)->whereIn('status', [TicketOrder::STATUS_PAID, TicketOrder::STATUS_REFUNDED])
            ->with(['member.avatar.file', 'tickets.type', 'tickets.member'])->orderByDesc('id')->limit(500)->get();
        $paid = $orders->where('status', TicketOrder::STATUS_PAID);

        return Inertia::render('tickets/manage', [
            'event' => $this->publicEvent($event) + [
                'groupId' => $event->group_id !== null ? (int) $event->group_id : null,
                'audience' => $event->audience,
                'rawStatus' => $event->status,
            ],
            'types' => $this->typeRows($event, true),
            'orders' => $orders->map(fn (TicketOrder $o) => [
                'id' => (int) $o->id,
                'member' => $o->member ? MemberNames::ref($o->member) : null,
                'name' => (string) ($o->details['name'] ?? ''),
                'amount' => $o->amount,
                'status' => $o->status,
                'paidAt' => $o->paid_at?->toIso8601String(),
                'refundedAt' => $o->refunded_at?->toIso8601String(),
                'refundReason' => $o->refund_reason,
                'tickets' => $o->tickets->map(fn (Ticket $t) => [
                    'code' => $t->code, 'type' => $t->type?->name, 'attendeeName' => $t->attendee_name, 'checkedInAt' => $t->checked_in_at?->toIso8601String(),
                    // 譲渡されて、いまの持ち主が買った人でない
                    'holder' => $t->member !== null && (int) $t->member_id !== (int) $o->member_id ? MemberNames::plain($t->member) : null,
                ])->values()->all(),
            ])->values()->all(),
            'totals' => [
                'amount' => (int) $paid->sum('amount'),
                'tickets' => (int) $paid->sum(fn (TicketOrder $o) => $o->tickets->count()),
            ],
            'payjpReady' => Payjp::enabled(),
        ]);
    }

    public function save(Request $request, TicketEvent $event, SaveTicketEvent $saveEvent): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'],
            'venue' => ['nullable', 'string', 'max:200'],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date'],
            'audience' => ['required', Rule::in(TicketEvent::AUDIENCES)],
            'maxPerMember' => ['required', 'integer', 'min:1', 'max:50'],
            'agreements' => ['array', 'max:20'],
            'agreements.*' => ['nullable', 'string', 'max:500'],
            'refundPolicy' => ['nullable', 'string', 'max:5000'],
            'types' => ['required', 'array', 'min:1', 'max:30'],
            'types.*.id' => ['nullable', 'integer'],
            'types.*.name' => ['required', 'string', 'max:100'],
            'types.*.description' => ['nullable', 'string', 'max:2000'],
            'types.*.price' => ['required', 'integer', 'min:0', 'max:9999999'],
            'types.*.capacity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'types.*.maxPerOrder' => ['nullable', 'integer', 'min:1', 'max:50'],
            'types.*.salesStartsAt' => ['nullable', 'date'],
            'types.*.salesEndsAt' => ['nullable', 'date'],
            'types.*.admission' => ['boolean'],
            'types.*.hidden' => ['boolean'],
        ]);
        if ($data['audience'] === TicketEvent::AUDIENCE_GROUP && $event->group_id === null) {
            throw ValidationException::withMessages(['audience' => 'グループのイベントだけ「グループのメンバーだけ」にできます']);
        }
        foreach ($data['types'] as $i => $t) {
            // Pay.jp の支払いは 50 円から
            if ((int) $t['price'] > 0 && (int) $t['price'] < 50) {
                throw ValidationException::withMessages(["types.{$i}.price" => '有料の券種は 50 円以上にしてください']);
            }
        }

        $saveEvent($event, $data);

        return redirect("/tickets/{$event->id}/manage");
    }

    public function status(Request $request, TicketEvent $event): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        $data = $request->validate(['status' => ['required', Rule::in(TicketEvent::STATUSES)]]);
        if ($data['status'] === TicketEvent::STATUS_OPEN && Str::trim($event->title) === '') {
            throw ValidationException::withMessages(['status' => 'イベントの名前を入れてから販売を始めてください']);
        }
        $event->update(['status' => $data['status']]);

        return redirect("/tickets/{$event->id}/manage");
    }

    /** 入口で番号を確かめ、入場済みにする（二度目は「入場済み」と返す）。 */
    public function checkin(Request $request, TicketEvent $event): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        $code = strtoupper(Str::trim((string) $request->validate(['code' => ['required', 'string', 'max:40']])['code']));
        $ticket = Ticket::query()->where('event_id', $event->id)->where('code', $code)->with('type')->first();
        if ($ticket === null || $ticket->status !== Ticket::STATUS_VALID) {
            return redirect("/tickets/{$event->id}/manage")->with('error', "{$code}: 見つからないか、使えないチケットです");
        }
        if ($ticket->checked_in_at !== null) {
            return redirect("/tickets/{$event->id}/manage")->with('error', "{$code}: すでに入場済みです（{$ticket->checked_in_at->timezone('Asia/Tokyo')->format('m/d H:i')}）");
        }
        $ticket->update(['checked_in_at' => Carbon::now()]);

        return redirect("/tickets/{$event->id}/manage")->with('status', "{$code}: {$ticket->type?->name}・{$ticket->attendee_name} を入場済みにしました");
    }

    public function destroy(Request $request, TicketEvent $event): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        if ($event->orders()->where('status', TicketOrder::STATUS_PAID)->exists()) {
            throw ValidationException::withMessages(['event' => '売れたチケットがあるイベントは消せません（販売終了にしてください）']);
        }
        $event->delete();

        return redirect('/tickets');
    }

    public function csv(Request $request, TicketEvent $event): Response
    {
        $member = $this->member($request);
        abort_unless(TicketAccess::canManage($member, $event), 404);
        $rows = Ticket::query()->where('event_id', $event->id)->where('status', Ticket::STATUS_VALID)->with(['type', 'order', 'member'])->orderBy('id')->get();
        $lines = [['番号', '券種', '値段', '参加者の名前', '申込者', 'メンバー', '注文', '支払い日時', '入場']];
        foreach ($rows as $t) {
            $lines[] = [
                $t->code, (string) $t->type?->name, (string) $t->price, (string) $t->attendee_name,
                (string) ($t->order?->details['name'] ?? ''), $t->member ? MemberNames::plain($t->member) : '',
                (string) $t->order_id, (string) $t->order?->paid_at?->timezone('Asia/Tokyo')->format('Y-m-d H:i'),
                (string) $t->checked_in_at?->timezone('Asia/Tokyo')->format('Y-m-d H:i'),
            ];
        }
        $csv = "\xEF\xBB\xBF".implode("\r\n", array_map(fn (array $cells) => implode(',', array_map(
            fn (string $c) => '"'.str_replace('"', '""', preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c).'"',
            $cells,
        )), $lines))."\r\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"tickets-{$event->id}.csv\"",
        ]);
    }

    /** 3D セキュアの本人認証を待っている自分の注文（?tds=注文の番号 で戻ってきたとき）。 */
    private function pendingTds(Request $request, TicketEvent $event, Member $member): ?array
    {
        $id = $request->integer('tds');
        if ($id <= 0) {
            return null;
        }
        $order = TicketOrder::query()->whereKey($id)->where('event_id', $event->id)->where('member_id', $member->getKey())
            ->where('status', TicketOrder::STATUS_PENDING)->whereNotNull('payjp_charge_id')->first();

        return $order === null ? null : ['orderId' => (int) $order->id, 'chargeId' => (string) $order->payjp_charge_id, 'amount' => $order->amount];
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    /** @return array<string, mixed> */
    private function row(TicketEvent $event): array
    {
        return [
            'id' => (int) $event->id,
            'title' => $event->title,
            'status' => $event->displayStatus(),
            'venue' => $event->venue,
            'startsAt' => $event->starts_at?->toIso8601String(),
            'endsAt' => $event->ends_at?->toIso8601String(),
            'group' => $event->group ? ['id' => (int) $event->group->id, 'name' => $event->group->name] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function publicEvent(TicketEvent $event): array
    {
        $event->loadMissing('group:id,name');

        return $this->row($event) + [
            'description' => $event->description ?? '',
            'maxPerMember' => $event->max_per_member,
            'agreements' => $event->agreementList(),
            'refundPolicy' => $event->refund_policy ?? '',
            'audience' => $event->audience,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function typeRows(TicketEvent $event, bool $forManager): array
    {
        $types = $event->types()->get();
        $taken = Ticket::query()->whereIn('ticket_type_id', $types->pluck('id'))->whereIn('status', Ticket::HOLDING)
            ->selectRaw('ticket_type_id, count(*) as n')->groupBy('ticket_type_id')->pluck('n', 'ticket_type_id');

        return $types->filter(fn (TicketType $t) => $forManager || ! $t->hidden)->map(function (TicketType $t) use ($taken, $forManager) {
            $n = (int) ($taken[$t->id] ?? 0);

            return [
                'id' => (int) $t->id,
                'name' => $t->name,
                'description' => $t->description ?? '',
                'price' => $t->price,
                'capacity' => $t->capacity,
                'remaining' => $t->remaining($n),
                'maxPerOrder' => $t->max_per_order,
                'salesStartsAt' => $t->sales_starts_at?->toIso8601String(),
                'salesEndsAt' => $t->sales_ends_at?->toIso8601String(),
                'admission' => $t->admission,
                'saleState' => $t->saleState($n),
            ] + ($forManager ? ['hidden' => $t->hidden, 'sold' => $n] : []);
        })->values()->all();
    }
}
