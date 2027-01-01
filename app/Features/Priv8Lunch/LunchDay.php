<?php

namespace App\Features\Priv8Lunch;

use App\Features\GroupEvent\GroupEventAccess;
use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * ランチランダマイザー: 1 日分のくじ。参加する人は SNS のイベントが持つので、ここには写さない。
 *
 * @property int $id
 * @property string $day サイトの日付
 * @property int $group_id
 * @property int|null $event_id だれも来なかった日は、イベントごと消えて null
 * @property Carbon $closes_at
 * @property Carbon|null $drawn_at
 * @property-read Group $group
 * @property-read GroupEvent|null $event
 */
class LunchDay extends Model
{
    use StoresTimesInUtc;

    protected $table = 'site_lunch_days';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['closes_at' => 'datetime', 'drawn_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->drawn_at === null && $this->closes_at->isFuture();
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<GroupEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(GroupEvent::class, 'event_id');
    }

    /** 画面やカードに出すときは、必ずこちら。イベントを見られない人には、無いものにする */
    public function eventFor(Member $viewer): ?GroupEvent
    {
        return $this->event !== null && GroupEventAccess::canViewEvent($this->event, $viewer) ? $this->event : null;
    }

    /** @return HasMany<LunchSeat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(LunchSeat::class, 'day_id');
    }
}
