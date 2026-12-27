// openpne-report の、下書き・点検・URL 作り。ネットワークの無いコンテナの中で動く。
import fs from 'node:fs';
import path from 'node:path';

const REPO = 'https://github.com/tejima/openpne-generics';
const FORMS = { use: '0-use.yml', bug: 'bug.yml', install: 'install-problem.yml' };
const SECURITY = [
    ['version', '試したコミット', true], ['impact', '攻撃する人にできること', true], ['needs', 'そのために先に要るもの（アカウント、役割、設定）', true],
    ['steps', '再現の手順、または再現するリクエスト', true],
];
const LIMIT = 6000; // これより長い URL は、GitHub が 414 で断ることがある

const [command, ...args] = process.argv.slice(2);
const stdin = () => fs.readFileSync(0, 'utf8');
const read = (f) => (fs.existsSync(f) ? fs.readFileSync(f, 'utf8') : '');

// 項目は、このリポジトリのひな形から読む。ひな形が変わっても、下書きと URL が合うように
function form(kind) {
    if (kind === 'security') return { title: '', fields: SECURITY.map(([id, label, required]) => ({ id, label, required, type: 'textarea', options: [] })) };
    const text = read(`.github/ISSUE_TEMPLATE/${FORMS[kind]}`);
    if (!text) throw new Error(`.github/ISSUE_TEMPLATE/${FORMS[kind]} が無い`);
    const one = (block, key) => block.match(new RegExp(`^ +${key}: *"?(.*?)"?$`, 'm'))?.[1] ?? '';
    const fields = text.split(/^ {2}- type: /m).slice(1).map((b) => ({
        type: b.split('\n')[0].trim(), id: one(b, 'id'), label: one(b, 'label'), description: one(b, 'description'),
        required: /^ +required: true/m.test(b), options: [...(b.split(/^ +options:$/m)[1] ?? '').matchAll(/^ {8}- (.*)$/gm)].map((m) => m[1]),
    })).filter((f) => f.id);
    return { title: text.match(/^title: *"?(.*?)"?$/m)?.[1] ?? '', fields };
}

// Laravel のログから、エラーの種類と場所だけを残す。SQL の値には、メンバーの書き込みが入っている
function cleanLog(text) {
    const entries = text.split(/^(?=\[\d{4}-\d\d-\d\d[T ])/m).filter((e) => /^\[[^\]]+\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY)/.test(e)).slice(-3);
    return entries.map((e) => {
        const head = e.split('\n')[0].replace(/ ?\((?:Connection|SQL):.*$/, ' （SQL は省いた）').replace(/ \{"(?:userId|exception|view).*$/, '');
        const type = e.match(/\[object\] \(([\w\\]+)/)?.[1] ?? '';
        const from = e.match(/ at (\/var\/www\/html\/[^\s)]+:\d+)\)/)?.[1] ?? '';
        const frames = [...e.matchAll(/^#\d+ (\/var\/www\/html\/(?:app|routes|resources|config|database)\/[^\s(]+\(\d+\))/gm)].slice(0, 6).map((m) => `  ${m[1]}`);
        return mask([head.slice(0, 400), [type, from].filter(Boolean).join(' at '), ...frames].filter(Boolean).join('\n'));
    }).join('\n\n').replaceAll('/var/www/html/', '').replaceAll('\\\\', '\\');
}
const mask = (s) => s.replace(/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/g, '<メール>').replace(/https?:\/\/[^\s"'）)]+/g, '<URL>').replace(/\b[A-Za-z0-9_-]{32,}\b/g, '<長い文字列>');

function parse(dir) {
    const text = read(path.join(dir, 'report.md')).replace(/<!--[\s\S]*?-->/g, '');
    const kind = text.match(/^kind: *(\w+)$/m)?.[1];
    if (!kind) throw new Error('report.md の kind の行が無い');
    const shape = form(kind);
    const values = {};
    for (const part of text.split(/^(?=## \[)/m).slice(1)) {
        const m = part.match(/^## \[(\w+)\][^\n]*\n([\s\S]*)$/);
        if (m) values[m[1]] = m[2].trim();
    }
    return { kind, title: text.match(/^title: *(.*)$/m)?.[1].trim() ?? '', values, fields: shape.fields, prefix: shape.title };
}

// 送ってはいけないもの。見つけた値は出さず、欄と種類だけを出す
function inspect(report, names) {
    const ng = [], ask = [];
    const secrets = [...read('.env').matchAll(/^(\w*(?:KEY|SECRET|PASSWORD|TOKEN|SALT)\w*)="?([^"\n]{6,})"?$/gm)].map((m) => m[2]).filter((v) => !['null', 'local'].includes(v));
    const own = (read('.env').match(/^APP_URL=https:\/\/([^\s/"]+)/m) ?? [])[1];
    const known = new Set(['オーナー', 'AI管理人', 'コミュニティ管理人', 'さくら', 'はると', 'みお', 'OpenPNE']);
    const rules = [
        ['メールアドレス', (s) => [...s.matchAll(/[\w.+-]+@([\w-]+(?:\.[\w-]+)+)/g)].some((m) => !/(^|\.)example\.(com|net|org)$/.test(m[1]))],
        ['鍵やトークンらしい文字', (s) => /base64:[A-Za-z0-9+/=]{20,}|\b(?:sk|pk|gh[pousr]|github_pat|xox[abprs])[-_][\w-]{16,}|Bearer +[\w.|-]{16,}|-----BEGIN/.test(s)],
        ['招待・登録・パスワード再設定のリンク', (s) => /\/(?:register|invite|invitation|reset-password|password|login)\/[^\s)]{12,}|[?&](?:token|signature|code)=[^\s&]{6,}/.test(s)],
        ['.env の秘密の値', (s) => secrets.some((v) => s.includes(v))],
        ['この SNS の URL', (s) => (own !== undefined && s.includes(own)) || /\w+\.trycloudflare\.com/.test(s)],
        ['メンバーのメールアドレス', (s) => (names.emails ?? []).some((v) => s.includes(v) && !/@example\.(com|net|org)$/.test(v))],
        ['メンバーの名前', (s) => (names.members ?? []).some((v) => [...v].length >= 3 && !known.has(v) && s.includes(v))],
    ];
    const soft = [
        ['メンバーの名前と同じ短い言葉', (s) => (names.members ?? []).some((v) => [...v].length === 2 && !known.has(v) && s.includes(v))],
        ['グループの名前', (s) => (names.groups ?? []).some((v) => [...v].length >= 3 && s.includes(v))],
        ['SNS の名前', (s) => names.site && !known.has(names.site) && s.includes(names.site)],
        ['電話番号か、長い番号', (s) => /(?<![\w-])0\d{1,4}-?\d{1,4}-?\d{3,4}(?![\w-])/.test(s)],
        ['パソコンの利用者の名前が入ったパス', (s) => /\/(?:Users|home)\/[^\s/]+|[A-Z]:\\Users\\/.test(s)],
    ];
    const all = [['題', report.title], ...report.fields.map((f) => [f.label, report.values[f.id] ?? ''])];
    for (const [where, value] of all) {
        for (const [what, hit] of rules) if (hit(value)) ng.push(`「${where}」に${what}がある`);
        for (const [what, hit] of soft) if (hit(value)) ask.push(`「${where}」に${what}がある。出してよいかを確かめる`);
    }
    if (!report.title || report.title === report.prefix.trim()) ng.push('題が空');
    for (const f of report.fields) {
        const v = report.values[f.id] ?? '';
        if (f.required && !v) ng.push(`「${f.label}」が空（必ず書く欄）`);
        if (f.type === 'dropdown' && v && !f.options.includes(v)) ng.push(`「${f.label}」は次のどれかをそのまま: ${f.options.join(' / ')}`);
        if (f.type === 'input' && v.includes('\n')) ng.push(`「${f.label}」は 1 行で書く`);
    }
    if (names.members === undefined) ask.push('SNS が動いていないので、メンバーの名前は調べられなかった。自分で読んで確かめる');
    return { ng, ask };
}

const media = (dir) => fs.readdirSync(dir).filter((f) => /\.(png|jpe?g|gif|webm|mp4|mov)$/i.test(f));

function check(dir, report) {
    let names = {};
    try { names = JSON.parse(stdin() || '{}'); } catch { /* 名前なしで調べる */ }
    const { ng, ask } = inspect(report, names);
    for (const f of media(dir)) {
        ask.push(`${f} を開いて、名前・顔・書き込み・URL が写っていないかを見る`);
        if (fs.statSync(path.join(dir, f)).size > 10 * 1048576) ng.push(`${f} が 10MB を超えていて、GitHub に置けない`);
    }
    for (const x of ng) console.log(`NG\t${x}`);
    for (const x of ask) console.log(`確認\t${x}`);
    console.log(ng.length ? 'NG を直してから、もう一度' : '下書きに問題は見つからなかった。全文と画像をオーナーに見せて確かめる');
    return ng.length === 0;
}

if (command === 'log') {
    process.stdout.write(cleanLog(stdin()) + '\n');
} else if (command === 'new') {
    const [kind, dir] = args;
    const env = Object.fromEntries(read(path.join(dir, 'environment.txt')).split('\n').filter(Boolean).map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1).trim()]));
    const { title, fields } = form(kind);
    const own = Number(env.changed) || Number(env.dirty) ? '（この SNS だけの変更あり）' : '';
    const known = {
        version: env.commit + own, system: `${env.os}、Docker ${env.docker}`,
        environment: `PHP ${env.php}、${env.db}、Docker ${env.docker}（${env.os}）${env.published === 'yes' ? '、Cloudflare Tunnel で公開中' : ''}`,
        method: kind === 'install' ? 'Docker（bin/dev-up）' : '',
    };
    if (kind !== 'use' && kind !== 'security') known[kind === 'bug' ? 'log' : 'output'] = read(path.join(dir, 'log.txt')).trim();
    const lines = [`kind: ${kind}`, `title: ${title}`, '', '<!-- 見出しの [ ] は変えない。この印の中は送られない。オンの機能: ' + (env.features || 'なし') + ' -->', ''];
    for (const f of fields) {
        lines.push(`## [${f.id}] ${f.label}`);
        const hint = [f.required ? '必ず書く' : '', f.description, f.options.length ? `どれか 1 つをそのまま: ${f.options.join(' / ')}` : ''].filter(Boolean).join('。');
        if (hint) lines.push(`<!-- ${hint} -->`);
        lines.push(known[f.id] ?? '', '');
    }
    fs.writeFileSync(path.join(dir, 'report.md'), lines.join('\n'));
} else if (command === 'search') {
    const { items = [] } = JSON.parse(stdin());
    for (const i of items) console.log(`#${i.number}\t${i.state === 'open' ? '未解決' : '解決ずみ'}\t${i.title}\t${i.html_url}`);
    console.log(items.length ? '中身も読んで、同じものかを確かめる' : '似た知らせは見つからない');
} else if (command === 'check') {
    process.exitCode = check(args[0], parse(args[0])) ? 0 : 1;
} else if (command === 'link') {
    const [dir] = args;
    const report = parse(dir);
    if (!check(dir, report)) {
        process.exitCode = 1;
    } else {
        const body = report.fields.filter((f) => report.values[f.id]).map((f) => `### ${f.label}\n\n${report.values[f.id]}`).join('\n\n');
        fs.writeFileSync(path.join(dir, 'send.md'), `${report.title}\n\n${body}\n`);
        console.log('');
        if (report.kind === 'security') {
            console.log(`公開の Issue には書かない。非公開のフォーム: ${REPO}/security/advisories/new\n貼る文: ${dir}/send.md`);
        } else {
            const url = new URL(`${REPO}/issues/new`);
            url.searchParams.set('template', FORMS[report.kind]);
            url.searchParams.set('title', report.title);
            const left = [];
            for (const f of [...report.fields].sort((a, b) => (report.values[a.id] ?? '').length - (report.values[b.id] ?? '').length)) {
                if (!report.values[f.id]) continue;
                url.searchParams.set(f.id, report.values[f.id]);
                if (url.href.length > LIMIT) { url.searchParams.delete(f.id); left.push(f.label); }
            }
            console.log(`オーナーに開いてもらう URL:\n${url.href}`);
            if (left.length) console.log(`長くて URL に入らなかった欄（${dir}/send.md から貼ってもらう）: ${left.join('、')}`);
            console.log(`全文の控え: ${dir}/send.md`);
        }
        const files = media(dir);
        if (files.length) console.log(`オーナーに置いてもらう画像と動画:\n${files.map((f) => `  ${dir}/${f}`).join('\n')}`);
    }
}
