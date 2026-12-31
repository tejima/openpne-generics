<?php

namespace App\Features\Priv8Blueprint;

use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 見取り図（章 day3）: 紹介文から AI が描いた、SNS の形の案。オーナーが、何をする所かの紹介を読みながら、一つずつ選んで作っていく（2026-12-31）。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $title
 * @property string $source もとの紹介文
 * @property list<array<string, mixed>> $items BlueprintItems の形。作ったものには result、いまは作らないと決めたものには later が付く
 * @property list<string> $missing 紹介文からは分からなかったこと
 * @property Carbon|null $built_at
 * @property Carbon $created_at
 */
class Blueprint extends Model
{
    use StoresTimesInUtc;

    protected $table = 'priv8_blueprints';

    protected $guarded = [];

    protected $casts = ['owner_id' => 'integer', 'items' => 'array', 'missing' => 'array', 'built_at' => 'datetime'];

    public static function enabled(): bool
    {
        return (bool) config('priv8.blueprint');
    }

    /** 描いた人が、いまもサイトの管理者のときだけ。SNS の名前や色まで変えるので */
    public function opensTo(Member $member): bool
    {
        return $this->owner_id === (int) $member->getKey() && SiteAdmin::is($member);
    }

    public function url(): string
    {
        return '/blueprint/'.$this->id;
    }
}
