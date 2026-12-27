import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, ChevronRight, ClipboardCheck, Send } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { Avatar } from '@/components/avatar';
import { AppShell } from '@/components/priv8-app-shell';
import { Timestamp } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import type { PageProps } from '@/types';
import type { CircularRow } from './types';

/** waiting は、まだ見ていない人の数。回した側にだけ渡る */
type ListedCircular = CircularRow & { waiting: number | null };

interface Props extends PageProps {
    circulars: ListedCircular[];
    canSendAll: boolean;
    groups: { id: number; name: string }[];
}

/** priv8: 回覧板の入口。まだ見ていないものが、いちばん上に大きく並ぶ */
export default function CircularsIndex() {
    const { circulars } = usePage<Props>().props;
    const waiting = circulars.filter((c) => c.mine === 'waiting');
    const rest = circulars.filter((c) => c.mine !== 'waiting');

    return (
        <>
            <Head title="回覧板" />
            {circulars.length === 0 ? (
                <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed border-border px-6 py-14 text-center">
                    <ClipboardCheck className="size-9 text-muted-foreground" aria-hidden />
                    <p>まだ何も回っていません。</p>
                    <p className="text-sm text-muted-foreground">回ってきたら、読んで「見ました」を押します。だれがまだかは、回した人に分かります。</p>
                    <NewCircular />
                </div>
            ) : (
                <>
                    {waiting.length > 0 && (
                        <section className="mb-8">
                            <Heading as="h2" variant="section" className="mb-3">
                                まだ見ていない回覧 {waiting.length}件
                            </Heading>
                            <Rows circulars={waiting} />
                        </section>
                    )}
                    {rest.length > 0 && (
                        <section>
                            <Heading as="h2" variant="label" className="mb-2">
                                これまでの回覧
                            </Heading>
                            <Rows circulars={rest} />
                        </section>
                    )}
                </>
            )}
        </>
    );
}

function Rows({ circulars }: { circulars: ListedCircular[] }) {
    return (
        <ul className="overflow-hidden rounded-xl border border-border bg-card">
            {circulars.map((c) => (
                <li key={c.id} className="border-b border-border last:border-b-0">
                    <Link href={`/circulars/${c.id}`} className="flex min-h-16 items-center gap-3 px-4 py-3 hover:bg-accent">
                        {c.owner ? (
                            <Avatar id={c.owner.id} name={c.owner.name} src={c.owner.imageUrl} color={c.owner.avatarColor} isAi={c.owner.isAi} decorative />
                        ) : (
                            <ClipboardCheck className="size-8 shrink-0 text-muted-foreground" aria-hidden />
                        )}
                        <span className="min-w-0 flex-1">
                            <span className="line-clamp-2">{c.title}</span>
                            <span className="block truncate text-xs text-muted-foreground">
                                {c.group && `${c.group.name}・`}
                                <Timestamp at={c.at} preset="relative" />・{c.seen}人が見ました{c.waiting !== null && c.waiting > 0 && `・あと ${c.waiting}人`}
                            </span>
                        </span>
                        {c.mine === 'waiting' ? (
                            <span className="shrink-0 rounded-full bg-primary px-3 py-1 text-xs text-primary-foreground">読む</span>
                        ) : c.mine === 'seen' ? (
                            <span className="flex shrink-0 items-center gap-1 text-xs text-muted-foreground">
                                <CheckCircle2 className="size-4" aria-hidden />
                                見ました
                            </span>
                        ) : (
                            <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                        )}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

/** 回す窓。回せる人にだけ出る */
function NewCircular() {
    const { canSendAll, groups } = usePage<Props>().props;
    const form = useForm<{ title: string; body: string; groupId: number | null }>({ title: '', body: '', groupId: canSendAll ? null : (groups[0]?.id ?? null) });
    if (!canSendAll && groups.length === 0) {
        return null;
    }
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/circulars');
    };

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button size="sm" shape="pill">
                    <Send className="size-4" aria-hidden />
                    回す
                </Button>
            </DialogTrigger>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mb-3">
                        回覧を回す
                    </Heading>
                </DialogTitle>
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <Field label="回す相手" htmlFor="circular-to" error={form.errors.groupId}>
                        <Select id="circular-to" value={form.data.groupId ?? ''} onChange={(e) => form.setData('groupId', e.target.value === '' ? null : Number(e.target.value))}>
                            {canSendAll && <option value="">メンバー全員</option>}
                            {groups.map((g) => (
                                <option key={g.id} value={g.id}>
                                    {g.name}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field label="題" htmlFor="circular-title" error={form.errors.title}>
                        <Input
                            id="circular-title"
                            required
                            maxLength={200}
                            value={form.data.title}
                            onChange={(e) => {
                                form.setData('title', e.target.value);
                                form.clearErrors('title');
                            }}
                        />
                    </Field>
                    <Field label="本文" htmlFor="circular-body" error={form.errors.body}>
                        <Textarea
                            id="circular-body"
                            required
                            rows={8}
                            maxLength={10000}
                            value={form.data.body}
                            onChange={(e) => {
                                form.setData('body', e.target.value);
                                form.clearErrors('body');
                            }}
                        />
                    </Field>
                    <p className="text-xs text-muted-foreground">回すと、相手の全員に通知が届きます。回したあとは書き直せないので、間違えたら消して、もう一度回してください。</p>
                    <Button type="submit" loading={form.processing}>
                        回す
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    const { circulars } = usePage<Props>().props;

    return (
        // 何も無いときは、真ん中のボタンだけにする
        <AppShell name="回覧板" icon={ClipboardCheck} href="/circulars" actions={circulars.length > 0 && <NewCircular />}>
            {children}
        </AppShell>
    );
}

CircularsIndex.layout = () => Layout;
