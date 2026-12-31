<?php

namespace App\Features\Priv8Blueprint;

use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Priv8AiManager\GroupOperator;
use App\Features\Priv8AiManager\KitMaker;
use App\Features\Priv8AiManager\OperationContext;
use App\Features\Priv8AiManager\OperationResult;
use App\Features\Priv8Look\Look;
use App\Features\Priv8Manager\ManagerRefused;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 見取り図のうち、選ばれたものだけを作る。1 つが失敗しても、ほかは続ける。もう建てたものは二度作らない */
final class BlueprintBuilder
{
    public function __construct(
        private readonly GroupOperator $groups,
        private readonly KitMaker $kit,
        private readonly CreateEvent $createEvent,
        private readonly SnsSettingService $settings,
    ) {}

    /**
     * @param  list<int>  $chosen  作る中身の番号
     * @param  list<int>  $later  いまは作らない中身の番号。やっぱり作るなら $chosen に入れる
     */
    public function build(Blueprint $blueprint, Member $owner, array $chosen, array $later = []): void
    {
        $context = new OperationContext($owner, 'ai-manager', 'blueprint:'.$blueprint->id);
        $items = array_map(fn (int $i, array $item): array => ['later' => in_array($i, $later, true) || (($item['later'] ?? false) && ! in_array($i, $chosen, true))] + $item,
            array_keys($blueprint->items), $blueprint->items);
        $blueprint->update(['items' => $items]);
        foreach ($items as $i => $item) {
            if (! in_array($i, $chosen, true) || ($item['result']['ok'] ?? false)) {
                continue;
            }
            try {
                $items[$i]['result'] = DB::transaction(fn (): array => $this->put($context, $item));
            } catch (ManagerRefused $e) {
                $items[$i]['result'] = ['ok' => false, 'note' => $e->getMessage()];
            } catch (Throwable $e) {
                report($e);
                $items[$i]['result'] = ['ok' => false, 'note' => 'うまく作れませんでした。'];
            }
            // 途中で止まっても、建てたところまでは残す（もう一度押したときに、二度作らない）
            $blueprint->update(['items' => $items, 'built_at' => $blueprint->built_at ?? now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{ok: bool, url?: string, note?: string}
     */
    private function put(OperationContext $context, array $item): array
    {
        return match ($item['kind']) {
            'name' => $this->setting(SnsSettingKey::SnsName, $item['value']),
            'tagline' => $this->setting(SnsSettingKey::SnsTitle, $item['value']),
            'look' => $this->look($context->requestedBy, $item),
            'group' => $this->group($context, $item),
            'stock' => self::made($this->kit->make($context, 'stock', ['title' => $item['title'], 'content' => $item['content']])),
            'topic' => self::made($this->kit->make($context, 'topic', ['title' => $item['title'], 'content' => $item['content']], self::find($item['group']))),
            'event' => $this->event($context->requestedBy, $item),
        };
    }

    /** @return array{ok: bool} */
    private function setting(SnsSettingKey $key, string $value): array
    {
        DB::table('sns_settings')->updateOrInsert(['key' => $key->value], ['value' => $key->encode($key->coerce($value))]);
        $this->settings->clearCache();

        return ['ok' => true];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{ok: bool}
     */
    private function look(Member $owner, array $item): array
    {
        if (! Look::enabled()) {
            throw new ManagerRefused('この SNS では、見た目を変える機能がオフです。');
        }
        Look::wear(Look::spec($item), '見取り図の色', $owner);

        return $this->setting(SnsSettingKey::BrandColor, $item['accent']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{ok: bool, url: string, note?: string}
     */
    private function group(OperationContext $context, array $item): array
    {
        $same = Group::query()->where('name', $item['name'])->first();
        if ($same !== null) {
            return ['ok' => true, 'url' => '/groups/'.$same->id, 'note' => 'もうあったので、そのまま使います。'];
        }
        $made = $this->groups->create($context, $item['name'], $context->requestedBy, $item['description'] ?? null, secret: (bool) ($item['secret'] ?? false), everyone: (bool) ($item['everyone'] ?? false))[0];

        return $made->ok() ? ['ok' => true, 'url' => '/groups/'.$made->groupId] : throw new ManagerRefused($made->message);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{ok: bool, url: string, note?: string}
     */
    private function event(Member $owner, array $item): array
    {
        $group = self::find($item['group']);
        if (! Feature::GroupEvent->enabled() || ! GroupEventAccess::canPostEvent($group, $owner)) {
            throw new ManagerRefused("「{$group->name}」には、イベントを作れません。");
        }
        $same = GroupEvent::query()->where(['group_id' => $group->getKey(), 'name' => $item['title']])->whereDate('open_date', $item['date'])->first();
        if ($same !== null) {
            return ['ok' => true, 'url' => '/events/'.$same->id, 'note' => 'もうあったので、そのまま使います。'];
        }
        $event = ($this->createEvent)($owner, $group, new GroupEventFormData(
            name: $item['title'],
            body: $item['content'] ?? $item['title'],
            open_date: $item['date'],
            open_date_comment: '',
            area: $item['place'] ?? '',
            application_deadline: null,
            capacity: isset($item['capacity']) ? (int) $item['capacity'] : null,
            open_time: $item['time'] ?? '',
        ));

        return ['ok' => true, 'url' => '/events/'.$event->id];
    }

    /** 書き込む先のグループ。見取り図で選ばれなかったときは、ここに来ても無い */
    private static function find(string $name): Group
    {
        return Group::query()->where('name', $name)->first() ?? throw new ManagerRefused("グループ「{$name}」が無いので、作れませんでした。");
    }

    /** @return array{ok: bool, url?: string, note?: string} */
    private static function made(OperationResult $result): array
    {
        if (! $result->ok()) {
            throw new ManagerRefused($result->message);
        }
        $path = parse_url((string) ($result->detail['url'] ?? ''), PHP_URL_PATH);

        return ['ok' => true] + (is_string($path) ? ['url' => $path] : [])
            + ($result->outcome === OperationResult::UNCHANGED ? ['note' => 'もうあったので、そのまま使います。'] : []);
    }
}
