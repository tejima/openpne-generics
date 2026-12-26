import { Link } from "@inertiajs/react";
import { BookOpen, PenLine } from "lucide-react";
import { useEffect, useState } from "react";
import { KitTalkButton, useKitTalk } from "@/components/priv8-kit-talk";
import { Timestamp } from "@/components/timestamp";
import { fetchPlaceDiaries } from "./api";
import type { PlaceDiary } from "./types";

/**
 * その場所の「ここでの日記」と「この場所の日記を書く」（map-sns-diary-photos）。
 * 日記の本文にこの場所のリンクがあれば、ここに並ぶ（見られる日記だけ）。書く画面は、この場所のリンクを本文に入れて開く。
 */
export function PlaceDiaries({
    mapId,
    target,
    query,
}: {
    mapId: number;
    /** "feature:12"・"group:3"・"member:5" */
    target: string;
    /** この場所へのリンクの ?の後ろ（f=12・pin=group:3） */
    query: string;
}) {
    const talkOn = useKitTalk();
    const [diaries, setDiaries] = useState<PlaceDiary[] | null>(null);
    useEffect(() => {
        let live = true;
        setDiaries(null);
        fetchPlaceDiaries(mapId, target)
            .then((r) => live && setDiaries(r.diaries))
            .catch(() => live && setDiaries([]));
        return () => {
            live = false;
        };
    }, [mapId, target]);

    const link = `${window.location.origin}/map/${mapId}?${query}`;
    const write = `/diary/new?${new URLSearchParams({ body: `📍 ${link}\n\n` }).toString()}`;

    return (
        <section className="space-y-2">
            <div className="flex items-center gap-2">
                <h3 className="flex items-center gap-1.5 text-sm">
                    <BookOpen
                        className="size-4 text-muted-foreground"
                        aria-hidden
                    />
                    ここでの日記
                    {diaries && diaries.length > 0 && (
                        <span className="text-xs text-muted-foreground">
                            {diaries.length}
                        </span>
                    )}
                </h3>
                {talkOn ? (
                    // 行き先に日記もある（kit-to-sns）
                    <span className="ml-auto">
                        <KitTalkButton
                            href={`/map/${mapId}`}
                            share={`/map/${mapId}?${query}`}
                        />
                    </span>
                ) : (
                    <a
                        href={write}
                        className="ml-auto inline-flex items-center gap-1 rounded-full border border-border px-3 py-1 text-xs hover:bg-accent"
                    >
                        <PenLine className="size-3.5" aria-hidden />
                        この場所の日記を書く
                    </a>
                )}
            </div>
            {diaries === null ? (
                <p className="text-xs text-muted-foreground">読み込み中…</p>
            ) : diaries.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                    まだありません。書いた日記はここに並び、写真はマップの「みんなの写真」に出ます。
                </p>
            ) : (
                <ul className="space-y-2">
                    {diaries.map((d) => (
                        <li key={d.id}>
                            <Link
                                href={d.href}
                                className="block rounded-lg border border-border p-2 hover:bg-accent"
                            >
                                {d.photos.length > 0 && (
                                    <span className="mb-1.5 flex gap-1">
                                        {d.photos.map((src) => (
                                            <img
                                                key={src}
                                                src={src}
                                                alt=""
                                                loading="lazy"
                                                className="size-14 rounded-md object-cover"
                                            />
                                        ))}
                                    </span>
                                )}
                                <span className="block truncate text-sm">
                                    {d.title}
                                </span>
                                <span className="block truncate text-xs text-muted-foreground">
                                    {d.author.name}
                                    {d.createdAt && (
                                        <>
                                            {" ・ "}
                                            <Timestamp
                                                at={d.createdAt}
                                                preset="listStamp"
                                            />
                                        </>
                                    )}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
