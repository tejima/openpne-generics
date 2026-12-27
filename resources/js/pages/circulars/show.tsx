import { Head, Link, router, usePage } from '@inertiajs/react';
import { BellRing, Check, CheckCircle2, ClipboardCheck } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { AppShell } from '@/components/priv8-app-shell';
import { KitTalk } from '@/components/priv8-kit-talk';
import { Timestamp } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { UserText } from '@/components/user-text';
import type { PageProps } from '@/types';
import type { CircularPerson, CircularRow } from './types';

interface Props extends PageProps {
    circular: CircularRow & { body: string };
    /** 回した側にだけ渡る */
    people: { waiting: CircularPerson[]; seen: CircularPerson[]; canRemind: boolean; remindedAt: string | null } | null;
}

/** priv8: 回覧 1 枚。題 → 本文 → 「見ました」。回した側には、まだの人が並ぶ */
export default function CircularShow() {
    const { circular, people } = usePage<Props>().props;
    const [sending, setSending] = useState(false);
    const url = `/circulars/${circular.id}`;
    const post = (path: string) => router.post(`${url}/${path}`, {}, { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) });

    return (
        <>
            <Head title={circular.title} />
            <Heading variant="display">{circular.title}</Heading>
            <p className="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground">
                {circular.owner && (
                    <Link href={`/member/${circular.owner.id}`} className="flex items-center gap-1.5 text-foreground hover:underline">
                        <Avatar id={circular.owner.id} name={circular.owner.name} src={circular.owner.imageUrl} color={circular.owner.avatarColor} isAi={circular.owner.isAi} size="xs" decorative />
                        {circular.owner.name}
                    </Link>
                )}
                <span>{circular.group?.name ?? 'メンバー全員'}へ</span>
                <Timestamp at={circular.at} preset="relative" />
            </p>
            <div className="mt-5 rounded-xl border border-border bg-card p-5 leading-relaxed whitespace-pre-wrap">
                <UserText text={circular.body} />
            </div>

            {circular.mine === 'waiting' && (
                <Button className="mt-5 w-full" size="lg" shape="pill" loading={sending} onClick={() => post('seen')}>
                    <Check className="size-5" aria-hidden />
                    見ました
                </Button>
            )}
            {circular.mine === 'seen' && (
                <p role="status" className="mt-5 flex items-center justify-center gap-2 text-sm">
                    <CheckCircle2 className="size-5 text-primary" aria-hidden />
                    見ました。ありがとうございます
                </p>
            )}
            {people === null && <p className="mt-3 text-center text-xs text-muted-foreground">{circular.seen}人が見ました。だれがまだかは、回した人にだけ見えます。</p>}

            {people && <Status people={people} sending={sending} post={post} title={circular.title} />}
            <KitTalk href={url} className="mt-8" />
        </>
    );
}

function Status({ people, sending, post, title }: { people: NonNullable<Props['people']>; sending: boolean; post: (path: string) => void; title: string }) {
    const confirm = useConfirm();
    const total = people.waiting.length + people.seen.length;
    const remove = async () => {
        if (await confirm({ title: `「${title}」を消しますか`, description: 'みんなの画面から消えます。「見ました」の記録も消えて、もとに戻せません。', confirmLabel: '消す', danger: true })) {
            post('delete');
        }
    };

    return (
        <section aria-label="見た人" className="mt-6 rounded-xl border border-border p-4">
            {total === 0 ? (
                <p className="text-sm text-muted-foreground">回したときに、ほかのメンバーがいませんでした。</p>
            ) : (
                <>
                    <Heading as="h2" variant="section">
                        {people.waiting.length === 0 ? '全員が見ました' : `あと ${people.waiting.length}人`}
                        <span className="ml-2 text-sm text-muted-foreground">
                            {total}人中 {people.seen.length}人が見ました
                        </span>
                    </Heading>
                    {people.waiting.length > 0 && (
                        <>
                            <People people={people.waiting} label="まだの人" />
                            <Button className="mt-4" variant="outline" size="sm" shape="pill" disabled={!people.canRemind || sending} onClick={() => post('remind')}>
                                <BellRing className="size-4" aria-hidden />
                                まだの人に、もう一度知らせる
                            </Button>
                            {people.remindedAt && (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    <Timestamp at={people.remindedAt} preset="relative" />
                                    に知らせました。{!people.canRemind && '次は、1日ほど空けてから知らせられます。'}
                                </p>
                            )}
                        </>
                    )}
                    {people.seen.length > 0 && <People people={people.seen} label="見た人" />}
                </>
            )}
            <div className="mt-4 border-t border-border pt-2">
                <Button variant="ghost" size="sm" tone="muted" onClick={() => void remove()}>
                    この回覧を消す
                </Button>
            </div>
        </section>
    );
}

function People({ people, label }: { people: CircularPerson[]; label: string }) {
    return (
        <div className="mt-4">
            <Heading as="h3" variant="label" className="mb-2">
                {label}
            </Heading>
            <ul className="grid gap-x-4 gap-y-2 sm:grid-cols-2">
                {people.map((m) => (
                    <li key={m.id}>
                        <Link href={`/member/${m.id}`} className="flex min-w-0 items-center gap-2.5 rounded-lg py-1 hover:bg-accent">
                            <Avatar id={m.id} name={m.name} src={m.imageUrl} color={m.avatarColor} isAi={m.isAi} size="sm" decorative />
                            <span className="min-w-0 flex-1 truncate text-sm">{m.name}</span>
                            {m.seenAt && (
                                <span className="shrink-0 text-xs text-muted-foreground">
                                    <Timestamp at={m.seenAt} preset="relative" />
                                </span>
                            )}
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    return (
        <AppShell name="回覧板" icon={ClipboardCheck} href="/circulars">
            {children}
        </AppShell>
    );
}

CircularShow.layout = () => Layout;
