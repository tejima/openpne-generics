/** priv8: 公開する前に招待の画面を開いた人への断り。招待リンクは、いま開いているアドレス（localhost）で作られるため（2026-12-28） */
export function InviteLocalNote({ hostname = window.location.hostname }: { hostname?: string }) {
    if (!['localhost', '127.0.0.1'].includes(hostname)) {
        return null;
    }

    return (
        <p role="alert" className="rounded-xl border border-border bg-accent px-4 py-3 text-sm">
            この SNS は、まだこのパソコンの中だけで動いています。いま作る招待リンクは、ほかの人のスマホやパソコンでは開けません。先に、管理人に「公開して」と頼んでください。公開してアドレスが決まってから、この画面で招待リンクを作ります。
        </p>
    );
}
