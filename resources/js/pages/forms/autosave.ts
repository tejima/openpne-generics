/**
 * priv8: ドキュメントの自動保存。打つたびに保存するのではなく、手が止まってから一度送る。
 * 送っている間の変更はためておき、返事が来たら続けて送る（同時に二つは送らない）。
 * サーバーは version を突き合わせ、ほかの人の保存と重なったら 409 を返す。そのときは
 * ためた変更を持ったまま止まり、どうするかを画面に任せる。
 */

export interface DocPatch {
    title?: string;
    icon?: string | null;
    /** Tiptap の JSON を文字列にしたもの */
    content?: string;
}

export type SaveStatus = 'saved' | 'pending' | 'saving' | 'conflict' | 'error';

export type SendResult<TSaved, TConflict> =
    | { kind: 'saved'; version: number; saved: TSaved }
    | { kind: 'conflict'; latest: TConflict }
    | { kind: 'error' };

export interface SaverOptions<TSaved, TConflict> {
    version: number;
    send: (patch: DocPatch, version: number) => Promise<SendResult<TSaved, TConflict>>;
    onStatus: (status: SaveStatus) => void;
    onSaved?: (saved: TSaved, version: number) => void;
    onConflict?: (latest: TConflict) => void;
    debounceMs?: number;
    /** テスト用 */
    setTimer?: (fn: () => void, ms: number) => unknown;
    clearTimer?: (handle: unknown) => void;
}

export class DocSaver<TSaved, TConflict> {
    private version: number;
    private queued: DocPatch = {};
    private inFlight = false;
    private timer: unknown = null;
    private status: SaveStatus = 'saved';
    private readonly opts: SaverOptions<TSaved, TConflict>;

    constructor(opts: SaverOptions<TSaved, TConflict>) {
        this.opts = opts;
        this.version = opts.version;
    }

    get currentVersion(): number {
        return this.version;
    }

    get currentStatus(): SaveStatus {
        return this.status;
    }

    /** 保存していない変更があるか（送っている最中も含む） */
    get dirty(): boolean {
        return this.inFlight || Object.keys(this.queued).length > 0;
    }

    /** 変更をためる。手が止まってから送る。 */
    change(patch: DocPatch): void {
        this.queued = { ...this.queued, ...patch };
        if (this.status === 'conflict') {
            return;
        }
        this.setStatus('pending');
        this.schedule();
    }

    /** すぐに送る（ページを離れるときなど）。 */
    flush(): Promise<void> {
        this.cancelTimer();

        return this.run();
    }

    /** ほかの人の版を読み込んだ: ためた変更を捨て、その版から続ける。 */
    adopt(version: number): void {
        this.cancelTimer();
        this.queued = {};
        this.version = version;
        this.setStatus('saved');
    }

    /** 自分の版で上書きする: ほかの人の版の version を土台に、自分の変更を送り直す。 */
    overwrite(version: number, mine: DocPatch): Promise<void> {
        this.version = version;
        this.queued = { ...mine, ...this.queued };
        this.setStatus('pending');

        return this.flush();
    }

    /** ほかの人の保存を（自分に変更がないときに）取り込んだ */
    syncVersion(version: number): void {
        if (!this.dirty) {
            this.version = version;
        }
    }

    dispose(): void {
        this.cancelTimer();
    }

    private schedule(): void {
        this.cancelTimer();
        const set = this.opts.setTimer ?? ((fn, ms) => setTimeout(fn, ms));
        this.timer = set(() => {
            this.timer = null;
            void this.run();
        }, this.opts.debounceMs ?? 800);
    }

    private cancelTimer(): void {
        if (this.timer !== null) {
            const clear = this.opts.clearTimer ?? ((handle) => clearTimeout(handle as ReturnType<typeof setTimeout>));
            clear(this.timer);
            this.timer = null;
        }
    }

    private async run(): Promise<void> {
        if (this.inFlight || this.status === 'conflict' || Object.keys(this.queued).length === 0) {
            return;
        }

        const patch = this.queued;
        this.queued = {};
        this.inFlight = true;
        this.setStatus('saving');

        let result: SendResult<TSaved, TConflict>;
        try {
            result = await this.opts.send(patch, this.version);
        } catch {
            result = { kind: 'error' };
        }
        this.inFlight = false;

        if (result.kind === 'saved') {
            this.version = result.version;
            this.opts.onSaved?.(result.saved, result.version);
            if (Object.keys(this.queued).length > 0) {
                this.setStatus('pending');
                await this.run();
            } else {
                this.setStatus('saved');
            }

            return;
        }

        // 送れなかった分はためた変更に戻す（あとから打った分が勝つ）
        this.queued = { ...patch, ...this.queued };
        if (result.kind === 'conflict') {
            this.setStatus('conflict');
            this.opts.onConflict?.(result.latest);
        } else {
            this.setStatus('error');
            // 通信の失敗はしばらくしてから送り直す
            this.schedule();
        }
    }

    private setStatus(status: SaveStatus): void {
        if (this.status !== status) {
            this.status = status;
            this.opts.onStatus(status);
        }
    }
}
