<?php

namespace App\Site\Lend;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * かしかり: 「借りたい」の印。
 *
 * @property int $id
 * @property int $item_id
 * @property int $member_id
 */
class LendRequest extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_lend_requests';

    protected $guarded = ['id'];

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
