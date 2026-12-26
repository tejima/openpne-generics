<?php

namespace App\Features\Priv8Tickets;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * priv8: 一枚のチケット。code が入口で見せる番号（QR の中身）。
 *
 * @property int $id
 * @property int $order_id
 * @property int $event_id
 * @property int $ticket_type_id
 * @property int|null $member_id
 * @property string $code
 * @property string|null $attendee_name
 * @property int $price
 * @property string $status
 * @property Carbon|null $checked_in_at
 */
class Ticket extends Model
{
    use StoresTimesInUtc;

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_VALID = 'valid';

    public const STATUS_CANCELED = 'canceled';

    /** 在庫を押さえている状態 */
    public const HOLDING = [self::STATUS_RESERVED, self::STATUS_VALID];

    /** 番号に使う文字（読み違えやすい 0/O・1/I/L を外す） */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    protected $table = 'priv8_tickets';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'checked_in_at' => 'datetime'];
    }

    /** @return BelongsTo<TicketOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(TicketOrder::class, 'order_id');
    }

    /** @return BelongsTo<TicketEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(TicketEvent::class, 'event_id');
    }

    /** @return BelongsTo<TicketType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(TicketType::class, 'ticket_type_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** 「T-XXXX-XXXX」の形の番号。ぶつかったら引き直す。 */
    public static function newCode(): string
    {
        do {
            $raw = '';
            for ($i = 0; $i < 8; $i++) {
                $raw .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = 'T-'.substr($raw, 0, 4).'-'.substr($raw, 4);
        } while (self::query()->where('code', $code)->exists());

        return Str::upper($code);
    }
}
