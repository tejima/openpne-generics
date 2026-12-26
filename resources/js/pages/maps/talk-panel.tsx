import { X } from "lucide-react";
import { KitTalk } from "@/components/priv8-kit-talk";
import { Heading } from "@/components/ui/heading";

/** このマップ（中の場所も）に触れている SNS の会話（kit-to-sns）。 */
export function TalkPanel({
    mapId,
    onClose,
}: {
    mapId: number;
    onClose: () => void;
}) {
    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <Heading as="h2" variant="section">
                    このマップの話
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
            <KitTalk href={`/map/${mapId}`} />
        </div>
    );
}
