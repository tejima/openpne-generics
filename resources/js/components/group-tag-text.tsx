import { usePage } from '@inertiajs/react';
import { Hash, MessagesSquare } from 'lucide-react';
import { createContext, Fragment, useContext, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { BodyLink } from '@/components/body-link';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { useLongPress } from '@/lib/use-long-press';
import { splitGroupTags, type GroupTagGroup } from '@/lib/group-tags';
import { mapTagHref, splitMapTags } from '@/lib/priv8-map-tags';
import type { PageProps } from '@/types';

/**
 * priv8: plain text whose `#group name` runs link to that group (App\Support\GroupTags renders the
 * same on the server). Through <BodyLink>, so the compose preview opens it in a new tab like any
 * other link of ours.
 */
export function GroupTagText({ text }: { text: string }) {
    // Only a text with a marker reads the page props, so a body without one renders as it did.
    return /[#＃@＠]/.test(text) ? <GroupTagLinks text={text} /> : <>{text}</>;
}

/**
 * The shared `groupTags`, or none outside an Inertia page (a component rendered on its own in a
 * test), where usePage throws rather than answering.
 */
export function useGroupTags(): GroupTagGroup[] {
    const props = usePageProps();
    return props === null ? [] : mergeTagTargets(props.groupTags ?? [], props.priv8MemberTags ?? []);
}

/** Only the groups: what the `#` pickers offer */
export function useGroupTagGroups(): GroupTagGroup[] {
    const props = usePageProps();
    return props?.groupTags ?? [];
}

export function usePageProps(): PageProps | null {
    try {
        return usePage<PageProps>().props;
    } catch {
        return null;
    }
}

/** priv8: groups and members, longest name first; on the same name the group wins (GroupTags::targets) */
function mergeTagTargets(groups: GroupTagGroup[], others: GroupTagGroup[]): GroupTagGroup[] {
    if (others.length === 0) return groups;
    return [...groups, ...others].sort((a, b) => Array.from(b.name).length - Array.from(a.name).length);
}

function GroupTagLinks({ text }: { text: string }) {
    // priv8: `#map:名前` はマップのその場所へ（lib/priv8-map-tags）。残りの文字で `#グループ` を探す
    return (
        <>
            {splitMapTags(text).map((segment, i) =>
                segment.type === 'map' ? (
                    <BodyLink key={i} href={`${window.location.origin}${mapTagHref(segment.name)}`} className="text-link underline">
                        {segment.value}
                    </BodyLink>
                ) : (
                    <GroupTagRuns key={i} text={segment.value} />
                ),
            )}
        </>
    );
}

function GroupTagRuns({ text }: { text: string }) {
    const groups = useGroupTags();

    return (
        <>
            {splitGroupTags(text, groups).map((segment, i) =>
                segment.type === 'group' && segment.href === undefined ? (
                    <GroupTagLink key={i} groupId={segment.groupId} text={segment.label ?? segment.value} />
                ) : segment.type === 'group' ? (
                    <BodyLink key={i} href={`${window.location.origin}${segment.href}`} className="text-link underline">
                        {segment.value}
                    </BodyLink>
                ) : (
                    <Fragment key={i}>{segment.value}</Fragment>
                ),
            )}
        </>
    );
}

/**
 * priv8: `#グループ名` を読んでいる場所。Flow の中（'flow'）なら、押すとそのチャンネルを開く。
 * ほか（SNS の画面）は、押すとグループのページ（/g{id}）へ（2026-12-16）。
 */
export const GroupTagPlace = createContext<'sns' | 'flow'>('sns');

const HOVER_OPEN_MS = 250;
const HOVER_CLOSE_MS = 200;

/**
 * priv8: `#グループ名` のリンク。押すと、Flow の中で入っているチャンネルなら Flow で開き、ほかはグループのページへ。
 * PC ではマウスを乗せると、スマホでは長押しすると、Flow とグループのページ（SNS）を選ぶメニューが出る。
 * Flow で開けない（入っていない）グループは、行き先が一つなのでメニューを出さない。
 */
function GroupTagLink({ groupId, text }: { groupId: number; text: string }) {
    const place = useContext(GroupTagPlace);
    const flowIds = usePageProps()?.priv8FlowGroupIds ?? [];
    const canFlow = flowIds.includes(groupId);
    const flowHref = `/flow/${groupId}`;
    const snsHref = `/g${groupId}`;
    const primary = place === 'flow' && canFlow ? flowHref : snsHref;

    const [open, setOpen] = useState(false);
    const timer = useRef<number | null>(null);
    const clear = () => {
        if (timer.current !== null) window.clearTimeout(timer.current);
        timer.current = null;
    };
    useEffect(() => clear, []);
    const later = (next: boolean, ms: number) => {
        clear();
        timer.current = window.setTimeout(() => setOpen(next), ms);
    };
    // 指の長押し。外側（Flow のメッセージの長押し）へは渡さない
    const press = useLongPress(() => setOpen(true), { enabled: canFlow, own: true });
    const stop = (e: ReactPointerEvent) => {
        e.stopPropagation();
        (press.onPointerDown as ((e: ReactPointerEvent) => void) | undefined)?.(e);
    };

    const link = (
        <BodyLink href={`${window.location.origin}${primary}`} className="text-link underline">
            {text}
        </BodyLink>
    );
    if (!canFlow) return link;

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverAnchor asChild>
                <span
                    {...press}
                    onPointerDown={stop}
                    onPointerEnter={(e) => e.pointerType === 'mouse' && later(true, HOVER_OPEN_MS)}
                    onPointerLeave={(e) => e.pointerType === 'mouse' && later(false, HOVER_CLOSE_MS)}
                    className="[-webkit-touch-callout:none]"
                    data-testid="group-tag"
                >
                    {link}
                </span>
            </PopoverAnchor>
            <PopoverContent
                aria-label={`${text} を開く`}
                side="top"
                align="start"
                className="w-auto min-w-52"
                onOpenAutoFocus={(e) => e.preventDefault()}
                onPointerEnter={clear}
                onPointerLeave={(e) => e.pointerType === 'mouse' && later(false, HOVER_CLOSE_MS)}
            >
                <ul className="flex flex-col text-sm">
                    <li>
                        <BodyLink href={`${window.location.origin}${flowHref}`} className="flex items-center gap-2 rounded-md px-3 py-2 hover:bg-muted">
                            <MessagesSquare className="size-4 shrink-0" aria-hidden />
                            Flow でチャンネルを開く
                        </BodyLink>
                    </li>
                    <li>
                        <BodyLink href={`${window.location.origin}${snsHref}`} className="flex items-center gap-2 rounded-md px-3 py-2 hover:bg-muted">
                            <Hash className="size-4 shrink-0" aria-hidden />
                            グループのページ（SNS）
                        </BodyLink>
                    </li>
                </ul>
            </PopoverContent>
        </Popover>
    );
}
