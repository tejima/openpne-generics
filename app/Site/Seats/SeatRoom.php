<?php

namespace App\Site\Seats;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 座席表: 1 つの教室。見られるのは group_id のグループの人だけ。
 *
 * @property int $id
 * @property int $group_id
 * @property int $owner_id 幹事
 * @property string $title
 */
class SeatRoom extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_seat_rooms';

    protected $guarded = ['id'];

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'owner_id');
    }

    /** @return HasMany<Seat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class, 'room_id');
    }
}
