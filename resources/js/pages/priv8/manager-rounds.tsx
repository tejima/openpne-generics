import { Head, Link, usePage } from "@inertiajs/react";
import { Heading } from "@/components/ui/heading";
import { Panel } from "@/components/ui/surface";
import { shortTime } from "@/pages/priv8/ai-manager-log";
import type { PageProps } from "@/types";

/**
 * priv8: 管理人が見回りで気になった書き込み（App\Features\Priv8Manager\Care\RoundsController）。サイト管理者だけが見る。
 * 管理人は消さない。開いて見て、消すかどうかは人が決める。
 */
interface Found {
    url: string;
    admin: string | null;
    kind: string;
    author: string;
    body: string;
    why: string;
    at: number;
}

interface RoundsProps extends PageProps {
    found: Found[];
    on: boolean;
}

export default function ManagerRounds() {
    const { found, on } = usePage<RoundsProps>().props;
    const title = "管理人の見回り";

    return (
        <>
            <Head title={title} />
            <Heading variant="page">{title}</Heading>

            <Panel bodyClassName="space-y-3">
                <p className="text-sm text-muted-foreground">
                    管理人（AI）が気になった書き込みです。まだ何も消していません。間違っていることもあるので、書き込みを見て決めてください。このページは、SNS
                    の管理者だけが開けます。
                </p>
                {!on && (
                    <p className="text-sm text-muted-foreground">
                        いまは見回りをしていません。管理人室で「見回りをして」と頼むと始まります。
                    </p>
                )}

                {found.length === 0 ? (
                    <p className="text-foreground">
                        気になる書き込みはありません。
                    </p>
                ) : (
                    <ul className="divide-y">
                        {found.map((post) => (
                            <li
                                key={`${post.kind}:${post.url}:${post.at}:${post.body}`}
                                className="space-y-2 py-4"
                            >
                                <p className="text-sm text-muted-foreground">
                                    {post.kind} ・ {post.author}さん ・{" "}
                                    {shortTime(
                                        new Date(post.at * 1000).toISOString(),
                                    )}
                                    に見つけました
                                </p>
                                <p className="break-words text-foreground">
                                    {post.body}
                                </p>
                                {post.why !== "" && (
                                    <p className="rounded bg-muted px-3 py-2 text-sm break-words">
                                        気になったわけ: {post.why}
                                    </p>
                                )}
                                <p className="flex flex-wrap gap-4 text-sm">
                                    <Link
                                        href={post.url}
                                        className="text-link hover:underline"
                                    >
                                        書き込みを開く
                                    </Link>
                                    {post.admin !== null && (
                                        <a
                                            href={post.admin}
                                            className="text-link hover:underline"
                                        >
                                            管理画面で消す
                                        </a>
                                    )}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}
