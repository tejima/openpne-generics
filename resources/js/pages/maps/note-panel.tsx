import {
    ArrowLeft,
    Check,
    CornerDownRight,
    Crosshair,
    RotateCcw,
    StickyNote,
    Trash2,
    X,
} from "lucide-react";
import { type FormEvent, useState } from "react";
import { Avatar } from "@/components/avatar";
import { useConfirm } from "@/components/confirm-dialog";
import { Timestamp } from "@/components/timestamp";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { UserText } from "@/components/user-text";
import {
    createNote,
    deleteNote,
    deleteNoteReply,
    replyNote,
    resolveNote,
} from "./api";
import type { MapNote } from "./types";
import { NoteLinkCopy } from "./map-tag-copy";
import { useDirty } from "./use-dirty";

type Member = MapNote["author"];

/**
 * 地図の上の付箋（map-sticky-notes）。貼る（draft）と、付箋の中身・返信・解決。
 * マップを見られる人ならだれでも貼れて返信でき、解決・消すのは貼った人とマップを編集できる人。
 */
export function NotePanel({
    mapId,
    note,
    draft,
    onSaved,
    onDeleted,
    onClose,
    onBack,
    onFocus,
    onError,
    onDirty,
    linkOn,
}: {
    mapId: number;
    /** 貼った付箋。null なら、これから貼る付箋（draft の位置） */
    note: MapNote | null;
    draft: { lat: number; lng: number } | null;
    onSaved: (note: MapNote) => void;
    onDeleted: (id: number) => void;
    onClose: () => void;
    /** 一覧から開いたときだけ。一覧に戻る */
    onBack?: () => void;
    onFocus: () => void;
    onError: (message: string) => void;
    /** 送っていない書きかけがあるか */
    onDirty: (dirty: boolean) => void;
    /** 付箋へのリンクをコピーする行を出すか（設定がオンのとき） */
    linkOn: boolean;
}) {
    const [text, setText] = useState("");
    useDirty(text.trim() !== "", onDirty);
    const [busy, setBusy] = useState(false);
    const confirm = useConfirm();

    const run = async (job: () => Promise<void>) => {
        setBusy(true);
        try {
            await job();
        } catch (e) {
            onError((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    if (note === null) {
        const submit = (e: FormEvent) => {
            e.preventDefault();
            if (!draft || text.trim() === "") return;
            void run(async () => {
                const res = await createNote(mapId, draft.lat, draft.lng, text);
                setText("");
                onSaved(res.note);
            });
        };
        return (
            <form onSubmit={submit} className="space-y-3">
                <Header title="付箋を貼る" onClose={onClose} />
                <p className="text-xs text-muted-foreground">
                    この場所について、気づいたこと・お願い・相談を書いてください。マップを見られる人みんなに見えます。
                </p>
                <Textarea
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    rows={4}
                    autoFocus
                    placeholder="ここに水場がほしい"
                    aria-label="付箋に書くこと"
                />
                <div className="flex gap-2">
                    <Button
                        type="submit"
                        size="sm"
                        loading={busy}
                        disabled={text.trim() === ""}
                    >
                        <StickyNote className="size-4" aria-hidden />
                        貼る
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={onClose}
                    >
                        やめる
                    </Button>
                </div>
            </form>
        );
    }

    const reply = (e: FormEvent) => {
        e.preventDefault();
        if (text.trim() === "") return;
        void run(async () => {
            const res = await replyNote(mapId, note.id, text);
            setText("");
            onSaved(res.note);
        });
    };
    const resolved = note.resolvedAt !== null;

    return (
        <div className="space-y-4">
            {onBack && (
                <button
                    type="button"
                    onClick={onBack}
                    className="flex items-center gap-1 text-xs text-link hover:underline"
                >
                    <ArrowLeft className="size-3.5" aria-hidden />
                    付箋の一覧に戻る
                </button>
            )}
            <Header
                title={resolved ? "付箋（解決済み）" : "付箋"}
                onClose={onClose}
            />

            <Post member={note.author} at={note.createdAt} body={note.body} />
            {resolved && (
                <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                    <Check className="size-3.5" aria-hidden />
                    {note.resolvedBy?.name ?? "だれか"} が解決にしました
                    {note.resolvedAt && (
                        <>
                            {" ・ "}
                            <Timestamp
                                at={note.resolvedAt}
                                preset="listStamp"
                            />
                        </>
                    )}
                </p>
            )}

            <div className="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" onClick={onFocus}>
                    <Crosshair className="size-4" aria-hidden />
                    地図で見る
                </Button>
                {note.canManage && (
                    <Button
                        size="sm"
                        variant={resolved ? "outline" : "default"}
                        loading={busy}
                        onClick={() =>
                            void run(async () =>
                                onSaved(
                                    (
                                        await resolveNote(
                                            mapId,
                                            note.id,
                                            !resolved,
                                        )
                                    ).note,
                                ),
                            )
                        }
                    >
                        {resolved ? (
                            <RotateCcw className="size-4" aria-hidden />
                        ) : (
                            <Check className="size-4" aria-hidden />
                        )}
                        {resolved ? "もう一度開く" : "解決にする"}
                    </Button>
                )}
                {note.canManage && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            void (async () => {
                                if (
                                    !(await confirm({
                                        title: "この付箋を消しますか",
                                        description: "返信も一緒に消えます。",
                                        confirmLabel: "消す",
                                        danger: true,
                                    }))
                                )
                                    return;
                                await run(async () => {
                                    await deleteNote(mapId, note.id);
                                    onDeleted(note.id);
                                });
                            })()
                        }
                    >
                        <Trash2 className="size-4" aria-hidden />
                        消す
                    </Button>
                )}
            </div>

            {linkOn && <NoteLinkCopy noteId={note.id} />}

            <section className="space-y-3 border-t border-border pt-3">
                <h3 className="text-sm">
                    返信
                    {note.replies.length > 0 && (
                        <span className="ml-1 text-xs text-muted-foreground">
                            {note.replies.length}
                        </span>
                    )}
                </h3>
                {note.replies.map((r) => (
                    <div key={r.id} className="flex gap-1.5">
                        <CornerDownRight
                            className="mt-1 size-3.5 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                        <div className="min-w-0 flex-1">
                            <Post
                                member={r.author}
                                at={r.createdAt}
                                body={r.body}
                            />
                        </div>
                        {r.canDelete && (
                            <button
                                type="button"
                                aria-label="この返信を消す"
                                className="self-start rounded-md p-1 text-muted-foreground hover:bg-accent"
                                onClick={() =>
                                    void run(async () =>
                                        onSaved(
                                            (
                                                await deleteNoteReply(
                                                    mapId,
                                                    note.id,
                                                    r.id,
                                                )
                                            ).note,
                                        ),
                                    )
                                }
                            >
                                <X className="size-3.5" aria-hidden />
                            </button>
                        )}
                    </div>
                ))}
                <form onSubmit={reply} className="space-y-2">
                    <Textarea
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        rows={2}
                        placeholder="返信を書く"
                        aria-label="返信"
                    />
                    <Button
                        type="submit"
                        size="sm"
                        variant="outline"
                        loading={busy}
                        disabled={text.trim() === ""}
                    >
                        返信する
                    </Button>
                </form>
            </section>
        </div>
    );
}

function Header({ title, onClose }: { title: string; onClose: () => void }) {
    return (
        <div className="flex items-center gap-2">
            <span className="flex size-9 items-center justify-center rounded-md bg-priv8-note text-priv8-note-foreground shadow-sm">
                <StickyNote className="size-5" aria-hidden />
            </span>
            <h2 className="flex-1 text-base">{title}</h2>
            <button
                type="button"
                onClick={onClose}
                aria-label="閉じる"
                className="rounded-full p-1 text-muted-foreground hover:bg-accent"
            >
                <X className="size-5" />
            </button>
        </div>
    );
}

function Post({
    member,
    at,
    body,
}: {
    member: Member;
    at: string | null;
    body: string;
}) {
    return (
        <div className="flex gap-2 text-sm">
            {member ? (
                <Avatar
                    id={member.id}
                    name={member.name}
                    src={member.imageUrl}
                    color={member.avatarColor}
                    isAi={member.isAi}
                    size="xs"
                    decorative
                />
            ) : (
                <span className="size-6 shrink-0 rounded-full bg-accent" />
            )}
            <div className="min-w-0 flex-1">
                <p className="text-xs text-muted-foreground">
                    {member?.name ?? "退会したメンバー"}
                    {at && (
                        <>
                            {" ・ "}
                            <Timestamp at={at} preset="listStamp" />
                        </>
                    )}
                </p>
                <p className="whitespace-pre-wrap break-words">
                    <UserText text={body} />
                </p>
            </div>
        </div>
    );
}
