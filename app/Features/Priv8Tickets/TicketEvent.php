<?php

namespace App\Features\Priv8Tickets;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * priv8: チケットを売るイベント（例: 湖畔の手づくり祭 2027）。
 *
 * @property int $id
 * @property int|null $owner_id
 * @property int|null $group_id
 * @property string $audience
 * @property string $title
 * @property string|null $description
 * @property string|null $venue
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string $status
 * @property Carbon|null $opened_at 初めて販売中にした時（App\Features\Priv8Kit\KitMoments）
 * @property int $max_per_member
 * @property list<string>|null $agreements
 * @property string|null $refund_policy
 */
class TicketEvent extends Model
{
    use StoresTimesInUtc;

    public const AUDIENCE_MEMBERS = 'members';

    public const AUDIENCE_GROUP = 'group';

    public const AUDIENCES = [self::AUDIENCE_MEMBERS, self::AUDIENCE_GROUP];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_OPEN, self::STATUS_CLOSED];

    protected $table = 'priv8_ticket_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'opened_at' => 'datetime',
            'max_per_member' => 'integer',
            'agreements' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (TicketEvent $event): void {
            if ($event->isDirty('status') && $event->status === self::STATUS_OPEN) {
                $event->opened_at ??= Carbon::now();
            }
        });
    }

    /** @return BelongsTo<Member, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'owner_id');
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return HasMany<TicketType, $this> */
    public function types(): HasMany
    {
        return $this->hasMany(TicketType::class, 'event_id')->orderBy('sort')->orderBy('id');
    }

    /** @return HasMany<TicketOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(TicketOrder::class, 'event_id');
    }

    /** @return list<string> */
    public function agreementList(): array
    {
        return array_values(array_filter(array_map(fn ($a) => Str::trim((string) $a), $this->agreements ?? []), fn ($a) => $a !== ''));
    }

    /** 販売中か（販売中にしてあり、イベントが終わっていない）。券種ごとの期間は TicketType::onSale。 */
    public function isSelling(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->status === self::STATUS_OPEN && ($this->ends_at === null || $this->ends_at->greaterThan($now));
    }

    public function displayStatus(): string
    {
        return $this->status === self::STATUS_OPEN && ! $this->isSelling() ? self::STATUS_CLOSED : $this->status;
    }
}
