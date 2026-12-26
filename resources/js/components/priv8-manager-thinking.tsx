import { useEffect, useState } from 'react';
import type { FlowMessage } from '@/lib/priv8-flow';

const GIVE_UP_MS = 6 * 60_000;

/** 管理人の返事を待っている書き込みか（最後の書き込みが人のもので、ほかの人あてでない） */
export function waitingForManager(last: FlowMessage | undefined, messages: FlowMessage[], now: number): boolean {
    if (!last || !last.author || last.author.isAi || now - Date.parse(last.createdAt) > GIVE_UP_MS || /^\s*[@＠]/.test(last.body ?? '')) return false;
    const to = last.inReplyTo && 'id' in last.inReplyTo ? last.inReplyTo.id : null;
    const replied = to === null ? undefined : messages.find((m) => m.id === to);
    return !replied || replied.author?.isAi === true;
}

/** priv8: 管理人室（manager-room）で、管理人の AI が考えている間に出す。返事が届くと消える */
export function Priv8ManagerThinking({ last, messages }: { last: FlowMessage | undefined; messages: FlowMessage[] }) {
    const [now, setNow] = useState(() => Date.now());
    const waiting = waitingForManager(last, messages, now);
    useEffect(() => {
        setNow(Date.now());
        if (!waiting) return;
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, [waiting, last?.id]);
    if (!waiting || !last) return null;
    const seconds = Math.max(0, Math.floor((now - Date.parse(last.createdAt)) / 1000));
    return (
        <p role="status" className="mt-3 flex items-center gap-2 px-4 pb-2 pl-18 text-sm text-dc-muted">
            <span className="flex gap-1" aria-hidden>
                {['', '[animation-delay:150ms]', '[animation-delay:300ms]'].map((delay) => (
                    <span key={delay} className={`size-1.5 animate-bounce rounded-full bg-dc-soft motion-reduce:animate-none ${delay}`} />
                ))}
            </span>
            {seconds < 40 ? '管理人が考えています' : '時間がかかっています。閉じても、終わったらここに返事が届きます'}
        </p>
    );
}
