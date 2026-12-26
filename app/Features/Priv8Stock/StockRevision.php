<?php

namespace App\Features\Priv8Stock;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: Stock のページの版。保存のたびに1行（MediaWiki の revision）。
 *
 * @property int $id
 * @property int $page_id
 * @property int|null $parent_id
 * @property int|null $member_id
 * @property string $content
 * @property string $summary
 * @property int $size
 * @property Carbon|null $created_at
 */
class StockRevision extends Model
{
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    protected $table = 'priv8_wiki_revisions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /** @return BelongsTo<StockPage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(StockPage::class, 'page_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
