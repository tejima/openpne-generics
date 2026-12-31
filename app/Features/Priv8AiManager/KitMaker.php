<?php

namespace App\Features\Priv8AiManager;

use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Priv8Blueprint\Blueprint;
use App\Features\Priv8Blueprint\BlueprintItems;
use App\Features\Priv8Blueprint\BlueprintTalk;
use App\Features\Priv8Forms\Actions\CreateForm;
use App\Features\Priv8Forms\Actions\SaveForm;
use App\Features\Priv8Forms\Actions\SetFormStatus;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormQuestions;
use App\Features\Priv8Forms\FormSettings;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8Maps\Actions\CreateMap;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Features\Priv8Stock\Actions\SaveStockPage;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Features\Priv8Tickets\Actions\SaveTicketEvent;
use App\Features\Priv8Tickets\Payjp;
use App\Features\Priv8Tickets\TicketAccess;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * priv8: サーバーの中の管理人が、頼まれたアンケート・チケット・Stock のページ・マップを中身まで作る（priv8:kit:make、2026-12-26）。
 *
 * - 作るのも持ち主も、頼んだ人（あとから本人が画面で直せて、結果も見られる）。その人が画面で作れないものは作らない
 * - 外してあるアプリは、サイトの管理者の頼みなら入れ直してから作る。設定（.env など）で切ってあれば作らない
 * - 同じ題のものがもうあれば作らず、そのことを伝える（同じ頼みを二度行わないため）
 * - アンケートとチケットは受け付けまで始める。ただし、有料の券種があって支払いの準備ができていなければ、下書きのまま残す
 * - 結果の文に開く先を付ける。グループの操作と同じ記録に残る
 */
class KitMaker
{
    /** 種類 => 出し入れの印（SiteApps::APPS）。もとからある機能は null */
    public const KINDS = ['form' => 'form', 'tickets' => 'ticket', 'stock' => 'stock', 'map' => 'map', 'topic' => null, 'blueprint' => null, 'plan' => null];

    public function __construct(
        private readonly CreateForm $createForm,
        private readonly SaveForm $saveForm,
        private readonly SetFormStatus $setFormStatus,
        private readonly SaveTicketEvent $saveTickets,
        private readonly SaveStockPage $saveStock,
        private readonly CreateMap $createMap,
        private readonly CreateTopic $createTopic,
        private readonly SiteApps $apps,
    ) {}

    /** @param array<string, mixed> $spec */
    public function make(OperationContext $context, string $kind, array $spec, ?Group $group = null): OperationResult
    {
        $title = Str::trim(is_scalar($spec['title'] ?? null) ? (string) $spec['title'] : '');
        $refused = match (true) {
            ! array_key_exists($kind, self::KINDS) => '作れるのは form・tickets・stock・map・topic・blueprint・plan のどれかです。',
            $title === '' || mb_strlen($title) > 200 => '題は 1〜200 文字で決めてください。',
            self::KINDS[$kind] !== null && ! $this->appReady($context->requestedBy, self::KINDS[$kind]) => "「{$title}」は作れませんでした。このサイトでは、そのアプリを外しています。",
            default => null,
        };
        if ($refused !== null) {
            return $this->record($context, $kind, $group, $title, OperationResult::REFUSED, $refused);
        }

        try {
            [$outcome, $message, $url] = DB::transaction(fn (): array => match ($kind) {
                'form' => $this->form($context->requestedBy, $title, $spec, $group),
                'tickets' => $this->tickets($context->requestedBy, $title, $spec, $group),
                'stock' => $this->stock($context->requestedBy, $title, $spec),
                'map' => $this->map($context->requestedBy, $title, $spec, $group),
                'blueprint' => $this->blueprint($context->requestedBy, $title, $spec),
                'plan' => $this->plan($context->requestedBy, $spec),
                'topic' => $this->topic($context->requestedBy, $title, $spec, $group),
            });
        } catch (ValidationException $e) {
            return $this->record($context, $kind, $group, $title, OperationResult::REFUSED, "「{$title}」は作れませんでした。".implode(' ', $e->validator->errors()->all()));
        }

        return $this->record($context, $kind, $group, $title, $outcome, $message.($url === null ? '' : ' '.$url), $url === null ? [] : ['url' => $url]);
    }

    /** アプリを使えるか。SNS の中で外してあるだけなら、サイトの管理者の頼みのときは入れ直す（使いたいから頼んでいるので） */
    private function appReady(Member $member, string $app): bool
    {
        [, $key] = SiteApps::APPS[$app];
        if (config("priv8.{$key}")) {
            return true;
        }
        if (! SiteApps::enabled() || ! SiteAdmin::is($member) || app(SiteValues::class)->get("app.{$app}") !== false) {
            return false;
        }
        $this->apps->put($app, null);
        if (config("priv8.{$key}")) {
            return true;
        }
        $this->apps->put($app, false);

        return false;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function form(Member $member, string $title, array $spec, ?Group $group): array
    {
        $same = Form::query()->where('owner_id', $member->getKey())->where('title', $title)->where('status', '!=', Form::STATUS_CLOSED)->first();
        if ($same !== null) {
            return [OperationResult::UNCHANGED, "アンケート「{$title}」がもうあります。", route('priv8.forms.show', $same)];
        }
        $questions = array_map(fn (mixed $q): mixed => is_array($q) ? ['id' => Str::lower(Str::random(8))] + $q : $q,
            is_array($spec['questions'] ?? null) ? array_values($spec['questions']) : []);
        // 選ぶ質問に選択肢が無いと答えられないので、作る前に断る
        foreach ($questions as $q) {
            if (is_array($q) && in_array($q['type'] ?? null, FormQuestions::CHOICE_TYPES, true) && ! is_array($q['options'] ?? null)) {
                throw ValidationException::withMessages(['questions' => '選ぶ質問には、選択肢を入れてください。']);
            }
        }

        $form = ($this->createForm)($member, (int) $group?->getKey())->refresh();
        $saved = ($this->saveForm)($form, (int) $form->version, FormSettings::changes($member, $form, [
            'title' => $title,
            'description' => $spec['description'] ?? '',
            'scope' => $group === null ? Form::SCOPE_MEMBERS : Form::SCOPE_GROUP,
            'groupId' => $group?->getKey(),
            'anonymous' => ($spec['anonymous'] ?? false) === true,
            'allowEdit' => true,
            'showSummary' => ($spec['show_summary'] ?? true) !== false,
            'closesAt' => $spec['closes_at'] ?? null,
            'questions' => $questions,
        ]));
        ($this->setFormStatus)($saved, Form::STATUS_OPEN);

        return [OperationResult::DONE, "アンケート「{$title}」（質問 ".count($questions).' 個）を作り、受け付けを始めました。'.self::seenBy($group), route('priv8.forms.show', $saved)];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function tickets(Member $member, string $title, array $spec, ?Group $group): array
    {
        if (! TicketAccess::canCreate($member, $group?->getKey())) {
            throw ValidationException::withMessages(['title' => 'チケットの催しを作れるのは、サイトの管理者と、グループの管理者・副管理者です。']);
        }
        $same = TicketEvent::query()->where('owner_id', $member->getKey())->where('title', $title)->where('status', '!=', TicketEvent::STATUS_CLOSED)->first();
        if ($same !== null) {
            return [OperationResult::UNCHANGED, "チケットの催し「{$title}」がもうあります。", route('priv8.tickets.show', $same)];
        }
        $data = validator($spec, [
            'description' => ['nullable', 'string', 'max:20000'],
            'venue' => ['nullable', 'string', 'max:200'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'max_per_member' => ['nullable', 'integer', 'min:1', 'max:50'],
            'types' => ['required', 'array', 'min:1', 'max:30'],
            'types.*.name' => ['required', 'string', 'max:100'],
            'types.*.description' => ['nullable', 'string', 'max:2000'],
            'types.*.price' => ['nullable', 'integer', 'min:0', 'max:9999999', fn (string $a, mixed $v, callable $fail) => $v > 0 && $v < 50 ? $fail('有料の券種は 50 円以上にしてください。') : null],
            'types.*.capacity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ])->validate();

        $event = TicketEvent::query()->create([
            'owner_id' => $member->getKey(),
            'group_id' => $group?->getKey(),
            'audience' => TicketEvent::AUDIENCE_MEMBERS,
            'title' => $title,
        ]);
        ($this->saveTickets)($event, [
            'title' => $title,
            'description' => $data['description'] ?? '',
            'venue' => $data['venue'] ?? '',
            'startsAt' => $data['starts_at'] ?? null,
            'endsAt' => $data['ends_at'] ?? null,
            'audience' => $group === null ? TicketEvent::AUDIENCE_MEMBERS : TicketEvent::AUDIENCE_GROUP,
            'maxPerMember' => $data['max_per_member'] ?? 4,
            'types' => array_map(fn (array $t): array => ['price' => (int) ($t['price'] ?? 0)] + $t, $data['types']),
        ]);

        $paid = array_filter($data['types'], fn (array $t): bool => (int) ($t['price'] ?? 0) > 0) !== [];
        if ($paid && Payjp::disabledReason() !== null) {
            return [OperationResult::DONE, "チケットの催し「{$title}」を下書きで作りました。有料の券種は、支払い（PAY.JP）の準備ができてから受付を始められます。", route('priv8.tickets.manage', $event)];
        }
        $event->update(['status' => TicketEvent::STATUS_OPEN]);

        return [OperationResult::DONE, "チケットの催し「{$title}」（券種 ".count($data['types']).' つ）を作り、受付を始めました。', route('priv8.tickets.show', $event)];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function stock(Member $member, string $given, array $spec): array
    {
        $title = StockTitle::normalize($given);
        if (! StockTitle::isValid($title) || StockTitle::isSpecial($title)) {
            throw ValidationException::withMessages(['title' => 'この題は Stock のページには使えません。']);
        }
        if (StockPage::query()->where('title', $title)->exists()) {
            return [OperationResult::UNCHANGED, "Stock のページ「{$title}」がもうあります（書き換えていません）。", url(StockTitle::url($title))];
        }
        $content = is_string($spec['content'] ?? null) ? rtrim(str_replace(["\r\n", "\r"], "\n", $spec['content'])) : '';
        $content = self::stockText($title, $content);
        if (strlen($content) > 200_000) {
            throw ValidationException::withMessages(['content' => '本文が長すぎます。']);
        }
        $this->saveStock->save($member, $title, $content, '管理人が下書きを作りました', null);
        // Stock を開くと最初に出るページが無いと、「ページはありません」と出て、作ったものにたどり着けない
        if ($title !== StockTitle::MAIN_PAGE && StockPage::query()->where('title', StockTitle::MAIN_PAGE)->doesntExist()) {
            $this->saveStock->save($member, StockTitle::MAIN_PAGE, "ここから、みんなで書いたページを開けます。\n\n* [[{$title}]]", '管理人が入口を作りました', null);
        }

        return [OperationResult::DONE, "Stock のページ「{$title}」を作りました。読めるのは SNS の参加者だけです。ログインしていない人にも見せるには、ページのいちばん下の「外部に公開する」を押します。", url(StockTitle::url($title))];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function map(Member $member, string $title, array $spec, ?Group $group): array
    {
        if ($group !== null && ! MapAccess::inGroup($member, (int) $group->getKey())) {
            throw ValidationException::withMessages(['group' => '参加しているグループを選んでください。']);
        }
        $same = Map::query()->where('owner_id', $member->getKey())->where('title', $title)->first();
        if ($same !== null) {
            return [OperationResult::UNCHANGED, "マップ「{$title}」がもうあります。", route('priv8.maps.show', $same)];
        }
        $at = validator($spec, [
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-85,85'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ])->validate();
        $map = ($this->createMap)($member, $title, $group?->getKey());
        if (isset($at['lat'], $at['lng'])) {
            $map->update(['center_lat' => (float) $at['lat'], 'center_lng' => (float) $at['lng'], 'zoom' => 16]);
        }

        return [OperationResult::DONE, "マップ「{$title}」を作りました。", route('priv8.maps.show', $map)];
    }

    /**
     * お知らせなど、時間とともに流れていく話（2026-12-28）
     *
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function topic(Member $member, string $title, array $spec, ?Group $group): array
    {
        if ($group === null || ! Feature::GroupTopic->enabled() || ! GroupTopicAccess::canPostTopic($group, $member)) {
            throw ValidationException::withMessages(['group' => 'トピックは、書き込めるグループを選んで書いてください。']);
        }
        $body = validator($spec, ['content' => ['required', 'string', 'max:10000']], [], ['content' => '本文'])->validate()['content'];
        $same = GroupTopic::query()->where(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'name' => $title])->first();
        if ($same !== null) {
            return [OperationResult::UNCHANGED, "「{$group->name}」に、トピック「{$title}」がもうあります。", url('/topics/'.$same->id)];
        }
        $topic = ($this->createTopic)($member, $group, new GroupTopicFormData($title, self::topicText($body)));

        return [OperationResult::DONE, "「{$group->name}」に、トピック「{$title}」を書きました。".(Fixed::is($group) ? 'SNS ホームの「お知らせ」に並びます。' : self::seenBy($group)), url('/topics/'.$topic->id)];
    }

    /**
     * 見取り図（章 day3）。描くだけで、何も作らない。作るのは、管理人室で一つずつ勧めて、オーナーがよいと答えたとき
     *
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function blueprint(Member $member, string $title, array $spec): array
    {
        if (! Blueprint::enabled() || ! SiteAdmin::is($member)) {
            throw ValidationException::withMessages(['title' => '見取り図を描けるのは、サイトの管理者の頼みだけです。']);
        }
        $source = is_string($spec['source'] ?? null) ? mb_substr($spec['source'], 0, 15000) : '';
        $items = BlueprintItems::clean(is_array($spec['items'] ?? null) ? $spec['items'] : [], $source);
        $missing = array_values(array_filter(is_array($spec['missing'] ?? null) ? $spec['missing'] : [], fn (mixed $m): bool => is_string($m) && Str::trim($m) !== '' && mb_strlen($m) <= 200));
        $blueprint = Blueprint::query()->create(['owner_id' => $member->getKey(), 'title' => $title, 'source' => $source, 'items' => $items, 'missing' => array_slice($missing, 0, 8)]);

        app(BlueprintTalk::class)->begin($blueprint);

        return [OperationResult::DONE, '紹介文を読みました（中身 '.count($items).' つ）。まだ何も作っていません。', null];
    }

    /**
     * いま勧めているものへの、オーナーの答え（AI が読み取ったもの）
     *
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function plan(Member $member, array $spec): array
    {
        $said = app(BlueprintTalk::class)->decide($member, is_string($spec['answer'] ?? null) ? $spec['answer'] : '', is_array($spec['change'] ?? null) ? $spec['change'] : []);

        return [OperationResult::DONE, $said === '' ? '次のものを勧める。' : (string) preg_replace('/\s*\n\s*/u', ' ', $said), null];
    }

    /**
     * AI の書きぐせを、Stock の書き方に直す。スマホでは見出しの下が畳まれるので、全体が 1 つの見出しの下にあると白紙に見える（2026-12-30 の点検）。
     * 題と同じ見出しは外し、ほかの見出しは、同じ段が続かないなら太字の行にする
     */
    private static function stockText(string $title, string $content): string
    {
        $content = (string) preg_replace('/\A\s*(={1,6})\s*'.preg_quote($title, '/').'\s*\1[ \t]*(\n+|\z)/u', '', $content);
        if (preg_match('/\A\s*(={1,6})\s*([^=\n]+?)\s*\1[ \t]*(?:\n+|\z)(.*)\z/us', $content, $m) === 1
            && preg_match('/^={1,'.strlen($m[1]).'}[^=]/mu', $m[3]) !== 1) {
            $content = "'''{$m[2]}'''\n\n{$m[3]}";
        }

        return (string) preg_replace('/\*\*(?=\S)([^*\n]+?)(?<=\S)\*\*/u', "'''$1'''", $content);
    }

    /** トピックは飾りの記号がそのまま出るので外し、[[Stock のページ名]] を開けるリンクにする（AI にはアドレスが分からず、行き先のないリンクを書いた） */
    private static function topicText(string $body): string
    {
        $body = (string) preg_replace('/\*\*(?=\S)([^*\n]+?)(?<=\S)\*\*/u', '$1', $body);

        return (string) preg_replace_callback('/\[\[([^\[\]|\n]+)\]\]/u', function (array $m): string {
            $title = StockTitle::normalize($m[1]);

            return StockPage::query()->where('title', $title)->exists() ? "{$title}\n".url(StockTitle::url($title)) : $m[1];
        }, $body);
    }

    /** グループの中だけのものは、見える人を結果に書く（「全員が答えられます」と、うその返事をさせないため） */
    private static function seenBy(?Group $group): string
    {
        return match (true) {
            $group === null => '',
            Fixed::is($group) => "（「{$group->name}」に入っている全員に見えます）",
            default => "（見えるのは「{$group->name}」に入っている ".$group->members()->count().' 人だけです。ほかの人には出ません）',
        };
    }

    /** @param array<string, mixed> $detail */
    private function record(OperationContext $context, string $kind, ?Group $group, string $title, string $outcome, string $message, array $detail = []): OperationResult
    {
        GroupOperation::create([
            'operation' => 'make',
            'group_id' => $group?->getKey(),
            'group_name' => $group->name ?? mb_substr($title, 0, 200),
            'requested_by' => $context->requestedBy->getKey(),
            'approved_by' => $context->approvedBy?->getKey(),
            'actor' => $context->actor,
            'via' => $context->via,
            'outcome' => $outcome,
            'message' => $message,
            'detail' => ['kind' => $kind] + $detail,
        ]);

        return new OperationResult('make', $outcome, $message, $group?->getKey(), $detail);
    }
}
