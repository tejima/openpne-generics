<?php

namespace App\Features\Priv8Kit;

use App\Features\Group\GroupMembership;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\LinkCard\InternalCardTarget;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Site\Apps;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8 SNS ツールキット: ジェネリックアプリの物（KitSource）に触れている SNS の書き込み（2026-12-25、kit-fusion）。
 *
 * - 触れている = 本文に、その物のリンクがある。日記・トピック・イベント・タイムライン・Flow の本文を見る（コメントは見ない）
 * - DM とプライベートチャンネルの書き込みは控えない
 * - 見せるのは、見る人が読める書き込みだけ（決まりは InternalCardTarget::canView のまま）。読めないものの数も出さない
 */
final class KitRefs
{
    /** 見せる数の上限 */
    public const LIMIT = 20;

    /** 読めるかを確かめる数の上限（新しい順） */
    private const SCAN = 300;

    /** @var array<class-string<Model>, InternalCardTarget> */
    private const SOURCES = [
        Diary::class => InternalCardTarget::Diary,
        GroupTopic::class => InternalCardTarget::Topic,
        GroupEvent::class => InternalCardTarget::Event,
        TimelinePost::class => InternalCardTarget::TimelinePost,
        GroupMessage::class => InternalCardTarget::TalkMessage,
    ];

    /** 書いた・直した・消したときに控えを直す（Priv8ServiceProvider の boot から） */
    public static function register(): void
    {
        foreach (array_keys(self::SOURCES) as $model) {
            // 新しい書き込みのほとんどはリンクが無い。控えを消しに行く問い合わせも省く
            $model::created(fn (Model $record) => self::targetsIn($record) === [] ? null : self::sync($record));
            $model::updated(fn (Model $record) => $record->wasChanged(['body', 'format']) ? self::sync($record) : null);
            $model::deleted(fn (Model $record) => self::forget($record));
        }
    }

    public static function sync(Model $record): void
    {
        $targets = self::targetsIn($record);
        $source = ['source_kind' => self::SOURCES[$record::class]->value, 'source_id' => (int) $record->getKey()];
        DB::transaction(function () use ($record, $targets, $source): void {
            DB::table('priv8_kit_refs')->where($source)->delete();
            DB::table('priv8_kit_refs')->insert(array_map(fn (array $t): array => $source + [
                'target_kind' => $t[0], 'target_id' => $t[1], 'written_at' => $record->getAttribute('created_at') ?? now(),
            ], $targets));
        });
    }

    /** いまある書き込みの控えをまとめて作り直す */
    public static function syncAll(): void
    {
        DB::table('priv8_kit_refs')->delete();
        foreach (array_keys(self::SOURCES) as $model) {
            // 移行のときに動くので、モデルの既定の条件・いっしょに読むものを付けない
            $model::query()->withoutGlobalScopes()->setEagerLoads([])->chunkById(500, function (Collection $records): void {
                $records->filter(fn (Model $r): bool => self::targetsIn($r) !== [])->each(fn (Model $r) => self::sync($r));
            });
        }
    }

    /**
     * その物に触れている書き込みのうち、見る人が読めるもの（新しい順）
     *
     * @return list<array<string, mixed>>
     */
    public static function to(Member $viewer, string $targetKind, int $targetId): array
    {
        $rows = DB::table('priv8_kit_refs')->where('target_kind', $targetKind)->where('target_id', $targetId)
            ->orderByDesc('written_at')->orderByDesc('id')->limit(self::SCAN)->get();

        $records = [];
        foreach ($rows->groupBy('source_kind') as $kind => $some) {
            $source = InternalCardTarget::tryFrom((string) $kind);
            if ($source === null || $source->feature()?->enabled() === false) {
                continue;
            }
            $found = $source->findMany($some->pluck('source_id')->map(fn ($id): int => (int) $id)->all());
            $source->warmRelations($found, $viewer);
            foreach ($found as $record) {
                // 消えたグループ・ほかの人のプライベートチャンネルは、グループが無いものとして返る
                if (($record instanceof GroupMessage || $record instanceof GroupTopic || $record instanceof GroupEvent) && $record->group === null) {
                    continue;
                }
                if ($source->canView($record, $viewer)) {
                    $records["{$kind}:{$record->getKey()}"] = $record;
                }
            }
        }

        $shown = $rows->map(fn (object $row): ?Model => $records["{$row->source_kind}:{$row->source_id}"] ?? null)
            ->filter()->unique(fn (Model $r): string => $r::class.':'.$r->getKey())->take(self::LIMIT)->values();
        $authors = Member::query()->with('avatar.file')->findMany($shown->pluck('member_id')->filter()->unique()->all())->keyBy('id');

        return $shown->map(fn (Model $record): array => self::row($viewer, $record, $authors->get($record->getAttribute('member_id'))))->all();
    }

    /** @return array<string, mixed> */
    private static function row(Member $viewer, Model $record, ?Member $author): array
    {
        $kind = self::SOURCES[$record::class];
        $group = $record instanceof Diary || $record instanceof TimelinePost ? null : $record->getRelationValue('group');

        return [
            'kind' => $kind->value,
            'id' => (int) $record->getKey(),
            'href' => match (true) {
                $record instanceof Diary => "/diary/{$record->getKey()}",
                $record instanceof GroupTopic => "/topics/{$record->getKey()}",
                $record instanceof GroupEvent => "/events/{$record->getKey()}",
                $record instanceof TimelinePost => "/timeline/{$record->getKey()}",
                // Flow はメンバーだけが開ける。ほかの人は上流のトークの画面へ（NotificationFeedSerializer と同じ）
                default => $group instanceof Group && GroupMembership::isMember($group, $viewer)
                    ? "/flow/{$group->getKey()}?m={$record->getKey()}"
                    : "/groups/{$record->getAttribute('group_id')}/talk?m={$record->getKey()}",
            },
            // 題のある書き込みだけ（日記・トピック・イベント）
            'title' => match (true) {
                $record instanceof Diary => (string) $record->title,
                $record instanceof GroupTopic, $record instanceof GroupEvent => (string) $record->name,
                default => null,
            },
            'excerpt' => self::excerpt($record),
            // 退会していれば null
            'author' => $author === null ? null : MemberRefSerializer::ref($author),
            'group' => $group instanceof Group ? ['id' => (int) $group->id, 'name' => (string) $group->name, 'href' => '/g'.$group->id] : null,
            'at' => $record->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /**
     * 本文の書き出し。並んでいる物はみな同じリンクを含むので、リンクは除く。
     * リンクの終わりは BodyText の URL と同じにし、空白なしで続く日本語は残す
     */
    private static function excerpt(Model $record): ?string
    {
        $text = BodyRenderer::excerpt((string) $record->getAttribute('body'), self::format($record), 400);
        $text = Str::trim((string) preg_replace('%https?://[!#-;=?-~]+[#-(*+\-/-9=@-[\\\\^-~]%i', '', $text));

        return $text === '' ? null : mb_strimwidth((string) preg_replace('/\s+/u', ' ', $text), 0, 120, '…');
    }

    /** @return list<array{0: string, 1: int}> */
    private static function targetsIn(Model $record): array
    {
        $body = (string) $record->getAttribute('body');
        // このサイトだけのアプリがあれば、その道はここでは分からないので、リンクのある本文をみな見る
        if (preg_match(Apps::KIT_SOURCES === [] ? '~/(?:forms|map|stock|wiki|tickets)/~' : '~https?://~i', $body) !== 1
            || ($record instanceof GroupMessage && PrivateChannels::isPrivate((int) $record->group_id))) {
            return [];
        }
        // 設定が切られているアプリの物も控える（あとでオンにしたときに、そのまま出る）
        $sources = KitSources::all();
        $out = [];
        foreach (BodyRenderer::urls($body, self::format($record)) as $url) {
            $target = KitSources::targetOf($url, $sources);
            if ($target !== null) {
                $out[implode(':', $target)] = $target;
            }
        }

        return array_values($out);
    }

    private static function format(Model $record): BodyFormat
    {
        $format = $record->getAttribute('format');

        return $format instanceof BodyFormat ? $format : BodyFormat::Plain;
    }

    private static function forget(Model $record): void
    {
        DB::table('priv8_kit_refs')->where('source_kind', self::SOURCES[$record::class]->value)->where('source_id', $record->getKey())->delete();
    }
}
