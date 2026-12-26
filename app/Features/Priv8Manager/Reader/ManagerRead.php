<?php

namespace App\Features\Priv8Manager\Reader;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * priv8: サーバーの外の Claude に読んでもらう頼みの 1 件（manager-reader）。
 *
 * @property int $id
 * @property int $group_id
 * @property int $manager_id
 * @property int $requester_id
 * @property int|null $message_id
 * @property int|null $topic_id
 * @property int|null $topic_comment_id
 * @property string $status
 * @property Carbon|null $taken_at
 * @property-read Group|null $group
 * @property-read Member|null $manager
 * @property-read Member|null $requester
 */
class ManagerRead extends Model
{
    use StoresTimesInUtc;

    public const WAITING = 'waiting';

    public const TAKEN = 'taken';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $table = 'priv8_manager_reads';

    protected $guarded = [];

    protected $casts = ['taken_at' => 'datetime'];

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'manager_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'requester_id');
    }
}
