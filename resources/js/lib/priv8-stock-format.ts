/**
 * priv8: Stock（/stock）の表示の決まり。MediaWiki（日本語版）と同じ書き方にする。
 */

const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];

/**
 * 2026年12月12日 (土) 22:50（MediaWiki の日本語の日時）。day はサイトの暦の日（Y-m-d、useDateFormat().siteDay）、
 * clock はサイトの時刻の「22:50」（useDateFormat().clockTime）。
 */
export function stockDate(day: string | null, clock: string): string {
    const m = day ? /^(\d{4})-(\d{2})-(\d{2})$/.exec(day) : null;
    if (!m) return '';
    const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
    const weekday = new Date(Date.UTC(y, mo - 1, d)).getUTCDay();

    return `${y}年${mo}月${d}日 (${WEEKDAYS[weekday] ?? ''}) ${clock}`;
}

/** 3 桁ごとのカンマ（1,234） */
export function stockNumber(n: number): string {
    return String(Math.trunc(n)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

/** 1,234 バイト */
export function stockBytes(size: number): string {
    return `${stockNumber(size)} バイト`;
}

/** 履歴の増減（+56・−12・0）。MediaWiki と同じく500バイト以上は太字にする */
export function stockSizeDiff(diff: number): { text: string; tone: 'pos' | 'neg' | 'null'; strong: boolean } {
    const text = diff > 0 ? `+${stockNumber(diff)}` : diff < 0 ? `−${stockNumber(Math.abs(diff))}` : '0';

    return { text, tone: diff > 0 ? 'pos' : diff < 0 ? 'neg' : 'null', strong: Math.abs(diff) >= 500 };
}

/** /stock/ページ名 の形（サーバーの StockTitle::url と同じ） */
export function stockUrl(title: string): string {
    const path = title
        .replace(/ /g, '_')
        .split('/')
        .map((s) => encodeURIComponent(s))
        .join('/');

    return `/stock/${path.replace(/%3A/g, ':').replace(/%28/g, '(').replace(/%29/g, ')').replace(/%2C/g, ',')}`;
}

/** ウィキテキストを打つ欄の「@」「#」「[[」のあとの語（無ければ null） */
export function stockTrigger(before: string): { kind: '@' | '#' | '[['; query: string; from: number } | null {
    const link = /\[\[([^[\]|\n]*)$/.exec(before);
    if (link) return { kind: '[[', query: link[1] ?? '', from: link.index };
    const m = /(^|[\s\u3000（(、。])([@#])([^\s@#[\]|{}]*)$/u.exec(before);
    if (!m) return null;
    const from = m.index + (m[1] ?? '').length;
    // 行頭の # は番号付きの箇条書き（ウィキテキストの書き方）なので候補を出さない
    if (m[2] === '#' && (from === 0 || before[from - 1] === '\n')) return null;

    return { kind: m[2] as '@' | '#', query: m[3] ?? '', from };
}
