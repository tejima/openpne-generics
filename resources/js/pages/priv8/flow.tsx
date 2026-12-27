import { Head, Link, router, usePage } from '@inertiajs/react';
import type { CSSProperties, MouseEvent as ReactMouseEvent, PointerEvent as ReactPointerEvent, ReactNode, RefObject } from 'react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { ArrowDown, Bell, BellOff, Blocks, Check, Copy, Paperclip, Reply, Trash2, Undo2, Hash, ChevronDown, Link2, ListTree, Menu, Pencil, Plus, Search, SendHorizontal, SmilePlus, X } from 'lucide-react';
import { Priv8SnsHome } from '@/components/priv8-sns-home';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { KitInsertButton, useFieldInsert } from '@/components/compose/priv8-kit-insert';
import { useImageUpload } from '@/components/images-field';
import { shrink } from '@/lib/image-shrink';
import { carriesFiles, droppedFiles, pastedFiles } from '@/lib/file-drop';
import { isPicture, MAX_POST_IMAGES, sizeLabel, withinAttachmentCap } from '@/lib/image-picks';
import { ImageGrid } from '@/components/image-grid';
import { LinkCard } from '@/components/link-card';
import { EmojiPicker } from '@/components/priv8-flow-emoji-picker';
import { GroupTagPlace } from '@/components/group-tag-text';
import { UserText } from '@/components/user-text';
import { applyEdit, type DraftMention, toPayload } from '@/lib/mention-draft';
import type { PageProps } from '@/types';
import { xsrfHeader } from '@/lib/csrf';
import { Priv8ManagerExamples } from '@/components/priv8-manager-examples';
import { Priv8ManagerThinking } from '@/components/priv8-manager-thinking';
import { refreshLook } from '@/lib/priv8-look';
import type { FlowSection } from '@/lib/priv8-flow-layout';
import { ArrangeChannels } from './flow-arrange';
import { hasFlowFormat, parseFlowFormat, type FlowInline } from '@/lib/priv8-flow-format';
import { useMarkRead } from '@/lib/chat/use-mark-read';
import { dividerBeforeId, readThroughBoundary } from '@/lib/chat/unread';
import type { ChatUnreadSnapshot } from '@/lib/chat/types';
import { UNREAD_REFRESH_EVENT } from '@/lib/unread-refresh';
import {
    channelMark,
    showWhenFolded,
    type FlowUnread,
    groupRuns,
    type FlowMessage,
    type FlowReplyRef,
    keepAround,
    mergeMessages,
    dayLabel,
    timeLabel,
    splitMentions,
    highlightParts,
    searchWords,
    loadDraft,
    saveDraft,
    draftGroupIds,
    titlePrefix,
    neighborChannel,
    matchChannels,
    bodyWithoutChoices,
} from '@/lib/priv8-flow';
import { FlowChoiceButtons } from '@/components/priv8-flow-choices';
import { FlowMemberFaces } from '@/components/priv8-flow-members';
import { ShiftChip, ShiftPanel, useFlowShifts } from '@/components/priv8-flow-shifts';
import { SlotBandBar, SlotLine, SlotManager, SlotPaper, useFlowSlots, useOlderSlots, useSlotClosings, useSlotDescend } from '@/components/priv8-flow-slots';
import { EventEnding, EventPanel, EventThingRows } from '@/components/priv8-flow-events';
import { KitMomentLines, useKitMoments } from '@/components/priv8-flow-moments';
import { AnnounceConfirm, AnnouncementBand, AnnouncementTag, mentionsEveryone, useFlowAnnouncements } from '@/components/priv8-flow-announcements';
import { withoutSilent } from '@/lib/priv8-flow-slot-silent';
import { PrivateAiButton, RECEIPT_MARK, ReceiptText, type PrivateAi } from '@/components/priv8-flow-private';
import { type FlowMark, mixMarks, stackMoments } from '@/lib/priv8-flow-moments';
import { shiftOf } from '@/lib/priv8-flow-shifts';
import { bandOf, closingOf, insideBefore, insideSlot, joinOccurrences, marksOf, trailingMarks, type SlotMark, type SlotOccurrence } from '@/lib/priv8-flow-slots';

/** 書きかけを覚えておく場所（覚えられない端末では null） */
function draftStore(): Storage | null {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

/** 入力欄・検索欄など、字を打つ所にいるか（そこではキーボードの近道を使わない） */
function typingIn(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

/** 書いた人の名前（通知の控えには書いた人がいない） */
const authorName = (m: FlowMessage) => m.author?.name ?? (m.receipt ? '通知の控え' : '退会したメンバー');

const focusComposer = () => document.querySelector<HTMLTextAreaElement>('textarea[aria-label="メッセージ"]')?.focus();

/**
 * priv8: フローを Discord に近い見た目で使う画面（/flow/{group}、App\Features\Priv8Flow\FlowController）。
 * 読み書きは既存のトークの JSON をそのまま使う。アプリの枠は使わず、画面いっぱいに出す。
 */
interface MemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}
interface FlowProps extends PageProps {
    /** 自分のグループを、カテゴリーの外（id null、先頭）とカテゴリーごとに（FlowLayout） */
    sections: FlowSection[];
    /** 管理者だけ: 並べ替えの入口と、並べるサイトのすべてのグループ（開いたときに読む） */
    canArrange: boolean;
    arrangeable?: FlowSection[];
    current: { id: number; name: string; emoji?: string | null; picture?: string | null; description: string; canPost: boolean; private?: { ais: PrivateAi[] } | null } | null;
    /** 自分だけのチャンネル（flow-private-channel）。設定がオフなら null */
    privateChannel?: FlowSection['groups'][number] | null;
    /** 管理人に頼む部屋（manager-room）。設定がオフなら null */
    managerRoom?: FlowSection['groups'][number] | null;
    /** オーナーと管理人だけの管理人室（manager-owner-room）。ほかの人には null */
    ownerRoom?: FlowSection['groups'][number] | null;
    /** 最初の案内（manager-welcome）を、はじめから受けられる */
    canWelcome?: boolean;
    managerPlain?: boolean;
    members: MemberRef[];
    me: MemberRef;
    reactionVocabulary?: string[];
    /** 時間の枠（flow-time-slots-proto）。設定 PRIV8_FLOW_TIME_SLOTS がオンのときだけ true */
    timeSlots?: boolean;
    /** 物の節目（kit-moments）。設定 PRIV8_KIT_MOMENTS がオンのときだけ true */
    kitMoments?: boolean;
    announcements?: boolean;
    /** チャンネルごとの未読（未読もメンションもないものは載らない）。開いている間、これだけを読み直す */
    channelUnread?: FlowUnread[];
    /** 開いたときの既読の位置。「新着」の線はこれで引き、開いている間は動かさない */
    unreadSnapshot?: ChatUnreadSnapshot | null;
    /** 検索の結果から開いたときの、そのメッセージ */
    focus?: { id: number; cursor: string } | null;
    /** 自分がミュートしているチャンネル（上流のトークのミュート＝メンションだけ通知する） */
    mutedChannels?: number[];
    /** 「何も通知しない」にしたチャンネル（App\Features\Priv8Flow\FlowSilence） */
    silencedChannels?: number[];
}

interface FlowPage {
    messages: FlowMessage[];
    hasOlder: boolean;
    hasNewer?: boolean;
}

const POLL_MS = 4000;
/** ほかのチャンネルの未読を読み直す間隔 */
const UNREAD_POLL_MS = 15_000;

export default function Flow() {
    const { sections, canArrange, current, members, me, reactionVocabulary, name, channelUnread, unreadSnapshot, focus, mutedChannels, silencedChannels, privateChannel, managerRoom, ownerRoom } = usePage<FlowProps>().props;
    // 通知の設定（チャンネル名の右クリック・長押し、上の帯のベルで開く）。押してすぐ見た目を変え、あとで読み直す
    const [notifyMenu, setNotifyMenu] = useState<NotifyMenuAt | null>(null);
    // 通知の設定（Discord と同じ3段。'nothing' は返信・メンションも止める、priv8-flow-notify-more）
    const [levelOverride, setLevelOverride] = useState<Map<number, NotifyLevel>>(new Map());
    const mutedSet = new Set(mutedChannels ?? []);
    const silencedSet = new Set(silencedChannels ?? []);
    const levelOf = (id: number): NotifyLevel => levelOverride.get(id) ?? (silencedSet.has(id) ? 'nothing' : mutedSet.has(id) ? 'mentions' : 'all');
    const isMuted = (id: number) => levelOf(id) !== 'all';
    const forget = (id: number) =>
        setLevelOverride((now) => {
            const next = new Map(now);
            next.delete(id);
            return next;
        });
    const setLevel = async (id: number, level: NotifyLevel) => {
        setNotifyMenu(null);
        setLevelOverride((now) => new Map(now).set(id, level));
        const res = await fetch(`/flow/${id}/notify`, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ level }),
        });
        if (!res.ok) {
            forget(id);
            return;
        }
        router.reload({ only: ['mutedChannels', 'silencedChannels', 'channelUnread'], onSuccess: () => forget(id) });
    };
    useUnreadPolling();
    // スマホでは、チャンネル一覧を上に重ねて開く
    const [channelsOpen, setChannelsOpen] = useState(false);
    // 検索（右の列に結果を出す。開いている間はメンバー一覧の代わり）
    const [search, setSearch] = useState<{ query: string; here: boolean } | null>(null);
    // 結果を開いている間（flow-search-deeper）。狭い画面では一覧を隠すだけにして、続きから見られるようにする。
    // from は探す前に見ていた所で、mid が null ならいちばん下
    const [visiting, setVisiting] = useState<{ from: { groupId: number; mid: number | null }; listed: boolean } | null>(null);
    const lookingAt = useRef<() => number | null>(() => null);
    // 同じ書き込みをもう一度開いたときも、そこへ送り直す
    const [reopened, setReopened] = useState(0);
    const goTo = (groupId: number, mid: number | null) => {
        if (current?.id === groupId && mid !== null && focus?.id === mid) setReopened((n) => n + 1);
        else router.visit(`/flow/${groupId}${mid === null ? '' : `?m=${mid}`}`, { preserveState: true, preserveScroll: true });
    };
    const openHit = (hit: SearchHit) => {
        const from = visiting?.from ?? (current ? { groupId: current.id, mid: lookingAt.current() } : null);
        if (from) setVisiting({ from, listed: false });
        goTo(hit.groupId, hit.id);
    };
    const closeSearch = () => {
        setSearch(null);
        setVisiting(null);
    };
    // Ctrl+K のチャンネルへ飛ぶ小窓（polish-flow-keys）
    const [switcherOpen, setSwitcherOpen] = useState(false);
    const channels = [...(managerRoom ? [managerRoom] : []), ...(ownerRoom ? [ownerRoom] : []), ...(privateChannel ? [privateChannel] : []), ...sections.flatMap((s) => s.groups)];
    useChannelKeys(channels.map((g) => g.id), current?.id ?? null, channelUnread ?? [], () => setSwitcherOpen(true));
    // 画面いっぱいに出すので、ページのスクロールバーの場所を空けない（app.css の scrollbar-gutter）
    useEffect(() => {
        document.documentElement.classList.add('priv8-flow-page');
        return () => document.documentElement.classList.remove('priv8-flow-page');
    }, []);

    return (
        <div className="priv8-flow-theme fixed inset-0 flex overflow-hidden bg-dc-main text-dc-text">
            {/* 別のタブにいても気づけるよう、未読の数をタブの題に出す（polish-flow-draft） */}
            <Head title={`${titlePrefix(channelUnread ?? [], current?.id ?? null)}${current ? `#${current.name}` : 'Flow'}`} />
            {switcherOpen && <ChannelSwitcher channels={channels} onClose={() => setSwitcherOpen(false)} />}
            <ChannelSidebar siteName={name} managerRoom={managerRoom ?? null} ownerRoom={ownerRoom ?? null} privateChannel={privateChannel ?? null} sections={sections} canArrange={canArrange} unread={channelUnread ?? []} current={current} me={me} members={current ? members : []} open={channelsOpen} onClose={() => setChannelsOpen(false)} isMuted={isMuted} isSilenced={(id) => levelOf(id) === 'nothing'} onMenu={setNotifyMenu} />
            {notifyMenu && <NotifyMenu at={notifyMenu} level={levelOf(notifyMenu.id)} onPick={(level) => void setLevel(notifyMenu.id, level)} onClose={() => setNotifyMenu(null)} />}
            {current ? (
                <>
                    {/* key: グループを移ったとき・検索の結果から開いたときに読み直す */}
                    <MessagePane
                        key={`${current.id}:${focus?.id ?? ''}:${reopened}`}
                        group={current}
                        vocabulary={reactionVocabulary ?? []}
                        snapshot={unreadSnapshot ?? null}
                        focus={focus ?? null}
                        onOpenChannels={() => setChannelsOpen(true)}
                        onSearch={(query) => {
                            setSearch((now) => ({ query, here: now?.here ?? false }));
                            setVisiting((now) => now && { ...now, listed: true });
                        }}
                        lookingAt={lookingAt}
                        searchTrail={
                            visiting && (
                                <SearchTrail
                                    onList={() => setVisiting({ ...visiting, listed: true })}
                                    onBack={() => {
                                        closeSearch();
                                        goTo(visiting.from.groupId, visiting.from.mid);
                                    }}
                                    onClose={closeSearch}
                                />
                            )
                        }
                        muted={isMuted(current.id)}
                        onNotifyMenu={(x, y) => setNotifyMenu({ id: current.id, name: current.name, x, y })}
                    />
                    {/* 右の列は検索の結果だけ。メンバーは左のペインにアイコンで並べる（priv8-flow-left-pane） */}
                    {search && (
                        <SearchPanel
                            query={search.query}
                            here={search.here}
                            channel={current}
                            aside={visiting !== null && !visiting.listed}
                            onHere={(here) => setSearch({ ...search, here })}
                            onOpen={openHit}
                            onClose={closeSearch}
                        />
                    )}
                </>
            ) : (
                <div className="flex flex-1 items-center justify-center text-dc-muted">参加しているグループがありません</div>
            )}
        </div>
    );
}
/**
 * ほかのチャンネルの未読を、見えている間だけ読み直す。既読を送ったとき（useMarkRead が鳴らす
 * UNREAD_REFRESH_EVENT）は、すぐに読み直す。
 */
function useUnreadPolling() {
    useEffect(() => {
        const refresh = () => {
            if (document.visibilityState === 'visible') router.reload({ only: ['channelUnread'] });
        };
        const timer = window.setInterval(refresh, UNREAD_POLL_MS);
        window.addEventListener(UNREAD_REFRESH_EVENT, refresh);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            window.clearInterval(timer);
            window.removeEventListener(UNREAD_REFRESH_EVENT, refresh);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, []);
}

/**
 * Discord と同じキーボードの近道（polish-flow-keys）: Alt+↑↓ でチャンネルを移る（Shift も押すと
 * 未読・メンションのあるものへ）、Ctrl/⌘+K で名前を打って飛ぶ、字を打つ所にいなければ打った字は入力欄へ。
 * Esc（既読にして下へ）は読んでいるチャンネルの側（MessagePane）で受ける。
 */
function useChannelKeys(ids: number[], currentId: number | null, unread: FlowUnread[], openSwitcher: () => void) {
    const state = useRef({ ids, currentId, unread, openSwitcher });
    state.current = { ids, currentId, unread, openSwitcher };
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.defaultPrevented || e.isComposing) return;
            const { ids, currentId, unread, openSwitcher } = state.current;
            if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                openSwitcher();
                return;
            }
            if (e.altKey && !e.ctrlKey && !e.metaKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
                const marked = e.shiftKey ? new Set(unread.filter((u) => { const m = channelMark(u, false); return m.unread || m.mentions > 0; }).map((u) => u.id)) : null;
                const next = neighborChannel(ids, currentId, e.key === 'ArrowDown' ? 1 : -1, marked);
                e.preventDefault();
                if (next !== null) router.visit(`/flow/${next}`);
                return;
            }
            // どこでも字を打てば入力欄へ（その字も入力欄に入る）
            if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && !typingIn(e.target) && !document.querySelector('[role="dialog"]')) {
                focusComposer();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);
}

/** Ctrl/⌘+K: チャンネルの名前を打って飛ぶ小窓 */
function ChannelSwitcher({ channels, onClose }: { channels: FlowSection['groups']; onClose: () => void }) {
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const hits = matchChannels(channels, query).slice(0, 12);
    const go = (id: number | undefined) => {
        if (id === undefined) return;
        onClose();
        router.visit(`/flow/${id}`);
    };
    return (
        <div className="fixed inset-0 z-50 flex items-start justify-center bg-dc-rail/70 px-4 pt-24" onMouseDown={onClose}>
            <div role="dialog" aria-label="チャンネルへ飛ぶ" className="w-full max-w-lg rounded-lg bg-dc-side p-4 shadow-2xl" onMouseDown={(e) => e.stopPropagation()}>
                <p className="mb-2 text-sm text-dc-soft">チャンネルの名前を打って Enter</p>
                <input
                    autoFocus
                    value={query}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        setIndex(0);
                    }}
                    onKeyDown={(e) => {
                        if (e.nativeEvent.isComposing) return;
                        if (e.key === 'Escape') {
                            e.preventDefault();
                            onClose();
                        } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                            e.preventDefault();
                            if (hits.length > 0) setIndex((i) => (i + (e.key === 'ArrowDown' ? 1 : hits.length - 1)) % hits.length);
                        } else if (e.key === 'Enter') {
                            e.preventDefault();
                            go(hits[index]?.id);
                        }
                    }}
                    aria-label="チャンネルの名前"
                    className="w-full rounded bg-dc-rail px-3 py-2 text-lg text-dc-text outline-none placeholder:text-dc-muted"
                    placeholder="どこへ行きますか？"
                />
                <ul role="listbox" aria-label="チャンネル" className="mt-2 max-h-80 overflow-y-auto">
                    {hits.length === 0 && <li className="px-2 py-3 text-sm text-dc-muted">見つかりません</li>}
                    {hits.map((g, i) => (
                        <li key={g.id} role="option" aria-selected={i === index}>
                            <button
                                type="button"
                                onMouseEnter={() => setIndex(i)}
                                onClick={() => go(g.id)}
                                className={`flex w-full items-center gap-1.5 rounded px-2 py-1.5 text-left ${i === index ? 'bg-dc-active text-dc-bright' : 'text-dc-muted'}`}
                            >
                                <ChannelIcon emoji={g.emoji} picture={g.picture} className="size-4" />
                                <span className="truncate">{g.name}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}

// アプリの枠（ナビ）を使わない
function Bare({ children }: { children: ReactNode }) {
    return children;
}
// Page.layout が部品を返すと、アプリの枠（MemberLayout）の代わりにそれを使う（app.tsx）
Flow.layout = () => Bare;

function Initial({ name, color, className }: { name: string; color?: string | null; className: string }) {
    return (
        <span
            className={`flex items-center justify-center bg-(--dc-avatar,var(--color-dc-blurple)) font-semibold text-dc-bright ${className}`}
            style={color ? ({ '--dc-avatar': color } as CSSProperties) : undefined}
            aria-hidden
        >
            {[...name][0] ?? '?'}
        </span>
    );
}

function Avatar({ member, size }: { member: MemberRef | null; size: 'xs' | 'sm' | 'md' }) {
    const box = size === 'xs' ? 'size-4' : size === 'sm' ? 'size-8' : 'size-10';
    if (member?.imageUrl) {
        return <img src={member.imageUrl} alt="" className={`${box} shrink-0 rounded-full object-cover`} />;
    }
    return (
        <span className={`${box} block shrink-0`}>
            <Initial name={member?.name ?? '?'} color={member?.avatarColor} className={`size-full rounded-full ${size === 'xs' ? 'text-3xs' : 'text-sm'}`} />
        </span>
    );
}

/**
 * サーバーは一つ（このサイト）だけ。グループがチャンネルとして並ぶ（2026-12-02）。
 * 並びとカテゴリーは全員共通で、管理者が決める（2026-12-03、App\Features\Priv8Flow\FlowLayout）。
 * カテゴリーを畳んだかどうかは、この端末に覚えておく。畳んでも、開いているチャンネルは出す。
 */
function ChannelSidebar({
    siteName,
    managerRoom,
    ownerRoom,
    privateChannel,
    sections,
    canArrange,
    unread,
    current,
    me,
    members,
    open,
    onClose,
    isMuted,
    isSilenced,
    onMenu,
}: {
    siteName: string;
    managerRoom: FlowSection['groups'][number] | null;
    ownerRoom: FlowSection['groups'][number] | null;
    privateChannel: FlowSection['groups'][number] | null;
    sections: FlowSection[];
    canArrange: boolean;
    unread: FlowUnread[];
    current: FlowProps['current'];
    me: MemberRef;
    members: MemberRef[];
    open: boolean;
    onClose: () => void;
    isMuted: (id: number) => boolean;
    isSilenced: (id: number) => boolean;
    onMenu: (at: NotifyMenuAt) => void;
}) {
    const [folded, toggleFolded] = useFoldedCategories();
    // スマホはチャンネルを長押しで通知の設定を開く（押したまま動かしたらやめる。開いたらその押しでは移らない）
    const press = useRef<{ timer: number; x: number; y: number; opened: boolean } | null>(null);
    const cancelPress = () => {
        if (press.current) window.clearTimeout(press.current.timer);
    };
    // 開いたときの並びを持っておく（保存が断られて画面のデータが届き直しても、直していた並びを消さない）
    const [initial, setInitial] = useState<FlowSection[] | null>(null);
    const arranging = initial !== null;
    const showMembers = !arranging && members.length > 0;
    const hasCategories = sections.some((s) => s.id !== null);

    const startArranging = () => {
        // サイトのすべてのグループは、並べ替えを開いたときだけ読む
        router.reload({ only: ['arrangeable'], onSuccess: (page) => setInitial((page.props as unknown as FlowProps).arrangeable ?? null) });
    };

    const unreadById = new Map(unread.map((u) => [u.id, u]));
    // 書きかけのあるチャンネル（描くたびに読む。数件の鍵を見るだけ。開いているチャンネルには出さない）
    const drafts = draftGroupIds(draftStore());
    const markOf = (g: FlowSection['groups'][number]) => channelMark(unreadById.get(g.id), g.id === current?.id, isSilenced(g.id));

    const channel = (g: FlowSection['groups'][number]) => {
        const active = g.id === current?.id;
        const mark = markOf(g);
        // 管理人室は、いつも同じ見え方にする（知らせは自分への返事だけなので、はじめからミュートしてある）
        const muted = isMuted(g.id) && g.id !== managerRoom?.id;
        const label = [g.name, mark.unread ? '未読あり' : null, mark.mentions > 0 ? `メンション ${mark.mentions} 件` : null].filter(Boolean).join('、');
        return (
            <Link
                key={g.id}
                href={`/flow/${g.id}`}
                onClick={(e) => {
                    if (press.current?.opened) {
                        e.preventDefault();
                        press.current = null;
                        return;
                    }
                    onClose();
                }}
                // Discord と同じく、右クリックで通知の設定
                // プライベートチャンネルは通知を出さないので、設定も無い
                onContextMenu={(e) => {
                    e.preventDefault();
                    if (g.id === privateChannel?.id) return;
                    onMenu({ id: g.id, name: g.name, x: e.clientX, y: e.clientY });
                }}
                onPointerDown={(e) => {
                    if (e.pointerType !== 'touch' || g.id === privateChannel?.id) return;
                    cancelPress();
                    const at = { id: g.id, name: g.name, x: e.clientX, y: e.clientY };
                    press.current = {
                        x: e.clientX,
                        y: e.clientY,
                        opened: false,
                        timer: window.setTimeout(() => {
                            if (press.current) press.current.opened = true;
                            onMenu(at);
                        }, 500),
                    };
                }}
                onPointerMove={(e) => {
                    if (press.current && !press.current.opened && Math.hypot(e.clientX - press.current.x, e.clientY - press.current.y) > 10) cancelPress();
                }}
                onPointerUp={cancelPress}
                onPointerCancel={cancelPress}
                aria-current={active ? 'page' : undefined}
                aria-label={muted ? `${label}、ミュート中` : label}
                // ミュートしたチャンネルは薄く出す（Discord と同じ。未読の太字・白い点は出さない、メンションの数は出す）
                className={`relative mb-0.5 flex items-center gap-1.5 rounded px-2 py-1.5 [-webkit-touch-callout:none] ${active ? 'bg-dc-active text-dc-bright' : muted ? 'text-dc-muted opacity-50 hover:bg-dc-hover hover:opacity-80' : mark.unread ? 'text-dc-bright hover:bg-dc-hover' : 'text-dc-muted hover:bg-dc-hover hover:text-dc-text'}`}
            >
                {/* Discord と同じく、未読は左端の白い点 */}
                {mark.unread && <span className="absolute -left-2 h-2 w-1 rounded-r-full bg-dc-bright" aria-hidden />}
                <ChannelIcon emoji={g.emoji} picture={g.picture} className="size-5" />
                <span className={`min-w-0 flex-1 truncate ${mark.unread ? 'font-semibold' : ''}`}>{g.name}</span>
                {muted && <BellOff className="size-3.5 shrink-0" aria-hidden />}
                {!active && drafts.has(g.id) && <Pencil className="size-3.5 shrink-0 text-dc-muted" aria-label="書きかけあり" />}
                {mark.mentions > 0 && (
                    <span className="min-w-4 shrink-0 rounded-full bg-dc-red px-1 text-center text-xs leading-4 font-semibold text-dc-bright" aria-hidden>
                        {mark.mentions > 99 ? '99+' : mark.mentions}
                    </span>
                )}
            </Link>
        );
    };

    return (
        <>
            {open && <button type="button" aria-label="チャンネル一覧を閉じる" onClick={onClose} className="fixed inset-0 z-10 bg-dc-rail/60 md:hidden" />}
            <aside
                aria-label="チャンネル"
                // メンバーの丸を 4・3（xl 以上は 5・4）で並べられる幅（components/priv8-flow-members、priv8-flow-left-pane）
                className={`${open ? 'fixed inset-y-0 left-0 z-20 flex' : 'hidden'} ${showMembers ? 'w-81 sm:w-87 xl:w-108' : 'w-60'} shrink-0 flex-col bg-dc-side md:static md:flex`}
            >
                <header className="flex h-12 items-center gap-2 border-b border-dc-edge px-3 font-semibold text-dc-bright shadow-sm">
                    <Priv8SnsHome />
                    <span className="min-w-0 flex-1 truncate">{arranging ? 'チャンネルを並べる' : siteName}</span>
                    {canArrange && !arranging && (
                        <button type="button" onClick={startArranging} title="チャンネルを並べる" aria-label="チャンネルを並べる" className="text-dc-muted hover:text-dc-bright">
                            <ListTree className="size-5" aria-hidden />
                        </button>
                    )}
                </header>
                {initial ? (
                    <ArrangeChannels initial={initial} onDone={() => setInitial(null)} />
                ) : (
                    // チャットを開いているときは、チャンネル一覧はペインの半分ほどまで。残りはスクロールで見る（priv8-flow-left-pane）
                    <nav aria-label="チャンネル一覧" className={`${showMembers ? 'max-h-[45%] shrink-0' : 'flex-1'} overflow-y-auto px-2 py-4`}>
                        {(managerRoom || ownerRoom || privateChannel) && (
                            <div className="mb-4">
                                {managerRoom && channel(managerRoom)}
                                {ownerRoom && channel(ownerRoom)}
                                {privateChannel && channel(privateChannel)}
                            </div>
                        )}
                        {!hasCategories && <p className="px-2 pb-1 text-xs font-semibold tracking-wide text-dc-muted">テキストチャンネル</p>}
                        {sections.map((section) => {
                            if (section.id === null) {
                                return <div key="outside" className="mb-4">{section.groups.map(channel)}</div>;
                            }
                            const isFolded = folded.includes(section.id);
                            const shown = isFolded ? section.groups.filter((g) => showWhenFolded(markOf(g), g.id === current?.id)) : section.groups;
                            return (
                                <div key={section.id} className="mb-4">
                                    <button
                                        type="button"
                                        onClick={() => toggleFolded(section.id!)}
                                        aria-expanded={!isFolded}
                                        className="flex w-full items-center gap-0.5 px-0.5 pb-1 text-left text-xs font-semibold tracking-wide text-dc-muted hover:text-dc-text"
                                    >
                                        <ChevronDown className={`size-3 shrink-0 transition-transform ${isFolded ? '-rotate-90' : ''}`} aria-hidden />
                                        <span className="truncate">{section.name}</span>
                                    </button>
                                    {shown.map(channel)}
                                </div>
                            );
                        })}
                    </nav>
                )}
                {showMembers && (
                    <section aria-label="メンバー" className="min-h-0 flex-1 overflow-y-auto border-t border-dc-edge px-4 pt-3 pb-4">
                        <p className="pb-3 text-xs font-semibold tracking-wide text-dc-muted">メンバー — {members.length}</p>
                        <FlowMemberFaces members={members} me={me.id} onPick={onClose} />
                    </section>
                )}
                <footer className="flex h-13 items-center gap-2 bg-dc-foot px-2">
                    <Avatar member={me} size="sm" />
                    {/* オンライン表示（priv8-flow-presence）を作るまでは状態を出さない */}
                    <span className="min-w-0 flex-1 truncate text-sm font-semibold text-dc-bright">{me.name}</span>
                </footer>
            </aside>
        </>
    );
}

interface NotifyMenuAt {
    id: number;
    name: string;
    x: number;
    y: number;
}

/**
 * チャンネルの通知の設定（Discord の「通知設定」）。上流のトークのミュートをそのまま使う:
 * ミュート＝メッセージごとの通知は止め、メンション・リアクション・返信は届く（Discord の「@メンションのみ」）。
 */
type NotifyLevel = 'all' | 'mentions' | 'nothing';

function NotifyMenu({ at, level, onPick, onClose }: { at: NotifyMenuAt; level: NotifyLevel; onPick: (level: NotifyLevel) => void; onClose: () => void }) {
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKey);
        ref.current?.querySelector<HTMLButtonElement>('[aria-checked="true"]')?.focus();
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    // 画面からはみ出さないように置く（幅 240px・高さ 200px ほど）
    const left = Math.max(8, Math.min(at.x, window.innerWidth - 248));
    const top = Math.max(8, Math.min(at.y, window.innerHeight - 210));
    const option = (value: NotifyLevel, title: string, note: string) => (
        <button
            type="button"
            role="menuitemradio"
            aria-checked={level === value}
            onClick={() => onPick(value)}
            className="flex w-full items-start gap-2 rounded px-2 py-1.5 text-left text-sm text-dc-text hover:bg-dc-blurple hover:text-dc-bright focus-visible:bg-dc-blurple focus-visible:text-dc-bright focus-visible:outline-none"
        >
            <span className="min-w-0 flex-1">
                <span className="block text-dc-bright">{title}</span>
                <span className="block text-xs opacity-80">{note}</span>
            </span>
            {level === value && <Check className="mt-0.5 size-4 shrink-0" aria-hidden />}
        </button>
    );
    return (
        <>
            <button type="button" aria-label="通知の設定を閉じる" onClick={onClose} onContextMenu={(e) => { e.preventDefault(); onClose(); }} className="fixed inset-0 z-40 cursor-default" />
            <div
                ref={ref}
                role="menu"
                aria-label={`#${at.name} の通知`}
                className="priv8-flow-notify-menu fixed z-50 w-60 rounded-md border border-dc-edge bg-dc-rail p-1.5 shadow-2xl"
                style={{ '--flow-menu-left': `${left}px`, '--flow-menu-top': `${top}px` } as CSSProperties}
            >
                <p className="truncate px-2 pt-0.5 pb-1 text-xs text-dc-muted">#{at.name} の通知</p>
                {option('all', 'すべてのメッセージ', '新しいメッセージごとに知らせる')}
                {option('mentions', '@メンションだけ', 'メンション・返信・リアクションだけ知らせる')}
                {option('nothing', '何も通知しない', 'メンション・返信・リアクションも知らせない')}
            </div>
        </>
    );
}

/** 畳んだカテゴリーの id。この端末に覚えておく（覚えられない端末では、いつも開いておく） */
const FOLDED_KEY = 'priv8.flow.foldedCategories';

function useFoldedCategories(): [number[], (id: number) => void] {
    const [folded, setFolded] = useState<number[]>([]);
    useEffect(() => {
        try {
            const saved: unknown = JSON.parse(window.localStorage.getItem(FOLDED_KEY) ?? '[]');
            if (Array.isArray(saved)) setFolded(saved.filter((v): v is number => typeof v === 'number'));
        } catch {
            // 覚えていないものとして扱う
        }
    }, []);
    const toggle = useCallback((id: number) => {
        setFolded((now) => {
            const next = now.includes(id) ? now.filter((v) => v !== id) : [...now, id];
            try {
                window.localStorage.setItem(FOLDED_KEY, JSON.stringify(next));
            } catch {
                // 同上
            }
            return next;
        });
    }, []);
    return [folded, toggle];
}

/** いま上の端に見えている書き込みと、その高さ */
function placeOf(box: HTMLElement | null): { id: number; top: number } | null {
    if (!box) return null;
    const edge = box.getBoundingClientRect().top;
    for (const row of box.querySelectorAll<HTMLElement>('[data-mid]')) {
        const at = row.getBoundingClientRect();
        if (at.bottom > edge + 1) return { id: Number(row.dataset.mid), top: at.top };
    }
    return null;
}

function MessagePane({
    group,
    vocabulary,
    snapshot,
    focus,
    onOpenChannels,
    onSearch,
    lookingAt,
    searchTrail,
    muted,
    onNotifyMenu,
}: {
    group: NonNullable<FlowProps['current']>;
    vocabulary: string[];
    snapshot: ChatUnreadSnapshot | null;
    focus: FlowProps['focus'];
    onOpenChannels: () => void;
    onSearch: (query: string) => void;
    /** いま見ている書き込みの id を答える（いちばん下を見ていれば null） */
    lookingAt: RefObject<() => number | null>;
    /** 検索の結果を開いている間の帯 */
    searchTrail: ReactNode;
    muted: boolean;
    onNotifyMenu: (x: number, y: number) => void;
}) {
    const { me, timeSlots, kitMoments, announcements, managerRoom, ownerRoom, canWelcome, managerPlain } = usePage<FlowProps>().props;
    const inManagerRoom = managerRoom?.id === group.id || ownerRoom?.id === group.id;
    const [messages, setMessages] = useState<FlowMessage[]>([]);
    const [hasOlder, setHasOlder] = useState(false);
    const hasOlderRef = useRef(false);
    hasOlderRef.current = hasOlder;
    const loadingOlder = useRef(false);
    // さかのぼって読んでいる間に届いた数。下に「新しいメッセージ ↓」を出す（polish-flow-scroll）
    const [unseen, setUnseen] = useState(0);
    // 長押し（スマホ）で開くメッセージのメニュー（polish-flow-touch）
    const [sheet, setSheet] = useState<FlowMessage | null>(null);
    // 途中から開いたとき（新着の線・検索の結果）は、その先がまだある。読み終えるまでは見張らない
    const [hasNewer, setHasNewer] = useState(false);
    const hasNewerRef = useRef(false);
    hasNewerRef.current = hasNewer;
    const loadingNewer = useRef(false);
    // 開いたあとで一度だけ、そこまで送る（メッセージの id、または新着の線）
    const scrollTo = useRef<number | 'unread' | null>(null);
    const dividerRef = useRef<HTMLDivElement>(null);
    // 上の帯（〇件の新しいメッセージ）。下まで読んだか「既読にする」で消す
    const [banner, setBanner] = useState(snapshot !== null && snapshot.count > 0);
    const [highlight, setHighlight] = useState<number | null>(focus?.id ?? null);
    const [loaded, setLoaded] = useState(false);
    // 書きかけはチャンネルごとにこの端末に覚えておき、戻ってきたら戻す（polish-flow-draft）
    const [draft, setDraft] = useState(() => loadDraft(draftStore(), group.id)?.body ?? '');
    const [mentions, setMentions] = useState<DraftMention[]>(() => loadDraft(draftStore(), group.id)?.mentions ?? []);
    const composer = useRef<HTMLFormElement>(null);
    const kitInsert = useFieldInsert(
        () => composer.current?.querySelector('textarea') ?? null,
        draft,
        (next) => {
            setMentions(applyEdit(mentions, draft, next));
            setDraft(next);
        },
    );
    useEffect(() => {
        saveDraft(draftStore(), group.id, { body: draft, mentions });
    }, [group.id, draft, mentions]);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // 返信するメッセージ（Discord の「返信」。入力欄の上に「〇〇に返信中 ×」を出し、送るときに reply_to_message_id を付ける）
    const [replyTo, setReplyTo] = useState<FlowMessage | null>(null);
    const startReply = (message: FlowMessage) => {
        setSheet(null);
        setReplyTo(message);
        window.setTimeout(focusComposer, 0);
    };
    // 添えるもの（貼り付け・ドラッグ・＋で選ぶ）。画像も PDF などのファイルも、上流のトークと同じく一度に3つまで。画像は送る前に縮める
    const imagePolicy = useImageUpload();
    const [attached, setAttached] = useState<{ file: File; url: string; picture: boolean }[]>([]);
    const [shrinking, setShrinking] = useState(0);
    const [dragging, setDragging] = useState(false);
    const picker = useRef<HTMLInputElement>(null);
    const attachedRef = useRef(attached);
    attachedRef.current = attached;
    useEffect(() => () => attachedRef.current.forEach((a) => a.url && URL.revokeObjectURL(a.url)), []);

    const attach = async (picked: File[]) => {
        if (!group.canPost || picked.length === 0) return;
        setError(null);
        const capped = withinAttachmentCap(picked, imagePolicy);
        const room = Math.max(0, MAX_POST_IMAGES - attachedRef.current.length);
        const taking = capped.files.slice(0, room);
        if (capped.refused) setError(`ファイルは1つ ${sizeLabel(imagePolicy.attachmentMaxBytes)} までです`);
        else if (capped.files.length > room) setError(`添えられるのは一度に ${MAX_POST_IMAGES} つまでです`);
        if (taking.length === 0) return;
        setShrinking((n) => n + 1);
        try {
            const files = await Promise.all(taking.map((f) => shrink(f, imagePolicy)));
            setAttached((now) =>
                [
                    ...now,
                    ...files.map((file) => {
                        const picture = isPicture(file, imagePolicy.accept);
                        return { file, picture, url: picture ? URL.createObjectURL(file) : '' };
                    }),
                ].slice(0, MAX_POST_IMAGES),
            );
        } finally {
            setShrinking((n) => n - 1);
        }
    };

    const detach = (index: number) => {
        setAttached((now) => {
            const gone = now[index];
            if (gone?.url) URL.revokeObjectURL(gone.url);
            return now.filter((_, i) => i !== index);
        });
    };
    const scroller = useRef<HTMLDivElement>(null);
    const stick = useRef(true);
    useEffect(() => {
        lookingAt.current = () => (stick.current ? null : (placeOf(scroller.current)?.id ?? null));
    }, [lookingAt]);
    // 足したり外したりする前に見ていた書き込みと、その高さ。描いたあと同じ高さに戻す
    const keepPlace = useRef<{ id: number; top: number } | null>(null);
    // 時間の枠（flow-time-slots-proto、試作）。過ぎた開始・終わりは線としてタイムラインに挟む
    const slots = useFlowSlots(group.id, timeSlots === true);
    const shifts = useFlowShifts(group.id, slots.state?.shifts === true);
    const [slotManager, setSlotManager] = useState(false);
    // イベントにまとめた物（flow-event-things）。帯を開くと、いまの回とこのさきの回が並ぶ
    const events = slots.state?.events === true;
    const [eventsOpen, setEventsOpen] = useState(false);
    const [eventError, setEventError] = useState<string | null>(null);
    const addThing = async (o: SlotOccurrence, href: string) => setEventError(await slots.addThing(o, href));
    const removeThing = (id: number) => void slots.post(`/things/${id}/delete`);
    // 当番（flow-shifts）。通知から来たとき（?shifts=1）は一覧を開いておく
    const [shiftPanel, setShiftPanel] = useState(() => typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('shifts') === '1');
    // お知らせ（flow-announcements-proto、試作）。未読があれば上の帯は時間の枠より先にお知らせを出す
    const ann = useFlowAnnouncements(announcements === true);
    const [announceAsk, setAnnounceAsk] = useState(false);
    const bandLook = useRef<{ previous: string; current: string; rect: DOMRect | null }>({ previous: '', current: '', rect: null });
    const scroll = slots.state?.scroll === true;
    const band = slots.state ? bandOf(slots.state.occurrences, slots.now) : null;
    // 帯の回が当番の枠なら、その札（flow-shifts）
    const bandShift = band && shifts.state ? shiftOf(shifts.state.board, band.occurrence.slotId, band.occurrence.scheduledAt ?? band.occurrence.startsAt) : null;
    const shortCount = shifts.state?.board.filter((b) => !b.ended && b.short > 0).length ?? 0;
    // 誰も発言しないまま終わった回は、跡を残さない（flow-slot-silent）
    const recent = withoutSilent(slots.state?.occurrences ?? [], slots.now, messages.map((m) => m.createdAt), loaded && !hasNewer);
    const firstLoaded = messages[0]?.createdAt;
    // 15日以上前の巻は、遡って読み込んだ分だけ（flow-slot-archive）
    const older = useOlderSlots(group.id, scroll, firstLoaded, messages.at(-1)?.createdAt, slots.now, () => {
        if (!stick.current) keepPlace.current = placeOf(scroller.current);
    });
    const occurrences = joinOccurrences(older.occurrences, recent);
    const allMarks = marksOf(occurrences, slots.now);
    // 終わった回の締めのカード（flow-slot-closing）
    const recentClosings = useSlotClosings(group.id, scroll, recent, slots.now);
    const closings = [...recentClosings, ...older.closings];
    const onPaper = (iso: string) => scroll && insideSlot(occurrences, new Date(iso).getTime());
    // 読み込んだ範囲より前の線は出さない（さかのぼって読み込んだら出る）
    const loadedMarks = <M extends { at: string }>(all: M[]) =>
        hasOlder && firstLoaded ? all.filter((m) => new Date(m.at).getTime() >= new Date(firstLoaded).getTime()) : all;
    const slotMarks = loadedMarks(allMarks);
    // 物の節目（kit-moments）。届いて行が増えても、見ている位置は動かさない
    const moments = useKitMoments(group.id, kitMoments === true, () => {
        if (!stick.current) keepPlace.current = placeOf(scroller.current);
    });
    const marks = mixMarks(slotMarks, loadedMarks(moments));
    const tailMarks = hasNewer ? [] : trailingMarks(marks, messages.at(-1)?.createdAt ?? null);
    useSlotDescend({ marks: loaded ? slotMarks : [], scroller, lastLook: bandLook, ready: loaded && slots.state !== null, now: slots.now });
    // 下まで見ているときだけ既読にする（さかのぼって読んでいるのは、届いたものを読んだことにならない）
    const [atBottom, setAtBottom] = useState(true);
    // 一覧の中身はここが正。読み込みが重なっても、待っている間に変わった分を見落とさない
    const latest = useRef<FlowMessage[]>([]);
    // 遠くなった新しい側を外したとき、届いているいちばん新しい書き込み。ここから先を数えて「〇件の新しいメッセージ」に出す
    const head = useRef<string | null>(null);
    // 一覧がここまでは抜けなく揃っている、という位置。自分が送った分では進めない（送る直前にほかの人が書いた分を、次の確認で読むため、flow-send-skips-others）
    const through = useRef<string | null>(null);
    // 一覧を開き直したり端を外したりした回数。読み込みを待っている間に変わっていたら、その分は間が抜けるので足さない
    const cuts = useRef(0);
    const change = useCallback((next: FlowMessage[]) => {
        latest.current = next;
        setMessages(next);
    }, []);
    const setEnds = useCallback((older: boolean, newer: boolean) => {
        hasOlderRef.current = older;
        hasNewerRef.current = newer;
        if (!newer) head.current = null;
        setHasOlder(older);
        setHasNewer(newer);
    }, []);
    /** 別の場所を開き直す（つながっていないので、今の一覧は捨てる） */
    const replacePage = useCallback((page: FlowPage) => {
        keepPlace.current = null;
        cuts.current += 1;
        through.current = page.messages.at(-1)?.cursor ?? null;
        setEnds(page.hasOlder, page.hasNewer ?? false);
        change(page.messages);
    }, [change, setEnds]);
    /** 読み込んだ分を足し、見ている所から遠いものは外す。見ている位置は動かさない（flow-endless-scale） */
    const addPage = useCallback((added: FlowMessage[], ends: { older?: boolean; newer?: boolean; through?: string } = {}) => {
        const merged = mergeMessages(latest.current, added);
        const place = stick.current ? null : placeOf(scroller.current);
        const kept = keepAround(merged, place?.id ?? null);
        const newer = ends.newer ?? hasNewerRef.current;
        if (kept.cutNewer && !newer) head.current = merged.at(-1)?.cursor ?? null;
        if (kept.cutOlder || kept.cutNewer) cuts.current += 1;
        if (kept.cutNewer) through.current = kept.messages.at(-1)?.cursor ?? null;
        else if (ends.through) through.current = ends.through;
        keepPlace.current = place;
        setEnds(kept.cutOlder || (ends.older ?? hasOlderRef.current), kept.cutNewer || newer);
        change(kept.messages);
        // 管理人の「こう変えます」が見た目なら、頼んだ人の画面だけ試着になる（manager-look）
        if (ends.older === undefined && added.some((m) => m.author?.isAi)) {
            void refreshLook();
            // 管理人が変えた SNS の名前や、作ったグループを、すぐ左の一覧に出す
            if (inManagerRoom) router.reload({ only: ['name', 'sections', 'members'] });
        }
    }, [change, setEnds, inManagerRoom]);

    const base = `/groups/${group.id}/talk`;
    const get = useCallback(async (query: string) => {
        const res = await fetch(`${base}/messages${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        return res.ok ? ((await res.json()) as FlowPage) : null;
    }, [base]);

    useEffect(() => {
        let alive = true;
        // 検索の結果ならそのメッセージ、未読があれば既読の位置のまわりから開く（上流のトークの ?context=）
        const anchor = focus?.cursor ?? (snapshot && snapshot.count > 0 ? snapshot.cursor : null);
        void get(anchor ? `?context=${encodeURIComponent(anchor)}` : '').then((page) => {
            if (!alive || !page) return;
            if (anchor) {
                stick.current = false;
                scrollTo.current = focus?.id ?? 'unread';
            }
            replacePage(page);
            setLoaded(true);
        });
        const timer = window.setInterval(async () => {
            if (document.hidden) return;
            if (hasNewerRef.current) {
                // 新しい側を外しているあいだは、届いた数だけを数える
                const from = head.current;
                const page = from ? await get(`?after=${encodeURIComponent(from)}`) : null;
                const newest = page?.messages.at(-1);
                if (!alive || !page || !newest || head.current !== from) return;
                head.current = newest.cursor;
                setUnseen((n) => n + page.messages.length);
                return;
            }
            // まだ何も無いチャンネルは最新を読む（最初の1件も開いたまま届くように）
            const from = through.current;
            const cut = cuts.current;
            const page = await get(from ? `?after=${encodeURIComponent(from)}` : '');
            if (alive && page && page.messages.length > 0 && cuts.current === cut) {
                if (!stick.current) {
                    const known = new Set(latest.current.map((m) => m.id));
                    const fresh = page.messages.filter((m) => !known.has(m.id)).length;
                    if (fresh > 0) setUnseen((n) => n + fresh);
                }
                addPage(page.messages, { through: page.messages.at(-1)?.cursor });
            }
        }, POLL_MS);
        return () => {
            alive = false;
            window.clearInterval(timer);
        };
        // 開く位置（snapshot・focus）は開いたときのものだけを使う。変わったら key で作り直す
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [get]);

    // 下に張りついているときは、新しいメッセージで下まで送る。昔のを足したときは見ている位置を保つ
    useLayoutEffect(() => {
        const el = scroller.current;
        if (!el) return;
        if (scrollTo.current !== null) {
            const target = scrollTo.current === 'unread' ? dividerRef.current : el.querySelector(`[data-mid="${scrollTo.current}"]`);
            const block = scrollTo.current === 'unread' ? 'start' : 'center';
            scrollTo.current = null;
            if (target) {
                target.scrollIntoView({ block });
                return;
            }
            // 線を引けなかった（未読がこのページより前から続く）ときは下から
            el.scrollTop = el.scrollHeight;
            return;
        }
        const place = keepPlace.current;
        keepPlace.current = null;
        if (place !== null) {
            const now = el.querySelector(`[data-mid="${place.id}"]`);
            if (now) el.scrollTop += now.getBoundingClientRect().top - place.top;
        } else if (stick.current) {
            el.scrollTop = el.scrollHeight;
        }
    }, [messages, older, moments]);

    // 締めのカードと、イベントにまとめた物もあとから届いて背が伸びる
    const thingsShown = occurrences.map((o) => `${o.things?.length ?? 0}.${o.talked?.length ?? 0}`).join();
    useLayoutEffect(() => {
        const el = scroller.current;
        if (el && stick.current) el.scrollTop = el.scrollHeight;
    }, [recentClosings, thingsShown, eventsOpen]);

    // 画像はあとから読み込まれて背が伸びる。下に張りついていたら、伸びた分も下まで送る（load は泡立たないのでキャプチャで受ける）
    useEffect(() => {
        const el = scroller.current;
        if (!el) return;
        const onLoad = (e: Event) => {
            if (e.target instanceof HTMLImageElement && stick.current) el.scrollTop = el.scrollHeight;
        };
        el.addEventListener('load', onLoad, true);
        return () => el.removeEventListener('load', onLoad, true);
    }, []);

    const loadOlder = async () => {
        const first = latest.current[0];
        if (!first || loadingOlder.current) return;
        loadingOlder.current = true;
        try {
            const cut = cuts.current;
            const page = await get(`?before=${encodeURIComponent(first.cursor)}`);
            if (!page || cuts.current !== cut) return;
            addPage(page.messages, { older: page.hasOlder });
        } finally {
            loadingOlder.current = false;
        }
    };

    // いちばん新しいところへ（途中を見ていたら最新を読み直す）
    const jumpToPresent = async () => {
        setUnseen(0);
        stick.current = true;
        if (hasNewerRef.current) {
            const page = await get('');
            if (!page) return;
            replacePage(page);
            return;
        }
        const el = scroller.current;
        if (el) el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
    };

    const loadNewer = async () => {
        const from = through.current;
        if (!from || loadingNewer.current) return;
        loadingNewer.current = true;
        try {
            const cut = cuts.current;
            const page = await get(`?after=${encodeURIComponent(from)}`);
            if (!page || cuts.current !== cut) return;
            addPage(page.messages, { newer: page.hasNewer ?? false, through: page.messages.at(-1)?.cursor });
        } finally {
            loadingNewer.current = false;
        }
    };

    // 返信の引用を押したら、元のメッセージへ飛ぶ。読み込んでいなければ、そのまわりを読み直す（上流のトークの ?context=）
    const jumpTo = async (target: { id: number; cursor: string }) => {
        const el = scroller.current?.querySelector(`[data-mid="${target.id}"]`);
        stick.current = false;
        if (el) {
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            setHighlight(target.id);
            return;
        }
        const page = await get(`?context=${encodeURIComponent(target.cursor)}`);
        if (!page) return;
        scrollTo.current = target.id;
        replacePage(page);
        setHighlight(target.id);
    };

    // 検索の結果から開いたメッセージは、しばらく色を付けておく
    useEffect(() => {
        if (highlight === null) return;
        const timer = window.setTimeout(() => setHighlight(null), 3000);
        return () => window.clearTimeout(timer);
    }, [highlight]);

    // 「既読にする」: 上流のトークの既読（本文なしで最新まで）
    const markAllRead = async () => {
        setBanner(false);
        await fetch(`${base}/read`, { method: 'POST', headers: { ...xsrfHeader(), Accept: 'application/json' }, credentials: 'same-origin' });
        window.dispatchEvent(new Event(UNREAD_REFRESH_EVENT));
    };

    // Esc: メニューを閉じる。なければ既読にして下へ（Discord と同じ、polish-flow-keys）
    const escape = useRef<() => void>(() => {});
    escape.current = () => {
        if (sheet) {
            setSheet(null);
            return;
        }
        if (replyTo) {
            setReplyTo(null);
            return;
        }
        void markAllRead();
        void jumpToPresent();
    };
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing) return;
            if (e.target instanceof HTMLInputElement || document.querySelector('[role="dialog"]')) return;
            escape.current();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    // 長押し（指で約0.5秒）でメニュー。動かしたらスクロールなのでやめる
    const press = useRef<{ timer: number; x: number; y: number } | null>(null);
    const cancelPress = () => {
        if (press.current) window.clearTimeout(press.current.timer);
        press.current = null;
    };
    const pressProps = (m: FlowMessage) => ({
        onPointerDown: (e: ReactPointerEvent) => {
            if (e.pointerType !== 'touch') return;
            cancelPress();
            press.current = { timer: window.setTimeout(() => setSheet(m), 500), x: e.clientX, y: e.clientY };
        },
        onPointerMove: (e: ReactPointerEvent) => {
            if (press.current && Math.hypot(e.clientX - press.current.x, e.clientY - press.current.y) > 10) cancelPress();
        },
        onPointerUp: cancelPress,
        onPointerCancel: cancelPress,
        // 長押しで出るブラウザのメニュー（Android）は出さない
        onContextMenu: (e: ReactMouseEvent) => {
            if (press.current || sheet) e.preventDefault();
        },
    });

    const jumpToUnread = () => {
        if (dividerRef.current) {
            dividerRef.current.scrollIntoView({ block: 'start', behavior: 'smooth' });
            return;
        }
        // 線のあたりを読み込んでいない（未読がこのページより前から続く）ときは、そこから開き直す
        if (snapshot) {
            void get(`?context=${encodeURIComponent(snapshot.cursor)}`).then((page) => {
                if (!page) return;
                stick.current = false;
                scrollTo.current = 'unread';
                replacePage(page);
            });
        }
    };

    const send = async (mode: 'ask' | 'announce' | 'plain' = 'ask') => {
        // 前後の空白は落とさない: メンションの位置は打ったままの文字で数えている（サーバーが整える）
        const body = draft;
        const images = attachedRef.current;
        if ((body.trim() === '' && images.length === 0) || sending || shrinking > 0) return;
        // サイトの管理者が @everyone を書いたら、出す前に確かめる（お知らせ）
        if (mode === 'ask' && ann.state?.canAnnounce && mentionsEveryone(body)) {
            setAnnounceAsk(true);
            return;
        }
        setAnnounceAsk(false);
        setSending(true);
        setError(null);
        const form = new FormData();
        form.append('body', body);
        if (replyTo) form.append('reply_to_message_id', String(replyTo.id));
        images.forEach((a) => form.append('images[]', a.file));
        // メンションは既存のトークと同じ形で送る（mentions[i][member_id/offset/length]）
        toPayload(mentions, body).forEach((mention, index) => {
            form.append(`mentions[${index}][member_id]`, String(mention.member_id));
            form.append(`mentions[${index}][offset]`, String(mention.offset));
            form.append(`mentions[${index}][length]`, String(mention.length));
        });
        try {
            const res = await fetch(base, { method: 'POST', headers: { ...xsrfHeader(), Accept: 'application/json' }, credentials: 'same-origin', body: form });
            if (!res.ok) throw new Error(String(res.status));
            const message = (await res.json()) as FlowMessage;
            stick.current = true;
            if (hasNewerRef.current) {
                // 途中を見ていたら、最新を読み直して下へ
                const page = await get('');
                replacePage({ messages: mergeMessages(page?.messages ?? [], [message]), hasOlder: page?.hasOlder ?? true, hasNewer: false });
            } else {
                addPage([message]);
            }
            // 管理人を呼んだら（manager-ask）、返事はもう書かれている。次の確認を待たずに読む
            if (/^\s*[@＠]?(コミュニティ)?管理人/.test(body)) window.setTimeout(() => void loadNewer(), 700);
            setDraft('');
            setReplyTo(null);
            images.forEach((a) => a.url && URL.revokeObjectURL(a.url));
            setAttached([]);
            setMentions([]);
            if (mode === 'announce') {
                const result = await ann.announce(group.id, message.id);
                if (!result.ok) setError(result.reason === 'limit' ? '出せる回数の上限に達したので、ふつうの書き込みとして出しました' : 'お知らせにできませんでした（ふつうの書き込みとしては出ています）');
            }
        } catch {
            setError('送れませんでした。もう一度お試しください');
        } finally {
            setSending(false);
        }
    };

    // リアクションは既存のトークの仕組み（/groups/{id}/talk/messages/{id}/reactions）で付け外しする
    const toggle = async (message: FlowMessage, emoji: string) => {
        const mine = message.reactions.some((r) => r.emoji === emoji && r.mine);
        const form = new FormData();
        form.append('emoji', emoji);
        const res = await fetch(`${base}/messages/${message.id}/reactions${mine ? '/delete' : ''}`, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json' },
            credentials: 'same-origin',
            body: form,
        });
        if (!res.ok) return;
        const { reactions } = (await res.json()) as { reactions: FlowMessage['reactions'] };
        change(latest.current.map((m) => (m.id === message.id ? { ...m, reactions } : m)));
    };
    const react = group.canPost ? { vocabulary, toggle, reply: startReply } : null;

    // 削除（上流のトークの POST …/messages/{id}/delete）。確かめてから消す。Shift を押しながらなら確かめない（Discord と同じ）
    const [deleting, setDeleting] = useState<FlowMessage | null>(null);
    const remove = async (message: FlowMessage) => {
        setDeleting(null);
        const res = await fetch(`${base}/messages/${message.id}/delete`, { method: 'POST', headers: { ...xsrfHeader(), Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) {
            setError('消せませんでした。もう一度お試しください');
            return;
        }
        if (replyTo?.id === message.id) setReplyTo(null);
        // 一覧から外し、これに返信していたメッセージの引用は「削除されました」にする
        change(
            latest.current
                .filter((m) => m.id !== message.id)
                .map((m) => (m.inReplyTo && !m.inReplyTo.deleted && m.inReplyTo.id === message.id ? { ...m, inReplyTo: { deleted: true as const } } : m)),
        );
    };
    // 選択肢のボタンを押す（priv8-flow-choices）。答えの返信が投稿されるので、続けて新しい分を読む
    const choose = async (message: FlowMessage, index: number) => {
        const res = await fetch(`/flow/${group.id}/choices/${message.id}`, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ index }),
        });
        const data = (await res.json().catch(() => null)) as { answered?: boolean; gone?: boolean; choices?: FlowMessage['choices'] } | null;
        if (data?.choices) change(latest.current.map((m) => (m.id === message.id ? { ...m, choices: data.choices } : m)));
        if (!res.ok) {
            setError(data?.choices?.answer ? 'ほかの人が先に答えました' : '押せませんでした');
            return;
        }
        if (data?.gone) {
            router.visit('/flow');
            return;
        }
        // 新しい側を外していたら、続きを読んでも答えまで届かないので、いちばん下へ
        if (hasNewerRef.current) {
            await jumpToPresent();
            return;
        }
        stick.current = true;
        await loadNewer();
        // 管理人へのお願い（manager-ask）の答えなら、グループの名前・並び・予定が変わっている
        if (message.author?.isAi) {
            router.reload({ only: ['sections', 'current', 'members', 'me', 'snsLogo'] });
            void slots.reload();
            void refreshLook();
        }
    };
    const askDelete = (message: FlowMessage, now: boolean) => {
        if (now) void remove(message);
        else setDeleting(message);
    };

    // 既読は既存のトークと同じ仕組み（POST /groups/{id}/talk/read）。トークの画面・ナビの未読も消える
    useMarkRead(`${base}/read`, messages.at(-1)?.id, loaded && atBottom);
    // 下まで読んだら帯は消す（線は残す、Discord と同じ）
    useEffect(() => {
        if (loaded && atBottom && !hasNewer) {
            setBanner(false);
            setUnseen(0);
        }
    }, [loaded, atBottom, hasNewer]);
    const dividerId = dividerBeforeId(messages, readThroughBoundary(snapshot), hasOlder);
    const runs = groupRuns(messages, dividerId, marks);
    const slotLine = (mark: SlotMark) => {
        const closing = closingOf(closings, mark);
        return (
            <SlotLine key={mark.key} mark={mark} scroll={scroll} closing={closing} onReplay={closing ? () => void jumpTo(closing.first) : undefined}>
                {events &&
                    (mark.kind === 'start' ? (
                        // 会話の途中でうっかり外さないよう、続いている間は帯を開いた所だけで外す
                        <EventThingRows things={mark.occurrence.things ?? []} onRemove={new Date(mark.occurrence.endsAt).getTime() <= slots.now ? removeThing : undefined} />
                    ) : (
                        <EventEnding
                            occurrence={mark.occurrence}
                            group={group}
                            firstUrl={closing ? `${window.location.origin}/flow/${group.id}?m=${closing.first.id}` : null}
                            // 話のなかった回に、まとめは勧めない
                            canWriteUp={mark.occurrence.canWriteUp === true && (closing !== null || !scroll)}
                            onAdd={(href) => void addThing(mark.occurrence, href)}
                        />
                    ))}
            </SlotLine>
        );
    };

    const markLines = (list: FlowMark[]) =>
        stackMoments(list).map((item) =>
            Array.isArray(item) ? (
                <SlotPaper key={item[0]!.key} inside={onPaper(item[0]!.at)}>
                    <KitMomentLines moments={item} />
                </SlotPaper>
            ) : (
                slotLine(item)
            ),
        );

    return (
        <section
            className="relative flex min-w-0 flex-1 flex-col"
            // パソコンから画像のファイルをドラッグして添える（Discord と同じく画面のどこに落としてもよい）
            onDragOver={(e) => {
                if (!group.canPost || !carriesFiles(e.dataTransfer)) return;
                e.preventDefault();
                setDragging(true);
            }}
            onDragLeave={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setDragging(false);
            }}
            onDrop={(e) => {
                if (!carriesFiles(e.dataTransfer)) return;
                e.preventDefault();
                setDragging(false);
                void attach(droppedFiles(e.dataTransfer));
            }}
        >
            {dragging && (
                <div className="pointer-events-none absolute inset-0 z-20 flex items-center justify-center bg-dc-rail/80" aria-hidden>
                    <p className="rounded-xl bg-dc-blurple px-6 py-4 text-lg text-dc-bright">#{group.name} に添える</p>
                </div>
            )}
            <header className="flex h-12 shrink-0 items-center gap-2 border-b border-dc-edge px-4 shadow-sm">
                {/* 左上は SNS のマーク、右上はメニュー（チャンネル一覧。SNS と同じ並び） */}
                <Priv8SnsHome className="md:hidden" />
                <ChannelIcon emoji={group.emoji} picture={group.picture} className="size-6" />
                <h1 className="min-w-0 shrink truncate font-semibold whitespace-nowrap text-dc-bright md:shrink-0">{group.name}</h1>
                {group.description && (
                    <>
                        {/* スマホでは幅が足りないので、チャンネルの説明は出さない */}
                        <span className="mx-2 hidden h-6 w-px bg-dc-line md:block" aria-hidden />
                        <span className="hidden truncate text-sm text-dc-muted md:block">{group.description}</span>
                    </>
                )}
                {group.private ? (
                    <PrivateAiButton initial={group.private.ais} />
                ) : (
                    <button
                        type="button"
                        onClick={(e) => {
                            const r = e.currentTarget.getBoundingClientRect();
                            onNotifyMenu(r.right, r.bottom + 6);
                        }}
                        aria-label={muted ? '通知の設定（ミュート中）' : '通知の設定（すべてのメッセージ）'}
                        title="通知の設定"
                        className={`ml-auto shrink-0 hover:text-dc-bright ${muted ? 'text-dc-bright' : 'text-dc-muted'}`}
                    >
                        {muted ? <BellOff className="size-5" aria-hidden /> : <Bell className="size-5" aria-hidden />}
                    </button>
                )}
                <SearchBox onSearch={onSearch} />
                <button type="button" onClick={onOpenChannels} aria-label="チャンネル一覧" className="shrink-0 text-dc-muted hover:text-dc-bright md:hidden">
                    <Menu className="size-6" aria-hidden />
                </button>
            </header>
            {searchTrail}
            {ann.state && ann.state.unread.length > 0 ? (
                <AnnouncementBand items={ann.state.unread} onRead={(id) => void ann.read(id)} />
            ) : slots.state && (
                <SlotBandBar band={band} offset={slots.offset} canManage={slots.state.canManage} onManage={() => setSlotManager((v) => !v)} onShift={(what, o) => void slots.post(`/${o.slotId}/${what}`, { scheduled: o.scheduledAt ?? o.startsAt })} lastLook={bandLook} open={eventsOpen} onOpen={events ? () => setEventsOpen((v) => !v) : undefined} extra={
                        bandShift ? (
                            <ShiftChip item={bandShift} current={band?.kind === 'current'} onOpen={() => setShiftPanel((v) => !v)} />
                        ) : shifts.state ? (
                            <button type="button" onClick={() => setShiftPanel((v) => !v)} className={`shrink-0 rounded px-2 py-0.5 text-xs ${shortCount > 0 ? 'bg-dc-red text-dc-bright' : 'text-dc-muted hover:text-dc-bright'}`}>
                                {shifts.state.words.shift}
                                {shortCount > 0 && ` 足りない ${shortCount}`}
                            </button>
                        ) : null
                    }
                />
            )}
            {events && eventsOpen && slots.state && !(ann.state && ann.state.unread.length > 0) && (
                <EventPanel state={slots.state} now={slots.now} group={group} onAdd={(o, href) => void addThing(o, href)} onRemove={removeThing} />
            )}
            {eventError && (
                <button type="button" onClick={() => setEventError(null)} className="shrink-0 bg-dc-side px-4 py-2 text-left text-sm text-dc-red">
                    {eventError}
                </button>
            )}
            {slotManager && slots.state && <SlotManager state={slots.state} now={slots.now} post={slots.post} upload={slots.upload} rotas={shifts.state?.rotas} shiftWord={shifts.state?.words.shift} onClose={() => setSlotManager(false)} />}
            {shiftPanel && shifts.state && (
                <ShiftPanel groupId={group.id} state={shifts.state} error={shifts.error} post={shifts.post} draft={shifts.draft} onDraft={(text) => { setDraft(text); setShiftPanel(false); }} onClose={() => setShiftPanel(false)} />
            )}
            {banner && snapshot && (
                <div className="relative z-1 mx-4 -mb-6 flex h-6 shrink-0 items-center rounded-b-lg bg-dc-blurple px-3 text-sm text-dc-bright shadow">
                    <button type="button" onClick={jumpToUnread} className="min-w-0 flex-1 truncate text-left hover:underline">
                        {snapshot.count > 99 ? '99+' : snapshot.count} 件の新しいメッセージ（{dayLabel(snapshot.readThrough.at)} {timeLabel(snapshot.readThrough.at)} 以降）
                    </button>
                    <button type="button" onClick={() => void markAllRead()} className="shrink-0 underline-offset-2 hover:underline">
                        既読にする
                    </button>
                </div>
            )}

            <div
                ref={scroller}
                onScroll={(e) => {
                    const el = e.currentTarget;
                    const nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
                    stick.current = nearBottom && !hasNewerRef.current;
                    setAtBottom(nearBottom);
                    if (el.scrollHeight - el.scrollTop - el.clientHeight < 400 && hasNewerRef.current) void loadNewer();
                    // 上の端に近づいたら前を読む（ボタンを押さなくても続けて出る）
                    if (el.scrollTop < 300 && hasOlderRef.current && scrollTo.current === null) void loadOlder();
                }}

                className="flex-1 overflow-y-auto pb-4"
                aria-live="polite"
            >
                {loaded && !hasOlder && (
                    <div className="px-4 pb-4 pt-12">
                        <span className="flex size-17 items-center justify-center rounded-full bg-dc-circle">
                            {group.picture ? <img src={group.picture} alt="" className="size-17 rounded-full object-cover" /> : group.emoji ? <span className="text-4xl leading-none" aria-hidden>{group.emoji}</span> : <Hash className="size-10 text-dc-bright" aria-hidden />}
                        </span>
                        <p className="mt-2 text-3xl font-bold text-dc-bright">{group.picture ? '' : (group.emoji ?? '#')}{group.name} へようこそ！</p>
                        <p className="text-dc-soft">
                            {group.private ? '通知の控えが残り、メモも書けます。見えるのは自分と、自分が誘った AI だけです。' : inManagerRoom ? '書いたことが、そのまま管理人への頼みになります。変える前に、必ず見せてくれます。' : `ここは #${group.name} チャンネルのはじまりです。`}
                        </p>
                    </div>
                )}
                {hasOlder && (
                    <div className="flex justify-center py-3">
                        <button type="button" onClick={() => void loadOlder()} className="rounded bg-dc-side px-3 py-1 text-sm text-dc-link hover:underline">
                            前のメッセージを読み込む
                        </button>
                    </div>
                )}
                {runs.map((run) => (
                    <div key={run.first.id}>
                        {run.newDay && (
                            <SlotPaper inside={run.marks?.[0] ? scroll && insideBefore(occurrences, run.marks[0]) : onPaper(run.first.createdAt)}>
                            <div className="mx-4 mb-1 mt-6 flex items-center gap-2 text-xs font-semibold text-dc-muted" role="separator">
                                <span className="h-px flex-1 bg-dc-line" />
                                {dayLabel(run.first.createdAt)}
                                <span className="h-px flex-1 bg-dc-line" />
                            </div>
                            </SlotPaper>
                        )}
                        {run.marks && markLines(run.marks)}
                        <SlotPaper inside={onPaper(run.first.createdAt)}>
                        {run.unreadLine && (
                            // Discord と同じく、赤い線と右端の「新着」
                            <div ref={dividerRef} className="relative mx-4 mt-4 mb-0 flex h-0 scroll-mt-8 items-center border-t border-dc-red" role="separator" aria-label="ここから新着">
                                <span className="absolute -top-2 right-0 rounded-r rounded-l-sm bg-dc-red px-1 text-3xs leading-4 text-dc-bright">新着</span>
                            </div>
                        )}
                        {run.messages.map((m, i) =>
                            m.receipt ? (
                                // 通知の控え（flow-private-channel）。書き込みより控えめに出す（DM は中身も）
                                <article key={m.id} data-mid={m.id} {...pressProps(m)} className={`group relative flex gap-4 px-4 py-1 [-webkit-touch-callout:none] pointer-coarse:select-none transition-colors duration-1000 hover:bg-dc-row ${highlight === m.id ? 'bg-dc-blurple-soft' : ''}`}>
                                    <span className="flex w-10 shrink-0 justify-center pt-0.5 text-dc-muted">
                                        <Bell className="size-4" aria-label="通知の控え" />
                                    </span>
                                    <div className="min-w-0 flex-1 text-sm">
                                        <Body message={m} react={react} onDelete={askDelete} me={me.id} onChoose={choose} />
                                    </div>
                                    <time className="shrink-0 pt-0.5 text-xs text-dc-muted" dateTime={m.createdAt}>
                                        {timeLabel(m.createdAt)}
                                    </time>
                                </article>
                            ) : i === 0 ? (
                                <article key={m.id} data-mid={m.id} {...pressProps(m)} className={`group relative mt-4 flex gap-4 px-4 py-0.5 [-webkit-touch-callout:none] pointer-coarse:select-none transition-colors duration-1000 hover:bg-dc-row ${highlight === m.id ? 'bg-dc-blurple-soft' : ''} ${ann.state?.messages[m.id] ? 'border-l-2 border-dc-red bg-dc-row pl-3.5' : ''}`}>
                                    {m.author ? (
                                        <Link href={`/m${m.author.id}`} className={`${m.inReplyTo ? 'mt-6' : 'mt-0.5'} block h-fit rounded-full`} aria-label={`${m.author.name} のプロフィール`}>
                                            <Avatar member={m.author} size="md" />
                                        </Link>
                                    ) : (
                                        <span className={`${m.inReplyTo ? 'mt-6' : 'mt-0.5'} block`}>
                                            <Avatar member={null} size="md" />
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        {ann.state?.messages[m.id] && <AnnouncementTag info={ann.state.messages[m.id]!} />}
                                        {m.inReplyTo && <ReplyQuote reference={m.inReplyTo} onJump={(t) => void jumpTo(t)} />}
                                        <p className="flex items-baseline gap-2">
                                            {m.author ? (
                                                <Link href={`/m${m.author.id}`} className="font-medium text-dc-bright hover:underline">
                                                    {m.author.name}
                                                </Link>
                                            ) : (
                                                <span className="font-medium text-dc-bright">退会したメンバー</span>
                                            )}
                                            {m.author?.isAi && <span className="rounded bg-dc-blurple px-1 text-xs font-semibold text-dc-bright">AI</span>}
                                            <time className="text-xs text-dc-muted" dateTime={m.createdAt}>
                                                {dayLabel(m.createdAt)} {timeLabel(m.createdAt)}
                                            </time>
                                        </p>
                                        <Body message={m} react={react} onDelete={askDelete} me={me.id} onChoose={choose} />
                                    </div>
                                </article>
                            ) : (
                                <article key={m.id} data-mid={m.id} {...pressProps(m)} className={`group relative flex gap-4 px-4 py-0.5 [-webkit-touch-callout:none] pointer-coarse:select-none transition-colors duration-1000 hover:bg-dc-row ${highlight === m.id ? 'bg-dc-blurple-soft' : ''} ${ann.state?.messages[m.id] ? 'border-l-2 border-dc-red bg-dc-row pl-3.5' : ''}`}>
                                    <time className="w-10 shrink-0 pt-1 text-right text-xs text-dc-muted opacity-0 group-hover:opacity-100" dateTime={m.createdAt}>
                                        {timeLabel(m.createdAt)}
                                    </time>
                                    <div className="min-w-0 flex-1">
                                        {ann.state?.messages[m.id] && <AnnouncementTag info={ann.state.messages[m.id]!} />}
                                        <Body message={m} react={react} onDelete={askDelete} me={me.id} onChoose={choose} />
                                    </div>
                                </article>
                            ),
                        )}
                        </SlotPaper>
                    </div>
                ))}
                {loaded && markLines(tailMarks)}
                {/* 続いている枠は、下の端を閉じずに紙を少し先まで見せる */}
                {loaded && !hasNewer && scroll && insideSlot(occurrences, slots.now) && (
                    <SlotPaper inside>
                        <div className="h-6" />
                    </SlotPaper>
                )}
                {inManagerRoom && loaded && !hasNewer && <Priv8ManagerThinking last={messages[messages.length - 1]} messages={messages} />}
                {hasNewer && (
                    <div className="flex justify-center py-3">
                        <button type="button" onClick={() => void loadNewer()} className="rounded bg-dc-side px-3 py-1 text-sm text-dc-link hover:underline">
                            新しいメッセージを読み込む
                        </button>
                    </div>
                )}
            </div>

            {/* プライベートチャンネルには新着の数を出さない */}
            {unseen > 0 && !atBottom && !group.private && (
                <div className="relative mb-0 h-0">
                    <button
                        type="button"
                        onClick={() => void jumpToPresent()}
                        className="absolute bottom-2 left-1/2 z-10 flex -translate-x-1/2 items-center gap-1.5 rounded-full bg-dc-blurple px-4 py-1.5 text-sm text-dc-bright shadow-lg hover:brightness-110"
                    >
                        {unseen > 99 ? '99+' : unseen} 件の新しいメッセージ
                        <ArrowDown className="size-4" aria-hidden />
                    </button>
                </div>
            )}
            {sheet && <MessageSheet message={sheet} react={react} onDelete={askDelete} onClose={() => setSheet(null)} />}
            {announceAsk && ann.state && (
                <AnnounceConfirm state={ann.state} onAnnounce={() => void send('announce')} onPlain={() => void send('plain')} onClose={() => setAnnounceAsk(false)} />
            )}
            {deleting && <DeleteConfirm message={deleting} onConfirm={() => void remove(deleting)} onClose={() => setDeleting(null)} />}
            <form
                ref={composer}
                className="shrink-0 px-4 pb-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    void send();
                }}
            >
                {error && <p className="pb-1 text-sm text-dc-red">{error}</p>}
                {inManagerRoom && draft === '' && attached.length === 0 && !replyTo && (
                    <Priv8ManagerExamples
                        plain={managerPlain}
                        onWelcome={canWelcome ? () => router.post('/flow/welcome') : undefined}
                        onPick={(text) => {
                            setDraft(text);
                            focusComposer();
                        }}
                    />
                )}
                {replyTo && (
                    <div className="flex items-center gap-2 rounded-t-lg bg-dc-side px-3 py-1.5 text-sm text-dc-muted">
                        <span className="min-w-0 flex-1 truncate">
                            <span className="text-dc-text">{authorName(replyTo)}</span> に返信中
                        </span>
                        <button type="button" onClick={() => setReplyTo(null)} aria-label="返信をやめる" title="返信をやめる（Esc）" className="shrink-0 text-dc-soft hover:text-dc-bright">
                            <X className="size-4" aria-hidden />
                        </button>
                    </div>
                )}
                {(attached.length > 0 || shrinking > 0) && (
                    <ul aria-label="添えるもの" className="mb-2 flex flex-wrap gap-2 rounded-lg bg-dc-input p-2">
                        {attached.map((a, i) => (
                            <li key={a.url || `${a.file.name}:${i}`} className="relative">
                                {a.picture ? (
                                    <img src={a.url} alt={a.file.name} className="size-24 rounded object-cover" />
                                ) : (
                                    <span className="flex size-24 flex-col items-center justify-center gap-1 rounded bg-dc-side p-2 text-center text-xs text-dc-soft">
                                        <Paperclip className="size-6 text-dc-muted" aria-hidden />
                                        <span className="line-clamp-2 break-all">{a.file.name}</span>
                                        <span className="text-dc-muted">{sizeLabel(a.file.size)}</span>
                                    </span>
                                )}
                                <button
                                    type="button"
                                    onClick={() => detach(i)}
                                    aria-label={`${a.file.name} を外す`}
                                    className="absolute -top-1.5 -right-1.5 flex size-6 items-center justify-center rounded-full bg-dc-rail text-dc-soft hover:text-dc-red"
                                >
                                    <X className="size-4" aria-hidden />
                                </button>
                            </li>
                        ))}
                        {shrinking > 0 && <li className="flex size-24 items-center justify-center rounded bg-dc-side text-xs text-dc-muted">用意しています…</li>}
                    </ul>
                )}
                <div className="flex items-end gap-2">
                    <button
                        type="button"
                        onClick={() => picker.current?.click()}
                        disabled={!group.canPost || attached.length >= MAX_POST_IMAGES}
                        aria-label="ファイルを添える"
                        title="画像・ファイルを添える（貼り付け・ドラッグでも）"
                        className="mb-2.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-dc-soft text-dc-input hover:bg-dc-bright disabled:opacity-40"
                    >
                        <Plus className="size-4" aria-hidden />
                    </button>
                    {/* アンケート・マップなどを貼る・その場で作る（kit-insert） */}
                    <KitInsertButton
                        group={group}
                        {...kitInsert}
                        disabled={!group.canPost}
                        className="mb-2.5 flex size-6 shrink-0 items-center justify-center rounded text-dc-soft hover:text-dc-bright disabled:opacity-40"
                    >
                        <Blocks className="size-5" aria-hidden />
                    </KitInsertButton>
                    <input
                        ref={picker}
                        type="file"
                        multiple
                        hidden
                        onChange={(e) => {
                            const files = Array.from(e.target.files ?? []);
                            e.target.value = '';
                            void attach(files);
                        }}
                    />
                    <div
                        // クリップボードの画像（スクリーンショット・コピーした画像）を添える。文字も一緒なら文字を貼る
                        onPaste={(e) => {
                            const files = pastedFiles(e.clipboardData);
                            if (files.length === 0) return;
                            e.preventDefault();
                            void attach(files);
                        }}
                        className="min-w-0 flex-1"
                        // 入力欄のあとで受ける: 候補の一覧が Enter を使ったとき（defaultPrevented）は送らない
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && !e.defaultPrevented) {
                                e.preventDefault();
                                void send();
                            }
                        }}
                    >
                        <MentionTextarea
                            aria-label="メッセージ"
                            placeholder={inManagerRoom ? '管理人に頼む' : group.private ? 'メモを書く' : group.canPost ? `#${group.name} へメッセージを送信` : 'このチャンネルには書き込めません'}
                            disabled={!group.canPost}
                            rows={1}
                            autoGrow
                            popup="above"
                            value={draft}
                            onChange={setDraft}
                            mentions={mentions}
                            onMentionsChange={setMentions}
                            candidatesUrl={`${base}/mention-candidates`}
                            // PC の幅でも本文と同じ 16px（flow-input-font-size）
                            variant="flow"
                            className="max-h-40 min-h-11 resize-none overflow-y-auto"
                        />
                    </div>
                    <button type="submit" disabled={sending || shrinking > 0 || (draft.trim() === '' && attached.length === 0)} aria-label="送信" className="mb-3 text-dc-soft hover:text-dc-bright disabled:opacity-40">
                        <SendHorizontal className="size-5" aria-hidden />
                    </button>
                </div>
            </form>
        </section>
    );
}

type MentionRange = { memberId?: number; offset: number; length: number };

/** 字の部分（@メンション・URL・#グループ）。offset は文字（コードポイント）で数える */
function PlainText({ text, mentions }: { text: string; mentions: MentionRange[] }) {
    return (
        <>
            {splitMentions(text, mentions).map((part, i) =>
                part.mention ? (
                    // @メンバーはその人のページへ（priv8-mentions-everywhere）
                    part.memberId !== undefined ? (
                        <Link key={i} href={`/m${part.memberId}`} className="rounded bg-dc-blurple-soft px-0.5 text-dc-bright hover:underline">
                            {part.text}
                        </Link>
                    ) : (
                        <span key={i} className="rounded bg-dc-blurple-soft px-0.5 text-dc-bright">
                            {part.text}
                        </span>
                    )
                ) : (
                    <UserText key={i} text={part.text} />
                ),
            )}
        </>
    );
}

/** Discord と同じく、押すまで中身を隠す（||スポイラー||） */
function Spoiler({ children }: { children: ReactNode }) {
    const [open, setOpen] = useState(false);
    if (open) return <span className="rounded bg-dc-hover px-0.5">{children}</span>;
    return (
        <span
            role="button"
            tabIndex={0}
            aria-label="スポイラー（押すと見える）"
            onClick={(e) => {
                e.preventDefault();
                e.stopPropagation();
                setOpen(true);
            }}
            onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    setOpen(true);
                }
            }}
            className="cursor-pointer rounded bg-dc-rail px-0.5 text-transparent select-none hover:bg-dc-foot [&_*]:pointer-events-none [&_*]:invisible"
        >
            {children}
        </span>
    );
}

/** 本文を Discord の書式で描く（priv8-flow-format。保存は字のまま、上流のトークの画面では字のまま） */
function FlowText({ body, mentions }: { body: string; mentions: MentionRange[] }) {
    if (!hasFlowFormat(body)) return <PlainText text={body} mentions={mentions} />;
    const chars = [...body];
    const blocks = parseFlowFormat(body, mentions);
    const inline = (nodes: FlowInline[]): ReactNode =>
        nodes.map((n, i) => {
            switch (n.t) {
                case 'text':
                    return (
                        <PlainText
                            key={i}
                            text={chars.slice(n.from, n.to).join('')}
                            mentions={mentions.filter((m) => m.offset >= n.from && m.offset + m.length <= n.to).map((m) => ({ ...m, offset: m.offset - n.from }))}
                        />
                    );
                case 'code':
                    return (
                        <code key={i} className="rounded bg-dc-rail px-1 py-0.5 font-mono text-sm">
                            {n.text}
                        </code>
                    );
                case 'bold':
                    return (
                        <strong key={i}>
                            {inline(n.children)}
                        </strong>
                    );
                case 'italic':
                    return (
                        <em key={i} className="italic">
                            {inline(n.children)}
                        </em>
                    );
                case 'strike':
                    return (
                        <s key={i} className="line-through">
                            {inline(n.children)}
                        </s>
                    );
                case 'spoiler':
                    return <Spoiler key={i}>{inline(n.children)}</Spoiler>;
            }
        });
    return (
        <>
            {blocks.map((b, i) =>
                b.t === 'codeblock' ? (
                    <pre key={i} className="my-1 max-w-3xl overflow-x-auto rounded border border-dc-edge bg-dc-rail p-2 font-mono text-sm whitespace-pre">
                        {b.text}
                    </pre>
                ) : b.t === 'quote' ? (
                    <div key={i} className="my-0.5 border-l-4 border-dc-faint pl-3">
                        {inline(b.children)}
                    </div>
                ) : (
                    <div key={i}>{inline(b.children)}</div>
                ),
            )}
        </>
    );
}

interface React {
    vocabulary: string[];
    toggle: (message: FlowMessage, emoji: string) => Promise<void>;
    reply: (message: FlowMessage) => void;
}

/** 返信の引用（本文の上に、元の人と一行の引用。押すと元のメッセージへ飛ぶ。Discord と同じ形） */
function ReplyQuote({ reference, onJump }: { reference: FlowReplyRef; onJump: (target: { id: number; cursor: string }) => void }) {
    if (reference.deleted) {
        return (
            <p className="mb-0.5 flex items-center gap-1 text-sm text-dc-muted">
                <span aria-hidden className="-ml-9 mr-1 h-2.5 w-7 shrink-0 self-end rounded-tl-md border-t-2 border-l-2 border-dc-faint" />
                <span className="italic">元のメッセージは削除されました</span>
            </p>
        );
    }
    return (
        <button type="button" onClick={() => onJump({ id: reference.id, cursor: reference.cursor })} className="mb-0.5 flex w-full min-w-0 items-center gap-1.5 text-left text-sm text-dc-muted hover:text-dc-text">
            <span className="sr-only">返信先のメッセージへ移動: </span>
            <span aria-hidden className="-ml-9 mr-1 h-2.5 w-7 shrink-0 self-end rounded-tl-md border-t-2 border-l-2 border-dc-faint" />
            <Avatar member={reference.author} size="xs" />
            <span className="shrink-0 text-dc-soft">{reference.author?.name ?? (reference.excerpt.startsWith(RECEIPT_MARK) ? '通知の控え' : '退会したメンバー')}</span>
            {reference.thumbnailUrl !== null && <img src={reference.thumbnailUrl} alt="" className="size-4 shrink-0 rounded object-cover" />}
            <span className="min-w-0 truncate">{reference.excerpt || (reference.thumbnailUrl !== null ? '画像' : '')}</span>
        </button>
    );
}

function Body({ message, react, onDelete, me, onChoose }: { message: FlowMessage; react: React | null; onDelete: (message: FlowMessage, now: boolean) => void; me: number; onChoose: (message: FlowMessage, index: number) => Promise<void> }) {
    // 全部の絵文字から選ぶ一覧（priv8-flow-emoji-picker）。開いたボタンの位置
    const [pickerAt, setPickerAt] = useState<DOMRect | null>(null);
    const picking = pickerAt !== null;
    const openPicker = (e: ReactMouseEvent<HTMLElement>) => setPickerAt(e.currentTarget.getBoundingClientRect());
    return (
        // priv8: 本文の #グループ名 は、押すと Flow のそのチャンネルを開く（components/group-tag-text）
        <GroupTagPlace.Provider value="flow">
        <div className="whitespace-pre-wrap break-words leading-snug text-dc-text [&_a]:text-dc-link">
            {message.receipt ? (
                <>
                    <ReceiptText receipt={message.receipt} />
                    {message.receipt.text && (
                        <div>
                            <FlowText body={message.receipt.text} mentions={[]} />
                        </div>
                    )}
                </>
            ) : message.body ? <FlowText body={bodyWithoutChoices(message) ?? ''} mentions={message.mentions ?? []} /> : null}
            {message.choices && <FlowChoiceButtons message={message} me={me} onChoose={onChoose} />}
            {message.images.length > 0 && (
                // 押すと大きく開く（上流と同じ components/image-grid）
                <div className="mt-1 max-w-md whitespace-normal">
                    <ImageGrid images={message.images} variant="boxed" />
                </div>
            )}
            {(message.files ?? []).length > 0 && (
                <ul className="mt-1 flex flex-col gap-1 whitespace-normal">
                    {message.files!.map((file) => (
                        <li key={file.id}>
                            <a
                                href={file.url}
                                className="inline-flex max-w-full items-center gap-3 rounded-lg border border-dc-edge bg-dc-side px-3 py-2 text-sm no-underline hover:bg-dc-hover"
                            >
                                <Paperclip className="size-6 shrink-0 text-dc-muted" aria-hidden />
                                <span className="min-w-0">
                                    <span className="block truncate text-dc-link">{file.name}</span>
                                    <span className="block text-xs text-dc-muted">{file.sizeLabel}</span>
                                </span>
                            </a>
                        </li>
                    ))}
                </ul>
            )}
            {message.linkCard && (
                // 本文の最初の URL のカード（Discord の埋め込みと同じ場所）
                <div className="mt-1 max-w-md whitespace-normal">
                    <LinkCard card={message.linkCard} control={message.linkCardControl} />
                </div>
            )}
            {message.reactions.length > 0 && (
                <div className="mt-1 flex flex-wrap gap-1">
                    {message.reactions.map((r) => (
                        <button
                            key={r.emoji}
                            type="button"
                            disabled={!react}
                            onClick={() => void react?.toggle(message, r.emoji)}
                            aria-pressed={r.mine}
                            aria-label={`${r.emoji} ${r.count}`}
                            className={`rounded-lg border px-1.5 py-0.5 text-sm transition hover:border-dc-faint ${r.mine ? 'border-dc-blurple bg-dc-blurple-soft' : 'border-transparent bg-dc-side'}`}
                        >
                            {r.emoji} <span className="text-xs text-dc-soft">{r.count}</span>
                        </button>
                    ))}
                    {react && (
                        // Discord と同じく、並びの後ろからもほかの絵文字を足せる（priv8-flow-emoji-picker）
                        <button type="button" onClick={openPicker} aria-label="リアクションを足す" title="リアクションを足す" className="rounded-lg border border-transparent bg-dc-side px-1.5 py-0.5 text-dc-soft hover:border-dc-faint hover:text-dc-bright">
                            <SmilePlus className="size-4" aria-hidden />
                        </button>
                    )}
                </div>
            )}
            {(react || message.canDelete) && (
                // Discord と同じく、メッセージに乗ると右上に出る
                <div className={`absolute -top-4 right-4 ${picking ? 'flex' : 'hidden group-hover:flex group-focus-within:flex'} items-center gap-0.5 rounded-lg border border-dc-edge bg-dc-main p-0.5 shadow-lg`}>
                    {react?.vocabulary.slice(0, 3).map((emoji) => (
                        <button key={emoji} type="button" onClick={() => void react.toggle(message, emoji)} aria-label={`${emoji} を付ける`} className="rounded p-1 text-lg leading-none hover:bg-dc-hover">
                            {emoji}
                        </button>
                    ))}
                    {react && react.vocabulary.length > 0 && (
                        <button type="button" onClick={openPicker} aria-label="リアクションを選ぶ" title="リアクションを選ぶ" className="rounded p-1 text-dc-soft hover:bg-dc-hover hover:text-dc-bright">
                            <SmilePlus className="size-5" aria-hidden />
                        </button>
                    )}
                    {react && (
                        <button type="button" onClick={() => react.reply(message)} aria-label="返信" title="返信" className="rounded p-1 text-dc-soft hover:bg-dc-hover hover:text-dc-bright">
                            <Reply className="size-5" aria-hidden />
                        </button>
                    )}
                    {message.canDelete && (
                        // Discord と同じく、Shift を押しながらだと確かめずに消す
                        <button type="button" onClick={(e) => onDelete(message, e.shiftKey)} aria-label="削除" title="削除（Shift を押しながらで確認なし）" className="rounded p-1 text-dc-red hover:bg-dc-hover">
                            <Trash2 className="size-5" aria-hidden />
                        </button>
                    )}
                </div>
            )}
            {pickerAt && react && (
                <EmojiPicker
                    anchor={pickerAt}
                    vocabulary={react.vocabulary}
                    chosen={message.reactions.filter((r) => r.mine).map((r) => r.emoji)}
                    onPick={(emoji) => void react.toggle(message, emoji)}
                    onClose={() => setPickerAt(null)}
                />
            )}
        </div>
        </GroupTagPlace.Provider>
    );
}

/**
 * 長押しで下から出るメッセージのメニュー（スマホにはマウスを乗せて出るバーが無いので、polish-flow-touch）。
 */
function MessageSheet({ message, react, onDelete, onClose }: { message: FlowMessage; react: React | null; onDelete: (message: FlowMessage, now: boolean) => void; onClose: () => void }) {
    const [copied, setCopied] = useState<'body' | 'link' | null>(null);
    const { current } = usePage<FlowProps>().props;
    // 全部の絵文字から選ぶ一覧（priv8-flow-emoji-picker）。スマホでは下から出す
    const [picking, setPicking] = useState(false);
    if (picking && react) {
        return (
            <EmojiPicker
                anchor={null}
                vocabulary={react.vocabulary}
                chosen={message.reactions.filter((r) => r.mine).map((r) => r.emoji)}
                onPick={(emoji) => void react.toggle(message, emoji)}
                onClose={onClose}
            />
        );
    }
    const copy = async (what: 'body' | 'link') => {
        try {
            await navigator.clipboard.writeText(what === 'body' ? (message.body ?? '') : `${window.location.origin}/flow/${current?.id}?m=${message.id}`);
            setCopied(what);
            window.setTimeout(onClose, 600);
        } catch {
            onClose();
        }
    };
    return (
        <>
            <button type="button" aria-label="メニューを閉じる" onClick={onClose} className="fixed inset-0 z-30 bg-dc-rail/60" />
            <div role="dialog" aria-label="メッセージのメニュー" className="fixed inset-x-0 bottom-0 z-40 rounded-t-2xl bg-dc-side px-4 pt-3 pb-safe-6 shadow-2xl">
                <span className="mx-auto mb-3 block h-1 w-10 rounded-full bg-dc-line" aria-hidden />
                <p className="mb-3 line-clamp-2 text-sm text-dc-muted">
                    <span className="text-dc-text">{authorName(message)}</span>
                    {message.body ? `：${message.body}` : ''}
                </p>
                {react && react.vocabulary.length > 0 && (
                    <div className="mb-3 flex flex-wrap gap-2">
                        {react.vocabulary.map((emoji) => {
                            const mine = message.reactions.some((r) => r.emoji === emoji && r.mine);
                            return (
                                <button
                                    key={emoji}
                                    type="button"
                                    aria-pressed={mine}
                                    aria-label={mine ? `${emoji} を外す` : `${emoji} を付ける`}
                                    onClick={() => {
                                        onClose();
                                        void react.toggle(message, emoji);
                                    }}
                                    className={`flex size-12 items-center justify-center rounded-full text-2xl ${mine ? 'bg-dc-blurple-soft' : 'bg-dc-main'}`}
                                >
                                    {emoji}
                                </button>
                            );
                        })}
                        <button type="button" onClick={() => setPicking(true)} aria-label="ほかの絵文字を選ぶ" className="flex size-12 items-center justify-center rounded-full bg-dc-main text-dc-soft">
                            <SmilePlus className="size-6" aria-hidden />
                        </button>
                    </div>
                )}
                {react && (
                    <button type="button" onClick={() => react.reply(message)} className="mb-2 flex min-h-12 w-full items-center gap-3 rounded-lg bg-dc-main px-4 text-left text-dc-text">
                        <Reply className="size-5 text-dc-muted" aria-hidden />
                        返信
                    </button>
                )}
                {message.canDelete && (
                    <button
                        type="button"
                        onClick={() => {
                            onClose();
                            onDelete(message, false);
                        }}
                        className="mb-2 flex min-h-12 w-full items-center gap-3 rounded-lg bg-dc-main px-4 text-left text-dc-red"
                    >
                        <Trash2 className="size-5" aria-hidden />
                        メッセージを削除
                    </button>
                )}
                {message.body && (
                    <button type="button" onClick={() => void copy('body')} className="flex min-h-12 w-full items-center gap-3 rounded-lg bg-dc-main px-4 text-left text-dc-text">
                        <Copy className="size-5 text-dc-muted" aria-hidden />
                        {copied === 'body' ? 'コピーしました' : '本文をコピー'}
                    </button>
                )}
                {/* 管理人室（manager-room）で「この書き込みを消して」と頼むときに貼れる */}
                <button type="button" onClick={() => void copy('link')} className="mt-2 flex min-h-12 w-full items-center gap-3 rounded-lg bg-dc-main px-4 text-left text-dc-text">
                    <Link2 className="size-5 text-dc-muted" aria-hidden />
                    {copied === 'link' ? 'コピーしました' : 'リンクをコピー'}
                </button>
            </div>
        </>
    );
}

/** 削除の確かめ（Discord の「メッセージを削除」）。Enter で消す、Esc でやめる */
function DeleteConfirm({ message, onConfirm, onClose }: { message: FlowMessage; onConfirm: () => void; onClose: () => void }) {
    const ok = useRef<HTMLButtonElement>(null);
    useEffect(() => {
        ok.current?.focus();
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <>
            <button type="button" aria-label="削除をやめる" onClick={onClose} className="fixed inset-0 z-40 bg-dc-rail/70" />
            <div role="dialog" aria-modal="true" aria-label="メッセージを削除" className="fixed top-1/2 left-1/2 z-50 w-[min(28rem,92vw)] -translate-x-1/2 -translate-y-1/2 rounded-lg bg-dc-main shadow-2xl">
                <div className="p-4">
                    <p className="text-lg text-dc-bright">メッセージを削除</p>
                    <p className="mt-1 text-sm text-dc-soft">このメッセージを削除しますか？元には戻せません。</p>
                    <div className="mt-3 max-h-40 overflow-hidden rounded border border-dc-edge bg-dc-side p-3 text-sm">
                        <p className="text-dc-bright">{authorName(message)}</p>
                        <p className="line-clamp-4 whitespace-pre-wrap text-dc-text">{message.body || (message.images.length > 0 || (message.files ?? []).length > 0 ? '（添付）' : '')}</p>
                    </div>
                    <p className="mt-2 text-xs text-dc-muted">ヒント: Shift を押しながら削除を押すと、これを出さずに消せます</p>
                </div>
                <div className="flex justify-end gap-2 rounded-b-lg bg-dc-side p-3">
                    <button type="button" onClick={onClose} className="rounded px-4 py-2 text-sm text-dc-text hover:underline">
                        キャンセル
                    </button>
                    <button ref={ok} type="button" onClick={onConfirm} className="rounded bg-dc-red px-4 py-2 text-sm text-dc-bright hover:brightness-110">
                        削除
                    </button>
                </div>
            </div>
        </>
    );
}

/** 上の帯の右の検索欄（Discord と同じ場所）。Enter で右の列に結果を出す */
function SearchBox({ onSearch }: { onSearch: (query: string) => void }) {
    const [value, setValue] = useState('');
    return (
        <form
            role="search"
            className="flex h-7 w-36 min-w-0 shrink items-center gap-1 md:shrink-0 rounded bg-dc-rail px-2 text-sm transition-all focus-within:w-60"
            onSubmit={(e) => {
                e.preventDefault();
                if (value.trim() !== '') onSearch(value.trim());
            }}
        >
            <input
                type="search"
                value={value}
                onChange={(e) => setValue(e.target.value)}
                placeholder="検索"
                aria-label="メッセージを検索（from:名前 after:2026-12-01 before:2026-12-31 も使える）"
                title="from:名前・after:日付・before:日付 でも絞れます"
                className="min-w-0 flex-1 bg-transparent text-dc-text outline-none placeholder:text-dc-muted [&::-webkit-search-cancel-button]:hidden"
            />
            <Search className="size-4 shrink-0 text-dc-muted" aria-hidden />
        </form>
    );
}

interface SearchHit {
    id: number;
    groupId: number;
    groupName: string;
    /** priv8: グループのアイコンの絵文字 */
    groupEmoji?: string | null;
    cursor: string;
    body: string;
    createdAt: string;
    author: MemberRef | null;
}

/** 検索の結果を開いている間、上に出す帯。結果の一覧（狭い画面）と、探す前に見ていた所へ戻れる */
function SearchTrail({ onList, onBack, onClose }: { onList: () => void; onBack: () => void; onClose: () => void }) {
    return (
        <div className="flex h-10 shrink-0 items-center gap-4 border-b border-dc-edge bg-dc-side px-4 text-sm">
            <button type="button" onClick={onList} className="flex h-full items-center gap-1.5 text-dc-link hover:underline xl:hidden">
                <Search className="size-4" aria-hidden />
                検索の結果
            </button>
            <button type="button" onClick={onBack} className="flex h-full items-center gap-1.5 text-dc-link hover:underline">
                <Undo2 className="size-4" aria-hidden />
                元の場所に戻る
            </button>
            <button type="button" onClick={onClose} aria-label="検索を終える" className="ml-auto flex h-full items-center text-dc-muted hover:text-dc-bright">
                <X className="size-5" aria-hidden />
            </button>
        </div>
    );
}

interface SearchPage {
    results: SearchHit[];
    hasMore: boolean;
    /** 続きを読む位置（FlowSearch の next） */
    next: string | null;
}

/** 検索の結果（GET /flow/search）。押すとそのメッセージのまわりを開く */
function SearchPanel({
    query,
    here,
    channel,
    aside,
    onHere,
    onOpen,
    onClose,
}: {
    query: string;
    here: boolean;
    channel: NonNullable<FlowProps['current']>;
    /** 結果を開いている。狭い画面では、読み込んだ続きと位置を残したまま隠す */
    aside: boolean;
    onHere: (here: boolean) => void;
    onOpen: (hit: SearchHit) => void;
    onClose: () => void;
}) {
    const [result, setResult] = useState<SearchPage | null>(null);
    const [more, setMore] = useState<'idle' | 'loading' | 'failed'>('idle');
    const [failed, setFailed] = useState(false);
    // すべてのチャンネルを探しているときは、結果を開いてチャンネルが変わっても探し直さない
    const only = here ? channel.id : null;
    const load = useCallback(async (before: string | null, signal?: AbortSignal) => {
        const params = new URLSearchParams({ q: query });
        if (only !== null) params.set('group', String(only));
        if (before !== null) params.set('before', before);
        const res = await fetch(`/flow/search?${params.toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
        if (!res.ok) throw new Error(String(res.status));
        return (await res.json()) as SearchPage;
    }, [query, only]);
    // 探し直したら、待っていた続きは足さない
    const searching = useRef<AbortController | null>(null);
    useEffect(() => {
        const abort = new AbortController();
        searching.current = abort;
        setResult(null);
        setFailed(false);
        setMore('idle');
        load(null, abort.signal)
            .then((page) => !abort.signal.aborted && setResult(page))
            .catch(() => !abort.signal.aborted && setFailed(true));
        return () => abort.abort();
    }, [load]);
    const loadMore = async () => {
        const signal = searching.current?.signal;
        if (!result?.next || more === 'loading') return;
        setMore('loading');
        try {
            const page = await load(result.next, signal);
            if (signal?.aborted) return;
            setResult({ ...page, results: [...result.results, ...page.results] });
            setMore('idle');
        } catch {
            if (!signal?.aborted) setMore('failed');
        }
    };

    const words = searchWords(query);
    const scope = (value: boolean, label: string) => (
        <button
            type="button"
            onClick={() => onHere(value)}
            aria-pressed={here === value}
            className={`rounded px-2 py-0.5 ${here === value ? 'bg-dc-active text-dc-bright' : 'text-dc-muted hover:text-dc-text'}`}
        >
            {label}
        </button>
    );

    return (
        <aside aria-label="検索の結果" className={`fixed inset-0 z-30 flex flex-col bg-dc-side md:left-auto md:w-[420px] xl:visible xl:static xl:z-auto xl:shrink-0 ${aside ? 'invisible' : ''}`}>
            <header className="flex h-12 shrink-0 items-center gap-2 border-b border-dc-edge px-4 shadow-sm">
                <span className="min-w-0 flex-1 truncate text-sm text-dc-bright">
                    {result === null ? (failed ? '探せませんでした' : '探しています…') : `${result.results.length}${result.hasMore ? '+' : ''} 件`}
                    <span className="ml-2 font-normal text-dc-muted">「{query}」</span>
                </span>
                <button type="button" onClick={onClose} aria-label="検索を閉じる" className="text-dc-muted hover:text-dc-bright">
                    <X className="size-5" aria-hidden />
                </button>
            </header>
            <div className="flex shrink-0 gap-1 px-4 py-2 text-xs">
                {scope(false, 'すべてのチャンネル')}
                {scope(true, `#${channel.name}`)}
            </div>
            <div className="flex-1 space-y-2 overflow-y-auto px-3 pb-4">
                {result !== null && result.results.length === 0 && <p className="px-1 py-6 text-center text-sm text-dc-muted">見つかりませんでした</p>}
                {result?.results.map((hit) => (
                    <button key={hit.id} type="button" onClick={() => onOpen(hit)} className="block w-full rounded-lg bg-dc-main p-3 text-left hover:bg-dc-hover">
                        <span className="mb-1 flex items-center gap-1 text-xs text-dc-muted">
                            {hit.groupEmoji ? <span aria-hidden>{hit.groupEmoji}</span> : <Hash className="size-3" aria-hidden />}
                            {hit.groupName}
                        </span>
                        <span className="flex gap-3">
                            <Avatar member={hit.author} size="sm" />
                            <span className="min-w-0 flex-1">
                                <span className="flex items-baseline gap-2">
                                    <span className="truncate text-sm text-dc-bright">{hit.author?.name ?? (hit.body?.startsWith(RECEIPT_MARK) ? '通知の控え' : '退会したメンバー')}</span>
                                    <time className="shrink-0 text-xs text-dc-muted" dateTime={hit.createdAt}>
                                        {dayLabel(hit.createdAt)} {timeLabel(hit.createdAt)}
                                    </time>
                                </span>
                                <span className="line-clamp-4 text-sm break-words whitespace-pre-wrap text-dc-text">
                                    {highlightParts(hit.body, words).map((part, i) =>
                                        part.hit ? (
                                            <mark key={i} className="rounded-sm bg-dc-blurple-soft px-0.5 text-dc-bright">
                                                {part.text}
                                            </mark>
                                        ) : (
                                            <span key={i}>{part.text}</span>
                                        ),
                                    )}
                                </span>
                            </span>
                        </span>
                    </button>
                ))}
                {result?.hasMore && (
                    <button type="button" onClick={() => void loadMore()} disabled={more === 'loading'} className="block w-full rounded-lg py-3 text-center text-sm text-dc-link hover:underline disabled:text-dc-muted disabled:no-underline">
                        {more === 'loading' ? '探しています…' : more === 'failed' ? '探せませんでした。もう一度' : 'もっと前の結果を見る'}
                    </button>
                )}
            </div>
        </aside>
    );
}

/** priv8: チャンネル名の前の印。管理人に頼んで画像にしたグループは画像、アイコンの絵文字があればそれ、無ければ「#」（App\Features\Priv8GroupIcon） */
function ChannelIcon({ emoji, picture, className }: { emoji?: string | null; picture?: string | null; className: string }) {
    if (picture) return <img src={picture} alt="" className={`${className} shrink-0 rounded-sm object-cover`} />;
    if (emoji) {
        return (
            <span className={`${className} inline-flex shrink-0 items-center justify-center leading-none`} aria-hidden>
                {emoji}
            </span>
        );
    }
    return <Hash className={`${className} shrink-0 text-dc-icon`} aria-hidden />;
}
