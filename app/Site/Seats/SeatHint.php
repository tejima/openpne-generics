<?php

namespace App\Site\Seats;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 座席表: 「この人の連絡先を知ってるよ」の印。連絡先そのものは持たない。
 *
 * @property int $seat_id
 * @property int $member_id
 */
class SeatHint extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_seat_hints';

    protected $guarded = ['id'];

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
