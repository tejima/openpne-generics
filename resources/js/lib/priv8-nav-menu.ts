/**
 * priv8: ナビの運営者のカテゴリーとリンク（App\Features\Priv8Nav\NavMenu、共有 prop priv8NavMenu）。
 * 「通知」の後ろに並べる。通知が出ていなければ「メンバー検索」の前、どちらもなければ末尾。
 */

export interface Priv8NavLink {
    label: string;
    url: string;
    external: boolean;
}

export interface Priv8NavCategory {
    title: string;
    icon: string | null;
    links: Priv8NavLink[];
}

export const NOTIFICATIONS_HREF = '/notifications';
export const MEMBER_SEARCH_HREF = '/member/search';

/** カテゴリーを、並びの何番目の項目の後ろに置くか（-1 なら先頭） */
export function customMenuSlot(hrefs: string[]): number {
    const notifications = hrefs.indexOf(NOTIFICATIONS_HREF);
    if (notifications !== -1) {
        return notifications;
    }
    const search = hrefs.indexOf(MEMBER_SEARCH_HREF);

    return search !== -1 ? search - 1 : hrefs.length - 1;
}

/** いま開いているページが、カテゴリーのリンクのどれかか */
export function isActiveLink(link: Priv8NavLink, url: string): boolean {
    if (link.external) {
        return false;
    }
    const [path] = link.url.split(/[?#]/);

    return path !== undefined && path !== '/' && (url === link.url || url === path || url.startsWith(`${path}/`) || url.startsWith(`${path}?`));
}
