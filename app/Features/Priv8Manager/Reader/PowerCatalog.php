<?php

namespace App\Features\Priv8Manager\Reader;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Power\ScreenRunner;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * priv8: サーバーの外の Claude に渡す「画面でできることの一覧」と、Claude が返した手（do）を確かめて PowerActs の形にする所（manager-reader）。
 * 一覧は今のルートと入力の決まりから作るので、画面が増えれば頼めることも増える。
 *
 * Claude の説明の文だけを信じて押してもらうことはしない。実際に動かす操作・だれとして・入れる値を、サーバーが必ず添えて見せる。
 */
final class PowerCatalog
{
    /** 作る操作 => [できるものの表, 作った人の列, 元に戻すルート, その引数] */
    private const MAKES = [
        'diary.store' => ['diaries', 'member_id', 'diary.delete', 'diary'],
        'timeline.store' => ['timeline_posts', 'member_id', 'timeline.delete', 'timelinePost'],
        'group.topics.store' => ['group_topics', 'member_id', 'group.topics.delete', 'topic'],
        'group.events.store' => ['group_events', 'member_id', 'group.events.delete', 'event'],
        'priv8.forms.store' => ['priv8_forms', 'owner_id', 'priv8.forms.delete', 'form'],
        'priv8.maps.store' => ['priv8_maps', 'owner_id', 'priv8.maps.delete', 'map'],
    ];

    /** 戻す手を言われても、戻せるとは見せない操作 */
    private const FINAL = '/delete|destroy|purge|discard|^message\.|quit|refund/';

    private const INVERSE = ['ban' => 'unban', 'unban' => 'ban', 'grant' => 'revoke', 'revoke' => 'grant', 'withdraw' => null];

    /** @return list<array{route: string, uri: string, input: array<string, string>}> */
    public static function screens(): array
    {
        $screens = [];
        foreach (Routes::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if ($name === '' || array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === [] || ! ScreenRunner::allowed($name) || ! in_array('web', $route->gatherMiddleware(), true)) {
                continue;
            }
            $screens[] = ['route' => $name, 'uri' => $route->uri(), 'input' => str_contains($name, '.reactions.') ? ['emoji' => 'required'] : self::input($route)];
        }

        return $screens;
    }

    /**
     * @param  array<string, mixed>  $change  line・do・undo
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    public static function change(array $change, Member $requester): array
    {
        $do = self::act((array) ($change['do'] ?? []), $requester);
        [$undo, $made] = [null, null];
        if ($do['type'] === 'setting') {
            $undo = ['value' => app(SnsSettingService::class)->get(SnsSettingKey::from($do['key']))] + $do;
        } elseif ($do['type'] === 'rename') {
            $undo = ['name' => (string) Member::query()->whereKey($do['id'])->value('name')] + $do;
        } elseif ($do['type'] === 'member') {
            $undo = self::INVERSE[$do['act']] === null ? null : ['act' => self::INVERSE[$do['act']]] + $do;
        } elseif (isset(self::MAKES[$do['route']])) {
            [$table, $by, $route, $param] = self::MAKES[$do['route']];
            $undo = ['type' => 'screen', 'route' => $route, 'as' => $do['as'], 'params' => [$param => null], 'input' => []];
            $made = [$table, $by];
        } elseif (is_array($change['undo'] ?? null) && $change['undo'] !== [] && preg_match(self::FINAL, $do['route']) !== 1) {
            $undo = self::act($change['undo'], $requester);
        }
        $line = Str::trim((string) ($change['line'] ?? ''));

        return ['kind' => 'power', 'value' => mb_substr($line, 0, 300)."\n　└ ".self::plain($do), 'do' => $do, 'undo' => $undo] + ($made === null ? [] : ['made' => $made]);
    }

    /**
     * @param  array<string, mixed>  $act
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    private static function act(array $act, Member $requester): array
    {
        switch ($act['type'] ?? null) {
            case 'member':
                if (! array_key_exists((string) ($act['act'] ?? ''), self::INVERSE) || ! Member::query()->whereKey((int) ($act['id'] ?? 0))->exists()) {
                    throw new ManagerRefused('member の act か id が正しくありません。');
                }

                return ['type' => 'member', 'act' => (string) $act['act'], 'id' => (int) $act['id']];
            case 'rename':
                if (! Member::query()->whereKey((int) ($act['id'] ?? 0))->exists() || Str::trim((string) ($act['name'] ?? '')) === '') {
                    throw new ManagerRefused('rename の id か name が正しくありません。');
                }

                return ['type' => 'rename', 'id' => (int) $act['id'], 'name' => Str::trim((string) $act['name'])];
            case 'setting':
                $key = SnsSettingKey::tryFrom((string) ($act['key'] ?? ''));
                if ($key === null || $key === SnsSettingKey::AdminMailAddress || ! is_scalar($act['value'] ?? null)) {
                    throw new ManagerRefused('setting の key か value が正しくありません。');
                }

                return ['type' => 'setting', 'key' => $key->value, 'value' => $act['value']];
            case 'screen':
                $name = (string) ($act['route'] ?? '');
                $route = Routes::getRoutes()->getByName($name);
                if ($route === null || ! ScreenRunner::allowed($name) || array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
                    throw new ManagerRefused("{$name} という操作は一覧にありません。");
                }
                $params = (array) ($act['params'] ?? []);
                foreach ($route->parameterNames() as $param) {
                    if (! is_scalar($params[$param] ?? null) && ! str_contains($route->uri(), '{'.$param.'?}')) {
                        throw new ManagerRefused("{$name} には params の {$param} が要ります。");
                    }
                }
                $as = (int) ($act['as'] ?? $requester->getKey());
                if (! Member::query()->whereKey($as)->exists()) {
                    throw new ManagerRefused("as の {$as} という人はいません。");
                }

                return ['type' => 'screen', 'route' => $name, 'as' => $as, 'params' => $params, 'input' => (array) ($act['input'] ?? [])];
            default:
                throw new ManagerRefused('do の type は screen・member・setting・rename のどれかです。');
        }
    }

    /** 動かす手を、そのまま 1 行で */
    private static function plain(array $act): string
    {
        $name = fn (int $id): string => (string) Member::query()->whereKey($id)->value('name');
        if ($act['type'] === 'member') {
            return ['ban' => 'ログインを止める', 'unban' => 'ログインを戻す', 'grant' => 'SNS の管理者にする', 'revoke' => 'SNS の管理者から外す', 'withdraw' => '退会させる'][$act['act']].'：'.$name($act['id']);
        }
        if ($act['type'] === 'rename') {
            return 'ニックネーム：'.$name($act['id']).' → '.$act['name'];
        }
        $values = $act['type'] === 'setting' ? [$act['key'] => $act['value']] : $act['params'] + $act['input'];
        $shown = [];
        foreach ($values as $key => $value) {
            $value = Str::trim((string) preg_replace('/\s+/u', ' ', is_scalar($value) ? (is_bool($value) ? ($value ? 'はい' : 'いいえ') : (string) $value) : (string) json_encode($value, JSON_UNESCAPED_UNICODE)));
            $shown[] = "{$key}=".(mb_strlen($value) > 80 ? mb_substr($value, 0, 80).'…' : $value);
        }

        return ($act['type'] === 'setting' ? '設定' : $act['route'].'（'.$name($act['as']).' として）').'：'.implode('、', $shown);
    }

    /** @return array<string, string> 入力の名前 => 決まり（コードの書き方のまま） */
    private static function input(Route $route): array
    {
        [$class, $method] = array_pad(explode('@', $route->getActionName()), 2, '__invoke');
        if ($class === 'Closure' || ! method_exists($class, $method)) {
            return [];
        }
        $action = new ReflectionMethod($class, $method);
        $source = self::source($action);
        preg_match_all('/(?:\$this->|self::)(\w+)\(/', $source, $called); // 同じクラスの中に分けてある決まりも、1 段だけ見る
        foreach (array_unique($called[1]) as $name) {
            if ($name !== $method && method_exists($class, $name) && ! method_exists(Controller::class, $name)) {
                $source .= self::source(new ReflectionMethod($class, $name));
            }
        }
        foreach ($action->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)) {
                foreach ([$type->getName(), get_parent_class($type->getName())] as $request) {
                    if (is_string($request) && $request !== FormRequest::class) {
                        $source .= file_get_contents((string) (new ReflectionClass($request))->getFileName());
                    }
                }
            }
        }
        $input = [];
        preg_match_all('/[\'"]([a-z_]+(?:\.[a-z_*]+)*)[\'"]\s*=>\s*(\[?[^\n]{0,160})/', $source, $found, PREG_SET_ORDER);
        foreach ($found as $one) {
            if (! str_contains($one[2], 'normalizeNewlines') && preg_match('/required|nullable|sometimes|\'(?:string|integer|boolean|array|date)|[rR]ule/', $one[2]) === 1) {
                $input[$one[1]] ??= rtrim(Str::trim($one[2]), ',');
            }
        }
        preg_match_all('/\$request->(?:input|string|integer|boolean)\(\s*\'([a-z_]+)\'/', $source, $read);
        foreach ($read[1] as $name) {
            $input[$name] ??= '';
        }

        return $input;
    }

    private static function source(ReflectionMethod $method): string
    {
        $from = $method->getStartLine() ?: 1;

        return implode('', array_slice(file((string) $method->getFileName()) ?: [], $from - 1, ($method->getEndLine() ?: $from) - $from + 1));
    }
}
