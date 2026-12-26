import { Link } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { useEffect, useState } from 'react';
import { staggerRows } from '@/lib/priv8-basic-page';

/**
 * priv8: Flow の左のペインの、アイコンだけのメンバー一覧（priv8-flow-left-pane、2026-12-23）。
 * 並びは priv8 トップの「メンバー」（pages/priv8/basic-page.tsx の Faces）と同じ互い違いで、
 * 広い画面（xl 以上）は 5・4・5・4、それより狭いと 4・3・4・3。丸の大きさ・間隔もトップと同じ
 * （丸 56px、sm 以上 64px。1人の枠 64px、横の間 12px・sm 以上 20px、段の間 12px）。名前は出さず、乗ると出す（title）。
 * 並べるのはそのチャンネル（グループ）のメンバー全員で、ログイン中の人が先頭（FlowController）。
 */
export interface FlowMemberFace {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

/** 広い画面（5・4）か。左のペインの幅もこれで変える（flow.tsx の ChannelSidebar） */
export const WIDE_FACES_QUERY = '(min-width: 1280px)';

export function useWideFaces(): boolean {
    const [wide, setWide] = useState(() => typeof window !== 'undefined' && window.matchMedia(WIDE_FACES_QUERY).matches);
    useEffect(() => {
        const query = window.matchMedia(WIDE_FACES_QUERY);
        const onChange = () => setWide(query.matches);
        onChange();
        query.addEventListener('change', onChange);
        return () => query.removeEventListener('change', onChange);
    }, []);
    return wide;
}

/** 段ごとの人数: 広い画面は 5・4・5・4、狭い画面は 4・3・4・3（先頭の段が多い方） */
export const faceRowSizes = (wide: boolean): readonly number[] => (wide ? [5, 4] : [4, 3]);

export function FlowMemberFaces({ members, me, onPick }: { members: FlowMemberFace[]; me: number; onPick?: () => void }) {
    const wide = useWideFaces();
    return (
        <div className="flex flex-col gap-3">
            {staggerRows(members, faceRowSizes(wide)).map((row, i) => (
                <ul key={i} className="flex justify-center gap-3 sm:gap-5">
                    {row.map((m) => {
                        const label = `${m.name}${m.isAi ? '（AI）' : ''}${m.id === me ? '（あなた）' : ''}`;
                        return (
                            <li key={m.id} className="w-16">
                                <Link href={`/m${m.id}`} onClick={onPick} title={label} aria-label={label} className="group block rounded-full focus-visible:outline-none">
                                    <span className="relative mx-auto block size-14 rounded-full group-hover:brightness-110 group-focus-visible:ring-2 group-focus-visible:ring-dc-blurple sm:size-16">
                                        {m.imageUrl ? (
                                            <img src={m.imageUrl} alt="" loading="lazy" className="size-full rounded-full object-cover" />
                                        ) : (
                                            <span
                                                aria-hidden
                                                className="flex size-full items-center justify-center rounded-full bg-(--dc-avatar,var(--color-dc-blurple)) text-lg text-dc-bright"
                                                style={m.avatarColor ? ({ '--dc-avatar': m.avatarColor } as CSSProperties) : undefined}
                                            >
                                                {[...m.name][0] ?? '?'}
                                            </span>
                                        )}
                                        {m.isAi && (
                                            <span aria-hidden className="absolute -right-0.5 -bottom-0.5 rounded bg-dc-blurple px-1 text-3xs leading-4 text-dc-bright ring-2 ring-dc-side">
                                                AI
                                            </span>
                                        )}
                                    </span>
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            ))}
        </div>
    );
}
