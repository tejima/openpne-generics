/** App\Features\Priv8Blueprint\BlueprintItems の形 */
export type BlueprintItem = {
    /** 紹介文の、もとになった一節。無ければ、AI が考えたもの */
    from: string | null;
    /** もとの文に無い数字と約束の言葉 */
    odd?: string[];
    /** いまは作らないと決めた */
    later?: boolean;
    result?: { ok: boolean; url?: string; note?: string };
} & (
    | { kind: 'name' | 'tagline'; value: string }
    | { kind: 'look'; background: string; text: string; accent: string; pattern: string; why?: string }
    | { kind: 'group'; name: string; description?: string; everyone?: boolean; secret?: boolean }
    | { kind: 'stock'; title: string; content: string }
    | { kind: 'topic'; group: string; title: string; content: string }
    | { kind: 'event'; group: string; title: string; content?: string; date: string; time?: string; place?: string; capacity?: number }
);

export interface BlueprintData {
    id: number;
    title: string;
    items: BlueprintItem[];
    missing: string[];
    /** 書き込む先のうち、もう SNS にあるグループ */
    groups: string[];
}
