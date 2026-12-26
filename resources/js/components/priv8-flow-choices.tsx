import { Check, Loader2 } from 'lucide-react';
import { useState } from 'react';
import type { FlowMessage } from '@/lib/priv8-flow';

/**
 * priv8: Flow のメッセージの選択肢のボタン（priv8-flow-choices、App\Features\Priv8Flow\TalkChoices）。
 * 押すと選択肢の文字を本文にした返信が自分の名前で投稿され、ボタンは押された選択肢だけを残して閉じる。
 * 押せない人（問いを出した本人・指定されていない人）には、押せない形で見せる。
 */
export function FlowChoiceButtons({ message, me, onChoose }: { message: FlowMessage; me: number; onChoose: (message: FlowMessage, index: number) => Promise<void> }) {
    const [busy, setBusy] = useState<number | null>(null);
    const choices = message.choices;
    if (!choices) return null;

    if (choices.answer) {
        const who = choices.answer.memberId === me ? 'あなた' : (choices.answer.memberName ?? '退会したメンバー');
        return (
            <div className="mt-1.5 flex flex-wrap items-center gap-2 whitespace-normal">
                <span className="inline-flex items-center gap-1.5 rounded-md border border-dc-blurple bg-dc-blurple/20 px-3 py-1.5 text-sm text-dc-bright">
                    <Check className="size-4" aria-hidden />
                    {choices.options[choices.answer.index] ?? ''}
                </span>
                <span className="text-xs text-dc-muted">{who}が選びました</span>
            </div>
        );
    }

    const note = choices.canAnswer
        ? null
        : message.author?.id === me && choices.allowed === null
          ? '答えを待っています'
          : choices.allowed !== null
            ? '押せるのは指定された人だけです'
            : null;

    return (
        <div className="mt-1.5 whitespace-normal">
            <div role="group" aria-label="選択肢" className="flex flex-wrap gap-2">
                {choices.options.map((option, i) => (
                    <button
                        key={i}
                        type="button"
                        disabled={!choices.canAnswer || busy !== null}
                        onClick={async () => {
                            setBusy(i);
                            try {
                                await onChoose(message, i);
                            } finally {
                                setBusy(null);
                            }
                        }}
                        className="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-dc-hover px-4 py-1.5 text-left text-sm text-dc-bright transition hover:bg-dc-blurple disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-dc-hover"
                    >
                        {busy === i && <Loader2 className="size-4 animate-spin" aria-hidden />}
                        {option}
                    </button>
                ))}
            </div>
            {note && <p className="mt-1 text-xs text-dc-muted">{note}</p>}
        </div>
    );
}
