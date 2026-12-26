import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { HashTextarea } from '@/components/compose/priv8-hash-picker';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { Column, Section } from './basic-page';

/**
 * priv8: ナビの「リンク集」とトップの「SNSリンク集」を書く画面（App\Features\Priv8Nav\LinkPageController）。管理者だけ。
 */
interface LinkPageProps extends PageProps {
    pageKey: string;
    pages: { key: string; title: string }[];
    /** リンクの出る場所（「トップページ」「メニュー」） */
    place: string;
    body: string;
    version: number;
    report: { count: number; problems: string[] };
}

export default function LinkPage() {
    const p = usePage<LinkPageProps>().props;

    return (
        <Column>
            <Head title={p.pages.find((page) => page.key === p.pageKey)?.title ?? 'リンク集'} />
            <nav className="flex gap-2" aria-label="書くリンク集">
                {p.pages.map((page) => (
                    <Link
                        key={page.key}
                        href={`/priv8/links/${page.key}`}
                        aria-current={page.key === p.pageKey ? 'page' : undefined}
                        className={cn('rounded-full border border-border px-3 py-1.5 text-sm hover:bg-accent', page.key === p.pageKey && 'bg-accent')}
                    >
                        {page.title}
                    </Link>
                ))}
            </nav>
            {/* 保存で版が進んだら、欄を新しい中身で作り直す */}
            <Editor key={`${p.pageKey}-${p.version}`} {...p} />
        </Column>
    );
}

function Editor({ pageKey, place, body, version, report }: LinkPageProps) {
    const form = useForm({ body, version });

    return (
        <Section title={`${place}に出るリンク ${report.count}`}>
            <form
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(`/priv8/links/${pageKey}`, { preserveScroll: true });
                }}
            >
                <p className="text-sm text-muted-foreground">
                    「## 見出し」がまとまりになります。その下に「#グループ」「#ページの題」「@メンバー」か「[名前](/map/1)」を書くと、リンクになります。
                </p>
                {report.problems.length > 0 && (
                    <ul className="list-disc rounded-md bg-muted py-2 pl-7 pr-3 text-sm">
                        {report.problems.map((problem) => (
                            <li key={problem}>{problem}</li>
                        ))}
                    </ul>
                )}
                <HashTextarea aria-label="リンク集の中身" rows={16} value={form.data.body} onChange={(value) => form.setData('body', value)} />
                {form.errors.body && (
                    <p role="alert" className="text-sm text-destructive">
                        {form.errors.body}
                    </p>
                )}
                <div>
                    <Button type="submit" loading={form.processing}>
                        保存
                    </Button>
                </div>
            </form>
        </Section>
    );
}
