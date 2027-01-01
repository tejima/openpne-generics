import { Armchair, type LucideIcon } from 'lucide-react';
import type { SiteAppKind } from '@/lib/priv8-kit';

/**
 * このサイトだけのアプリ（運営者が AI に頼んで足したもの）の、ナビ・トップ・カードに出す名前とアイコン。
 * 作り方は .agents/skills/openpne-app。サーバー側の登録は app/Site/Apps.php と routes/site.php。
 * OpenPNE Generics の側は、この先このファイルの中身を変えない。
 */
export interface SiteApp {
    /** App\Features\Priv8Kit\KitSource::kind と同じ（例: site-lend） */
    kind: SiteAppKind;
    name: string;
    /** トップのボタンに添える一言（例: 貸し借りする） */
    note: string;
    icon: LucideIcon;
    /** アプリの入口。物の画面は、この下の番号（例: /lend なら /lend/3） */
    href: string;
    /** 使い始めるまで、ナビとトップに出さない（使っているかは、サーバーの siteAppsInUse） */
    quiet?: boolean;
}

export const SITE_APPS: SiteApp[] = [{ kind: 'site-seats', name: '座席表', note: '自分の席に座る', icon: Armchair, href: '/seats', quiet: true }];

/** 出してよいアプリ */
export const siteAppsShown = (inUse: string[] = []): SiteApp[] => SITE_APPS.filter((app) => !app.quiet || inUse.includes(app.kind));
