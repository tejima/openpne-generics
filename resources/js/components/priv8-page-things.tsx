import { useState } from 'react';
import { KitCardView } from '@/components/priv8-kit-card';
import type { KitCard } from '@/lib/priv8-kit';

/** はじめに見せる数。これより多ければ「ほか n 件」で開く */
const FIRST = 6;

/**
 * priv8: グループ・メンバー・トップのページに並べる、ジェネリックアプリの物（kit-fusion-pages、
 * App\Features\Priv8Pages\PageThings）。見出しの枠はページの Section。
 */
export function PageThings({ things, groupId }: { things: KitCard[]; groupId?: number }) {
    const [open, setOpen] = useState(false);
    const shown = open ? things : things.slice(0, FIRST);
    const rest = things.length - shown.length;

    return (
        <>
            <ul className="grid gap-2 sm:grid-cols-2">
                {shown.map((card) => (
                    <li key={`${card.kind}-${card.id}`} className="flex min-w-0">
                        {/* 本文のリンクの部品（BodyLink）は絶対の URL だけを受け付ける */}
                        <KitCardView card={withGroup(card, groupId)} href={new URL(card.href, window.location.origin).href} className="my-0 max-w-none min-w-0" />
                    </li>
                ))}
            </ul>
            {rest > 0 && (
                <button type="button" onClick={() => setOpen(true)} className="mt-3 w-full rounded-full border border-border py-2 text-xs text-muted-foreground hover:bg-accent">
                    ほか {rest} 件を見る
                </button>
            )}
        </>
    );
}

/** グループのメンバーだけに見える物は、どのグループかを一行に足す（そのグループのページの中では、わかっているので足さない） */
function withGroup(card: KitCard, groupId?: number): KitCard {
    return card.group === null || card.group.id === groupId ? card : { ...card, line: [card.line, `${card.group.name}だけ`].filter(Boolean).join(' ・ ') };
}
