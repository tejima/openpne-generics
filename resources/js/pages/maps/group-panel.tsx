import { Link } from "@inertiajs/react";
import {
    History,
    LocateFixed,
    Mail,
    MessagesSquare,
    Move,
    Undo2,
    UserRound,
    Users,
    X,
} from "lucide-react";
import { Avatar } from "@/components/avatar";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import { dummyLandscape } from "@/lib/priv8-basic-page";
import { MapTagCopy } from "./map-tag-copy";
import { PlaceDiaries } from "./place-diaries";
import type { EntityPin } from "./types";

interface Props {
    mapId: number;
    group: EntityPin;
    flowOn: boolean;
    busy: boolean;
    onClose: () => void;
    onFocus: () => void;
    onPlace: () => void;
    onMove: () => void;
    onUnplace: () => void;
    onHistory: () => void;
}

/**
 * グループ・メンバーのピンの詳細。グループはグループのページ・Flow、メンバーはプロフィール・メッセージへの入口と、
 * 置く・動かす・未配置に戻す。
 */
export function GroupPanel({
    mapId,
    group,
    flowOn,
    busy,
    onClose,
    onFocus,
    onPlace,
    onMove,
    onUnplace,
    onHistory,
}: Props) {
    return (
        <div className="space-y-4">
            <div className="flex items-start gap-3">
                {group.kind === "member" ? (
                    <Avatar
                        id={group.id}
                        name={group.name}
                        src={group.imageUrl}
                        color={group.avatarColor ?? null}
                        isAi={group.isAi ?? false}
                        size="lg"
                        decorative
                    />
                ) : (
                    <img
                        src={group.imageUrl ?? dummyLandscape(group.id)}
                        alt=""
                        className="size-16 shrink-0 rounded-full border border-border object-cover"
                    />
                )}
                <div className="min-w-0 flex-1">
                    <Heading as="h2" variant="group" className="break-words">
                        {group.name}
                    </Heading>
                    <p className="mt-0.5 flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                        {group.kind === "member" ? (
                            <span>
                                メンバー{group.isMember ? "（自分）" : ""}
                            </span>
                        ) : (
                            <>
                                <span>グループ</span>
                                <span>・メンバー {group.memberCount}</span>
                            </>
                        )}
                        <span>
                            ・{group.position ? "地図に置いてある" : "未配置"}
                        </span>
                    </p>
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="閉じる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>

            <MapTagCopy
                name={group.name}
                query={`pin=${group.kind}:${group.id}`}
            />

            {group.description && (
                <p className="line-clamp-4 whitespace-pre-wrap break-words text-sm leading-relaxed">
                    {group.description}
                </p>
            )}

            {group.kind === "member" ? (
                <div className="flex flex-col gap-2">
                    <Link
                        href={`/m${group.id}`}
                        className="flex items-center gap-2 rounded-lg border border-border px-3 py-2.5 text-sm hover:bg-accent"
                    >
                        <UserRound
                            className="size-4 text-primary"
                            aria-hidden
                        />
                        プロフィールへ
                    </Link>
                    {!group.isMember && (
                        <Link
                            href={`/messages/${group.id}`}
                            className="flex items-center gap-2 rounded-lg border border-border px-3 py-2.5 text-sm hover:bg-accent"
                        >
                            <Mail className="size-4 text-primary" aria-hidden />
                            メッセージを送る
                        </Link>
                    )}
                </div>
            ) : (
                <div className="flex flex-col gap-2">
                    <Link
                        href={`/g${group.id}`}
                        className="flex items-center gap-2 rounded-lg border border-border px-3 py-2.5 text-sm hover:bg-accent"
                    >
                        <Users className="size-4 text-primary" aria-hidden />
                        グループのページへ
                    </Link>
                    {flowOn && (
                        <Link
                            href={`/flow/${group.id}`}
                            className="flex items-center gap-2 rounded-lg border border-border px-3 py-2.5 text-sm hover:bg-accent"
                        >
                            <MessagesSquare
                                className="size-4 text-primary"
                                aria-hidden
                            />
                            Flow で話す
                        </Link>
                    )}
                </div>
            )}

            <div className="flex flex-wrap gap-2 border-t border-border pt-3">
                {group.position && (
                    <Button size="sm" variant="outline" onClick={onFocus}>
                        <LocateFixed className="size-4" aria-hidden />
                        地図で見る
                    </Button>
                )}
                {group.canMove &&
                    (group.position ? (
                        <>
                            <Button size="sm" onClick={onMove} disabled={busy}>
                                <Move className="size-4" aria-hidden />
                                位置を動かす
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={onUnplace}
                                loading={busy}
                            >
                                <Undo2 className="size-4" aria-hidden />
                                未配置に戻す
                            </Button>
                        </>
                    ) : (
                        <Button size="sm" onClick={onPlace} disabled={busy}>
                            <Move className="size-4" aria-hidden />
                            地図に置く
                        </Button>
                    ))}
                <Button size="sm" variant="ghost" onClick={onHistory}>
                    <History className="size-4" aria-hidden />
                    履歴
                </Button>
            </div>

            <PlaceDiaries
                mapId={mapId}
                target={`${group.kind}:${group.id}`}
                query={`pin=${group.kind}:${group.id}`}
            />
        </div>
    );
}
