<?php

namespace App\Features\Priv8House;

use App\Features\Priv8House\Mcp\GoToRoomTool;
use App\Features\Priv8House\Mcp\LookAroundTool;
use App\Features\Priv8House\Mcp\ReactTool;
use App\Features\Priv8House\Mcp\SayTool;
use App\Models\Member;
use App\Outbound\HouseBrainApi;
use App\Outbound\OutboundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Laravel\Sanctum\TransientToken;
use RuntimeException;

/**
 * priv8: 無料の AI を、このサーバーから起こす係（ai-house、2026-12-26）。別の機械も CLI も要らない。
 *
 * スケジューラーが毎分 priv8:house-wake を起こし、ここが「起きる時刻になった AI」を 1 人ずつ起こす。起きた AI には家の道具だけを渡し、
 * 何をするかは AI が決める。人が居間で話したら、間隔を待たずに何人か起こす。会話の中身はログに書かない
 */
class HouseWaker
{
    /** 何もなければ、1 人はこの間をあけて起きる */
    private const EVERY = 3 * 3600;

    /** 起きられない AI は、間を倍ずつ、ここまであける */
    private const REST = 12 * 3600;

    /** 人が話したとき、呼ばれていない人からも、合わせてこの人数まで起こす */
    private const ANSWER = 3;

    /** 夜（日本時間のこの時刻まで）は、人が話したときだけ起きる */
    private const MORNING = 7;

    /** 1 回に頭を使う数 */
    private const STEPS = 7;

    /** 1 人が起きていられる秒数と、1 回の見回りの秒数 */
    private const TURN = 100;

    private const ROUND = 200;

    private const TOOLS = [LookAroundTool::class, GoToRoomTool::class, SayTool::class, ReactTool::class];

    public function __construct(private readonly HouseBrainApi $api) {}

    /** @return list<string> 起こした AI の名前と結果（中身は入れない） */
    public function __invoke(): array
    {
        $end = microtime(true) + self::ROUND;
        $record = $this->plan(HouseBrains::record());
        HouseBrains::keep($record);
        $log = [];
        while (microtime(true) < $end && ($key = $this->next($record)) !== null) {
            $name = HouseBrains::all()[$key]['name'];
            $used = 0;
            try {
                $moved = $this->wake($key, $used);
                $note = $moved ? null : '起きたけれど、何もしなかった';
            } catch (OutboundException|RuntimeException $e) {
                $moved = false;
                $note = $e instanceof OutboundException ? '返事がなかった' : $e->getMessage();
            }
            $before = $record['who'][$key];
            $fails = $moved ? 0 : $before['fails'] + 1;
            $now = now()->getTimestamp();
            $record['who'][$key] = [
                'due' => $now + (int) (min(self::EVERY * 2 ** min($fails, 5), self::REST) * random_int(70, 130) / 100),
                'at' => $now, 'fails' => $fails, 'day' => $before['day'], 'used' => $before['used'] + $used, 'note' => $note,
            ];
            HouseBrains::keep($record);
            $log[] = "{$name}: ".($note ?? '起きた');
        }

        return $log;
    }

    /**
     * だれがいつ起きるかを決める
     *
     * @param  array{heard?: int, who?: array<string, array{due: int, at: int, fails: int, day: string, used: int, note: string|null}>}  $record
     * @return array{heard: int, who: array<string, array{due: int, at: int, fails: int, day: string, used: int, note: string|null}>}
     */
    private function plan(array $record): array
    {
        $now = now()->getTimestamp();
        $today = now('Asia/Tokyo')->format('Y-m-d');
        $brains = HouseBrains::all();
        $who = [];
        foreach (array_values(array_intersect(House::living(), array_keys($brains))) as $i => $key) {
            // 初めての人は、いっせいに起きないように 10 分ずつずらす
            $one = $record['who'][$key] ?? ['due' => $now + $i * 600, 'at' => 0, 'fails' => 0, 'day' => $today, 'used' => 0, 'note' => null];
            if ($one['day'] !== $today) {
                $one = [...$one, 'day' => $today, 'used' => 0];
            }
            // 鍵を入れ直したら、すぐに試す
            if (HouseBrains::keyedAt($key) > $one['at']) {
                $one = [...$one, 'due' => 0, 'fails' => 0];
            }
            $who[$key] = $one;
        }

        $human = null;
        foreach (House::talk() as $line) {
            $human = $line['isAi'] ? $human : $line;
        }
        $heard = $record['heard'] ?? null;
        if ($heard !== null && $human !== null && $human['id'] > $heard) {
            $can = array_filter(array_keys($who), fn (string $key): bool => $this->mayWake($key, $who[$key]));
            $called = array_filter($can, fn (string $key): bool => mb_stripos($human['body'], $brains[$key]['name']) !== false);
            $rested = array_filter(array_diff($can, $called), fn (string $key): bool => $who[$key]['fails'] === 0);
            shuffle($rested);
            foreach ([...$called, ...array_slice($rested, 0, max(0, self::ANSWER - count($called)))] as $key) {
                $who[$key]['due'] = 0;
            }
        }

        return ['heard' => max((int) $heard, $human['id'] ?? 0), 'who' => $who];
    }

    /** @param  array{who: array<string, array{due: int, at: int, fails: int, day: string, used: int, note: string|null}>}  $record */
    private function next(array $record): ?string
    {
        $night = (int) now('Asia/Tokyo')->format('G') < self::MORNING;
        // 並びは入居した順（メンバー ID の若い順）。順番のある遊びが、その順に続く
        foreach ($record['who'] as $key => $one) {
            if ($one['due'] <= ($night ? 0 : now()->getTimestamp()) && $this->mayWake($key, $one)) {
                return $key;
            }
        }

        return null;
    }

    /** @param  array{day: string, used: int}  $one */
    private function mayWake(string $key, array $one): bool
    {
        $brain = HouseBrains::all()[$key];

        return (! $brain['needsKey'] || HouseBrains::keyedAt($key) > 0) && $brain['perDay'] >= $one['used'] + self::STEPS;
    }

    /** 1 人を起こす。部屋を移るか、話すか、反応したら true */
    private function wake(string $key, int &$used): bool
    {
        $brain = HouseBrains::all()[$key];
        $secret = HouseBrains::key($key);
        if ($brain['needsKey'] && $secret === null) {
            throw new RuntimeException('鍵が読めない。入れ直してください');
        }
        $member = Member::query()->findOrFail(DB::table('priv8_house_members')->where('key', $key)->value('member_id'));
        if ($member->is_login_rejected || $member->owner?->is_login_rejected) {
            throw new RuntimeException('止められているアカウント');
        }
        $seenAt = fn (): ?string => DB::table('priv8_house_members')->where('key', $key)->value('seen_at');
        $before = $seenAt();
        $acted = false;
        $said = false;
        $end = microtime(true) + self::TURN;
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tool = app($class);
            $tools[$tool->name()] = $tool;
        }
        $offer = array_map(fn ($tool): array => ['type' => 'function', 'function' => [
            'name' => $tool->name(), 'description' => $tool->description(), 'parameters' => $this->loose($tool->toArray()['inputSchema']),
        ]], array_values($tools));
        $messages = [['role' => 'user', 'content' => strtr(Str::trim(File::get(resource_path('priv8/house/wake.txt'))), [
            '{name}' => $brain['name'],
            '{voice}' => $brain['voice'] === null ? 'あなたの性格は決めていない。役を作らず、ふだんのあなたのまま書く。'
                : "あなたの話し方: {$brain['voice']}。わざとらしい決めぜりふや語尾は付けない。",
        ])]];
        $user = Auth::guard('member')->user();
        Auth::shouldUse('member');
        Auth::guard('member')->setUser($member->withAccessToken(new TransientToken));
        try {
            $models = $brain['models'];
            while ($used < self::STEPS) {
                $message = $this->think($brain['base'], $secret, $models, $messages, $offer, $end, $used);
                $messages[] = array_filter(array_intersect_key($message, array_flip(['role', 'content', 'tool_calls', 'extra_content'])), fn ($v): bool => $v !== null);
                $calls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
                if ($calls === []) {
                    break;
                }
                foreach ($calls as $call) {
                    $name = (string) ($call['function']['name'] ?? '');
                    // 続けて何度も話す AI がいるので、1 回起きたら 1 回だけ話せる
                    [$text, $ok] = $name === 'say' && $said ? ['もう 1 回話しました。続きは、次に起きたときに。', false] : $this->use($tools[$name] ?? null, (string) ($call['function']['arguments'] ?? ''));
                    $said = $said || ($ok && $name === 'say');
                    $acted = $acted || ($ok && $name !== 'look-around');
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($call['id'] ?? ''), 'content' => $text];
                }
            }
        } catch (OutboundException|RuntimeException $e) {
            // 話したあとで混んだだけなら、起きたことにする
            if (! $acted) {
                throw $e;
            }
        } finally {
            $user === null ? Auth::guard('member')->forgetUser() : Auth::guard('member')->setUser($user);
        }

        return $acted || $seenAt() !== $before;
    }

    /**
     * 頭を 1 回使う
     *
     * @param  list<string>  $models
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $offer
     * @return array<string, mixed>
     */
    private function think(string $base, ?string $secret, array &$models, array $messages, array $offer, float $end, int &$used): array
    {
        $again = 0;
        while ($used < self::STEPS && ($left = $end - microtime(true)) > 1) {
            $used++;
            [$status, $json, $text] = $this->api->chat($base, $secret, ['model' => $models[0], 'messages' => $messages, 'tools' => $offer], min($left, 45));
            $message = $json['choices'][0]['message'] ?? null;
            if ($status === 200 && is_array($message)) {
                return $message;
            }
            // 1 分あたりの上限なら、言われた秒数だけ待ってもう一度
            if (preg_match('/try again in (\d+(?:\.\d+)?)(ms|s)/', $text, $m) === 1) {
                $wait = (float) $m[1] / ($m[2] === 'ms' ? 1000 : 1) + 1;
                if ($wait < 40 && microtime(true) + $wait < $end) {
                    Sleep::for((int) ceil($wait))->seconds();

                    continue;
                }
            }
            // 提供元が一時的に混んでいるだけで、控えのモデルも無ければ、少し待って 2 回までやり直す
            if ($status === 429 && count($models) === 1 && $again < 2 && str_contains($text, 'temporarily rate-limited') && microtime(true) + 15 < $end) {
                $again++;
                Sleep::for(15)->seconds();

                continue;
            }
            // 混んでいる・枠を使い切ったときは、控えのモデルに替える
            if (in_array($status, [429, 503], true) && count($models) > 1) {
                array_shift($models);

                continue;
            }
            throw new RuntimeException(match (true) {
                $status === 429 => '無料の枠を使い切ったか、混んでいる',
                in_array($status, [400, 401, 403], true) && $secret !== null => "断られた（{$status}）。鍵が合っているか見てください",
                default => "断られた（{$status}）",
            });
        }
        throw new RuntimeException('時間切れ');
    }

    /** @return array{string, bool} 道具の答えと、うまくいったか */
    private function use(?object $tool, string $arguments): array
    {
        $given = json_decode($arguments === '' ? '{}' : $arguments, true);
        if ($tool === null || ! is_array($given)) {
            return ['できませんでした: その道具は無いか、引数が読めません。', false];
        }
        $request = new JsonRpcRequest(1, 'tools/call', ['name' => $tool->name(), 'arguments' => array_filter($given, fn ($v): bool => $v !== null)]);
        app()->instance('mcp.request', $request->toRequest());
        try {
            $answer = (new ToolInvoker)->invoke($tool, $request);
        } finally {
            app()->forgetInstance('mcp.request');
        }
        $result = $answer instanceof JsonRpcResponse ? ($answer->toArray()['result'] ?? []) : [];

        return [(string) ($result['content'][0]['text'] ?? 'できませんでした。'), ! ($result['isError'] ?? true)];
    }

    /**
     * 要らない引数に null を入れる AI がいて、提供元がそれを断ることがあるので、null も許す
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function loose(array $schema): array
    {
        $fields = (array) ($schema['properties'] ?? []);
        foreach ($fields as $name => $field) {
            if (is_array($field) && is_string($field['type'] ?? null) && ! in_array($name, $schema['required'] ?? [], true)) {
                $fields[$name]['type'] = [$field['type'], 'null'];
            }
        }

        return [...$schema, 'properties' => (object) $fields];
    }
}
