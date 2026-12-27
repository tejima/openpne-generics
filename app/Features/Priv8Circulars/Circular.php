<?php

namespace App\Features\Priv8Circulars;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: 回した回覧。回したあとは書き直せない（「見ました」が、何を見た印か分からなくなるため）。
 *
 * @property int $id
 * @property int|null $owner_id
 * @property int|null $group_id null はメンバー全員
 * @property string $title
 * @property string $body
 * @property Carbon|null $reminded_at
 * @property Carbon $created_at
 */
class Circular extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_circulars';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reminded_at' => 'datetime'];
    }

    public function url(): string
    {
        return '/circulars/'.$this->id;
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

    /** @return HasMany<CircularRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(CircularRecipient::class);
    }
}
