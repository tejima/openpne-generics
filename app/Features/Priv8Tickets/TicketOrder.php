<?php

namespace App\Features\Priv8Tickets;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: 一回の支払い（同じイベントの何枚かのチケットをまとめて買う）。
 *
 * @property int $id
 * @property int $event_id
 * @property int|null $member_id
 * @property string $status
 * @property int $amount
 * @property string|null $payjp_charge_id
 * @property string|null $failure
 * @property array{name?: string, email?: string, agreed?: list<string>}|null $details
 * @property Carbon|null $paid_at
 * @property Carbon|null $charge_attempted_at
 * @property Carbon|null $refunded_at
 * @property int|null $refunded_by
 * @property string|null $refund_reason
 * @property Carbon|null $created_at
 */
class TicketOrder extends Model
{
    use StoresTimesInUtc;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_REFUNDED = 'refunded';

    protected $table = 'priv8_ticket_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'details' => 'array', 'paid_at' => 'datetime', 'charge_attempted_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    /** @return BelongsTo<TicketEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(TicketEvent::class, 'event_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'order_id');
    }
}
