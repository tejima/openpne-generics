// openpne-report shot・play の中身。作り物の SNS にログインし、写真と動画を撮る。
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';

const { chromium, devices } = createRequire('/w/')('@playwright/test');
const [dir, what, ...rest] = process.argv.slice(2);
const phone = rest.includes('--phone');
const at = rest.indexOf('--as');
const who = at >= 0 ? rest[at + 1] : 'sakura';
const base = process.env.BASE;

// 開発中の画面の部品は localhost:5173 から来る。このコンテナから vite へ渡す
const relay = net.createServer((from) => {
    const to = net.connect(5173, 'vite');
    from.pipe(to).pipe(from);
    from.on('error', () => to.destroy());
    to.on('error', () => from.destroy());
});
if (fs.existsSync('public/hot')) {
    await new Promise((ok) => relay.once('error', ok).listen(5173, 'localhost', ok));
}

const browser = await chromium.launch();
const size = phone ? devices['iPhone 13'].viewport : { width: 1280, height: 800 };
const context = await browser.newContext({ ...(phone ? { ...devices['iPhone 13'], defaultBrowserType: undefined } : { viewport: size, deviceScaleFactor: 2 }), locale: 'ja-JP', timezoneId: 'Asia/Tokyo' });
const seen = [];
const watch = (page) => {
    page.on('console', (m) => m.type() === 'error' && seen.push(`console: ${m.text().slice(0, 300)}`));
    page.on('pageerror', (e) => seen.push(`script: ${String(e).slice(0, 300)}`));
    page.on('response', (r) => r.status() >= 400 && seen.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`));
};
const login = async (page, id) => {
    await page.goto(`${base}/login`);
    await page.locator('input[type=email], input[name=email]').first().fill(`${id}@example.com`);
    await page.locator('input[type=password]').first().fill('trial-pass-7391');
    await Promise.all([page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 30000 }), page.keyboard.press('Enter')]);
};
const save = (name) => path.join(dir, `${name.replace(/[^\w-]/g, '_')}${phone ? '-phone' : ''}`);

// ログインは動画に入れない
const first = await context.newPage();
await login(first, who);
const state = await context.storageState();
await context.close();

const script = what.endsWith('.mjs') ? (await import(pathToFileURL(path.resolve(what)).href)).default : null;
const main = await browser.newContext({
    ...(phone ? { ...devices['iPhone 13'], defaultBrowserType: undefined } : { viewport: size, deviceScaleFactor: 2 }),
    locale: 'ja-JP', timezoneId: 'Asia/Tokyo', storageState: state,
    ...(script ? { recordVideo: { dir, size } } : {}),
});
main.setDefaultTimeout(10000);
const page = await main.newPage();
watch(page);
// ボタンを押した直後でも、返事が来てから撮る。通信が 0.6 秒止まるまで、長くても 10 秒待つ
let busy = 0, last = Date.now();
main.on('request', () => { busy++; last = Date.now(); });
for (const end of ['requestfinished', 'requestfailed']) main.on(end, () => { busy = Math.max(0, busy - 1); last = Date.now(); });
const settle = async (p) => {
    last = Date.now();
    for (const until = Date.now() + 10000; Date.now() < until && (busy > 0 || Date.now() - last < 600);) await p.waitForTimeout(100);
};
const shot = async (name, p = page) => {
    await settle(p);
    await p.screenshot({ path: `${save(name)}.png` });
    console.log(`写真: ${save(name)}.png`);
};
let failed = null;
try {
    if (script) {
        await script({ page, base, shot, browser, login });
    } else {
        const answer = await page.goto(base + rest[0]);
        console.log(`${rest[0]}: ${answer?.status()}`);
        await shot(what);
    }
} catch (e) {
    failed = e;
    await shot('stopped').catch(() => {});
}
const video = page.video();
await main.close();
if (video) {
    const to = `${save(path.basename(what, '.mjs'))}.webm`;
    fs.renameSync(await video.path(), to);
    console.log(`動画: ${to}（${(fs.statSync(to).size / 1048576).toFixed(1)}MB。GitHub に置けるのは 10MB まで）`);
}
await browser.close();
relay.close();
fs.writeFileSync(path.join(dir, 'browser.txt'), [...new Set(seen)].join('\n') + '\n');
console.log(seen.length ? `画面で起きたエラー:\n${[...new Set(seen)].slice(0, 10).join('\n')}` : '画面のエラーは無い');
if (failed) {
    console.log(`手順が途中で止まった: ${String(failed.message).split('\n')[0]}`);
}
process.exit(failed ? 1 : 0);
