import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { xsrfHeader } from '@/lib/csrf';
import type { PageProps } from '@/types';

/**
 * priv8: Flow のお知らせのメールの受け取り方（flow-announcements-proto、App\Features\Priv8Flow\FlowAnnouncementController::mail）。
 * メールは「レシート」（記録用の写し）。受け取るかを選べ、受信箱を飛ばしてラベルを付ける Gmail のフィルタの作り方と、
 * 読み込めるフィルタのファイル（mailFilters.xml）、迷惑メールに入ったときの戻し方を案内する（2026-12-24）。
 */
interface MailProps extends PageProps {
    mail: boolean;
    from: string;
    site: string;
    subjectPrefix: string;
}

export default function FlowAnnouncementMail() {
    const { mail, from, site, subjectPrefix } = usePage<MailProps>().props;
    const [enabled, setEnabled] = useState(mail);
    const [saving, setSaving] = useState(false);
    const title = 'お知らせのメール';

    const save = async (next: boolean) => {
        setSaving(true);
        const res = await fetch('/flow/announcements/mail', {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ enabled: next }),
        });
        if (res.ok) setEnabled(next);
        setSaving(false);
    };

    return (
        <>
            <Head title={title} />
            <Heading variant="page">{title}</Heading>
            <Panel bodyClassName="space-y-6">
                <section className="space-y-2">
                    <p>
                        {site} のお知らせ（Flow の @everyone）は、サイトの全員にプッシュとメールで届きます。ふつうのトークの通知を切っていても届きます。
                        メールは記録用の写しで、本文を省かずに、元の書き込みへのリンクと一緒に送ります。
                    </p>
                    <label className="flex items-center gap-2">
                        <Checkbox checked={enabled} disabled={saving} onChange={(e) => void save(e.currentTarget.checked)} />
                        お知らせをメールでも受け取る
                    </label>
                    <p className="text-muted-foreground">止めても、通知の一覧・プッシュ・Flow の上の帯には、これまでどおり出ます。メールの下の「受け取らない」からも止められます。</p>
                </section>

                <section className="space-y-2">
                    <Heading as="h2" variant="section" divided>
                        受信箱を飛ばしてラベルを付けるには（Gmail）
                    </Heading>
                    <p>お知らせのメールは、いつも同じ形で届きます。</p>
                    <ul className="list-disc space-y-1 pl-5">
                        <li>
                            送り主: <code>{from}</code>
                        </li>
                        <li>
                            件名の頭: <code>{subjectPrefix}</code>
                        </li>
                        <li>
                            List-Id: <code>announcements</code>（メールを読む AI や振り分けで使えます）
                        </li>
                    </ul>
                    <Heading as="h3" variant="minor">いちばん簡単: フィルタのファイルを読み込む</Heading>
                    <ol className="list-decimal space-y-1 pl-5">
                        <li>
                            <a href="/flow/announcements/mailFilters.xml" className="text-link hover:underline">
                                mailFilters.xml を保存する
                            </a>
                        </li>
                        <li>パソコンの Gmail で、右上の歯車 → 「すべての設定を表示」→「フィルタとブロック中のアドレス」を開く</li>
                        <li>下の「フィルタをインポート」→ 保存したファイルを選ぶ →「ファイルを開く」→「フィルタを作成」</li>
                    </ol>
                    <p className="text-muted-foreground">受信箱を飛ばし（アーカイブ）、ラベル「{site}/お知らせ」を付け、迷惑メールにしないフィルタができます。</p>
                    <Heading as="h3" variant="minor">手で作るとき</Heading>
                    <ol className="list-decimal space-y-1 pl-5">
                        <li>Gmail の検索窓の右のボタンを押し、「From」に送り主、「件名」に件名の頭を入れる</li>
                        <li>「フィルタを作成」→「受信トレイをスキップ」「ラベルを付ける」「迷惑メールにしない」に印を付けて作成</li>
                    </ol>
                </section>

                <section className="space-y-2">
                    <Heading as="h2" variant="section" divided>
                        迷惑メールに入ったとき
                    </Heading>
                    <ul className="list-disc space-y-1 pl-5">
                        <li>迷惑メールのフォルダでそのメールを開き、「迷惑メールではないことを報告」を押す</li>
                        <li>
                            送り主 <code>{from}</code> を連絡先に入れておくと、迷惑メールに入りにくくなります
                        </li>
                        <li>上のフィルタ（「迷惑メールにしない」付き）を作っておくのも効きます</li>
                    </ul>
                </section>
            </Panel>
        </>
    );
}
