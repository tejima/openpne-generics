import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { Priv8SnsHome } from '@/components/priv8-sns-home';
import { cn } from '@/lib/utils';

/**
 * priv8: このサイトだけのアプリ（pages/site/）の専用の画面。SNS の枠（サイドナビ）を使わず、上の細いバーだけにする。
 * SNS と揃えるのは、左上の SNS に戻るアイコンだけ。中の作りは、そのアプリに合う形を選ぶ（.agents/skills/openpne-app）。
 */
export function AppShell({
    name,
    icon: Icon,
    href,
    actions,
    wide = false,
    fill = false,
    children,
}: {
    name: string;
    icon: LucideIcon;
    /** アプリの入口。バーの名前を押すと戻る */
    href: string;
    /** バーの右に置くもの（「出す」「自分の」など） */
    actions?: ReactNode;
    /** 写真や表を並べる広い画面 */
    wide?: boolean;
    /** 地図・表・会話のように、バーの下を画面いっぱいに使う */
    fill?: boolean;
    children?: ReactNode;
}) {
    const width = wide ? 'max-w-6xl' : 'max-w-3xl';

    return (
        <div className={cn('bg-background text-foreground', fill ? 'flex h-dvh flex-col' : 'min-h-dvh')}>
            <header className="sticky top-0 z-20 border-b border-border bg-card/95 pt-safe backdrop-blur print:hidden">
                <div className={cn('mx-auto flex h-12 w-full items-center gap-2 px-3 sm:px-6', !fill && width)}>
                    <Priv8SnsHome />
                    <Link href={href} className="flex min-w-0 items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent">
                        <Icon className="size-4 shrink-0 text-primary" aria-hidden />
                        <span className="truncate">{name}</span>
                    </Link>
                    {actions && <div className="ml-auto flex shrink-0 items-center gap-2">{actions}</div>}
                </div>
            </header>
            <main className={fill ? 'relative flex min-h-0 flex-1' : cn('mx-auto w-full px-3 py-5 pb-safe sm:px-6 sm:py-8', width)}>{children}</main>
            <ConfirmDialogHost />
        </div>
    );
}
