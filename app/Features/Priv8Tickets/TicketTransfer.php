<?php

namespace App\Features\Priv8Tickets;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: チケットの譲渡の申し出（Actions/TicketTransfers）。
 *
 * @property int $id
 * @property int $ticket_id
 * @property int|null $from_member_id
 * @property int|null $to_member_id
 * @property string $status
 * @property Carbon|null $responded_at
 * @property Carbon|null $created_at
 */
class TicketTransfer extends Model
{
    use StoresTimesInUtc;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELED = 'canceled';

    protected $table = 'priv8_ticket_transfers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['responded_at' => 'datetime'];
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'from_member_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'to_member_id');
    }
}
