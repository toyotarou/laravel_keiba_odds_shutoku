/**
 * keibaOddsGetTanpukuBatch_試作.mjs（12/1の週の下調べ用・本番では使わない）
 *
 * 【目的】
 *   今の keibaOddsGetTanpuku.mjs は1レースごとに
 *   「ブラウザ起動 → JRAトップ（networkidle 待ち）→ オッズ → 開催 → 単複」をくり返す。
 *   11/28 は1回平均39.6秒のうち、トップページの待ちが27.9秒だった。
 *   この試作は、1つのブラウザで、同じ開催の複数レースをまとめて取ったら何秒になるかを測るだけのもの。
 *   DBには何も書かない。JRAのページを読むだけ。
 *
 * 【今の作りとの違い】
 *   1. ブラウザは1回だけ起動する（レースごとに起動しない）
 *   2. 画像・フォント・動画は読み込まない
 *   3. トップページは networkidle を待たず、「オッズ」のリンクが出たら次へ進む
 *   4. 開催のレース一覧ページから、レースごとに「単複」を開いて表を読み、一覧へ戻る
 *
 * 【使い方】
 *   node keibaOddsGetTanpukuBatch_試作.mjs 2026-11-29 5 05 8 1,2,3
 *     引数：日付 開催回 場所コード 開催日次 レース番号（カンマ区切り）
 *
 * 【標準出力】
 *   { "races": { "1": [ {num,tan,fuku_min,fuku_max}, ... ], ... }, "timing_sec": { ... } }
 */
import { chromium } from 'playwright';

const args    = process.argv.slice(2);
const date    = args[0];
const kaisuu  = args[1];
const basho   = args[2];
const day     = args[3];
const raceNos = (args[4] ?? '').split(',').map(s => s.trim()).filter(s => s !== '');

const kaisaiMap = {
    '01': '札幌', '02': '函館', '03': '福島', '04': '新潟',
    '05': '東京', '06': '中山', '07': '中京', '08': '京都',
    '09': '阪神', '10': '小倉',
};
const bashoName = kaisaiMap[basho] ?? basho;
const kaisaiLabel = `${kaisuu}回${bashoName}${day}日`;

const t0 = Date.now();
const sec = () => Math.round((Date.now() - t0) / 100) / 10;
const timing = {};
const log = (msg) => process.stderr.write(`[${sec().toFixed(1)}秒] ${msg}\n`);

const result = { date, kaisai: kaisaiLabel, races: {}, timing_sec: timing, errors: [] };

let browser = null;
try {
    browser = await chromium.launch({ headless: true, args: ['--no-sandbox', '--disable-setuid-sandbox'] });
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    // 画像・フォント・動画は読み込まない（表の文字だけあればよい）
    await context.route('**/*', (route) => {
        const type = route.request().resourceType();
        if (type === 'image' || type === 'font' || type === 'media') return route.abort();
        return route.continue();
    });
    const page = await context.newPage();
    timing.browser_ready = sec();
    log('ブラウザ起動');

    // JRAトップ：networkidle は待たず、「オッズ」のリンクが出たら進む
    await page.goto('https://www.jra.go.jp/', { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.getByRole('link', { name: 'オッズ', exact: true }).first().waitFor({ timeout: 15000 });
    timing.top_ready = sec();
    log('トップページ（オッズのリンクが出た）');

    await page.getByRole('link', { name: 'オッズ', exact: true }).first().click();
    await page.locator('a', { hasText: kaisaiLabel }).first().waitFor({ timeout: 15000 });
    timing.odds_menu_ready = sec();
    log('オッズの開催選択ページ');

    await page.locator('a', { hasText: kaisaiLabel }).first().click();
    await page.waitForSelector('div.tanpuku a', { timeout: 15000 });
    timing.race_list_ready = sec();
    log(`${kaisaiLabel} のレース一覧`);

    for (const no of raceNos) {
        const tStart = sec();
        try {
            // 一覧の行から、そのレースの「単複」リンクを探して押す（今の mjs と同じ探し方）
            const ok = await page.evaluate((targetRace) => {
                const rows = Array.from(document.querySelectorAll('tbody tr'));
                for (const row of rows) {
                    const link = row.querySelector('div.tanpuku a');
                    if (!link) continue;
                    const attr = link.getAttribute('onclick') ?? link.getAttribute('href') ?? '';
                    const patterns = [
                        new RegExp(`\\/0*${targetRace}\\/`),
                        new RegExp(`[,']\\s*0*${targetRace}\\s*[,'"]`),
                    ];
                    if (patterns.some(p => p.test(attr))) { link.click(); return true; }
                }
                const row = rows[targetRace - 1];
                const link = row ? row.querySelector('div.tanpuku a') : null;
                if (link) { link.click(); return true; }
                return false;
            }, parseInt(no, 10));
            if (!ok) throw new Error(`${no}R の単複リンクが見つからない`);

            await page.waitForSelector('table.tanpuku tbody tr', { timeout: 15000 });
            const odds = await page.evaluate(() => {
                const out = [];
                document.querySelectorAll('table.tanpuku tbody tr').forEach(row => {
                    const num     = row.querySelector('td.num')?.textContent.trim() ?? '';
                    const tan     = row.querySelector('td.odds_tan')?.textContent.trim() ?? '';
                    const fukuMin = row.querySelector('td.odds_fuku span.min')?.textContent.trim() ?? '';
                    const fukuMax = row.querySelector('td.odds_fuku span.max')?.textContent.trim() ?? '';
                    if (num && tan) out.push({ num, tan, fuku_min: fukuMin, fuku_max: fukuMax });
                });
                return out;
            });
            result.races[no] = odds;
            timing[`race_${no}`] = Math.round((sec() - tStart) * 10) / 10;
            log(`${no}R：${odds.length}頭（${timing[`race_${no}`]}秒）`);

            // 一覧へ戻る
            await page.goBack({ waitUntil: 'domcontentloaded', timeout: 15000 });
            await page.waitForSelector('div.tanpuku a', { timeout: 15000 });
        } catch (e) {
            result.errors.push(`${no}R: ${e.message}`);
            log(`${no}R：失敗 ${e.message}`);
        }
    }
    timing.total = sec();
    log(`合計 ${timing.total}秒`);
} catch (e) {
    result.errors.push(e.message);
    timing.total = sec();
    log(`失敗 ${e.message}`);
} finally {
    if (browser) await browser.close();
}
console.log(JSON.stringify(result));
