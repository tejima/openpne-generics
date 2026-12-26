import type { NavSection } from './member-chrome.ts';

/**
 * priv8: ナビと見出しを絞る（2026-12-02、config/priv8.php の nav_trim、共有 prop priv8NavTrim）。
 * タイムラインはナビに出さず、グループの入口の見出しにトピック・イベントのタブを出さない
 * （member-chrome.ts の boardUnits）。機能そのものは切らない（URL を開けば使える）。
 */
export const PRIV8_HIDDEN_NAV = ['/timeline'];

/** priv8: サイトの設定（config/priv8.php nav_hidden）で外した項目を除く。機能そのものは残る */
export function withoutSiteHiddenNav(sections: NavSection[], hidden: readonly string[] = []): NavSection[] {
    return hidden.length === 0 ? sections : sections.filter((section) => !hidden.includes(section.href));
}

export function withoutHiddenNav(sections: NavSection[], trim: boolean): NavSection[] {
    return trim ? sections.filter((section) => !PRIV8_HIDDEN_NAV.includes(section.href)) : sections;
}
