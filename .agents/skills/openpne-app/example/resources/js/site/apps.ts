import { HandHeart } from 'lucide-react';
import type { SiteApp } from '@/site/apps';

/** 登録の書き方。中身を resources/js/site/apps.ts の SITE_APPS に足す（上の SiteApp の型は消さない） */
export const LEND: SiteApp = { kind: 'site-lend', name: 'かしかり', note: '貸せる物を見せ合う', icon: HandHeart, href: '/lend' };
