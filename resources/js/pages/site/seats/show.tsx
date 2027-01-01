import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Armchair, Plus, Search } from 'lucide-react';
import { type FormEvent, type ReactNode, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { AppShell } from '@/components/priv8-app-shell';
import { KitTalk } from '@/components/priv8-kit-talk';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import type { KitMemberRef } from '@/lib/priv8-kit';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

interface Seat {
    id: number;
    /** 卒業のときの名前 */
    name: string;
    person: KitMemberRef | null;
    mine: boolean;
    iKnow: boolean;
    clue: boolean;
    /** 幹事にだけ届く */
    knownBy: KitMemberRef[];
}

interface Props extends PageProps {
    room: { id: number; title: string; group: string };
    seats: Seat[];
    isOwner: boolean;
    canSit: boolean;
    open: number | null;
}

/** 座席表（App\Site\Seats）: 来た人の席には顔、まだの人の席は空いたまま */
export default function SeatsShow() {
    const { room, seats, isOwner, canSit, open } = usePage<Props>().props;
    const [picked, setPicked] = useState<number | null>(open);
    const [adding, setAdding] = useState(false);
    const seat = seats.find((s) => s.id === picked) ?? null;
    const here = seats.filter((s) => s.person !== null).length;
    const sitting = seats.some((s) => s.mine);

    return (
        <>
            <Head title={`${room.title}の座席表`} />
            <div className="rounded-2xl bg-primary px-5 py-6 text-center text-primary-foreground">
                <h1 className="text-2xl">{room.title}</h1>
                {seats.length > 0 && (
                    <p className="mt-1 text-sm" role="status">
                        {here} 人が来ています{here < seats.length ? ` ・ あと ${seats.length - here} 人` : '。全員そろいました！'}
                    </p>
                )}
            </div>
            {seats.length > 0 && !sitting && canSit && <p className="mt-4 text-center">自分の席を押して、座ってください</p>}
            {seats.length > 0 && sitting && here < seats.length && <p className="mt-4 text-center text-sm text-muted-foreground">空いている席の人の連絡先を知っていたら、押して教えてください</p>}
            {seats.length === 0 && <p className="mt-6 text-center text-sm text-muted-foreground">{isOwner ? '卒業のときの名前を貼ると、席が並びます。' : 'まだ席がありません。幹事が名前を並べるのを待っています。'}</p>}
            <ul className="mt-5 grid grid-cols-4 gap-2 sm:grid-cols-6 sm:gap-3">
                {seats.map((s) => (
                    <li key={s.id}>
                        <Desk seat={s} onPick={() => setPicked(s.id)} />
                    </li>
                ))}
            </ul>
            {isOwner && (
                <div className="mt-6 text-center">
                    <Button variant={seats.length === 0 ? 'default' : 'outline'} shape="pill" onClick={() => setAdding(true)}>
                        <Plus className="size-4" aria-hidden />
                        {seats.length === 0 ? '名前を並べる' : '名前を足す'}
                    </Button>
                </div>
            )}
            <p className="mt-6 text-center text-xs text-muted-foreground">この座席表が見えるのは、「{room.group}」のグループの人だけです。</p>
            <KitTalk href={`/seats/${room.id}`} className="mt-8" />

            <Dialog open={seat !== null} onOpenChange={(on) => !on && setPicked(null)}>
                <DialogContent>{seat && <SeatPanel key={seat.id} seat={seat} isOwner={isOwner} canSit={canSit} sitting={sitting} onClose={() => setPicked(null)} />}</DialogContent>
            </Dialog>
            <Dialog open={adding} onOpenChange={setAdding}>
                <DialogContent>
                    <AddNames room={room.id} onDone={() => setAdding(false)} />
                </DialogContent>
            </Dialog>
        </>
    );
}

function Desk({ seat, onPick }: { seat: Seat; onPick: () => void }) {
    return (
        <button
            type="button"
            onClick={onPick}
            className={cn(
                'flex size-full min-h-24 flex-col items-center gap-1 rounded-xl border px-1 py-2 text-center hover:bg-accent',
                seat.person ? 'border-border bg-card' : 'border-dashed border-input',
                seat.mine && 'ring-2 ring-primary',
            )}
        >
            {seat.person ? (
                <Avatar id={seat.person.id} isAi={seat.person.isAi} name={seat.person.name} src={seat.person.imageUrl} color={seat.person.avatarColor} size="md" />
            ) : (
                <span className="flex size-10 items-center justify-center text-muted-foreground">{seat.clue ? <Search className="size-5 text-primary" aria-hidden /> : <Armchair className="size-5" aria-hidden />}</span>
            )}
            <span className={cn('w-full text-xs leading-tight break-words', !seat.person && 'text-muted-foreground')}>{seat.name}</span>
            {seat.person && seat.person.name !== seat.name && <span className="w-full text-xs leading-tight break-words text-muted-foreground">いま {seat.person.name}</span>}
            {!seat.person && seat.clue && <span className="text-xs leading-tight text-primary">手がかりあり</span>}
        </button>
    );
}

function SeatPanel({ seat, isOwner, canSit, sitting, onClose }: { seat: Seat; isOwner: boolean; canSit: boolean; sitting: boolean; onClose: () => void }) {
    const confirm = useConfirm();
    const url = `/seats/seat/${seat.id}`;
    const form = useForm({ name: seat.name });
    const [problem, setProblem] = useState<string | null>(null);
    const send = (act: string, close = true) => router.post(`${url}/${act}`, {}, { preserveScroll: true, onSuccess: () => close && onClose(), onError: (errors) => setProblem(Object.values(errors)[0] ?? null) });
    const rename = (event: FormEvent) => {
        event.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: onClose });
    };
    const remove = async () => {
        if (await confirm({ title: `「${seat.name}」さんの席を外しますか`, description: '座席表から名前が消えます。本人から「のせないで」と言われたときも、ここから外せます。', confirmLabel: '外す', danger: true })) {
            send('delete');
        }
    };

    return (
        <div className="flex flex-col gap-4">
            <div>
                <DialogTitle>{seat.name}</DialogTitle>
                <DialogDescription>{seat.person ? 'SNS に来ています' : 'まだ空いている席です'}</DialogDescription>
            </div>
            {seat.person && <Person person={seat.person} href={`/member/${seat.person.id}`} note="プロフィールを見る" />}
            {seat.mine && (
                <Button variant="outline" onClick={() => send('leave')}>
                    席を立つ
                </Button>
            )}
            {!seat.person && canSit && (
                <>
                    <Button variant={seat.iKnow || !sitting ? 'outline' : 'default'} className={sitting ? undefined : 'order-last'} onClick={() => send('know', false)}>
                        {seat.iKnow ? '知ってるよ、と伝えました（押すと取り消し）' : 'この人の連絡先、知ってるよ'}
                    </Button>
                    <p className={cn('text-xs text-muted-foreground', !sitting && 'order-last')}>「知ってるよ」と言ったことは、幹事にだけ伝わります。電話番号やメールアドレスは、ここに書かないでください。</p>
                    <Button variant={sitting ? 'ghost' : 'default'} onClick={() => send('sit')}>
                        {sitting ? 'ここが私の席（移る）' : 'ここが私の席'}
                    </Button>
                </>
            )}
            {problem && <p className="text-sm text-destructive">{problem}</p>}
            {isOwner && !seat.person && seat.knownBy.length > 0 && (
                <div>
                    <p className="text-sm">知っている人（幹事にだけ見えます）</p>
                    <ul className="mt-2 space-y-2">
                        {seat.knownBy.map((person) => (
                            <li key={person.id}>
                                <Person person={person} href={`/message/chain/${person.id}`} note="メッセージで聞く" />
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {isOwner && (
                <details className="border-t border-border pt-3 text-sm">
                    <summary className="cursor-pointer text-muted-foreground">この席を直す（幹事）</summary>
                    <form onSubmit={rename} className="mt-3 flex items-end gap-2">
                        <Field label="卒業のときの名前" error={form.errors.name} className="flex-1">
                            <Input value={form.data.name} maxLength={50} onChange={(e) => (form.setData('name', e.target.value), form.clearErrors('name'))} />
                        </Field>
                        <Button type="submit" variant="outline">
                            直す
                        </Button>
                    </form>
                    <div className="mt-3 flex gap-2">
                        {seat.person && !seat.mine && (
                            <Button variant="outline" onClick={() => send('leave')}>
                                席を空ける
                            </Button>
                        )}
                        <Button variant="outline" onClick={() => void remove()}>
                            席を外す
                        </Button>
                    </div>
                </details>
            )}
        </div>
    );
}

function Person({ person, href, note }: { person: KitMemberRef; href: string; note: string }) {
    return (
        <Link href={href} className="flex items-center gap-3 rounded-xl border border-border bg-card p-3 hover:bg-accent">
            <Avatar id={person.id} isAi={person.isAi} name={person.name} src={person.imageUrl} color={person.avatarColor} size="md" />
            <span className="min-w-0">
                <span className="block truncate">{person.name}</span>
                <span className="block text-xs text-muted-foreground">{note}</span>
            </span>
        </Link>
    );
}

function AddNames({ room, onDone }: { room: number; onDone: () => void }) {
    const form = useForm({ names: '' });
    const send = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/seats/${room}/names`, { onSuccess: onDone });
    };

    return (
        <form onSubmit={send} className="flex flex-col gap-4">
            <DialogTitle>名前を並べる</DialogTitle>
            <DialogDescription>卒業のときの名前を、1 行に 1 人ずつ。名簿から、まとめて貼れます。</DialogDescription>
            <Field label="名前" error={form.errors.names}>
                <Textarea value={form.data.names} rows={10} placeholder={'佐藤 花子\n鈴木 一郎'} onChange={(e) => (form.setData('names', e.target.value), form.clearErrors('names'))} />
            </Field>
            <p className="text-xs text-muted-foreground">まだ SNS に来ていない人の名前も並びます。見えるのは、このグループの人だけです。住所や電話番号は書かないでください。</p>
            <Button type="submit" disabled={form.processing}>
                席を並べる
            </Button>
        </form>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    return (
        <AppShell name="座席表" icon={Armchair} href="/seats">
            {children}
        </AppShell>
    );
}

SeatsShow.layout = () => Layout;
