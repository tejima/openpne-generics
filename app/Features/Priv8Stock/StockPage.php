<?php

namespace App\Features\Priv8Stock;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * priv8: Stock のページ（2026-12-12。2026-12-26 に Wiki から名前を変えた。表の名前は priv8_wiki_* のまま）。本文は最新の版の写し。
 *
 * @property int $id
 * @property string $title
 * @property string $scope
 * @property string $content
 * @property int|null $latest_revision_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StockPage extends Model
{
    use StoresTimesInUtc;

    /** ログインしていない人も読める */
    public const SCOPE_PUBLIC = 'public';

    /** SNS の参加者（ログインしたメンバー）だけ */
    public const SCOPE_MEMBERS = 'members';

    public const SCOPES = [self::SCOPE_PUBLIC, self::SCOPE_MEMBERS];

    protected $table = 'priv8_wiki_pages';

    protected $guarded = ['id'];

    /** @return HasMany<StockRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(StockRevision::class, 'page_id');
    }

    /** @return BelongsTo<StockRevision, $this> */
    public function latestRevision(): BelongsTo
    {
        return $this->belongsTo(StockRevision::class, 'latest_revision_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by');
    }
}
