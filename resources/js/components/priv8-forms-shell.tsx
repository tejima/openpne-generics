import { Link } from "@inertiajs/react";
import { ClipboardList } from "lucide-react";
import { useEffect, type HTMLAttributes, type ReactNode } from "react";
import { ConfirmDialogHost } from "@/components/confirm-dialog";
import { Priv8SnsHome } from "@/components/priv8-sns-home";

/**
 * priv8: アンケート（/forms）の専用の画面（2026-12-08）。SNS の枠（サイドナビ）を使わず、上の細いバーと
 * 真ん中のカードの列だけにする。SNS に戻る道は左上の SNS のアイコン。
 */
export function FormsShell({ children }: { children?: ReactNode }) {
    // 明るい緑の紙（resources/css/priv8-forms.css）。開いているあいだだけ <html> に付け、出たら元に戻す
    useEffect(() => {
        const root = document.documentElement;
        const wasDark = root.classList.contains("dark");
        root.classList.remove("dark");
        root.classList.add("priv8-forms");
        return () => {
            root.classList.remove("priv8-forms");
            root.classList.toggle("dark", wasDark);
        };
    }, []);

    return (
        <div className="min-h-dvh bg-background text-foreground">
            <header className="sticky top-0 z-20 border-b border-border bg-card/95 pt-safe backdrop-blur">
                <div className="mx-auto flex h-12 w-full max-w-4xl items-center gap-2 px-3">
                    <Priv8SnsHome />
                    <Link
                        href="/forms"
                        className="flex items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent"
                    >
                        <ClipboardList
                            className="size-4 text-primary"
                            aria-hidden
                        />
                        Form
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

/** 白いカード（質問・見出し・答えの一つずつ）。 */
export function FormCard({
    children,
    className = "",
    accent = false,
    ...rest
}: {
    children: ReactNode;
    className?: string;
    accent?: boolean;
} & HTMLAttributes<HTMLElement>) {
    return (
        <section
            {...rest}
            className={`relative rounded-xl border border-border bg-card p-5 shadow-sm sm:p-6 ${accent ? "border-t-8 border-t-primary" : ""} ${className}`}
        >
            {children}
        </section>
    );
}
