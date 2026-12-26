<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8Maps\Actions\WriteMapNote;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * priv8: 地図の上の付箋（map-sticky-notes、2026-12-09）。マップを見られる人なら貼れて、返信できる。
 * 解決・再開・動かす・消すのは、貼った人とマップを編集できる人。返信を消すのは、書いた人とマップを編集できる人。
 */
class MapNoteController extends Controller
{
    public function __construct(private readonly WriteMapNote $write) {}

    /**
     * マップの画面に出す付箋（新しい順、解決したものも含む。画面が既定で隠す）
     *
     * @return list<array<string, mixed>>
     */
    public static function notesOf(Map $map, Member $viewer, bool $mapEdit): array
    {
        /** @var Collection<int, MapNote> $notes */
        $notes = MapNote::query()->where('map_id', $map->id)
            ->with(['member.avatar.file', 'resolver.avatar.file', 'replies.member.avatar.file'])
            ->orderByDesc('id')->limit(MapNote::LIMIT)->get();

        return $notes->map(fn (MapNote $n) => $n->payload($viewer, $mapEdit))->values()->all();
    }

    public function store(Request $request, Map $map): JsonResponse
    {
        [$member, $mapEdit] = $this->mapViewer($request, $map);
        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'body' => ['required', 'string', 'max:'.MapNote::MAX_BODY],
        ]);
        $note = $this->write->create($member, $map, (float) $data['lat'], (float) $data['lng'], (string) $data['body']);

        return response()->json(['note' => $note->payload($member, $mapEdit)], 201);
    }

    /** 本文を直す・動かす（貼った人とマップを編集できる人） */
    public function update(Request $request, Map $map, int $note): JsonResponse
    {
        [$member, $mapEdit, $row] = $this->managed($request, $map, $note);
        $data = $request->validate([
            'body' => ['sometimes', 'string', 'max:'.MapNote::MAX_BODY],
            'lat' => ['sometimes', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['sometimes', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);
        if (array_key_exists('body', $data)) {
            abort_if(Str::trim((string) $data['body']) === '', 422);
            $this->write->mention($member, $map, (int) $row->id, (string) $row->body, Str::trim((string) $data['body']));
            $row->body = Str::trim((string) $data['body']);
        }
        if (array_key_exists('lat', $data)) {
            $row->lat = round((float) $data['lat'], 7);
            $row->lng = round((float) $data['lng'], 7);
        }
        $row->save();

        return response()->json(['note' => $row->payload($member, $mapEdit)]);
    }

    public function resolve(Request $request, Map $map, int $note, WriteMapNote $write): JsonResponse
    {
        [$member, $mapEdit, $row] = $this->managed($request, $map, $note);
        $write->resolve($member, $map, $row, $request->boolean('resolved', true));

        return response()->json(['note' => $row->payload($member, $mapEdit)]);
    }

    public function destroy(Request $request, Map $map, int $note): JsonResponse
    {
        [, , $row] = $this->managed($request, $map, $note);
        $row->delete();

        return response()->json(['ok' => true]);
    }

    public function reply(Request $request, Map $map, int $note): JsonResponse
    {
        [$member, $mapEdit] = $this->mapViewer($request, $map);
        $row = $this->noteOf($map, $note);
        $data = $request->validate(['body' => ['required', 'string', 'max:'.MapNote::MAX_BODY]]);
        $this->write->reply($member, $map, $row, (string) $data['body']);

        return response()->json(['note' => $row->payload($member, $mapEdit)], 201);
    }

    public function destroyReply(Request $request, Map $map, int $note, int $reply): JsonResponse
    {
        [$member, $mapEdit] = $this->mapViewer($request, $map);
        $row = $this->noteOf($map, $note);
        $r = $row->replies()->whereKey($reply)->firstOrFail();
        abort_unless($mapEdit || (int) $r->member_id === (int) $member->getKey(), 403);
        $r->delete();
        $row->unsetRelation('replies');

        return response()->json(['note' => $row->payload($member, $mapEdit)]);
    }

    /** @return array{0: Member, 1: bool} */
    private function mapViewer(Request $request, Map $map): array
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);
        abort_unless(MapAccess::canView($member, $map), 404);

        return [$member, MapAccess::canEdit($member, $map)];
    }

    /** @return array{0: Member, 1: bool, 2: MapNote} */
    private function managed(Request $request, Map $map, int $note): array
    {
        [$member, $mapEdit] = $this->mapViewer($request, $map);
        $row = $this->noteOf($map, $note);
        abort_unless($row->canManage($member, $mapEdit), 403);

        return [$member, $mapEdit, $row];
    }

    private function noteOf(Map $map, int $note): MapNote
    {
        return MapNote::query()->where('map_id', $map->id)->findOrFail($note);
    }
}
