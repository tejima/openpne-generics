import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import type { PageProps } from '@/types';

const READING_MS = 3_000;
const IDLE_MS = 20_000;

/** priv8: 管理人と話すトピック（manager-local）で、管理人が読んでいる間の印を出し、返事が来たら画面に出す。ほかのトピックでは何もしない */
export function Priv8ManagerMood() {
    const mood = usePage<PageProps & { priv8ManagerMood?: 'reading' | 'asleep' | 'idle' | null }>().props.priv8ManagerMood ?? null;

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

    if (mood !== 'reading' && mood !== 'asleep') {
        return null;
    }

    return (
        <p role="status" className="px-1 text-sm text-muted-foreground">
            {mood === 'reading' ? '管理人が読んでいます。少し待つと、ここに返事が出ます。' : 'いまは管理人の AI が動いていません。動きだしたら読んで、ここに返事します。'}
        </p>
    );
}
