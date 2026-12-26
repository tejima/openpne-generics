<?php

declare(strict_types=1);

namespace App\Features\Priv8Tickets\Mcp;

use App\Features\Priv8Tickets\Ticket;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-my-tickets')]
#[Title('List your own tickets')]
#[Description('The valid tickets you hold yourself: event, type, attendee name, price in yen and whether it was used at the door. The code shown at the door is not given here; it is on the web page at url.')]
#[IsReadOnly]
class ListMyTicketsTool extends TicketTool
{
    private const LIMIT = 200;

    public function handle(Request $request): Response|ResponseFactory
    {
        // 入口で見せる番号（code）は、持っている人だけが使うものなので渡さない
        $tickets = Ticket::query()->where('member_id', $this->member($request)->getKey())->where('status', Ticket::STATUS_VALID)
            ->with(['event.group', 'type'])->orderByDesc('order_id')->orderBy('id')->limit(self::LIMIT)->get();

        return Response::structured([
            'tickets' => $tickets->map(fn (Ticket $t) => [
                'ticketId' => (int) $t->id,
                'orderId' => (int) $t->order_id,
                'event' => $t->event !== null ? self::summary($t->event) : null,
                'type' => $t->type?->name,
                'attendeeName' => $t->attendee_name,
                'price' => $t->price,
                'checkedInAt' => $t->checked_in_at?->toIso8601String(),
            ])->values()->all(),
            'url' => route('priv8.tickets.mine'),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
