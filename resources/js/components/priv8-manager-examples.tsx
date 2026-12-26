/** priv8: 管理人室（manager-room）の入力欄の上に出す、頼み方の例。押すと入力欄に入り、直してから送れる */
const EXAMPLES = ['夜の酒場っぽくして', '「写真部」というグループを作って', 'ファビコンをこの画像にして', '〇〇さんの写真をこの画像にして', '〇〇グループのアイコンを🍜にして', 'Map を外して'];

/** 画像を頼めない SNS（この SNS を入れた AI が答える形、manager-local）での例 */
const PLAIN_EXAMPLES = ['森っぽい緑色にして', '名前を「週末キャンプ部」にして', 'Flow を出して', '「写真部」というグループを作って', '参加アンケートを作って', '何ができる？'];

/** onWelcome は、最初の案内（manager-welcome）をはじめから受けられる人（SNS の管理者）にだけ渡す */
export function Priv8ManagerExamples({ onPick, onWelcome, plain = false }: { onPick: (text: string) => void; onWelcome?: () => void; plain?: boolean }) {
    return (
        <ul aria-label="頼み方の例" className="mb-2 flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none]">
            {onWelcome && (
                <li className="shrink-0">
                    <button type="button" onClick={onWelcome} className="rounded-full bg-dc-blurple px-3 py-1.5 text-sm text-dc-bright hover:opacity-90">
                        最初の案内
                    </button>
                </li>
            )}
            {(plain ? PLAIN_EXAMPLES : EXAMPLES).map((text) => (
                <li key={text} className="shrink-0">
                    <button type="button" onClick={() => onPick(text)} className="rounded-full border border-dc-line bg-dc-side px-3 py-1.5 text-sm text-dc-soft hover:text-dc-bright">
                        {text}
                    </button>
                </li>
            ))}
        </ul>
    );
}
