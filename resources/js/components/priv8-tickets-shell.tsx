import { Link, usePage } from "@inertiajs/react";
import { Ticket } from "lucide-react";
import type { ReactNode } from "react";
import { ConfirmDialogHost } from "@/components/confirm-dialog";
import { Priv8SnsHome } from "@/components/priv8-sns-home";

/**
 * priv8: チケット（/tickets）の専用の画面。Form と同じく SNS の枠の外に、上の細いバーと真ん中の列だけを置く。
 */
export function TicketsShell({ children }: { children?: ReactNode }) {
    const flash = (usePage().props as { flash?: { status?: string | null; error?: string | null } }).flash;

    return (
        <div className="min-h-dvh bg-background text-foreground">
            <header className="sticky top-0 z-20 border-b border-border bg-card/95 pt-safe backdrop-blur">
                <div className="mx-auto flex h-12 w-full max-w-4xl items-center gap-2 px-3">
                    <Priv8SnsHome />
                    <Link
                        href="/tickets"
                        className="flex items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent"
                    >
                        <Ticket className="size-4 text-primary" aria-hidden />
                        Tickets
                    </Link>
                    <span className="flex-1" />
                    <Link
                        href="/tickets/mine"
                        className="rounded-md px-2 py-1 text-sm hover:bg-accent"
                    >
                        自分のチケット
                    </Link>
                </div>
            </header>
            <main className="mx-auto w-full max-w-3xl px-3 py-5 pb-safe sm:px-6 sm:py-8">
                {flash?.status && (
                    <p role="status" className="mb-4 rounded-lg border border-primary/40 bg-primary/10 px-4 py-2 text-sm">
                        {flash.status}
                    </p>
                )}
                {flash?.error && (
                    <p role="alert" className="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-2 text-sm text-destructive">
                        {flash.error}
                    </p>
                )}
                {children}
            </main>
            <ConfirmDialogHost />
        </div>
    );
}

export function TicketCard({ children, className = "" }: { children: ReactNode; className?: string }) {
    return (
        <section className={`rounded-xl border border-border bg-card p-5 shadow-sm sm:p-6 ${className}`}>
            {children}
        </section>
    );
}
