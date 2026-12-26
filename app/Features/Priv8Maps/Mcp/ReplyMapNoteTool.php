<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\WriteMapNote;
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

#[Name('reply-map-note')]
#[Title('Reply to a sticky note')]
#[Description('Reply to a sticky note on a map you may see, as yourself. The member who wrote the note may be notified. Writing @name notifies that member.')]
class ReplyMapNoteTool extends MapTool
{
    public function handle(Request $request, WriteMapNote $write): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make(self::trimmed($request, ['note_id', 'body']), [
            'note_id' => ['required', 'integer', 'min:1'],
            'body' => ['required', 'string', 'max:'.MapNote::MAX_BODY],
        ])->validate();
        $note = MapNote::query()->find((int) $validated['note_id']);
        $map = $note !== null ? $this->findVisible($member, (int) $note->map_id) : null;
        if ($note === null || $map === null) {
            return $this->refused();
        }
        $write->reply($member, $map, $note, (string) $validated['body']);

        return Response::structured(['note' => self::note($note)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'note_id' => $schema->integer()->min(1)->required()->description('The note, as list-map-notes reports it in noteId.'),
            'body' => $schema->string()->required()->description('The reply, plain text, at most '.MapNote::MAX_BODY.' characters.'),
        ];
    }
}
