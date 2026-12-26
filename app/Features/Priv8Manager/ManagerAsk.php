<?php

namespace App\Features\Priv8Manager;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: 管理人へのお願いの 1 件（manager-ask、ManagerDesk）。
 *
 * @property int $id
 * @property int $group_id
 * @property int $manager_id
 * @property int $requester_id
 * @property int|null $request_message_id
 * @property int|null $proposal_message_id
 * @property int|null $result_message_id
 * @property string $status
 * @property int|null $decided_by
 * @property list<array<string, mixed>> $changes
 * @property-read Group|null $group
 * @property-read Member|null $manager
 * @property-read Member|null $requester
 */
class ManagerAsk extends Model
{
    use StoresTimesInUtc;

    public const PROPOSED = 'proposed';

    public const APPLIED = 'applied';

    public const DECLINED = 'declined';

    public const FAILED = 'failed';

    public const UNDONE = 'undone';

    protected $table = 'priv8_manager_asks';

    protected $guarded = [];

    protected $casts = ['changes' => 'array'];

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
