<?php

namespace App\Features\Priv8Forms\Actions;

use App\Features\Priv8Forms\Form;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Support\Str;

/**
 * priv8: 白紙のアンケートの下書きを作る（画面の「新しいアンケート」と MCP の save-form）。グループを渡すと、作る人が
 * そのグループに入っているときだけ、そのグループ向けにする。
 */
class CreateForm
{
    public function __invoke(Member $member, int $groupId = 0): Form
    {
        $inGroup = $groupId > 0 && GroupMember::query()->where('group_id', $groupId)->where('member_id', $member->getKey())->exists();

        return Form::query()->create([
            'owner_id' => $member->getKey(),
            'scope' => $inGroup ? Form::SCOPE_GROUP : Form::SCOPE_MEMBERS,
            'group_id' => $inGroup ? $groupId : null,
            'title' => '',
            'questions' => [[
                'id' => Str::lower(Str::random(8)),
                'type' => 'choice',
                'title' => '',
                'description' => '',
                'required' => false,
                'options' => ['選択肢 1'],
                'other' => false,
            ]],
        ]);
    }
}
