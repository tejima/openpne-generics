<?php

namespace App\Features\Priv8Kit;

use App\Models\Group;
use Illuminate\Support\Carbon;

/**
 * priv8 SNS ツールキット: ジェネリックアプリの物（アンケート・マップ・Stock のページ・チケット）を、
 * SNS のどこでも同じ形で見せるためのカード（2026-12-25、kit-fusion）。見る人ごとに作る（line・action は人によって違う）。
 */
final readonly class KitCard
{
    /**
     * @param  string  $kind  form・map・stock・ticket
     * @param  string  $href  開く先（サイトの中のパス）
     * @param  string|null  $line  状態の一行（「12/25 18:00 まで ・ 回答 3件」）
     * @param  array{label: string, primary: bool}|null  $action  見る人が次にすること。primary は、まだしていないこと
     * @param  string|null  $status  open・closed・draft。状態の無い物は null
     * @param  Group|null  $group  このグループのメンバーだけに見える物なら、そのグループ
     */
    public function __construct(
        public string $kind,
        public int $id,
        public string $href,
        public string $title,
        public ?string $line = null,
        public ?array $action = null,
        public ?string $imageUrl = null,
        public ?string $status = null,
        public ?Group $group = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'id' => $this->id,
            'href' => $this->href,
            'title' => $this->title,
            'line' => $this->line,
            'action' => $this->action,
            'imageUrl' => $this->imageUrl,
            'status' => $this->status,
            'group' => $this->group === null ? null
                : ['id' => (int) $this->group->id, 'name' => (string) $this->group->name, 'href' => '/g'.$this->group->id],
        ];
    }

    /** @param  list<string|null>  $parts */
    public static function line(array $parts): ?string
    {
        $parts = array_filter($parts, fn (?string $p): bool => $p !== null && $p !== '');

        return $parts === [] ? null : implode(' ・ ', $parts);
    }

    /** 12/25 18:00（ことしでなければ 2027/1/5 18:00）。サイトの時刻で */
    public static function time(Carbon $at): string
    {
        $at = $at->copy()->timezone(config('app.timezone'));

        return $at->format($at->isSameYear(Carbon::now(config('app.timezone'))) ? 'n/j H:i' : 'Y/n/j H:i');
    }
}
