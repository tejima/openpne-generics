<?php

namespace App\Site\Seats;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 座席表: 1 つの席。name は卒業のときの名前（幹事が書く）。座った人の、いまの名前と写真は SNS から引く。
 *
 * @property int $id
 * @property int $room_id
 * @property string $name
 * @property int|null $member_id 座っている人
 */
class Seat extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_seats';

    protected $guarded = ['id'];

    /** @return BelongsTo<SeatRoom, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(SeatRoom::class, 'room_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return HasMany<SeatHint, $this> */
    public function hints(): HasMany
    {
        return $this->hasMany(SeatHint::class, 'seat_id');
    }
}
