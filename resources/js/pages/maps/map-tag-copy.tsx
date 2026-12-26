import { Check, Copy } from "lucide-react";
import { type ReactNode, useState } from "react";
import { mapTagOf } from "@/lib/priv8-map-tags";

/**
 * そのピンを SNS の本文で指す書き方（`#map:名前`）と、ピンへの直リンク（貼ると地図のカードになる）。どちらもコピーできる。
 * Flow・日記・タイムライン・Stock などに貼ると、押した人がこのピンへ来る。
 */
export function MapTagCopy({ name, query }: { name: string; query: string }) {
    const tag = mapTagOf(name);
    const link =
        typeof window === "undefined"
            ? ""
            : `${window.location.origin}${window.location.pathname}?${query}`;
    return (
        <div className="flex flex-col gap-1 rounded-lg bg-accent px-3 py-2 text-sm">
            <span className="text-xs text-muted-foreground">
                SNS に書くと、ここへのリンクになります
            </span>
            {name.trim() !== "" && (
                <CopyRow
                    text={tag}
                    label={<code className="break-all">{tag}</code>}
                />
            )}
            <CopyRow
                text={link}
                label={
                    <span className="text-xs">
                        リンク（貼ると地図のカードになる）
                    </span>
                }
            />
        </div>
    );
}

/** 付箋への直リンク（貼ると付箋のカードになる、map-note-link-card） */
export function NoteLinkCopy({ noteId }: { noteId: number }) {
    return (
        <div className="rounded-lg bg-accent px-3 py-1.5 text-sm">
            <CopyRow
                text={`${window.location.origin}${window.location.pathname}?note=${noteId}`}
                label={
                    <span className="text-xs">
                        リンク（貼ると付箋のカードになる）
                    </span>
                }
            />
        </div>
    );
}

function CopyRow({ text, label }: { text: string; label: ReactNode }) {
    const [copied, setCopied] = useState(false);
    return (
        <span className="flex items-center gap-2">
            <span className="min-w-0 flex-1">{label}</span>
            <button
                type="button"
                onClick={() => {
                    void navigator.clipboard?.writeText(text).then(() => {
                        setCopied(true);
                        window.setTimeout(() => setCopied(false), 1500);
                    });
                }}
                aria-label={`${text} をコピー`}
                className="rounded-md p-1.5 text-muted-foreground hover:bg-background"
            >
                {copied ? (
                    <Check className="size-4 text-primary" aria-hidden />
                ) : (
                    <Copy className="size-4" aria-hidden />
                )}
            </button>
        </span>
    );
}
