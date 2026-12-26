import { BookOpen, ClipboardList, MapPinned, MessagesSquare, UserRound } from 'lucide-react';
import type { NavSection } from '@/lib/member-chrome';
import { SITE_APPS } from '@/site/apps';

/** priv8: Discord に近い見た目のフロー（/flow）。グループのすぐ後ろ */
export const PRIV8_FLOW_SECTION: NavSection = {
    href: '/flow',
    match: ['/flow'],
    icon: MessagesSquare,
    label: { key: 'Flow' },
};

/** priv8: アンケート（/forms）。Flow のすぐ後ろ */
export const PRIV8_FORMS_SECTION: NavSection = {
    href: '/forms',
    match: ['/forms'],
    icon: ClipboardList,
    label: { key: 'Form' },
};

/** priv8: マップ（/map）。Form のすぐ後ろ */
export const PRIV8_MAPS_SECTION: NavSection = {
    href: '/map',
    match: ['/map'],
    icon: MapPinned,
    label: { key: 'Map' },
};

/** priv8: Stock（/stock、長く残す情報）。Map のすぐ後ろ */
export const PRIV8_STOCK_SECTION: NavSection = {
    href: '/stock',
    match: ['/stock'],
    icon: BookOpen,
    label: { key: 'Stock' },
};

/** priv8: マイページ（/home、基本3ページ）。ナビの先頭。/home/… は「きのうのできごと」なので、/home だけで光る */
export const PRIV8_HOME_SECTION: NavSection = {
    href: '/home',
    match: ['/home?', '/home#'],
    icon: UserRound,
    label: { key: 'マイページ' },
};

/** このサイトだけのアプリ（resources/js/site/apps.ts）。Stock の後ろ */
const SITE_SECTIONS: NavSection[] = SITE_APPS.map(({ href, name, icon }) => ({ href, match: [href], icon, label: { key: name } }));

export function withPriv8Home(sections: NavSection[], enabled: boolean): NavSection[] {
    return enabled ? [PRIV8_HOME_SECTION, ...sections] : sections;
}

export function withPriv8Apps(sections: NavSection[], flow = false, forms = false, maps = false, stock = false): NavSection[] {
    const added = [
        ...(flow ? [PRIV8_FLOW_SECTION] : []),
        ...(forms ? [PRIV8_FORMS_SECTION] : []),
        ...(maps ? [PRIV8_MAPS_SECTION] : []),
        ...(stock ? [PRIV8_STOCK_SECTION] : []),
        ...SITE_SECTIONS,
    ];
    if (added.length === 0) {
        return sections;
    }
    const after = sections.findIndex((section) => section.href === '/groups/mine');
    const at = after === -1 ? sections.length : after + 1;

    return [...sections.slice(0, at), ...added, ...sections.slice(at)];
}
