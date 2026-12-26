import { Head, Link, usePage } from '@inertiajs/react';
import { HandHeart, Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Avatar } from '@/components/avatar';
import { AppShell } from '@/components/priv8-app-shell';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import type { KitMemberRef } from '@/lib/priv8-kit';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { ItemForm } from './item-form';

interface Props extends PageProps {
    items: { id: number; title: string; photoUrl: string | null; lent: boolean; owner: KitMemberRef | null }[];
    groups: { id: number; name: string }[];
    who: 'friends' | 'mine' | null;
    group: number | null;
}

/** かしかりの入口。フリマのアプリと同じ、写真のます目。開いてすぐ、何があるかが見える */
export default function LendIndex() {
    const { items, groups, who, group } = usePage<Props>().props;
    const chips = [
        { label: 'すべて', href: '/lend', on: who === null && group === null },
        { label: 'フレンドの', href: '/lend?who=friends', on: who === 'friends' },
        ...groups.map((g) => ({ label: g.name, href: `/lend?group=${g.id}`, on: group === g.id })),
        { label: '自分の', href: '/lend?who=mine', on: who === 'mine' },
    ];

    return (
        <>
            <Head title="かしかり" />
            <nav aria-label="絞り込み" className="-mx-3 mb-4 flex gap-2 overflow-x-auto px-3 pb-1">
                {chips.map(({ label, href, on }) => (
                    <Link key={href} href={href} aria-current={on ? 'page' : undefined} className={cn('shrink-0 rounded-full border px-4 py-2 text-sm', on ? 'border-foreground bg-foreground text-background' : 'border-border hover:bg-accent')}>
                        {label}
                    </Link>
                ))}
            </nav>
            {items.length === 0 ? (
                <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed border-border px-6 py-14 text-center">
                    <HandHeart className="size-9 text-muted-foreground" aria-hidden />
                    <p>{who === 'friends' ? 'フレンドが出した物は、まだありません。' : 'まだ何もありません。'}</p>
                    <p className="text-sm text-muted-foreground">年に一度しか使わない物を、ひとつ出してみませんか。</p>
                    <NewItem groups={groups} />
                </div>
            ) : (
                <ul className="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-3 md:grid-cols-4">
                    {items.map((item) => (
                        <li key={item.id}>
                            <Link href={`/lend/${item.id}`} className="block rounded-xl">
                                <span className="relative block aspect-square overflow-hidden rounded-xl bg-muted">
                                    {item.photoUrl ? <img src={item.photoUrl} alt="" loading="lazy" className={cn('size-full object-cover', item.lent && 'opacity-50')} /> : <HandHeart className="absolute inset-0 m-auto size-9 text-muted-foreground" aria-hidden />}
                                    {item.lent && <span className="absolute top-2 left-2 rounded-full bg-background/90 px-2.5 py-1 text-xs">貸し出し中</span>}
                                </span>
                                <span className="mt-2 line-clamp-2 text-sm">{item.title}</span>
                                {item.owner && (
                                    <span className="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground">
                                        <Avatar id={item.owner.id} name={item.owner.name} src={item.owner.imageUrl} color={item.owner.avatarColor} isAi={item.owner.isAi} size="xs" decorative />
                                        <span className="truncate">{item.owner.name}</span>
                                    </span>
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}

function NewItem({ groups }: { groups: Props['groups'] }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button size="sm" shape="pill">
                    <Plus className="size-4" aria-hidden />
                    出す
                </Button>
            </DialogTrigger>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mb-3">
                        貸せる物を出す
                    </Heading>
                </DialogTitle>
                <ItemForm action="/lend" initial={{ title: '', description: '', audience: 'members', groupId: null }} photoUrl={null} groups={groups} submit="出す" />
            </DialogContent>
        </Dialog>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    const { groups } = usePage<Props>().props;

    return (
        <AppShell name="かしかり" icon={HandHeart} href="/lend" wide actions={<NewItem groups={groups} />}>
            {children}
        </AppShell>
    );
}

LendIndex.layout = () => Layout;
