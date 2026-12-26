import type { Editor } from '@tiptap/core';
import { useEffect, useId, useRef, useState } from 'react';
import { GroupOption } from '@/components/compose/priv8-hash-picker';
import { useGroupTagGroups } from '@/components/group-tag-text';
import { detectGroupTagTrigger, groupTagCandidates } from '@/lib/group-tags';

/**
 * priv8: 書式つきの入力欄（RichTextEditor）で「#」を打つと、グループの候補を欄の下に
 * 出し、「#グループ名」の字を入れる。
 */

interface RichTrigger {
    from: number;
    to: number;
    query: string;
}

function detect(editor: Editor): RichTrigger | null {
    const { selection } = editor.state;
    if (!selection.empty) {
        return null;
    }
    const $from = selection.$from;
    if (!$from.parent.isTextblock || $from.parent.type.spec.code) {
        return null;
    }
    // 葉（画像など）は1字に数えるので、位置の対応がずれない
    const before = $from.parent.textBetween(0, $from.parentOffset, undefined, '￼');
    const trigger = detectGroupTagTrigger(before, before.length);
    if (trigger === null) {
        return null;
    }

    return { from: $from.start() + trigger.start, to: $from.pos, query: trigger.query };
}

export function RichHashPicker({ editor }: { editor: Editor }) {
    const listId = useId();
    const groups = useGroupTagGroups();
    const [trigger, setTrigger] = useState<RichTrigger | null>(null);
    const [dismissedAt, setDismissedAt] = useState<number | null>(null);
    const [active, setActive] = useState(0);

    const query = trigger !== null && dismissedAt !== trigger.from ? trigger.query : null;
    const groupCandidates = query === null ? [] : groupTagCandidates(groups, query);
    const count = groupCandidates.length;
    const open = count > 0;
    const index = Math.min(active, Math.max(0, count - 1));

    const pickAt = (i: number) => {
        if (trigger === null) {
            return;
        }
        const group = groupCandidates[i];
        if (group !== undefined) {
            editor.chain().focus().deleteRange({ from: trigger.from, to: trigger.to }).insertContent(`#${group.name} `).run();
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
            <ul id={listId} role="listbox" aria-label="グループの候補" hidden={!open} className="absolute inset-x-0 top-0 z-20 rounded-xl border border-border bg-card py-1 shadow-lg">
                {groupCandidates.map((group, i) => (
                    <GroupOption key={`group-${group.id}`} group={group} id={`${listId}-${i}`} active={i === index} onPick={() => pickAt(i)} />
                ))}
            </ul>
        </div>
    );
}
