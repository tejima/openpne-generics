import { Check, MessageCircle, X } from "lucide-react";
import { type ReactNode, useState } from "react";
import { Timestamp } from "@/components/timestamp";
import { Heading } from "@/components/ui/heading";
import { cn } from "@/lib/utils";
import { listNotes, type NoteSort, type NoteTab } from "./note-list";
import type { MapNote } from "./types";

/** 付箋の一覧（map-note-list）。まだ／解決済みで分けて並べ、押すとその付箋を地図の上で開く。 */
export function NoteListPanel({
    notes,
    onPick,
    onClose,
}: {
    notes: MapNote[];
    onPick: (note: MapNote) => void;
    onClose: () => void;
}) {
    const [tab, setTab] = useState<NoteTab>("open");
    const [sort, setSort] = useState<NoteSort>("new");
    const resolvedCount = notes.filter((n) => n.resolvedAt !== null).length;
    const list = listNotes(notes, tab, sort);

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <Heading as="h2" variant="section">
                    付箋の一覧
                </Heading>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="閉じる"
                    className="rounded-full p-1 text-muted-foreground hover:bg-accent"
                >
                    <X className="size-5" />
                </button>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex gap-1">
                    <Choice
                        active={tab === "open"}
                        onClick={() => setTab("open")}
                    >
                        まだ {notes.length - resolvedCount}
                    </Choice>
                    <Choice
                        active={tab === "resolved"}
                        onClick={() => setTab("resolved")}
                    >
                        解決済み {resolvedCount}
                    </Choice>
                </div>
                <div className="flex gap-1">
                    <Choice
                        active={sort === "new"}
                        onClick={() => setSort("new")}
                    >
                        新しい順
                    </Choice>
                    <Choice
                        active={sort === "replies"}
                        onClick={() => setSort("replies")}
                    >
                        返信の多い順
                    </Choice>
                </div>
            </div>

            {list.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {tab === "open"
                        ? "まだの付箋はありません"
                        : "解決した付箋はありません"}
                </p>
            )}
            <ul className="divide-y divide-border">
                {list.map((n) => (
                    <li key={n.id}>
                        <button
                            type="button"
                            onClick={() => onPick(n)}
                            className="block w-full rounded-md px-2 py-2.5 text-left hover:bg-accent"
                        >
                            <span className="line-clamp-2 break-words text-sm">
                                {n.body}
                            </span>
                            <span className="mt-1 flex items-center gap-2 text-xs text-muted-foreground">
                                <span className="truncate">
                                    {n.author?.name ?? "退会したメンバー"}
                                </span>
                                {n.createdAt && (
                                    <Timestamp
                                        at={n.createdAt}
                                        preset="listStamp"
                                        className="shrink-0"
                                    />
                                )}
                                {n.replies.length > 0 && (
                                    <span className="flex shrink-0 items-center gap-1">
                                        <MessageCircle
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                        <span className="sr-only">返信</span>
                                        {n.replies.length}
                                    </span>
                                )}
                                {n.resolvedAt !== null && (
                                    <Check
                                        className="size-3.5 shrink-0"
                                        aria-hidden
                                    />
                                )}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Choice({
    active,
    onClick,
    children,
}: {
    active: boolean;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                "rounded-md px-2 py-1 text-xs text-muted-foreground hover:bg-accent",
                active && "bg-accent text-foreground",
            )}
        >
            {children}
        </button>
    );
}
