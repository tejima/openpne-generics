import { cn } from "@/lib/utils";
import type { FormStatus } from "./types";
import { STATUS_LABEL } from "./types";

/** priv8: アンケートの状態（下書き・受付中・締め切り）。 */
export function StatusBadge({ status }: { status: FormStatus }) {
    return (
        <span
            className={cn(
                "inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-2xs",
                status === "open" && "bg-primary text-primary-foreground",
                status === "draft" && "bg-muted text-muted-foreground",
                status === "closed" && "bg-foreground/10 text-foreground",
            )}
        >
            {STATUS_LABEL[status]}
        </span>
    );
}
