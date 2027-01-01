<?php

namespace App\Features\Priv8Lunch;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ランチランダマイザー: だれが、どの組で、何時に出るか。
 *
 * @property int $day_id
 * @property int $member_id
 * @property int $party 0 が A
 * @property Carbon $leaves_at
 */
class LunchSeat extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $table = 'site_lunch_seats';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['leaves_at' => 'datetime'];
    }

    public static function letter(int $party): string
    {
        return chr(65 + $party % 26);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
