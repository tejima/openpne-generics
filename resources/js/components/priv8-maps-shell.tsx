import { Link } from "@inertiajs/react";
import { MapPinned } from "lucide-react";
import type { ReactNode } from "react";
import { ConfirmDialogHost } from "@/components/confirm-dialog";
import { Priv8SnsHome } from "@/components/priv8-sns-home";

/**
 * priv8: マップ（/map）の専用の画面（2026-12-08）。SNS の枠（サイドナビ）を使わず、上の細いバーだけにする。
 * SNS に戻る道は左上の SNS のアイコン。地図の画面（maps/show）は MapsMain で地図を画面いっぱいに出す。
 */
export function MapsShell({ children }: { children?: ReactNode }) {
    return (
        <div className="min-h-dvh bg-background text-foreground">
            <header className="sticky top-0 z-20 border-b border-border bg-card/95 pt-safe backdrop-blur">
                <div className="mx-auto flex h-12 w-full max-w-4xl items-center gap-2 px-3">
                    <Priv8SnsHome />
                    <Link
                        href="/map"
                        className="flex items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent"
                    >
                        <MapPinned
                            className="size-4 text-primary"
                            aria-hidden
                        />
                        Map
                    </Link>
                </div>
            </header>
            <main className="mx-auto w-full max-w-3xl px-3 py-5 pb-safe sm:px-6 sm:py-8">
                {children}
            </main>
            <ConfirmDialogHost />
        </div>
    );
}

/** 地図の画面の本体（上のバーの下を埋める）。 */
export function MapsMain({ children }: { children?: ReactNode }) {
    return <main className="relative flex min-h-0 flex-1">{children}</main>;
}
