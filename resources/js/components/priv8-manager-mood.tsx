import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { redress } from '@/lib/priv8-look';
import type { PageProps } from '@/types';

const READING_MS = 3_000;
const IDLE_MS = 20_000;

/** priv8: 管理人と話すトピック（manager-local）で、管理人が読んでいる間の印を出し、返事が来たら、変えた見た目と一緒に画面に出す。ほかのトピックでは何もしない */
export function Priv8ManagerMood() {
    const { priv8ManagerMood, priv8ManagerReaders: readers, name } = usePage<
        PageProps & { priv8ManagerMood?: 'reading' | 'asleep' | 'idle' | null; priv8ManagerReaders?: 'owner' | 'all' | null }
    >().props;
    const mood = priv8ManagerMood ?? null;

    useEffect(() => {
        if (mood === null) {
            return;
        }
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['priv8ManagerMood', 'thread', 'renderGeneration'] });
            }
        }, mood === 'reading' ? READING_MS : IDLE_MS);

        return () => window.clearInterval(timer);
    }, [mood]);

    // 返事が来たら、変わったかもしれない色・名前・入口を、開いたままの画面に出す（人に再読み込みをさせない）
    const before = useRef(mood);
    useEffect(() => {
        const answered = before.current === 'reading' && mood === 'idle';
        before.current = mood;
        if (answered) {
            void redress();
            router.reload();
        }
    }, [mood]);

    // 画面の題は、ページの題が変わらないかぎり描き直されないので、SNS の名前が変わったら後ろを付けかえる
    const named = useRef(name);
    useEffect(() => {
        if (named.current !== name && document.title.endsWith(named.current)) {
            document.title = document.title.slice(0, -named.current.length) + name;
        }
        named.current = name;
    }, [name]);

    return (
        <>
            {/* 管理人室は 2 つあり、名前が同じ。書く前に、だれが読むかが分かるようにする */}
            {readers && (
                <p className="px-1 text-sm text-muted-foreground">
                    {readers === 'owner' ? '🗝️ ここに書くことは、オーナーと管理人だけが読めます。' : '🛎️ ここに書くことは、メンバー全員が読めます。'}
                </p>
            )}
            {(mood === 'reading' || mood === 'asleep') && (
                <p role="status" className="px-1 text-sm text-muted-foreground">
                    {mood === 'reading' ? '管理人が読んでいます。少し待つと、ここに返事が出ます。' : 'いまは管理人の AI が動いていません。動きだしたら読んで、ここに返事します。'}
                </p>
            )}
        </>
    );
}
