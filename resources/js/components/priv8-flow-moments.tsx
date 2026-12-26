import { useEffect, useRef, useState } from 'react';
import { KIT_KINDS } from '@/components/priv8-kit-card';
import { dayLabel, timeLabel } from '@/lib/priv8-flow';
import { type KitMoment, SHOWN_MOMENTS } from '@/lib/priv8-flow-moments';

const REFRESH_MS = 60_000;

/** 開いているチャンネルの節目。1分ごとに読み直し、変わったときだけ描き直す（beforeChange はその直前） */
export function useKitMoments(groupId: number, enabled: boolean, beforeChange: () => void): KitMoment[] {
    const [moments, setMoments] = useState<KitMoment[]>([]);
    const before = useRef(beforeChange);
    before.current = beforeChange;
    useEffect(() => {
        setMoments([]);
        if (!enabled) return;
        let alive = true;
        let known = '[]';
        const load = async () => {
            if (document.hidden) return;
            try {
                const res = await fetch(`/flow/${groupId}/moments`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const next = ((await res.json()) as { moments: KitMoment[] }).moments;
                const text = JSON.stringify(next);
                if (!alive || text === known) return;
                known = text;
                before.current();
                setMoments(next);
            } catch {
                // 読めなければ、いま出ている行のまま。次の回で読み直す
            }
        };
        const refresh = () => void load();
        refresh();
        const id = window.setInterval(refresh, REFRESH_MS);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            alive = false;
            window.clearInterval(id);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [groupId, enabled]);

    return moments;
}

/** 続いた節目。多ければ新しいものだけを見せ、残りは押すと出る */
export function KitMomentLines({ moments }: { moments: KitMoment[] }) {
    const [open, setOpen] = useState(false);
    const hidden = open ? 0 : Math.max(0, moments.length - SHOWN_MOMENTS);

    return (
        <div className="py-2">
            {hidden > 0 && (
                <button type="button" onClick={() => setOpen(true)} className="ml-18 py-0.5 text-xs text-dc-link hover:underline">
                    ほか {hidden} 件のできごと
                </button>
            )}
            {moments.slice(hidden).map((m) => (
                <KitMomentLine key={m.key} moment={m} />
            ))}
        </div>
    );
}

/** 書き込みと同じ左右の位置に、控えめに出す（枠では囲まない） */
function KitMomentLine({ moment }: { moment: KitMoment }) {
    const Icon = KIT_KINDS[moment.kind].icon;

    return (
        <p className="flex gap-4 px-4 py-0.5 text-sm text-dc-muted">
            <span className="flex w-10 shrink-0 justify-center pt-0.5">
                <Icon className="size-4" aria-hidden />
            </span>
            <span className="min-w-0 flex-1 break-words">
                <span className="text-dc-soft">{moment.text}</span>{' '}
                <time className="text-xs whitespace-nowrap" dateTime={moment.at}>
                    {dayLabel(moment.at)} {timeLabel(moment.at)}
                </time>
                <br />
                {moment.detail && <>{moment.detail} ・ </>}
                <a href={moment.href} aria-label={`${moment.title}: ${moment.action}`} className="whitespace-nowrap text-dc-link hover:underline">
                    {moment.action}
                </a>
            </span>
        </p>
    );
}
