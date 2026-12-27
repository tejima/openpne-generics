import { Head, usePage } from '@inertiajs/react';
import { Printer, QrCode } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { AppShell } from '@/components/priv8-app-shell';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

interface Props extends PageProps {
    site: string;
    url: string;
    qr: string;
    maxUses: number | null;
    withoutEmail: boolean;
    expiresAt: string;
}

/** priv8: 招待リンクの貼り紙（App\Features\Priv8InvitePoster）。言葉を直して、そのまま印刷する。直した言葉は残さない */
export default function InvitePoster() {
    const { site, url, qr, maxUses, withoutEmail, expiresAt } = usePage<Props>().props;
    const { absolute } = useDateFormat();
    const [headline, setHeadline] = useState(`${site}に参加しませんか`);
    const [message, setMessage] = useState('お知らせや相談を、スマホで見られるようになります。');
    const local = ['localhost', '127.0.0.1'].includes(new URL(url).hostname);

    return (
        <>
            <Head title="招待の貼り紙" />
            <div className="mb-6 flex flex-col gap-4 print:hidden">
                {local && (
                    <p role="alert" className="rounded-xl border border-border bg-accent px-4 py-3 text-sm">
                        この SNS は、まだこのパソコンの外からは開けません。公開するとアドレスも QR コードも変わるので、刷るのは公開してからにしてください。
                    </p>
                )}
                <Field label="見出し" htmlFor="poster-headline">
                    <Input id="poster-headline" maxLength={60} value={headline} onChange={(e) => setHeadline(e.target.value)} />
                </Field>
                <Field label="ひとこと" htmlFor="poster-message">
                    <Textarea id="poster-message" rows={3} maxLength={200} value={message} onChange={(e) => setMessage(e.target.value)} />
                </Field>
                <p className="text-xs text-muted-foreground">
                    {maxUses === null ? '期限まで、何人でも使えます。' : `この QR コードで登録できるのは ${maxUses}人までです。`}
                    貼った場所を通る人は、だれでも登録できます。はがすときは、招待の画面でリンクも止めてください。
                </p>
                <Button onClick={() => window.print()}>
                    <Printer className="size-4" aria-hidden />
                    印刷する
                </Button>
            </div>

            {/* 刷る紙なので、画面が暗い色でも、白い紙に黒い字 */}
            <article aria-label="貼り紙" className="flex flex-col items-center gap-6 rounded-xl border border-border bg-white px-6 py-10 text-center text-black print:rounded-none print:border-0 print:py-0">
                <p className="text-3xl leading-snug text-balance wrap-anywhere [word-break:auto-phrase] print:text-5xl">{headline}</p>
                {message !== '' && <p className="text-lg leading-relaxed whitespace-pre-wrap wrap-anywhere print:text-2xl">{message}</p>}
                <img src={qr} alt="招待リンクの QR コード" className="w-64 max-w-full print:w-96" />
                <p className="text-base leading-relaxed print:text-xl">
                    スマホのカメラで読み取ると、登録の画面が開きます。
                    <br />
                    {withoutEmail ? '名前とパスワードを決めれば、すぐに使えます。' : 'メールアドレスを入れると、登録の案内が届きます。'}
                </p>
                <p className="text-sm print:text-base">
                    {absolute(expiresAt)} まで
                    <br />
                    <span className="break-all">{url}</span>
                </p>
            </article>
        </>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    return (
        <AppShell name="招待の貼り紙" icon={QrCode} href="/invite">
            {children}
        </AppShell>
    );
}

InvitePoster.layout = () => Layout;
