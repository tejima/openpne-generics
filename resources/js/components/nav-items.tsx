import { Link, usePage } from '@inertiajs/react';
import { BellOff, ExternalLink, ShieldCheck } from 'lucide-react';
import { CommunityImage } from '@/components/community-image';
import { CountPill } from '@/components/count-pill';
import { SiteLink } from '@/components/site-link';
import { TALK_ROOMS_HREF, visibleNavSections } from '@/lib/member-chrome';
import { withPriv8Apps, withPriv8Home } from '@/lib/priv8-apps-nav';
import { Priv8NavCategories } from '@/components/priv8-nav-categories';
import { customMenuSlot } from '@/lib/priv8-nav-menu';
import { withoutHiddenNav, withoutSiteHiddenNav } from '@/lib/priv8-nav-trim';
import { useFoldedRooms } from '@/components/priv8-folded-rooms';
import { ChevronDown } from 'lucide-react';
import { badgePhrase, unreadTalkPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { pressPrefetch } from '@/lib/press-prefetch';
import { cn } from '@/lib/utils';
import type { ModernGroupListId, PageProps, TalkNavRooms } from '@/types';

/**
 * Rendered from the member chrome registry, the same source the page frame reads for hub headers, so
 * nav labels and hub headings cannot drift. `rooms` is a parameter rather than a prop read here
 * because only the desktop sidebar wants it.
 */
export function NavItems({
    onNavigate,
    rooms,
    withAdminPanel = false,
}: {
    onNavigate?: () => void;
    rooms?: TalkNavRooms | null;
    withAdminPanel?: boolean;
}) {
    const t = useT();
    const { url, props } = usePage<PageProps>();
    const unread = props.unread;
    // priv8: no timeline entry (lib/priv8-nav-trim); our apps after the groups.
    const sections = withoutSiteHiddenNav(withPriv8Home(withPriv8Apps(withoutHiddenNav(visibleNavSections(props.enabledFeatures, props.modernHome, props.menu), props.priv8NavTrim === true), props.enabledFeatures.groupTalk === true, props.priv8Forms === true, props.priv8Maps === true, props.priv8Stock === true, props.priv8Lunch === true, props.siteAppsInUse), props.priv8BasicPages === true), props.priv8NavHidden);
    const [roomsOpen, toggleRooms] = useFoldedRooms();
    // priv8: the operator's own categories sit after notifications (lib/priv8-nav-menu).
    const custom = props.priv8NavMenu ?? [];
    const slot = customMenuSlot(sections.map((section) => section.href));
    const categories = custom.length > 0 ? <Priv8NavCategories categories={custom} url={url} onNavigate={onNavigate} /> : null;

    return (
        <ul className="flex flex-col gap-1">
            {slot === -1 && categories}
            {sections.map(({ href, icon: Icon, label, text, match, badge, id }, index) => {
                if (text !== undefined) {
                    return (
                        <li key={id} data-look={`menu:${id}`} onClick={onNavigate}>
                            <SiteLink href={href} className={cn(NAV_ROW, NAV_ROW_IDLE)}>
                                <Icon className="size-5 shrink-0" strokeWidth={2} />
                                <span className="flex-1 truncate">{text}</span>
                                {!href.startsWith('/') && <ExternalLink className="size-4 shrink-0" aria-hidden />}
                            </SiteLink>
                        </li>
                    );
                }
                // priv8: マイページ（/home）は /home/… と分けるため、そのものだけで光る
                const active = href === '/home' ? url === '/home' || match.some((prefix) => url.startsWith(prefix)) : match.some((prefix) => url.startsWith(prefix));
                const count = badge ? (unread?.[badge.count] ?? 0) : 0;
                return (
                    <li key={id} data-look={`menu:${id}`}>
                        <Link
                            href={href}
                            {...pressPrefetch(href)}
                            onClick={onNavigate}
                            aria-current={active ? 'page' : undefined}
                            className={cn(
                                NAV_ROW,
                                active ? 'bg-accent text-foreground' : NAV_ROW_IDLE,
                                // priv8: room for the fold toggle laid over the row's end
                                href === TALK_ROOMS_HREF && rooms && rooms.rooms.length > 0 && 'pr-12',
                            )}
                        >
                            <Icon className="size-5 shrink-0" strokeWidth={active ? 2.25 : 2} />
                            <span className="flex-1 truncate">{t(label.key, label.replacements)}</span>
                            {badge && <CountPill count={count} label={badgePhrase(t, badge, count)} />}
                        </Link>
                        {/* priv8: the rooms under the groups entry fold away (useFoldedRooms). */}
                        {href === TALK_ROOMS_HREF && rooms && rooms.rooms.length > 0 && (
                            <button
                                type="button"
                                onClick={toggleRooms}
                                aria-expanded={roomsOpen}
                                aria-label={roomsOpen ? 'グループの一覧を畳む' : 'グループの一覧を開く'}
                                className="-mt-11 ml-auto flex size-11 items-center justify-center rounded-full text-muted-foreground transition hover:bg-accent"
                            >
                                <ChevronDown className={cn('size-4 transition', !roomsOpen && '-rotate-90')} aria-hidden />
                            </button>
                        )}
                        {href === TALK_ROOMS_HREF && rooms && rooms.rooms.length > 0 && roomsOpen && (
                            <TalkRooms rooms={rooms} url={url} opens={props.groupList} />
                        )}
                        {index === slot && categories !== null && <ul className="mt-1 flex flex-col gap-1">{categories}</ul>}
                    </li>
                );
            })}
            {withAdminPanel && props.auth.user?.canAccessAdmin && (
                <li>
                    <AdminPanelRow onNavigate={onNavigate} />
                </li>
            )}
        </ul>
    );
}

const NAV_ROW = 'flex min-h-11 items-center gap-3 rounded-full px-3 text-base transition';
// Hover paints the background and leaves the text muted: in dark --accent-foreground and --foreground
// are the same value, so brightening it would make a hovered item identical to the current one.
const NAV_ROW_IDLE = 'text-muted-foreground hover:bg-accent';

/** The caller decides whether the viewer may see it. */
export function AdminPanelRow({ onNavigate }: { onNavigate?: () => void }) {
    const t = useT();

    return (
        // A plain anchor: the panel is not an Inertia page.
        <a href="/admin" onClick={onNavigate} className={cn(NAV_ROW, NAV_ROW_IDLE)}>
            <ShieldCheck className="size-5 shrink-0" strokeWidth={2} />
            <span className="flex-1 truncate">{t('Admin panel')}</span>
        </a>
    );
}

/** A room row and the "view all" that follows the last one: no horizontal padding of their own, so
 *  each sets the indent that lines its text up with the room names. */
const ROOM_ROW = 'flex min-h-9 items-center gap-2 rounded-full pr-2 text-sm transition';

/**
 * The conversations under the groups entry, newest-spoken-in first — the joined list's own order, so
 * the sidebar and the list it links to never disagree about where a room sits. A row opens what the
 * list's rows open, so the site setting decides both.
 */
function TalkRooms({ rooms: { rooms, hasMore }, url, opens }: { rooms: TalkNavRooms; url: string; opens: ModernGroupListId }) {
    const t = useT();

    return (
        <ul className="mt-0.5 mb-1 ml-3 flex flex-col gap-0.5">
            {rooms.map((room) => {
                const href = opens === 'group' ? `/groups/${room.id}` : `/groups/${room.id}/talk`;
                // Stopped at a segment boundary: `/groups/1` is a prefix of `/groups/12`.
                const active = url === href || url.startsWith(`${href}/`) || url.startsWith(`${href}?`);

                return (
                    <li key={room.id}>
                        <Link
                            href={href}
                            aria-current={active ? 'page' : undefined}
                            className={cn(ROOM_ROW, 'pl-2', active ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent')}
                        >
                            <CommunityImage name={room.name} src={room.imageUrl} color={room.color} className="size-6" textClassName="text-3xs" decorative />
                            <span className="min-w-0 flex-1 truncate">{room.name}</span>
                            {room.muted && <BellOff className="size-3 shrink-0" aria-label={t('Notifications limited')} />}
                            {/* The row is one link, so the pill's phrase joins its name; a muted room
                                keeps the number and gives up the pill's insistence. */}
                            <CountPill
                                count={room.unread}
                                label={unreadTalkPhrase(t, room.unread)}
                                className={cn(room.muted && 'bg-muted text-muted-foreground')}
                            />
                        </Link>
                    </li>
                );
            })}
            {hasMore && (
                <li>
                    <Link href={TALK_ROOMS_HREF} className={cn(ROOM_ROW, 'pl-10 text-muted-foreground hover:bg-accent')}>
                        {t('View all')}
                    </Link>
                </li>
            )}
        </ul>
    );
}
