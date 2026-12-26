<?php

namespace App\Features\Priv8Maps;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: 付箋への返信（map-sticky-notes）。
 *
 * @property int $id
 * @property int $note_id
 * @property int|null $member_id
 * @property string $body
 * @property Carbon|null $created_at
 */
class MapNoteReply extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_map_note_replies';

    protected $guarded = ['id'];

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<MapNote, $this> */
    public function note(): BelongsTo
    {
        return $this->belongsTo(MapNote::class, 'note_id');
    }
}
