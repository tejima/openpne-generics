<?php

declare(strict_types=1);

namespace App\Features\Priv8Tickets\Mcp;

use App\Features\Priv8Kit\Mcp\KitTool;
use App\Features\Priv8Tickets\TicketEvent;

/** priv8: チケットを MCP から見る道具の土台（kit-mcp）。購入・譲渡・払い戻しは決済を伴うので、画面でだけ行う。 */
abstract class TicketTool extends KitTool
{
    protected const FEATURE = 'tickets';

    protected const REFUSED = 'No such ticket event — or it is not yours to read.';

    /** @return array<string, mixed> */
    protected static function summary(TicketEvent $event): array
    {
        return [
            'eventId' => (int) $event->id,
            'title' => (string) $event->title,
            'status' => $event->displayStatus(),
            'venue' => $event->venue,
            'startsAt' => $event->starts_at?->toIso8601String(),
            'endsAt' => $event->ends_at?->toIso8601String(),
            'groupName' => $event->group?->name,
            'url' => route('priv8.tickets.show', $event),
        ];
    }
}
