<?php

namespace App\Features\Priv8Tickets;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: 券種（一般・初参加・U26・駐車券など）。
 *
 * @property int $id
 * @property int $event_id
 * @property string $name
 * @property string|null $description
 * @property int $price
 * @property int|null $capacity
 * @property int|null $max_per_order
 * @property Carbon|null $sales_starts_at
 * @property Carbon|null $sales_ends_at
 * @property bool $admission
 * @property bool $hidden
 * @property int $sort
 */
class TicketType extends Model
{
    use StoresTimesInUtc;

    public const SALE_ON = 'on_sale';

    public const SALE_NOT_YET = 'not_yet';

    public const SALE_ENDED = 'ended';

    public const SALE_SOLD_OUT = 'sold_out';

    protected $table = 'priv8_ticket_types';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'capacity' => 'integer',
            'max_per_order' => 'integer',
            'sales_starts_at' => 'datetime',
            'sales_ends_at' => 'datetime',
            'admission' => 'boolean',
            'hidden' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<TicketEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(TicketEvent::class, 'event_id');
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'ticket_type_id');
    }

    /** 押さえられている枚数（決済待ちも数える。売り過ぎないため）。 */
    public function takenCount(): int
    {
        return Ticket::query()->where('ticket_type_id', $this->id)->whereIn('status', Ticket::HOLDING)->count();
    }

    public function remaining(?int $taken = null): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - ($taken ?? $this->takenCount()));
    }

    /** 売っているか。期限の判定と売り切れの判定。 */
    public function saleState(?int $taken = null, ?Carbon $now = null): string
    {
        $now ??= Carbon::now();
        if ($this->sales_starts_at !== null && $this->sales_starts_at->greaterThan($now)) {
            return self::SALE_NOT_YET;
        }
        if ($this->sales_ends_at !== null && ! $this->sales_ends_at->greaterThan($now)) {
            return self::SALE_ENDED;
        }
        if ($this->remaining($taken) === 0) {
            return self::SALE_SOLD_OUT;
        }

        return self::SALE_ON;
    }
}
