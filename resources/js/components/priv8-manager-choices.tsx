import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { redress } from '@/lib/priv8-look';
import type { PageProps } from '@/types';

/** priv8: 管理人が勧めているものに、押して答える（章 day3、App\Features\Priv8Blueprint\BlueprintTalk）。押した言葉は、そのままオーナーのコメントになる */
export function Priv8ManagerChoices({ commentUrl }: { commentUrl: string }) {
    const choices = usePage<PageProps & { priv8ManagerChoices?: string[] | null }>().props.priv8ManagerChoices ?? null;
    const [sending, setSending] = useState<string | null>(null);

    // 名前と色が決まったら、開いたままの画面に出す（人に再読み込みをさせない）
    const key = choices?.join() ?? '';
    const before = useRef(key);
    useEffect(() => {
        if (before.current !== key) {
            before.current = key;
            void redress();
        }
    }, [key]);

    if (choices === null) {
        return null;
    }
    const send = (body: string) =>
        router.post(
            commentUrl,
            { body },
            {
                preserveScroll: true,
                onStart: () => setSending(body),
                onFinish: () => setSending(null),
                onSuccess: () => window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'smooth' }),
            },
        );

    return (
        <div role="group" aria-label="管理人に答える" className="flex flex-wrap gap-2 px-1">
            {choices.map((choice, i) => (
                <Button key={choice} type="button" variant={i === 0 ? 'default' : 'outline'} loading={sending === choice} disabled={sending !== null} onClick={() => send(choice)}>
                    {choice}
                </Button>
            ))}
        </div>
    );
}
