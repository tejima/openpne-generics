<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\WriteMapNote;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Maps\MapNote;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** priv8: マップの付箋を済みにする・戻す（priv8-mcp、画面と同じ WriteMapNote::resolve）。できるのは付箋を貼った人とマップを直せる人。 */
#[Name('resolve-map-note')]
#[Title('Mark a map note done')]
#[Description('Mark a sticky note on a map as done (resolved true), or open it again (false). The person who put the note is told the first time it is marked done. You may do this for your own notes, and for any note on a map you may edit.')]
class ResolveMapNoteTool extends MapTool
{
    public function handle(Request $request, WriteMapNote $write): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make($request->only(['note_id', 'resolved']), [
            'note_id' => ['required', 'integer', 'min:1'],
            'resolved' => ['sometimes', 'boolean'],
        ])->validate();
        $note = MapNote::query()->find((int) $validated['note_id']);
        $map = $note === null ? null : $this->findVisible($member, (int) $note->map_id);
        if ($note === null || $map === null) {
            return $this->refused();
        }
        if (! $note->canManage($member, MapAccess::canEdit($member, $map))) {
            return Response::error('Only the person who put this note, or someone who may edit the map, may mark it.');
        }

        return Response::structured(['note' => self::note($write->resolve($member, $map, $note, (bool) ($validated['resolved'] ?? true)))]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'note_id' => $schema->integer()->min(1)->required()->description('The note, as noteId from list-map-notes.'),
            'resolved' => $schema->boolean()->description('true (the default) marks it done; false opens it again.'),
        ];
    }
}
