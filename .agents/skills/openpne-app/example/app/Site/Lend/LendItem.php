<?php

namespace App\Site\Lend;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * かしかり: 貸せる物。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $audience
 * @property int|null $group_id
 * @property string $title
 * @property string|null $description
 * @property int|null $borrower_id
 * @property Carbon|null $lent_at 貸し出し中なら、貸した時
 */
class LendItem extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_lend_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lent_at' => 'datetime'];
    }

    public function isLent(): bool
    {
        return $this->lent_at !== null;
    }

    /** @return BelongsTo<Member, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'owner_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function borrower(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'borrower_id');
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return HasMany<LendRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(LendRequest::class, 'item_id');
    }
}
