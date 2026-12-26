import { Head, Link, router, usePage } from '@inertiajs/react';
import { HandHeart, Users } from 'lucide-react';
import type { ReactNode } from 'react';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { AppShell } from '@/components/priv8-app-shell';
import { KitTalk } from '@/components/priv8-kit-talk';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { UserText } from '@/components/user-text';
import type { KitMemberRef } from '@/lib/priv8-kit';
import type { PageProps } from '@/types';
import { type Audience, ItemForm } from './item-form';

interface Props extends PageProps {
    item: {
        id: number;
        title: string;
        description: string;
        photoUrl: string | null;
        audience: Audience;
        group: { id: number; name: string } | null;
        owner: KitMemberRef | null;
        lent: boolean;
        borrower: KitMemberRef | null;
    };
    isOwner: boolean;
    canAsk: boolean;
    asked: boolean;
    requests: KitMemberRef[];
    groups: { id: number; name: string }[];
}

/** 物の画面。写真 → 名前 → 持ち主 → することのボタン 1 つ → SNS での会話 */
export default function LendShow() {
    const { item, isOwner, canAsk, asked, requests, groups } = usePage<Props>().props;
    const confirm = useConfirm();
    const url = `/lend/${item.id}`;
    const remove = async () => {
        if (await confirm({ title: `「${item.title}」を消しますか`, description: '写真と、借りたいという返事も消えます。', confirmLabel: '消す', danger: true })) {
            router.post(`${url}/delete`);
        }
    };

    return (
        <>
            <Head title={item.title} />
            <div className="relative aspect-4/3 overflow-hidden rounded-2xl bg-muted">
                {item.photoUrl ? <img src={item.photoUrl} alt={item.title} className="size-full object-cover" /> : <HandHeart className="absolute inset-0 m-auto size-12 text-muted-foreground" aria-hidden />}
                {item.lent && <span className="absolute top-3 left-3 rounded-full bg-background/90 px-3 py-1 text-sm">貸し出し中</span>}
            </div>
            <Heading variant="display" className="mt-4">
                {item.title}
            </Heading>
            {item.owner && (
                <div className="mt-2">
                    <Person member={item.owner} note={item.group ? `${item.group.name} のメンバーに見せています` : item.audience === 'friends' ? 'フレンドだけに見せています' : item.audience === 'private' ? '自分だけに見えています' : undefined} />
                </div>
            )}
            {item.description !== '' && (
                <p className="mt-4 text-sm leading-relaxed whitespace-pre-wrap">
                    <UserText text={item.description} />
                </p>
            )}

            {!isOwner && (canAsk || asked) && (
                <Button className="mt-5 w-full" size="lg" shape="pill" variant={asked ? 'outline' : 'default'} onClick={() => router.post(`${url}/ask`)}>
                    {asked ? '返事を待っています（押すと取り消し）' : '借りたい'}
                </Button>
            )}
            {!isOwner && item.borrower && <p className="mt-5 rounded-xl bg-accent px-4 py-3 text-sm">あなたが借りています。受け渡しは、持ち主とのメッセージで決めてください。</p>}
            {isOwner && (
                <section aria-label="持ち主がすること" className="mt-5 rounded-xl border border-border p-4">
                    {item.lent ? (
                        <div className="flex flex-wrap items-center gap-3">
                            <div className="min-w-0 flex-1">{item.borrower ? <Person member={item.borrower} note="貸しています" /> : <p className="text-sm">貸しています</p>}</div>
                            <Button size="sm" shape="pill" onClick={() => router.post(`${url}/returned`)}>
                                返ってきた
                            </Button>
                        </div>
                    ) : requests.length === 0 ? (
                        <p className="text-sm text-muted-foreground">借りたい人が来ると、ここに並びます。</p>
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {requests.map((member) => (
                                <li key={member.id} className="flex items-center gap-3">
                                    <div className="min-w-0 flex-1">
                                        <Person member={member} note="借りたいそうです" />
                                    </div>
                                    <Button size="sm" shape="pill" onClick={() => router.post(`${url}/lend`, { member: member.id })}>
                                        貸す
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                    <div className="mt-3 flex gap-1 border-t border-border pt-2">
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button variant="ghost" size="sm" tone="muted">
                                    直す
                                </Button>
                            </DialogTrigger>
                            <DialogContent aria-describedby={undefined}>
                                <DialogTitle asChild>
                                    <Heading as="h2" variant="section" className="mb-3">
                                        直す
                                    </Heading>
                                </DialogTitle>
                                <ItemForm action={url} initial={{ title: item.title, description: item.description, audience: item.audience, groupId: item.group?.id ?? null }} photoUrl={item.photoUrl} groups={groups} submit="保存する" />
                            </DialogContent>
                        </Dialog>
                        <Button variant="ghost" size="sm" tone="muted" onClick={() => void remove()}>
                            消す
                        </Button>
                    </div>
                </section>
            )}

            {/* 会話はここに作らず、SNS のものを見せる */}
            <KitTalk href={url} className="mt-8" />
        </>
    );
}

/** 人は、いつも写真と名前で出し、押すと SNS のプロフィールへ */
function Person({ member, note }: { member: KitMemberRef; note?: ReactNode }) {
    return (
        <Link href={`/member/${member.id}`} className="flex min-w-0 items-center gap-2.5 rounded-lg hover:bg-accent">
            <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} decorative />
            <span className="min-w-0">
                <span className="block truncate text-sm">{member.name}</span>
                {note && (
                    <span className="flex items-center gap-1 text-xs text-muted-foreground">
                        <Users className="size-3 shrink-0" aria-hidden />
                        {note}
                    </span>
                )}
            </span>
        </Link>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    return (
        <AppShell name="かしかり" icon={HandHeart} href="/lend">
            {children}
        </AppShell>
    );
}

LendShow.layout = () => Layout;
