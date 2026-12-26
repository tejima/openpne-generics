/**
 * priv8: 書く画面を、URL の ?title= ・?body= で書きかけの状態から始める（マップの「この場所の日記を書く」、map-sns-diary-photos）。
 * 読むのは開いたときの一度だけで、送るまで何も保存しない。長すぎるものは切る。
 */
export function prefillFromQuery(name: 'title' | 'body', search: string = typeof window === 'undefined' ? '' : window.location.search): string {
    const value = new URLSearchParams(search).get(name) ?? '';
    return value.slice(0, name === 'title' ? 100 : 2000);
}
