import type { Editor } from '@tiptap/core';
import { useEffect, useId, useRef, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { candidatesUrlFor } from '@/lib/mention-candidates-url';
import { kitMembersEndpoint } from '@/lib/priv8-kit';
import { detectTrigger } from '@/lib/mention-draft';
import { cn } from '@/lib/utils';

/**
 * priv8: 書式つきの入力欄（Stock の本文）で「@」を打つと、メンバーの候補を出す（priv8-mentions-everywhere）。
 * 選ぶと「@名前」の見た目で、その人のページ（/m{id}）へのリンクが入る。候補はタイムラインの @ と同じ検索。
 */

interface Candidate {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

interface RichTrigger {
    from: number;
    to: number;
    query: string;
}

// priv8 SNS ツールキットの @ の候補（タイムラインの候補を借りない。2026-12-19）
const ENDPOINT = kitMembersEndpoint();
const DEBOUNCE_MS = 150;

function detect(editor: Editor): RichTrigger | null {
    const { selection } = editor.state;
    if (!selection.empty) {
        return null;
    }
    const $from = selection.$from;
    if (!$from.parent.isTextblock || $from.parent.type.spec.code) {
        return null;
    }
    const before = $from.parent.textBetween(0, $from.parentOffset, undefined, '￼');
    const trigger = detectTrigger(before, before.length);
    if (trigger === null) {
        return null;
    }

    return { from: $from.start() + trigger.start, to: $from.pos, query: trigger.query };
}

/**
 * asLink: 「@名前」の見た目のリンクで入れる（Stock。表示のときに名前を突き合わせないため）。false なら「@名前」の字だけ
 * （日記など SNS の本文。表示のときに GroupTags が名前を突き合わせてリンクにする）
 */
export function RichMentionPicker({ editor, asLink = true }: { editor: Editor; asLink?: boolean }) {
    const listId = useId();
    const [trigger, setTrigger] = useState<RichTrigger | null>(null);
    const [dismissedAt, setDismissedAt] = useState<number | null>(null);
    const [results, setResults] = useState<{ query: string; items: Candidate[] } | null>(null);
    const [active, setActive] = useState(0);

    const query = trigger !== null && dismissedAt !== trigger.from ? trigger.query : null;
    const candidates = query !== null && results?.query === query ? results.items : [];
    const count = candidates.length;
    const open = count > 0;
    const index = Math.min(active, Math.max(0, count - 1));

    useEffect(() => {
        if (query === null) {
            return;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(candidatesUrlFor(ENDPOINT, query), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .then((body: { candidates?: Candidate[] }) => {
                    setResults({ query, items: body.candidates ?? [] });
                    setActive(0);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setResults({ query, items: [] });
                    }
                });
        }, DEBOUNCE_MS);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [query]);

    const pickAt = (i: number) => {
        const member = candidates[i];
        if (trigger === null || member === undefined) {
            return;
        }
        const chain = editor.chain().focus().deleteRange({ from: trigger.from, to: trigger.to });
        if (asLink) {
            chain
                .insertContent([
                    { type: 'text', text: `@${member.name}`, marks: [{ type: 'link', attrs: { href: `/m${member.id}` } }] },
                    { type: 'text', text: ' ' },
                ])
                .run();
        } else {
            chain.insertContent(`@${member.name} `).run();
        }
        setTrigger(null);
    };

    // 最新の値を、エディタに付けた聞き手から読む
    const state = useRef({ open, count, index, pickAt, trigger });
    state.current = { open, count, index, pickAt, trigger };

    useEffect(() => {
        const update = () => {
            const next = detect(editor);
            const prev = state.current.trigger;
            if (prev?.query !== next?.query || prev?.from !== next?.from) {
                setActive(0);
            }
            setTrigger(next);
            if (next === null) {
                setDismissedAt(null);
            }
        };
        const blur = () => setTrigger(null);
        // ProseMirror より先に、候補を出しているあいだのキーを取る
        const keydown = (event: KeyboardEvent) => {
            const s = state.current;
            if (!s.open || event.isComposing) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                setActive((s.index + (event.key === 'ArrowDown' ? 1 : s.count - 1)) % s.count);
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
                event.stopPropagation();
                s.pickAt(s.index);
            } else if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                setDismissedAt(s.trigger?.from ?? null);
            }
        };
        const dom = editor.view.dom;
        editor.on('selectionUpdate', update);
        editor.on('update', update);
        editor.on('blur', blur);
        dom.addEventListener('keydown', keydown, true);

        return () => {
            editor.off('selectionUpdate', update);
            editor.off('update', update);
            editor.off('blur', blur);
            dom.removeEventListener('keydown', keydown, true);
        };
    }, [editor]);

    return (
        <div className="relative">
            <ul id={listId} role="listbox" aria-label="メンバーの候補" hidden={!open} className="absolute inset-x-0 top-0 z-20 rounded-xl border border-border bg-card py-1 shadow-lg">
                {candidates.map((member, i) => (
                    <li key={member.id} id={`${listId}-${i}`} role="option" aria-selected={i === index}>
                        <button
                            type="button"
                            // 押したときにエディタのフォーカスを外さない
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => pickAt(i)}
                            className={cn('flex min-h-10 w-full items-center gap-2 px-3 text-left text-sm', i === index ? 'bg-accent' : 'hover:bg-accent')}
                        >
                            <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size="xs" decorative />
                            <span className="truncate">{member.name}</span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}
