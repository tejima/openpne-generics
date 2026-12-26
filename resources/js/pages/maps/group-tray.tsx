import {
    ChevronDown,
    ChevronUp,
    GripVertical,
    LayoutGrid,
    Users,
} from "lucide-react";
import {
    useEffect,
    useRef,
    useState,
    type CSSProperties,
    type PointerEvent,
} from "react";
import { Avatar } from "@/components/avatar";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { dummyLandscape } from "@/lib/priv8-basic-page";
import type { EntityPin } from "./types";

/**
 * 「未配置のグループ」「未配置のメンバー」の枠（title で切り替え）。地図に置いていないグループが入る（グループが増えると自動でここに出る）。
 * 押すと詳細（置ける人は「地図に置く」）。onDrop があるとき（移動モード）は、動かせる行を地図へドラッグして置ける:
 * マウスは行のどこでも、指は行の右のつまみをつかむ（行の残りは枠のスクロールに使う、map-arrange-polish）。
 */
export function GroupTray({
    title,
    groups,
    onPick,
    onArrange,
    onDrop,
    busy,
}: {
    title: string;
    groups: EntityPin[];
    onPick: (pin: EntityPin) => void;
    /** 置けるグループを、見ている範囲にまとめて並べる（置けるものが無ければ出さない） */
    onArrange: (() => void) | null;
    /** 行を放した画面の点（clientX・clientY）。地図の上かどうかは受け取る側が決める */
    onDrop?: ((pin: EntityPin, x: number, y: number) => void) | null;
    busy: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState("");
    // つかんでいる行（指の下に名前の札を出す）
    const [drag, setDrag] = useState<{
        pin: EntityPin;
        x: number;
        y: number;
    } | null>(null);
    const grab = useRef<{
        pin: EntityPin;
        id: number;
        x: number;
        y: number;
        moved: boolean;
    } | null>(null);
    // ドラッグのあとの click で詳細を開かない
    const justDropped = useRef(false);
    useEffect(() => {
        if (!onDrop) {
            grab.current = null;
        }
    }, [onDrop]);
    const startGrab = (pin: EntityPin, e: PointerEvent<HTMLElement>) => {
        if (!onDrop || !pin.canMove || e.button !== 0) {
            return;
        }
        const onHandle = (e.target as Element).closest("[data-grip]");
        if (e.pointerType !== "mouse" && !onHandle) {
            return;
        }
        grab.current = {
            pin,
            id: e.pointerId,
            x: e.clientX,
            y: e.clientY,
            // 指でつまみをつかんだら、すぐにつかんだことにする
            moved: e.pointerType !== "mouse",
        };
        e.currentTarget.setPointerCapture?.(e.pointerId);
        if (grab.current.moved) {
            setDrag({ pin, x: e.clientX, y: e.clientY });
        }
    };
    const moveGrab = (e: PointerEvent<HTMLElement>) => {
        const g = grab.current;
        if (!g || g.id !== e.pointerId) {
            return;
        }
        if (!g.moved && Math.hypot(e.clientX - g.x, e.clientY - g.y) < 5) {
            return;
        }
        g.moved = true;
        setDrag({ pin: g.pin, x: e.clientX, y: e.clientY });
    };
    const endGrab = (e: PointerEvent<HTMLElement>, cancelled: boolean) => {
        const g = grab.current;
        if (!g || g.id !== e.pointerId) {
            return;
        }
        grab.current = null;
        setDrag(null);
        if (g.moved) {
            justDropped.current = true;
            window.setTimeout(() => (justDropped.current = false), 0);
            if (!cancelled) {
                onDrop?.(g.pin, e.clientX, e.clientY);
            }
        }
    };
    if (groups.length === 0) {
        return null;
    }
    const needle = q.trim().toLowerCase();
    const shown = needle
        ? groups.filter((g) => g.name.toLowerCase().includes(needle))
        : groups;
    return (
        <div className="w-64 max-w-full overflow-hidden rounded-xl border border-border bg-card/95 shadow-md">
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-accent"
            >
                <Users className="size-4 text-primary" aria-hidden />
                <span className="min-w-0 flex-1 truncate">{title}</span>
                <span className="rounded-full bg-accent px-2 text-xs">
                    {groups.length}
                </span>
                {open ? (
                    <ChevronDown className="size-4" aria-hidden />
                ) : (
                    <ChevronUp className="size-4" aria-hidden />
                )}
            </button>
            {open && onArrange && (
                <div className="border-t border-border px-3 py-2">
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={onArrange}
                        loading={busy}
                        className="w-full"
                    >
                        <LayoutGrid className="size-4" aria-hidden />
                        全部いまの地図に並べる
                    </Button>
                </div>
            )}
            {open && groups.length > 8 && (
                <div className="border-t border-border px-3 py-2">
                    <Input
                        type="search"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder="名前でしぼる"
                        aria-label={`${title}を名前でしぼる`}
                    />
                </div>
            )}
            {open && (
                <ul className="max-h-56 overflow-y-auto border-t border-border py-1">
                    {shown.map((g) => (
                        <li key={g.id}>
                            <button
                                type="button"
                                onClick={() => {
                                    if (!justDropped.current) {
                                        onPick(g);
                                    }
                                }}
                                onPointerDown={(e) => startGrab(g, e)}
                                onPointerMove={moveGrab}
                                onPointerUp={(e) => endGrab(e, false)}
                                onPointerCancel={(e) => endGrab(e, true)}
                                className={`flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm hover:bg-accent${onDrop && g.canMove ? " cursor-grab select-none" : ""}`}
                            >
                                {g.kind === "member" ? (
                                    <Avatar
                                        id={g.id}
                                        name={g.name}
                                        src={g.imageUrl}
                                        color={g.avatarColor ?? null}
                                        isAi={g.isAi ?? false}
                                        size="sm"
                                        decorative
                                    />
                                ) : (
                                    <img
                                        src={g.imageUrl ?? dummyLandscape(g.id)}
                                        alt=""
                                        className="size-7 shrink-0 rounded-full object-cover"
                                    />
                                )}
                                <span className="min-w-0 flex-1 truncate">
                                    {g.name}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {g.memberCount ?? ""}
                                </span>
                                {onDrop && g.canMove && (
                                    <span
                                        data-grip
                                        className="-my-1.5 -mr-3 flex touch-none items-center self-stretch px-3 text-muted-foreground"
                                        aria-hidden
                                    >
                                        <GripVertical className="size-4" />
                                    </span>
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {drag && (
                <div
                    className="pointer-events-none fixed top-[calc(var(--y)-8px)] left-[var(--x)] z-[2000] -translate-x-1/2 -translate-y-full rounded-full border border-primary bg-card px-3 py-1 text-sm shadow-lg"
                    style={
                        {
                            "--x": `${drag.x}px`,
                            "--y": `${drag.y}px`,
                        } as CSSProperties
                    }
                >
                    {drag.pin.name}
                </div>
            )}
        </div>
    );
}
