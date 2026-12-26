<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MailFromAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * priv8: Flow のお知らせ（FlowAnnouncements、flow-announcements-proto、試作）。設定がオフなら 404。
 */
class FlowAnnouncementController extends Controller
{
    /** 上の帯・見た目を変える書き込み・付けられるか */
    public function index(Request $request): JsonResponse
    {
        return response()->json(FlowAnnouncements::state($this->member($request)));
    }

    /** ふつうに書き込んだあと、その書き込みをお知らせにする */
    public function store(Request $request, Group $group): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(GroupTalkAccess::canView($group, $member), 404);
        $id = (int) $request->validate(['message_id' => ['required', 'integer']])['message_id'];
        $message = GroupMessage::query()->where('group_id', $group->getKey())->find($id);
        abort_if($message === null, 404);

        try {
            $announcement = FlowAnnouncements::announce($member, $message);
        } catch (RuntimeException $e) {
            return match ($e->getMessage()) {
                'forbidden', 'not-yours' => abort(403),
                'limit' => response()->json(['error' => 'limit', 'quota' => FlowAnnouncements::quota()], 422),
                default => response()->json(['error' => $e->getMessage()], 422),
            };
        }

        return response()->json(['id' => $announcement->getKey(), 'url' => $announcement->url()] + FlowAnnouncements::state($member), 201);
    }

    /** 読んだ（上の帯から消す） */
    public function read(Request $request, FlowAnnouncement $announcement): JsonResponse
    {
        $member = $this->member($request);
        FlowAnnouncements::markRead($member, (int) $announcement->getKey());

        return response()->json(FlowAnnouncements::state($member));
    }

    /** お知らせのメールの受け取り方の案内と、受け取るかどうか */
    public function mail(Request $request): InertiaResponse
    {
        $member = $this->member($request);

        return Inertia::render('priv8/flow-announcement-mail', [
            'mail' => FlowAnnouncements::wantsMail($member),
            'from' => MailFromAddress::sender(),
            'site' => sns_name(),
            'subjectPrefix' => '['.sns_name().' お知らせ]',
        ]);
    }

    public function setMail(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        FlowAnnouncements::setMail($member, $enabled);

        return response()->json(['mail' => $enabled]);
    }

    /** Gmail に読み込めるフィルタ（受信箱を飛ばしてラベルを付ける） */
    public function filters(Request $request): Response
    {
        $this->member($request);
        $from = htmlspecialchars(MailFromAddress::sender(), ENT_XML1);
        $prefix = htmlspecialchars('"['.sns_name().' お知らせ]"', ENT_XML1);
        $label = htmlspecialchars(sns_name().'/お知らせ', ENT_XML1);
        $updated = now()->toIso8601ZuluString();
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom" xmlns:apps="http://schemas.google.com/apps/2006">
  <title>Mail Filters</title>
  <updated>{$updated}</updated>
  <entry>
    <category term="filter"></category>
    <title>Mail Filter</title>
    <updated>{$updated}</updated>
    <content></content>
    <apps:property name="from" value="{$from}"/>
    <apps:property name="subject" value="{$prefix}"/>
    <apps:property name="label" value="{$label}"/>
    <apps:property name="shouldArchive" value="true"/>
    <apps:property name="shouldNeverSpam" value="true"/>
  </entry>
</feed>

XML;

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="mailFilters.xml"',
        ]);
    }

    /**
     * メールの「受け取らない」（署名付きの URL、ログインなし）。GET は確かめる画面、POST で止める
     * （メールの List-Unsubscribe-Post のワンクリックも POST で来る）。
     */
    public function unsubscribe(Request $request, Member $member): Response
    {
        abort_unless(FlowAnnouncements::enabled(), 404);
        if ($request->isMethod('post')) {
            FlowAnnouncements::setMail($member, false);

            return response(self::page('お知らせのメールを止めました。', '<p>通知の一覧とプッシュには、これまでどおり届きます。</p>'));
        }
        $action = htmlspecialchars($request->fullUrl(), ENT_QUOTES);

        return response(self::page('お知らせのメールを止めますか？', '<form method="post" action="'.$action.'"><button type="submit">止める</button></form>'));
    }

    private static function page(string $title, string $body): string
    {
        $t = htmlspecialchars($title, ENT_QUOTES);

        return '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.$t.'</title></head><body style="font-family:sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem">'
            .'<h1 style="font-size:1.2rem">'.$t.'</h1>'.$body.'</body></html>';
    }

    private function member(Request $request): Member
    {
        abort_unless(Feature::GroupTalk->enabled() && FlowAnnouncements::enabled(), 404);
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }
}
