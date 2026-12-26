<?php

namespace App\Features\Priv8Kit;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormQuestions;
use App\Features\Priv8Maps\Actions\CreateMap;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Stock\Actions\SaveStockPage;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Tickets\TicketAccess;
use App\Features\Priv8Tickets\TicketEvent;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * priv8 SNS ツールキット: 入力欄（Flow・日記・トピック）から、ジェネリックアプリの物を貼る・その場で作る口
 * （2026-12-25、kit-insert。設定 PRIV8_KIT_FUSION、オフなら 404）。
 *
 * - GET /kit/search?q= : 題で探す（/kit/things に並ばない古い物・ほかの人の物）
 * - GET /kit/create?group=3 : その場で作れる種類
 * - POST /kit/create : アンケート（質問ひとつ）・マップ・Stock のページを作り、貼るカードを返す
 *
 * group は書き込む先のグループ。付いていれば、アンケートとマップはそのグループのメンバーだけの物になる。
 */
class KitComposeController extends Controller
{
    /** 見られるかを確かめる前に、題で拾う数 */
    private const SEARCH_POOL = 50;

    private const MODELS = [
        'form' => Form::class,
        'ticket' => TicketEvent::class,
        'map' => Map::class,
        'stock' => StockPage::class,
    ];

    public function search(Request $request): JsonResponse
    {
        $viewer = $this->member($request);
        $q = Str::trim((string) ($request->validate(['q' => ['required', 'string', 'max:100']])['q']));

        $things = [];
        foreach (array_intersect_key(KitSources::enabled(), self::MODELS) as $kind => $source) {
            $query = self::MODELS[$kind]::query()->orderByDesc('updated_at')->orderByDesc('id')->limit(self::SEARCH_POOL);
            $ids = SearchCollation::whereContains($query, 'title', $q)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $cards = $ids === [] ? [] : $source->cards($viewer, $ids);
            // 新しい順に戻し、下書き（貼っても相手に見えない）を外す
            $cards = array_filter(array_map(fn (int $id) => $cards[$id] ?? null, $ids), fn (?KitCard $c) => $c !== null && $c->status !== Form::STATUS_DRAFT);
            array_push($things, ...array_slice(array_values($cards), 0, KitSource::LIMIT));
        }

        return response()->json(['things' => array_map(fn (KitCard $c) => $c->toArray(), $things)]);
    }

    public function options(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $group = $request->integer('group');

        return response()->json([
            'kinds' => $this->kinds(),
            // チケットは券種・値段・同意事項を決めるので、専用の画面で作る
            'tickets' => (bool) config('priv8.tickets') && TicketAccess::canCreate($member, $group > 0 ? $group : null),
        ]);
    }

    public function store(Request $request, CreateMap $createMap, SaveStockPage $saveStock): JsonResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in($this->kinds())],
            'group' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'options' => ['required_if:kind,form', 'array', 'max:'.FormQuestions::MAX_OPTIONS],
            'options.*' => ['nullable', 'string', 'max:200'],
            'multiple' => ['boolean'],
            'content' => ['required_if:kind,stock', 'nullable', 'string', 'max:20000'],
        ], [
            'title.required' => '題を書いてください',
            'content.required_if' => '本文を書いてください',
            'options.required_if' => '選択肢を2つ以上書いてください',
        ]);
        $groupId = ($data['group'] ?? 0) > 0 ? (int) $data['group'] : null;
        if ($groupId !== null && ! MapAccess::inGroup($member, $groupId)) {
            throw ValidationException::withMessages(['group' => 'このグループのメンバーだけが作れます']);
        }

        $id = match ($data['kind']) {
            'form' => $this->form($member, $data, $groupId),
            'map' => (int) $createMap($member, $data['title'], $groupId)->id,
            'stock' => $this->stock($member, $data, $saveStock),
        };

        return response()->json(['card' => KitSources::enabled()[$data['kind']]->cards($member, [$id])[$id]->toArray()], 201);
    }

    /**
     * 質問ひとつの、受付中のアンケート。貼る書き込みが知らせになるので、公開のお知らせ（FormNotices）は送らない
     * （日記から作ると対象が SNS の全員になり、全員に届いてしまう）。
     *
     * @param  array<string, mixed>  $data
     */
    private function form(Member $member, array $data, ?int $groupId): int
    {
        $questions = FormQuestions::normalize([[
            'id' => Str::lower(Str::random(8)),
            'type' => ($data['multiple'] ?? false) ? 'checkbox' : 'choice',
            'title' => $data['title'],
            'required' => true,
            'options' => $data['options'],
        ]]);
        if (count($questions[0]['options']) < 2) {
            throw ValidationException::withMessages(['options' => '選択肢を2つ以上書いてください']);
        }

        return (int) Form::query()->create([
            'owner_id' => $member->getKey(),
            'scope' => $groupId !== null ? Form::SCOPE_GROUP : Form::SCOPE_MEMBERS,
            'group_id' => $groupId,
            'title' => $data['title'],
            'questions' => $questions,
            'status' => Form::STATUS_OPEN,
            'show_summary' => true,
            'published_notified_at' => now(),
            'responses_notified_at' => now(),
        ])->id;
    }

    /** @param  array<string, mixed>  $data */
    private function stock(Member $member, array $data, SaveStockPage $save): int
    {
        $title = StockTitle::normalize($data['title']);
        if (! StockTitle::isValid($title) || StockTitle::isSpecial($title)) {
            throw ValidationException::withMessages(['title' => 'このページ名は使えません。']);
        }
        if (StockPage::query()->where('title', $title)->exists()) {
            throw ValidationException::withMessages(['title' => '同じ名前のページがもうあります。戻って、探して貼ってください。']);
        }

        return (int) $save->save($member, $title, rtrim(str_replace(["\r\n", "\r"], "\n", $data['content'])), '', null, null)->id;
    }

    /** @return list<string> その場で作れる種類（設定がオンのもの） */
    private function kinds(): array
    {
        return array_values(array_intersect(['form', 'map', 'stock'], array_keys(KitSources::enabled())));
    }

    private function member(Request $request): Member
    {
        abort_unless((bool) config('priv8.kit_fusion'), 404);
        /** @var Member $member */
        $member = $request->user();

        return $member;
    }
}
