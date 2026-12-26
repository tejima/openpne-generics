import assert from 'node:assert/strict';
import { test } from 'node:test';
import { withoutSiteHiddenNav } from './priv8-nav-trim.ts';
import type { NavSection } from './member-chrome';

// priv8: サイトの設定（PRIV8_NAV_HIDDEN）でサイドメニューから外す項目
const sections = ['/home', '/groups/mine', '/docs', '/flow', '/forms', '/stock'].map((href) => ({ href, match: [href] }) as unknown as NavSection);

test('the listed entries leave the menu and the rest keep their order', () => {
    assert.deepEqual(withoutSiteHiddenNav(sections, ['/docs', '/forms']).map((s) => s.href), ['/home', '/groups/mine', '/flow', '/stock']);
});

test('nothing listed keeps the menu as it is', () => {
    assert.equal(withoutSiteHiddenNav(sections), sections);
    assert.equal(withoutSiteHiddenNav(sections, []), sections);
});
