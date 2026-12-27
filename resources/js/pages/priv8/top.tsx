import { Head, Link, usePage } from '@inertiajs/react';
import { AtSign, CalendarDays, ClipboardCheck, ClipboardList, Hash, Library, Link2, MapPinned, Megaphone, MessagesSquare, Pencil, Ticket } from 'lucide-react';
import { PageThings } from '@/components/priv8-page-things';
import { dummyLandscape } from '@/lib/priv8-basic-page';
import type { KitCard } from '@/lib/priv8-kit';
import { Priv8LookLandscape } from '@/components/priv8-look-landscape';
import { SiteNotice } from '@/pages/home/site-notice';
import { SITE_APPS } from '@/site/apps';
import type { PageProps, PersonTile } from '@/types';
import { Actions, Column, Faces, KeyVisual, Section, Tiles } from './basic-page';

/**
 * priv8: SNS のトップページ（/、App\Features\Priv8Pages\TopController）。基本3ページと同じ作りで SNS そのものを
 * 見せる: キービジュアル → グループ（すべて）→ メンバー（36人まで、4人・5人の段）→ アクション → SNSリンク集。
 */
interface LinkCategory {
    title: string;
    icon: string | null;
    links: { label: string; url: string }[];
}

interface TopProps extends PageProps {
    drawnPicture: boolean;
    site: { name: string; title: string | null };
    memberCount: number;
    /** 一覧に出しているグループの数（トップに選んだ数ではない） */
    groupCount: number;
    members: PersonTile[];
    friendIds: number[];
    groups: { id: number; name: string; imageUrl: string | null; href: string; memberCount: number }[];
    /** /flow と同じカテゴリーごとの並び。名前が空のものはカテゴリーの外 */
    groupSections: { name: string; ids: number[] }[];
    joinedGroupIds: number[];
    groupUnread: Record<string, number>;
    links: LinkCategory[];
    linksEditUrl: string | null;
    flowOn: boolean;
    stockOn: boolean;
    formsOn: boolean;
    circulars: number | null;
    mapsOn: boolean;
    ticketsOn?: boolean;
    /** priv8: SNS 全員のグループ（Everyone）のお知らせ */
    notices: Notices | null;
    /** 管理画面の「お知らせ」 */
    siteNotice: { body: string; bodyHtml: string } | null;
    /** priv8: ジェネリックアプリの物（kit-fusion-pages）。設定がオフなら null */
    things?: { todo: KitCard[]; recent: KitCard[] } | null;
}

/** リンクの行き先で印を変える: メンバーは @、グループは # */
interface Notices {
    groupId: number;
    name: string;
    topics: { id: number; name: string; comments: number; at: string | null }[];
    events: { id: number; name: string; date: string }[];
}

/** 「12/18」の形の日付 */
function shortDate(iso: string): string {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '' : `${d.getMonth() + 1}/${d.getDate()}`;
}

/** priv8: Everyone のお知らせ（最近動いたトピックとこれからのイベント）。トップの一番上に出す（2026-12-18） */
function EveryoneNotices({ notices }: { notices: Notices }) {
    if (notices.topics.length === 0 && notices.events.length === 0) {
        return null;
    }
    return (
        <Section title={`${notices.name} のお知らせ`} more={{ href: `/groups/${notices.groupId}/topics`, label: 'すべて見る' }}>
            <ul className="divide-y">
                {notices.events.map((e) => (
                    <li key={`e${e.id}`}>
                        <Link href={`/events/${e.id}`} className="flex items-baseline gap-2 py-2 hover:underline">
                            <CalendarDays className="size-4 shrink-0 self-center text-muted-foreground" aria-label="イベント" />
                            <span className="shrink-0 text-xs text-muted-foreground tabular-nums">{shortDate(e.date)}</span>
                            <span className="min-w-0 flex-1 truncate">{e.name}</span>
                        </Link>
                    </li>
                ))}
                {notices.topics.map((t) => (
                    <li key={`t${t.id}`}>
                        <Link href={`/topics/${t.id}`} className="flex items-baseline gap-2 py-2 hover:underline">
                            <Megaphone className="size-4 shrink-0 self-center text-muted-foreground" aria-label="お知らせ" />
                            <span className="min-w-0 flex-1 truncate">{t.name}</span>
                            {t.comments > 0 && <span className="shrink-0 text-xs text-muted-foreground tabular-nums">{t.comments}</span>}
                            {t.at && <span className="shrink-0 text-xs text-muted-foreground tabular-nums">{shortDate(t.at)}</span>}
                        </Link>
                    </li>
                ))}
            </ul>
        </Section>
    );
}

function LinkIcon({ url }: { url: string }) {
    const Icon = /^\/m\d+$/.test(url) ? AtSign : /^\/g\d+$/.test(url) ? Hash : url.startsWith('/stock/') ? Library : Link2;
    return <Icon className="size-3.5 shrink-0 text-muted-foreground" aria-hidden />;
}

function SiteLinks({ categories, editUrl }: { categories: LinkCategory[]; editUrl: string | null }) {
    if (categories.length === 0 && editUrl === null) return null;
    return (
        <Section title="SNSリンク集" more={editUrl !== null ? { href: editUrl, label: '書き換える' } : undefined}>
            {categories.length === 0 ? (
                <p className="text-sm text-muted-foreground">まだ何もありません。「書き換える」から、見出しと「#グループ」「@メンバー」を書くとここに並びます。</p>
            ) : (
                <div className="flex flex-col gap-4">
                    {categories.map((category) => (
                        <div key={category.title}>
                            <h3 className="mb-2 flex items-center gap-1.5 text-xs text-muted-foreground">
                                {category.icon && <span aria-hidden>{category.icon}</span>}
                                {category.title}
                            </h3>
                            <ul className="flex flex-wrap gap-2">
                                {category.links.map((link) => (
                                    <li key={link.url + link.label}>
                                        <Link href={link.url} className="flex items-center gap-1.5 rounded-full border border-border px-3 py-1.5 text-sm transition hover:bg-accent">
                                            <LinkIcon url={link.url} />
                                            {link.label}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ))}
                </div>
            )}
        </Section>
    );
}

export default function Top() {
    const p = usePage<TopProps>().props;
    const joined = new Set(p.joinedGroupIds);
    const byId = new Map(p.groups.map((g) => [g.id, g]));

    return (
        <Column>
            <Head title={p.site.name} />
            <KeyVisual
                image={p.drawnPicture ? <Priv8LookLandscape /> : dummyLandscape(0)}
                title={p.site.name}
                bio={p.site.title}
                line={`メンバー ${p.memberCount}人 ・ グループ ${p.groupCount}`}
            />
            <SiteNotice notice={p.siteNotice} />
            {p.notices && <EveryoneNotices notices={p.notices} />}
            {p.things && p.things.todo.length > 0 && (
                <Section title="あなたを待っているもの">
                    <PageThings things={p.things.todo} />
                </Section>
            )}
            {p.groupSections.map((s, i) => {
                const tiles = s.ids.map((id) => byId.get(id)).filter((g) => g !== undefined);
                return (
                    tiles.length > 0 && (
                        <Section key={`${i}-${s.name}`} title={s.name || 'グループ'} more={i === 0 ? { href: '/groups', label: 'グループを探す' } : undefined}>
                            <Tiles
                                tiles={tiles}
                                badges={p.groupUnread}
                                notes={Object.fromEntries(tiles.map((g) => [g.id, joined.has(g.id) ? `参加中 ・ ${g.memberCount}人` : `メンバー ${g.memberCount}人`]))}
                            />
                        </Section>
                    )
                );
            })}
            {p.members.length > 0 && (
                <Section title="メンバー" more={{ href: '/member/search', label: `${p.memberCount}人を探す` }}>
                    <Faces people={p.members} ringed={p.friendIds} legend="あなたのフレンド" />
                </Section>
            )}
            {p.things && p.things.recent.length > 0 && (
                <Section title="最近動いたマップとページ">
                    <PageThings things={p.things.recent} />
                </Section>
            )}
            <Actions
                groups={[
                    {
                        items: [
                            p.flowOn && { icon: MessagesSquare, title: 'Flow', note: 'みんなで話す', href: '/flow', count: p.unread?.groupTalks ?? 0, tone: 'main' },
                            p.stockOn && { icon: Library, title: 'Stock', note: 'まとめたページ', href: '/stock' },
                            p.formsOn && { icon: ClipboardList, title: 'Form', note: 'アンケート', href: '/forms' },
                            p.mapsOn && { icon: MapPinned, title: 'Map', note: '会場の地図', href: '/map' },
                            p.circulars !== null && { icon: ClipboardCheck, title: '回覧板', note: '大事なお知らせ', href: '/circulars', count: p.circulars },
                            p.ticketsOn === true && { icon: Ticket, title: 'Tickets', note: 'イベントのチケット', href: '/tickets' },
                            ...SITE_APPS.map(({ icon, name, note, href }) => ({ icon, title: name, note, href })),
                        ],
                    },
                    ...(p.linksEditUrl !== null ? [{ label: '管理', items: [{ icon: Pencil, title: 'SNSリンク集', note: 'トップのリンクを書く', href: p.linksEditUrl, tone: 'admin' as const }] }] : []),
                ]}
            />
            <SiteLinks categories={p.links} editUrl={p.linksEditUrl} />
        </Column>
    );
}
