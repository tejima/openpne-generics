<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp\Tools;

use App\Features\Diary\Actions\DeleteDiary;
use App\Features\Diary\Exceptions\DiaryActionException;
use App\Features\Diary\Queries\ShowDiary;
use App\Features\Priv8SnsMcp\SnsTool;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** priv8-mcp: 自分の日記を消す（画面と同じ DeleteDiary。コメントと画像もいっしょに消え、戻せない）。 */
#[Name('delete-diary')]
#[Title('Delete your diary entry')]
#[Description('Delete a diary entry you wrote, with its comments and pictures. This cannot be undone. Pass confirm true.')]
class DeleteDiaryTool extends SnsTool
{
    protected const REFUSED = 'No such diary — or it is not yours to delete.';

    protected function feature(): ?Feature
    {
        return Feature::Diary;
    }

    public function handle(Request $request, ShowDiary $show, DeleteDiary $delete): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make($request->only(['diary_id', 'confirm']), [
            'diary_id' => ['required', 'integer', 'min:1'],
            'confirm' => ['required', 'accepted'],
        ])->validate();
        $diary = $show($member, (int) $validated['diary_id']);
        if ($diary === null || ! $member->is($diary->member)) {
            return $this->refused();
        }

        try {
            $delete($member, $diary);
        } catch (DiaryActionException) {
            return $this->refused();
        }

        return Response::structured(['deleted' => ['diaryId' => (int) $diary->id, 'title' => (string) $diary->title]]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'diary_id' => $schema->integer()->min(1)->required()->description('Your entry, as diaryId.'),
            'confirm' => $schema->boolean()->required()->description('true: you mean to delete it for good.'),
        ];
    }
}
