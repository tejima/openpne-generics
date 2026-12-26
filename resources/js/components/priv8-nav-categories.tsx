import { Link } from '@inertiajs/react';
import { BodyLink } from '@/components/body-link';
import { ChevronRight, ExternalLink, FolderOpen } from 'lucide-react';
import { isActiveLink, type Priv8NavCategory } from '@/lib/priv8-nav-menu';
import { cn } from '@/lib/utils';

/**
 * priv8: ナビの、運営者が作るカテゴリー。見出しを押すと下のリンクを畳める。外のサイトは BodyLink の
 * 決まりどおり新しいタブで開き、このサイトの中は Inertia で移る。
 */
export function Priv8NavCategories({ categories, url, onNavigate }: { categories: Priv8NavCategory[]; url: string; onNavigate?: () => void }) {
    return (
        <>
            {categories.map((category, c) => (
                <li key={`priv8-nav-${c}`}>
                    <details open className="group/category">
                        <summary className="flex min-h-11 cursor-pointer list-none items-center gap-3 rounded-full px-3 text-base text-muted-foreground transition hover:bg-accent [&::-webkit-details-marker]:hidden">
                            <span aria-hidden className="flex size-5 shrink-0 items-center justify-center">
                                {category.icon ?? <FolderOpen className="size-5" />}
                            </span>
                            <span className="flex-1 truncate">{category.title}</span>
                            <ChevronRight aria-hidden className="size-4 shrink-0 transition group-open/category:rotate-90" />
                        </summary>
                        <ul className="mt-0.5 mb-1 ml-3 flex flex-col gap-0.5">
                            {category.links.map((link, l) => {
                                const active = isActiveLink(link, url);
                                const row = cn(
                                    'flex min-h-9 items-center gap-2 rounded-full pr-2 pl-10 text-sm transition',
                                    active ? 'bg-accent text-foreground' : 'text-muted-foreground hover:bg-accent',
                                );

                                return (
                                    <li key={l}>
                                        {link.external ? (
                                            // 新しいタブで開くのは BodyLink の決まりに任せる
                                            <BodyLink href={link.url} className={row}>
                                                <span className="min-w-0 flex-1 truncate">{link.label}</span>
                                                <ExternalLink className="size-3 shrink-0" aria-hidden />
                                            </BodyLink>
                                        ) : (
                                            <Link href={link.url} aria-current={active ? 'page' : undefined} className={row} onClick={onNavigate}>
                                                <span className="min-w-0 flex-1 truncate">{link.label}</span>
                                            </Link>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </details>
                </li>
            ))}
        </>
    );
}
