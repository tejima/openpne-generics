<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Reader\LocalReader;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** priv8: 最初のトピックで、オーナーが呼び名を選ぶ（owner-name、2026-12-27）。選べるのは、聞かれているオーナーだけ */
final class OwnerNameController
{
    public function __invoke(Request $request, ManagerTopic $topics): RedirectResponse
    {
        $member = $request->user();
        $topic = LocalReader::enabled() ? ManagerTopic::topic() : null;
        abort_unless($member instanceof Member && $topic !== null && ManagerTopic::topicFor($member)?->is($topic), 404);
        $name = $request->validate(['name' => ['required', 'string']])['name'];
        try {
            $topics->named($member, $name);
        } catch (ManagerRefused $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        }

        return redirect()->route('group.topics.show', $topic);
    }
}
