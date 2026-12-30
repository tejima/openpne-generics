import { Head, Link, router, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    MapPinned,
    Ticket,
    BellOff,
    BellRing,
    BookOpen,
    CalendarDays,
    DoorOpen,
    Hash,
    History,
    Library,
    ListTodo,
    Images,
    LogIn,
    Mail,
    MessagesSquare,
    Newspaper,
    PenLine,
    Pencil,
    Pin,
    Settings,
    ShieldCheck,
    Sparkles,
    UserCheck,
    UserPlus,
    Users,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { xsrfHeader } from '@/lib/csrf';
import { useConfirm } from '@/components/confirm-dialog';
import type { HomePhoto } from '@/components/sections/photo-grid';
import { UserText } from '@/components/user-text';
import { NameSigns } from '@/components/name-signs';
import { badgeLabel, dummyAvatar, dummyLandscape, staggerRows, shortHref } from '@/lib/priv8-basic-page';
import type { PageProps, PersonTile } from '@/types';
import { FormCard } from '@/components/priv8-form-link-card';
import { MapPlacesBody, mapPlacesMore, type MapPlaces } from '@/components/priv8-map-places';
import { PageThings } from '@/components/priv8-page-things';
import { TodoSection, type TodosAhead } from '@/pages/group/todo/section';
import type { FormCardData } from '@/lib/priv8-form-links';
import type { KitCard } from '@/lib/priv8-kit';

/**
 * priv8: 基本3ページを「立体化」の画面で出す（priv8-basic-pages-3d）。
 * 上流の member/show・group/show は、共有の `priv8Page`（App\Features\Priv8Pages\BasicPageExtras）が
 * あるとき、ここに切り替える。データは上流のページのものをそのまま使い、足りない分だけ priv8Page で足す。
 *
 * 上から キービジュアル（写真＋名前）→ 立体化（グループ・関わりのある人・写真）→ アクション。
 * フロー（時系列）はページに出さず、アクションの入口と、未読のバッジだけにする。画像の無いところは
 * 必ずダミー画像にする（lib/priv8-basic-page）。
 */

export interface MemberExtras {
    kind: 'member';
    isSelf: boolean;
    friendCount: number;
    groupCount: number;
    mutualFriendIds: number[];
    sharedGroupIds: number[];
    groupUnread: Record<string, number>;
    mapPlaces: MapPlaces | null;
    /** チケット（/tickets）の入口。自分のページで、チケットが有効なときだけ枚数（priv8-tickets） */
    ticketCount?: number | null;
    /** 作った物（kit-fusion-pages）。設定がオフなら null */
    things?: KitCard[] | null;
}

export interface GroupExtras {
    kind: 'group';
    adminIds: number[];
    subAdminIds: number[];
    friendIdsInGroup: number[];
    talkMuted: boolean;
    pendingCount: number;
    mapPlaces: MapPlaces | null;
    forms: { forms: FormCardData[]; total: number } | null;
    /** グループと同じ名前の Stock のページ（priv8-stock-group-pages）。無ければ url は編集を開く */
    stockPage: { title: string; url: string; exists: boolean } | null;
    /** グループの物（kit-fusion-pages）。設定がオフなら null。あるときは、アンケートもここにまとめる */
    things?: KitCard[] | null;
}

interface Tile {
    id: number;
    name: string;
    imageUrl: string | null;
    href: string;
}

// ── 部品 ──────────────────────────────────────────

/** priv8: プロフィールの名前のそばに出す、グループの絵文字のバッジ（App\Features\Priv8GroupFlags の as_badge） */
export interface GroupBadge {
    groupId: number;
    name: string;
    emoji: string;
    href: string;
}

export function KeyVisual({ image, title, bio, line, chips, badges }: { image: ReactNode; title: string; bio: string | null; line?: ReactNode; chips?: string[]; badges?: GroupBadge[] }) {
    return (
        <section className="overflow-hidden rounded-none bg-card shadow-sm sm:rounded-2xl">
            <div className="relative h-64 sm:h-80">
                {typeof image === 'string' ? <img src={image} alt="" className="absolute inset-0 size-full object-cover" /> : image}
            </div>
            {/* 写真に弧で食い込む白い面に名前 */}
            <div className="relative -mt-16 priv8-kv-arc bg-card px-5 pt-6 pb-5 text-center">
                <h1 className="text-2xl">
                    {title}
                    {badges?.map((b) => (
                        <Link key={b.groupId} href={b.href} title={b.name} aria-label={b.name} className="ml-1.5 inline-block align-middle text-xl leading-none hover:opacity-80">
                            {b.emoji}
                        </Link>
                    ))}
                </h1>
                {bio && (
                    <p className="mx-auto mt-2 max-w-prose text-sm leading-relaxed whitespace-pre-wrap text-foreground/80">
                        <UserText text={bio} />
                    </p>
                )}
                {line && <p className="mt-2 text-xs text-muted-foreground">{line}</p>}
                {chips && chips.length > 0 && (
                    <ul className="mt-3 flex flex-wrap justify-center gap-1.5">
                        {chips.map((chip) => (
                            <li key={chip} className="rounded-full bg-muted px-3 py-0.5 text-xs text-foreground/80">
                                {chip}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </section>
    );
}

export function Section({ title, more, children }: { title: string; more?: { href: string; label: string }; children: ReactNode }) {
    return (
        <section className="rounded-none bg-card px-4 pt-4 pb-5 shadow-sm sm:rounded-2xl sm:px-5">
            <div className="mb-3 flex items-center">
                <h2 className="text-sm">{title}</h2>
                {more && (
                    <Link href={more.href} className="ml-auto text-xs text-muted-foreground hover:text-foreground">
                        {more.label} ›
                    </Link>
                )}
            </div>
            {children}
        </section>
    );
}

function Badge({ count, className = '' }: { count: number; className?: string }) {
    if (count <= 0) return null;
    return <span className={`rounded-full bg-destructive px-1.5 text-2xs leading-4.5 text-destructive-foreground tabular-nums ${className}`}>{badgeLabel(count)}</span>;
}

/** 写真のタイル（グループ）。画像が無ければ風景のダミー */
export function Tiles({ tiles, badges, notes }: { tiles: Tile[]; badges?: Record<string, number>; notes?: Record<string, string> }) {
    return (
        <ul className="grid grid-cols-3 gap-2">
            {tiles.map((tile) => (
                <li key={tile.id}>
                    <Link href={shortHref(tile.href)} className="relative block aspect-video overflow-hidden rounded-lg">
                        <img src={tile.imageUrl ?? dummyLandscape(tile.id)} alt="" className="absolute inset-0 size-full object-cover" />
                        <span className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-scrim to-transparent px-2 pt-4 pb-1.5 text-xs text-scrim-foreground">
                            <span className="block truncate">{tile.name}</span>
                            {notes?.[tile.id] && <span className="block truncate text-3xs text-scrim-foreground/80">{notes[tile.id]}</span>}
                        </span>
                        <Badge count={badges?.[tile.id] ?? 0} className="absolute top-1.5 right-1.5" />
                    </Link>
                </li>
            ))}
        </ul>
    );
}

/** 顔の丸。4人・5人と段ごとに数を変える。自分のフレンドには輪、役割には小さな札 */
export function Faces({ people, ringed, tags, legend }: { people: PersonTile[]; ringed?: number[]; tags?: Record<string, string>; legend?: string }) {
    const ring = new Set(ringed ?? []);
    return (
        <>
            <div className="flex flex-col gap-3">
                {staggerRows(people).map((row, i) => (
                    <ul key={i} className="flex justify-center gap-3 sm:gap-5">
                        {row.map((person) => (
                            <li key={person.id} className="w-16 text-center">
                                <Link href={shortHref(person.href ?? `/m${person.id}`)} className="group block" title={person.name}>
                                    <span className="relative mx-auto block size-14 sm:size-16">
                                        <img
                                            src={person.imageUrl ?? dummyAvatar(person.id)}
                                            alt=""
                                            className={`size-full rounded-full object-cover ${ring.has(person.id) ? 'ring-2 ring-link ring-offset-2 ring-offset-card' : ''}`}
                                        />
                                        {tags?.[person.id] && (
                                            <span className="absolute -bottom-1 left-1/2 -translate-x-1/2 rounded bg-foreground px-1 text-3xs whitespace-nowrap text-background">{tags[person.id]}</span>
                                        )}
                                    </span>
                                    <span className="mt-1.5 flex justify-center gap-1.5 text-2xs text-muted-foreground group-hover:text-foreground">
                                        <span className="truncate">{person.name}</span>
                                        <NameSigns id={person.id} />
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                ))}
            </div>
            {legend && ring.size > 0 && (
                <p className="mt-3 flex items-center gap-1.5 text-2xs text-muted-foreground">
                    <span className="inline-block size-2.5 rounded-full ring-2 ring-link" aria-hidden />
                    {legend}
                </p>
            )}
        </>
    );
}

function Photos({ photos }: { photos: HomePhoto[] }) {
    if (photos.length === 0) return null;
    return (
        <Section title="写真">
            <ul className="grid grid-cols-3 gap-2">
                {photos.slice(0, 6).map((photo) => (
                    <li key={`${photo.source}-${photo.image.id}`}>
                        <Link href={photo.href} className="block aspect-square overflow-hidden rounded-lg bg-muted">
                            <img src={photo.image.thumbnailUrl} alt="" loading="lazy" className="size-full object-cover" />
                        </Link>
                    </li>
                ))}
            </ul>
        </Section>
    );
}

export interface Action {
    icon: LucideIcon;
    title: string;
    note: string;
    href?: string;
    onClick?: () => void;
    count?: number;
    tone?: 'main' | 'warn' | 'admin';
}

/** 「アクション」: 2列のタイル。最もよく使うもの1つを黒く、未読はバッジで */
export function Actions({ groups }: { groups: { label?: string; items: (Action | false | null | undefined)[] }[] }) {
    const box = (tone?: Action['tone']) =>
        `relative flex min-h-16 w-full items-center gap-3 rounded-xl border px-3.5 py-2.5 text-left transition ${
            tone === 'main' ? 'border-foreground bg-foreground text-background' : tone === 'admin' ? 'border-dashed border-border hover:bg-accent' : 'border-border bg-card hover:bg-accent'
        }`;
    const inner = (a: Action) => (
        <>
            <a.icon className="size-5 shrink-0" strokeWidth={1.75} aria-hidden />
            <span className="min-w-0">
                <span className={`block text-sm ${a.tone === 'warn' ? 'text-destructive' : ''}`}>{a.title}</span>
                <span className={`block truncate text-2xs ${a.tone === 'main' ? 'text-background/70' : 'text-muted-foreground'}`}>{a.note}</span>
            </span>
            <Badge count={a.count ?? 0} className="absolute top-2 right-2" />
        </>
    );
    return (
        <section className="rounded-none bg-card px-4 pt-4 pb-5 shadow-sm sm:rounded-2xl sm:px-5" aria-labelledby="priv8-actions">
            <h2 id="priv8-actions" className="mb-3 flex items-center gap-2 text-sm">
                <span className="flex size-5 items-center justify-center rounded-full bg-muted text-destructive">
                    <Sparkles className="size-3" aria-hidden />
                </span>
                アクション
            </h2>
            {groups.map((group, gi) => {
                const items = group.items.filter((a): a is Action => !!a);
                if (items.length === 0) return null;
                return (
                    <div key={gi} className={gi > 0 ? 'mt-3' : ''}>
                        {group.label && <p className="mb-1.5 px-0.5 text-2xs text-muted-foreground">{group.label}</p>}
                        <ul className="grid grid-cols-2 gap-2">
                            {items.map((a) => (
                                <li key={a.title}>
                                    {a.href ? (
                                        <Link href={a.href} className={box(a.tone)}>
                                            {inner(a)}
                                        </Link>
                                    ) : (
                                        <button type="button" onClick={a.onClick} className={box(a.tone)}>
                                            {inner(a)}
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                );
            })}
        </section>
    );
}

export const Column = ({ children }: { children: ReactNode }) => <div className="mx-auto flex max-w-2xl flex-col gap-2 sm:gap-3.5">{children}</div>;

// ── メンバー（マイページ・メンバーページ）────────────────────

interface MemberPageProps extends PageProps {
    profile: { id: number; name: string; avatarUrlLarge: string | null; bio: string | null; isSelf: boolean; friendStatus: 'friend' | 'sent' | 'received' | 'none' | null; age?: number | null };
    fields: { name: string; caption: string; value: string }[];
    groups: Tile[];
    friends: PersonTile[];
    recentPhotos: HomePhoto[];
    priv8Page: MemberExtras;
    priv8Badges?: GroupBadge[];
}

export function MemberBasicPage() {
    const { profile, fields, groups, friends, recentPhotos, priv8Page: x, priv8Badges, enabledFeatures, unread } = usePage<MemberPageProps>().props;
    const self = x.isSelf;
    const shared = new Set(x.sharedGroupIds);
    // 関心のタグの代わりに、短いプロフィール項目を小さな札で
    const chips = fields.filter((f) => [...f.value].length <= 12 && !f.value.includes('\n')).slice(0, 5).map((f) => f.value);
    const line = self
        ? [`フレンド ${x.friendCount}人`, `グループ ${x.groupCount}`].filter(Boolean).join(' ・ ')
        : [
              profile.friendStatus === 'friend' ? 'あなたとフレンド' : null,
              x.mutualFriendIds.length > 0 ? `共通のフレンド ${x.mutualFriendIds.length}人` : null,
              x.sharedGroupIds.length > 0 ? `同じグループ ${x.sharedGroupIds.length}` : null,
              `フレンド ${x.friendCount}人`,
          ]
              .filter(Boolean)
              .join(' ・ ');

    const actions: { label?: string; items: (Action | false | null)[] }[] = self
        ? [
              {
                  items: [
                      enabledFeatures.diary && { icon: PenLine, title: '日記を書く', note: 'いまのことを残す', href: '/diary/new', tone: 'main' },
                      enabledFeatures.groupTalk && { icon: MessagesSquare, title: 'Flow', note: 'グループで話す', href: '/flow', count: unread?.groupTalks ?? 0 },
                      enabledFeatures.directMessage && { icon: Mail, title: 'DM', note: '個別のメッセージ', href: '/messages', count: unread?.unreadMessages ?? 0 },
                      x.ticketCount !== undefined && x.ticketCount !== null && { icon: Ticket, title: 'チケット', note: x.ticketCount > 0 ? `持っているチケット ${x.ticketCount}` : 'イベントのチケット', href: x.ticketCount > 0 ? '/tickets/mine' : '/tickets' },
                      { icon: Newspaper, title: '新着', note: 'きのうのできごと', href: '/home/latest' },
                      enabledFeatures.diary && { icon: BookOpen, title: '日記', note: '自分の日記', href: `/diary/listMember/${profile.id}` },
                      enabledFeatures.friend && { icon: Users, title: 'フレンド', note: unread?.friendRequests ? '申請が届いています' : 'フレンドを見る', href: unread?.friendRequests ? '/friend/requests' : `/friend/list?id=${profile.id}`, count: unread?.friendRequests ?? 0 },
                      { icon: BellRing, title: '通知', note: 'お知らせを見る', href: '/notifications', count: unread?.notifications ?? 0 },
                  ],
              },
              {
                  label: '自分のこと',
                  items: [
                      { icon: Pencil, title: 'プロフ', note: 'プロフィールを編集', href: '/member/edit/profile' },
                      { icon: Images, title: '写真', note: 'プロフィール写真', href: '/member/avatar' },
                      { icon: Settings, title: '設定', note: 'メール・通知など', href: '/member/config' },
                  ],
              },
          ]
        : [
              {
                  items: [
                      // 1対1は DM だけ（2026-12-03）
                      enabledFeatures.directMessage && { icon: Mail, title: 'DM', note: '個別にメッセージ', href: `/messages/${profile.id}`, tone: 'main' },
                      enabledFeatures.friend && profile.friendStatus === 'none' && { icon: UserPlus, title: 'フレンド申請', note: 'フレンドになる', href: `/friend/link?id=${profile.id}` },
                      enabledFeatures.friend && profile.friendStatus === 'received' && { icon: UserCheck, title: 'フレンド申請', note: '申請が届いています', href: '/friend/requests', count: 1 },
                      enabledFeatures.friend && profile.friendStatus === 'sent' && { icon: UserCheck, title: 'フレンド申請', note: '返事を待っています', href: '/friend/requests' },
                      enabledFeatures.diary && { icon: BookOpen, title: '日記', note: '日記を読む', href: `/diary/listMember/${profile.id}` },
                      enabledFeatures.timeline && { icon: History, title: 'タイムライン', note: '投稿を見る', href: `/member/${profile.id}/timeline` },
                      enabledFeatures.friend && { icon: Users, title: 'フレンド', note: `${x.friendCount}人`, href: `/friend/list?id=${profile.id}` },
                      enabledFeatures.group && { icon: Users, title: 'グループ', note: `所属グループ ${x.groupCount}`, href: `/groups/mine?id=${profile.id}` },
                  ],
              },
          ];

    return (
        <Column>
            <Head title={self ? 'マイページ' : profile.name} />
            <KeyVisual image={profile.avatarUrlLarge ?? dummyLandscape(profile.id, 'member')} title={profile.name} bio={profile.bio} line={line} chips={chips} badges={priv8Badges} />
            {groups.length > 0 && (
                <Section title="所属しているグループ" more={{ href: `/groups/mine?id=${profile.id}`, label: 'すべて見る' }}>
                    <Tiles
                        tiles={groups}
                        badges={self ? x.groupUnread : undefined}
                        notes={self ? undefined : Object.fromEntries(groups.filter((g) => shared.has(g.id)).map((g) => [g.id, 'あなたも参加']))}
                    />
                </Section>
            )}
            {friends.length > 0 && (
                <Section title="関わりのある人たち" more={{ href: `/friend/list?id=${profile.id}`, label: 'すべて見る' }}>
                    <Faces people={friends} ringed={x.mutualFriendIds} legend="あなたのフレンドでもある人" />
                </Section>
            )}
            {x.things && x.things.length > 0 && (
                <Section title="作ったもの・書いたもの">
                    <PageThings things={x.things} />
                </Section>
            )}
            <Photos photos={recentPhotos} />
            {x.mapPlaces && (
                <Section title="マップの上の場所" more={mapPlacesMore(x.mapPlaces)}>
                    <MapPlacesBody data={x.mapPlaces} who={self ? 'あなた' : profile.name} image={profile.avatarUrlLarge ?? dummyLandscape(profile.id, 'member')} />
                </Section>
            )}
            {fields.length > 0 && (
                <Section title="プロフィール">
                    <dl className="divide-y divide-border text-sm">
                        {fields.map((field) => (
                            <div key={field.name} className="flex gap-4 py-2">
                                <dt className="w-28 shrink-0 text-muted-foreground">{field.caption}</dt>
                                <dd className="min-w-0 break-words whitespace-pre-wrap">
                                    <UserText text={field.value} />
                                </dd>
                            </div>
                        ))}
                    </dl>
                </Section>
            )}
            <Actions groups={actions} />
        </Column>
    );
}

// ── グループ ──────────────────────────────────────

interface GroupPageProps extends PageProps {
    group: { id: number; name: string; avatarUrlLarge: string | null; bio: string | null; memberCount: number; categoryName: string | null; registerPolicy: 'open' | 'approval' };
    viewerRole: string | null;
    isPending: boolean;
    isTransferNominee: boolean;
    canManage: boolean;
    /** priv8: SNS の管理者（グループの管理者でなくてもメンバー管理を開ける） */
    priv8SiteAdmin?: boolean;
    canJoin: boolean;
    canLeave: boolean;
    members: PersonTile[];
    categoryGroups: (Tile & { memberCount: number })[];
    recentTopics: unknown[] | null;
    recentEvents: unknown[] | null;
    todos: TodosAhead | null;
    canViewTalk: boolean;
    talkUnread: number;
    recentPhotos: HomePhoto[];
    priv8Page: GroupExtras;
}

export function GroupBasicPage() {
    const confirm = useConfirm();
    const p = usePage<GroupPageProps>().props;
    const { group, priv8Page: x } = p;
    const member = p.viewerRole !== null;
    const tags = Object.fromEntries<string>([...x.adminIds.map((id): [number, string] => [id, '管理者']), ...x.subAdminIds.map((id): [number, string] => [id, '副'])]);
    const line = [`メンバー ${group.memberCount}人`, x.friendIdsInGroup.length > 0 ? `あなたのフレンド ${x.friendIdsInGroup.length}人が参加` : null].filter(Boolean).join(' ・ ');
    const chips = [group.categoryName, group.registerPolicy === 'approval' ? '参加は承認制' : '参加は自由'].filter((c): c is string => !!c);

    const leave = async () => {
        if (await confirm({ title: 'このグループを退会しますか？', confirmLabel: '退会する', danger: true })) {
            router.post(`/groups/${group.id}/quit`);
        }
    };
    const mute = async () => {
        const res = await fetch(`/flow/${group.id}/notify`, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ level: x.talkMuted ? 'all' : 'mentions' }),
        });
        if (res.ok) {
            router.reload({ only: ['priv8Page'] });
        }
    };

    return (
        <Column>
            <Head title={group.name} />
            {p.isTransferNominee && (
                <section className="rounded-2xl bg-card p-4 text-sm shadow-sm">
                    <p>このグループの管理者から、管理を引き継いでほしいと頼まれています。</p>
                    <div className="mt-3 flex gap-2">
                        <button type="button" onClick={() => router.post(`/groups/${group.id}/members/transfer/accept`)} className="rounded-full bg-foreground px-4 py-1.5 text-background">
                            引き受ける
                        </button>
                        <button type="button" onClick={() => router.post(`/groups/${group.id}/members/transfer/reject`)} className="rounded-full border border-border px-4 py-1.5">
                            断る
                        </button>
                    </div>
                </section>
            )}
            <KeyVisual image={group.avatarUrlLarge ?? dummyLandscape(group.id)} title={group.name} bio={group.bio} line={line} chips={chips} />
            {p.categoryGroups.length > 0 && (
                <Section title="同じカテゴリーのグループ">
                    <Tiles tiles={p.categoryGroups} notes={Object.fromEntries(p.categoryGroups.map((g) => [g.id, `メンバー ${g.memberCount}人`]))} />
                </Section>
            )}
            {p.members.length > 0 && (
                <Section title="メンバー" more={{ href: `/groups/${group.id}/members`, label: `${group.memberCount}人すべて` }}>
                    <Faces people={p.members} ringed={x.friendIdsInGroup} tags={tags} legend="あなたのフレンド" />
                </Section>
            )}
            {x.things && x.things.length > 0 && (
                <Section title="このグループのもの" more={x.forms && x.forms.total > x.forms.forms.length ? { href: `/forms?group=${group.id}`, label: `アンケート ${x.forms.total}件` } : undefined}>
                    <PageThings things={x.things} groupId={group.id} />
                </Section>
            )}
            {/* 上流の ToDo。残っているものがあるときだけ出る。無いときは下のアクションから開く */}
            {p.todos !== null && <TodoSection groupId={group.id} {...p.todos} />}
            <Photos photos={p.recentPhotos} />
            {x.mapPlaces && (
                <Section title="マップの上の場所" more={mapPlacesMore(x.mapPlaces)}>
                    <MapPlacesBody data={x.mapPlaces} who="このグループ" image={group.avatarUrlLarge ?? dummyLandscape(group.id)} />
                </Section>
            )}
            {!x.things && x.forms && (
                // このグループのアンケート（form-sns-card）。メニューには出さず、あるときだけ並べる
                <Section title="このグループのアンケート" more={x.forms.total > x.forms.forms.length ? { href: `/forms?group=${group.id}`, label: `${x.forms.total}件すべて` } : undefined}>
                    <div className="flex flex-col gap-1">
                        {x.forms.forms.map((f) => (
                            <FormCard key={f.id} card={f} />
                        ))}
                    </div>
                </Section>
            )}
            <Actions
                groups={[
                    {
                        items: [
                            p.canViewTalk && { icon: Hash, title: 'Flow', note: 'みんなで話す', href: `/flow/${group.id}`, count: p.talkUnread, tone: 'main' },
                            // アンケート（Form）は SNS 全体にぶら下げるので、グループのメニューには出さない（2026-12-16）
                            p.priv8Maps === true && member && { icon: MapPinned, title: 'Map', note: '地図に置いて残す', href: `/map?group=${group.id}` },
                            x.stockPage && { icon: Library, title: 'Stock', note: x.stockPage.exists ? 'グループのページ' : 'グループのページを書く', href: x.stockPage.url },
                            p.recentTopics !== null && { icon: Pin, title: 'トピック', note: '話題ごとに話す', href: `/groups/${group.id}/topics` },
                            p.recentEvents !== null && { icon: CalendarDays, title: 'イベント', note: '予定を見る', href: `/groups/${group.id}/events` },
                            p.todos !== null && { icon: ListTodo, title: 'ToDo', note: '分担して片付ける', href: `/groups/${group.id}/todo` },
                            { icon: Users, title: 'メンバー', note: `一覧を見る ${group.memberCount}`, href: `/groups/${group.id}/members` },
                            p.canJoin && { icon: LogIn, title: group.registerPolicy === 'approval' ? '参加を申し込む' : '参加する', note: 'このグループに入る', onClick: () => router.post(`/groups/${group.id}/join`), tone: p.canViewTalk ? undefined : 'main' },
                        ],
                    },
                    ...(member || p.isPending
                        ? [
                              {
                                  label: p.isPending ? '参加の承認を待っています' : 'メンバーとして',
                                  items: [
                                      p.canViewTalk && member && { icon: x.talkMuted ? BellRing : BellOff, title: '通知', note: x.talkMuted ? 'ミュートを解く' : 'Flow をミュート', onClick: mute },
                                      p.canLeave && { icon: DoorOpen, title: '退会する', note: 'このグループを抜ける', onClick: () => void leave(), tone: 'warn' as const },
                                  ],
                              },
                          ]
                        : []),
                    ...(!p.canManage && p.priv8SiteAdmin
                        ? [
                              {
                                  label: 'SNS の管理',
                                  items: [{ icon: ShieldCheck, title: 'メンバー管理', note: 'メンバーを入れる・外す', href: `/groups/${group.id}/members/manage`, tone: 'admin' as const }],
                              },
                          ]
                        : []),
                    ...(p.canManage
                        ? [
                              {
                                  label: '管理',
                                  items: [
                                      { icon: Pencil, title: '編集', note: '名前・写真・紹介', href: `/groups/edit?id=${group.id}`, tone: 'admin' as const },
                                      { icon: ShieldCheck, title: 'メンバー管理', note: '役割・強制退会', href: `/groups/${group.id}/members/manage`, tone: 'admin' as const },
                                      p.viewerRole === 'admin' && { icon: UserCheck, title: '承認待ち', note: x.pendingCount > 0 ? `${x.pendingCount}人が待っています` : 'いまはいません', href: `/groups/${group.id}/members/pending`, count: x.pendingCount, tone: 'admin' as const },
                                  ],
                              },
                          ]
                        : []),
                ]}
            />
        </Column>
    );
}
