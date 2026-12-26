<?php

namespace App\Features\Priv8DiscordLogin;

use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * priv8: Discord のアカウントとメンバーの結びつき（1対1）。
 *
 * @property int $member_id
 * @property string $discord_user_id
 * @property string|null $discord_username
 */
class DiscordAccount extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_discord_accounts';

    protected $fillable = ['member_id', 'discord_user_id', 'discord_username', 'last_login_at'];

    protected function casts(): array
    {
        return ['last_login_at' => 'datetime'];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
