<?php

namespace App\Features\Priv8Circulars;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: 回覧を回した相手（回した時にいた人）。あとから入った人は、読めるが、待つ人には数えない。
 *
 * @property int $id
 * @property int $circular_id
 * @property int $member_id
 * @property Carbon|null $seen_at 「見ました」を押した時
 */
class CircularRecipient extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $table = 'priv8_circular_recipients';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime'];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * まだ見ていない人。グループを抜けた人・ログインを止められた人は、もう見られないので待たない
     *
     * @param  Builder<CircularRecipient>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('priv8_circular_recipients.seen_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('members')
                ->whereColumn('members.id', 'priv8_circular_recipients.member_id')->where('members.is_login_rejected', false))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('priv8_circulars as c')
                ->whereColumn('c.id', 'priv8_circular_recipients.circular_id')
                ->where(fn ($q) => $q->whereNull('c.group_id')->orWhereExists(fn ($q) => $q->selectRaw('1')->from('group_members')
                    ->whereColumn('group_members.group_id', 'c.group_id')
                    ->whereColumn('group_members.member_id', 'priv8_circular_recipients.member_id'))));
    }
}
