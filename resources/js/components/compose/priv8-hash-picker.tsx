import { type ChangeEvent, type ComponentProps, type KeyboardEvent, useCallback, useId, useLayoutEffect, useRef, useState } from 'react';
import { useGroupTagGroups } from '@/components/group-tag-text';
import { Textarea } from '@/components/ui/textarea';
import { applyGroupTagPick, detectGroupTagTrigger, groupTagCandidates, type GroupTagGroup, type GroupTagTrigger } from '@/lib/group-tags';
import { keyAction } from '@/lib/mention-draft';
import { cn } from '@/lib/utils';

export function GroupOption({ group, id, active, onPick }: { group: GroupTagGroup; id: string; active: boolean; onPick: () => void }) {
    return (
        <li
            id={id}
            role="option"
            aria-selected={active}
            onMouseDown={(event) => event.preventDefault()}
            onClick={onPick}
            className={cn('flex min-h-11 cursor-pointer select-none items-center gap-3 px-3 text-sm text-foreground', active && 'bg-accent text-accent-foreground')}
        >
            <span aria-hidden className="flex size-6 shrink-0 items-center justify-center rounded-md bg-muted text-xs text-muted-foreground">
                #
            </span>
            <span className="truncate">{group.name}</span>
        </li>
    );
}

type HashTextareaProps = Omit<ComponentProps<typeof Textarea>, 'value' | 'onChange'> & {
    value: string;
    onChange: (value: string) => void;
};

/**
 * priv8: 「#」でグループの候補が出るテキストエリア。日記の本文・コメントなど、
 * メンションの入力欄（MentionTextarea）を使わない欄に置く。
 */
export function HashTextarea({ value, onChange, onKeyDown, onBlur, ref, ...props }: HashTextareaProps) {
    const listId = useId();
    const field = useRef<HTMLTextAreaElement>(null);
    // 上流の欄は自分でも ref を持つ（高さの調整など）ので、両方に渡す
    const setField = useCallback(
        (element: HTMLTextAreaElement | null) => {
            field.current = element;
            if (typeof ref === 'function') {
                return ref(element);
            }
            if (ref) {
                ref.current = element;
            }
        },
        [ref],
    );
    const composing = useRef(false);
    const caret = useRef<number | null>(null);
    const groups = useGroupTagGroups();
    const [trigger, setTrigger] = useState<GroupTagTrigger | null>(null);
    const [dismissed, setDismissed] = useState(false);
    const [active, setActive] = useState(0);

    const query = trigger !== null && !dismissed ? trigger.query : null;
    const groupCandidates = query === null ? [] : groupTagCandidates(groups, query);
    const count = groupCandidates.length;
    const open = count > 0;
    const index = Math.min(active, Math.max(0, count - 1));

    useLayoutEffect(() => {
        const at = caret.current;
        if (at === null) {
            return;
        }
        caret.current = null;
        field.current?.focus();
        field.current?.setSelectionRange(at, at);
    });

    const sync = (element: HTMLTextAreaElement) => {
        if (composing.current) {
            return;
        }
        const next = detectGroupTagTrigger(element.value, element.selectionStart);
        if (next?.query !== trigger?.query) {
            setActive(0);
        }
        setTrigger(next);
        if (next === null) {
            setDismissed(false);
        }
    };

    const close = () => {
        setTrigger(null);
        setDismissed(false);
    };

    const pickAt = (i: number) => {
        if (trigger === null) {
            return;
        }
        const group = groupCandidates[i];
        if (group === undefined) {
            return;
        }
        const result = applyGroupTagPick(value, trigger, group);
        onChange(result.value);
        caret.current = result.caret;
        close();
    };

    const handleKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        const action = keyAction(event.key, { open, composing: composing.current || event.nativeEvent.isComposing });
        if (action === null) {
            onKeyDown?.(event);

            return;
        }
        event.preventDefault();
        if (action === 'next' || action === 'previous') {
            const step = action === 'next' ? 1 : count - 1;
            setActive((index + step) % count);
        } else if (action === 'confirm') {
            pickAt(index);
        } else {
            setDismissed(true);
        }
    };

    return (
        <div className="relative">
            <Textarea
                {...props}
                ref={setField}
                value={value}
                onChange={(event: ChangeEvent<HTMLTextAreaElement>) => {
                    onChange(event.target.value);
                    sync(event.target);
                }}
                onKeyDown={handleKeyDown}
                onSelect={(event) => sync(event.currentTarget)}
                onBlur={(event) => {
                    close();
                    onBlur?.(event);
                }}
                onCompositionStart={() => {
                    composing.current = true;
                }}
                onCompositionEnd={(event) => {
                    composing.current = false;
                    sync(event.currentTarget);
                }}
                aria-haspopup="listbox"
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={open ? `${listId}-${index}` : undefined}
            />
            <ul id={listId} role="listbox" aria-label="グループの候補" hidden={!open} className="absolute inset-x-0 top-full z-20 mt-1 rounded-xl border border-border bg-card py-1 shadow-lg">
                {groupCandidates.map((group, i) => (
                    <GroupOption key={`group-${group.id}`} group={group} id={`${listId}-${i}`} active={i === index} onPick={() => pickAt(i)} />
                ))}
            </ul>
        </div>
    );
}
