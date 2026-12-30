import { eventDay } from './plan';
import type { BlueprintItem } from './types';

const short = (text: string, size: number) => (text.length > size ? `${text.slice(0, size - 1)}…` : text);

/** 建てる前の SNS ホームの見本。選んだ中身と色で描く（色は団体ごとに決まるので、図の塗りとして渡す） */
export function HomePreview({ items, fallback }: { items: BlueprintItem[]; fallback: string }) {
    const pick = <K extends BlueprintItem['kind']>(kind: K) => items.filter((i): i is Extract<BlueprintItem, { kind: K }> => i.kind === kind);
    const look = pick('look')[0] ?? { background: '#f4f6fb', text: '#1b2233', accent: '#2563eb' };
    const line = (kind: 'name' | 'tagline') => items.flatMap((i) => (i.kind === kind && 'value' in i ? [i.value] : []))[0];
    const tagline = line('tagline');
    const everyone = new Set(pick('group').flatMap((g) => (g.everyone ? [g.name] : [])));
    const rows = [...pick('event').map((e) => ({ room: e.group, text: `${eventDay(e.date)} ${e.title}` })), ...pick('topic').map((t) => ({ room: t.group, text: t.title }))]
        .filter((r) => everyone.has(r.room))
        .slice(0, 4);
    const height = 190 + rows.length * 30 + (rows.length > 0 ? 44 : 0);
    const title = line('name') ?? fallback;

    return (
        <svg viewBox={`0 0 340 ${height}`} role="img" aria-label={`${title} の SNS ホームの見本`} className="mx-auto block w-full max-w-sm rounded-2xl border border-border">
            <rect width="340" height={height} fill={look.background} />
            <rect width="340" height="112" fill={look.accent} opacity="0.22" />
            <circle cx="262" cy="42" r="15" fill={look.background} opacity="0.8" />
            <path d="M0 92 L70 40 L130 86 L190 52 L262 96 L340 62 V130 H0 Z" fill={look.accent} opacity="0.45" />
            <path d="M0 112 L90 78 L170 116 L250 88 L340 118 V150 H0 Z" fill={look.accent} />
            <ellipse cx="170" cy="168" rx="220" ry="62" fill={look.background} />
            <text x="170" y="146" textAnchor="middle" fontSize="20" fill={look.text}>
                {short(title, 15)}
            </text>
            {tagline && (
                <text x="170" y="170" textAnchor="middle" fontSize="11" fill={look.text} opacity="0.75">
                    {short(tagline, 26)}
                </text>
            )}
            {rows.length > 0 && (
                <>
                    <text x="24" y="206" fontSize="12" fill={look.text}>
                        お知らせ
                    </text>
                    {rows.map((r, i) => (
                        <g key={`${r.room}${r.text}`}>
                            <line x1="24" x2="316" y1={216 + i * 30} y2={216 + i * 30} stroke={look.text} opacity="0.15" />
                            <circle cx="30" cy={231 + i * 30} r="4" fill={look.accent} />
                            <text x="42" y={236 + i * 30} fontSize="13" fill={look.text}>
                                {short(r.text, 21)}
                            </text>
                        </g>
                    ))}
                </>
            )}
        </svg>
    );
}
