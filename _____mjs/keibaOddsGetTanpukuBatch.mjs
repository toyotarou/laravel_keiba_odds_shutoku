/**
 * keibaOddsGetTanpukuBatch.mjs
 *
 * 【概要】
 *   JRA公式サイトの「オッズ」→「単勝・複勝」ページから、
 *   同じ開催（例「5回東京9日」）の複数レースの単勝・複勝オッズを、1つのブラウザでまとめて取得する。
 *   @ANCHOR-20261130-ODDS-BATCH  豊田さん 11/29「コードの直しで軽くする」・なるさん 11/28夜「1つのブラウザでまとめて取る」
 *
 * 【今までの keibaOddsGetTanpuku.mjs との違い】
 *   今まで：1レースごとに「ブラウザ起動 → JRAトップ（networkidle 待ち）→ オッズ → 開催 → 単複」をくり返す。
 *           11/28 は1回平均39.6秒、そのうちトップの待ちが27.9秒。同じ1分に3レース重なると1分を超え、次の分が飛んだ。
 *   この版：1. ブラウザは1回だけ起動する
 *           2. 画像・フォント・動画は読み込まない
 *           3. トップは networkidle を待たず、「オッズ」のリンクが出たら次へ進む
 *           4. 開催のレース一覧から、レースごとに「単複」を開いて表を読み、一覧へ戻る（渡された順に取る）
 *   11/30 開催中の試し（Mac）：3レースで 38秒 → 8.8秒。
 *   読み取る表・列（table.tanpuku の td.num / td.odds_tan / span.min / span.max）と、
 *   レースの「単複」リンクの探し方は、今までの keibaOddsGetTanpuku.mjs と同じ。
 *
 * 【引数】
 *   $1: date    - 日付（例 "2026-12-05"）
 *   $2: kaisuu  - 開催回数（例 "5"）
 *   $3: basho   - 場所コード（例 "05"）
 *   $4: day     - 開催日次（例 "1"）
 *   $5: races   - レース番号をカンマ区切りで、取る順に（例 "3,1,2"。6分前のレースを先頭にする）
 *
 * 【標準出力】（1行のJSON）
 *   {
 *     "races": {
 *       "3": { "raw": "[{\"num\":\"1\",...}]",          ← 今までの mjs の標準出力と同じ文字列（そのまま監査の raw_payload に入れる）
 *              "requested_at": "2026-12-05T01:02:03.456Z",  ← そのレースの「単複」を押した実時刻（UTC）
 *              "received_at":  "2026-12-05T01:02:04.567Z" } ← そのレースの表を読み終えた実時刻（UTC）
 *     },
 *     "errors": [ "4R: ..." ],
 *     "timing_sec": { ... }
 *   }
 *   取れなかったレースは races に入らない（PHP 側で「取得失敗」として今までどおり記録する）。
 */
import { chromium } from 'playwright';
import { createWriteStream } from 'fs';
import { fileURLToPath } from 'url';
import { dirname, join } from 'path';

const args    = process.argv.slice(2);
const date    = args[0] ?? '';
const kaisuu  = args[1] ?? '';
const basho   = args[2] ?? '';
const day     = args[3] ?? '';
const raceNos = (args[4] ?? '').split(',').map(s => s.trim()).filter(s => s !== '');

const kaisaiMap = {
    '01': '札幌', '02': '函館', '03': '福島', '04': '新潟',
    '05': '東京', '06': '中山', '07': '中京', '08': '京都',
    '09': '阪神', '10': '小倉',
};
const bashoName   = kaisaiMap[basho] ?? basho;
const kaisaiLabel = `${kaisuu}回${bashoName}${day}日`;

const __dirname = dirname(fileURLToPath(import.meta.url));
const logStream = createWriteStream(join(__dirname, 'keibaOddsGetTanpukuBatch.log'), { flags: 'a' });
// ログに書けなくても（権限など）、オッズの取得は止めない
logStream.on('error', () => {});
const t0  = Date.now();
const sec = () => Math.round((Date.now() - t0) / 100) / 10;
const log = (msg) => {
    const line = `[${new Date().toLocaleString('ja-JP')}] [${sec().toFixed(1)}秒] ${kaisaiLabel} ${msg}\n`;
    logStream.write(line);
};

const result = { date, kaisai: kaisaiLabel, races: {}, errors: [], timing_sec: {} };

let browser = null;
try {
    if (raceNos.length === 0) throw new Error('レース番号がありません');
    log(`開始 races=${raceNos.join(',')}`);

    browser = await chromium.launch({ headless: true, args: ['--no-sandbox', '--disable-setuid-sandbox'] });
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    await context.route('**/*', (route) => {
        const type = route.request().resourceType();
        if (type === 'image' || type === 'font' || type === 'media') return route.abort();
        return route.continue();
    });
    const page = await context.newPage();
    result.timing_sec.browser_ready = sec();

    await page.goto('https://www.jra.go.jp/', { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.getByRole('link', { name: 'オッズ', exact: true }).first().waitFor({ timeout: 15000 });
    result.timing_sec.top_ready = sec();

    await page.getByRole('link', { name: 'オッズ', exact: true }).first().click();
    await page.locator('a', { hasText: kaisaiLabel }).first().waitFor({ timeout: 15000 });
    result.timing_sec.odds_menu_ready = sec();

    await page.locator('a', { hasText: kaisaiLabel }).first().click();
    await page.waitForSelector('div.tanpuku a', { timeout: 15000 });
    result.timing_sec.race_list_ready = sec();
    log('レース一覧まで来ました');

    for (const no of raceNos) {
        const requestedAt = new Date().toISOString();
        const tStart = sec();
        try {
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
            if (!ok) throw new Error('単複リンクが見つかりません');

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
            const receivedAt = new Date().toISOString();
            if (odds.length === 0) throw new Error('表が空でした');
            result.races[no] = { raw: JSON.stringify(odds), requested_at: requestedAt, received_at: receivedAt };
            result.timing_sec[`race_${no}`] = Math.round((sec() - tStart) * 10) / 10;
            log(`${no}R ${odds.length}頭（${result.timing_sec[`race_${no}`]}秒）`);

            await page.goBack({ waitUntil: 'domcontentloaded', timeout: 15000 });
            await page.waitForSelector('div.tanpuku a', { timeout: 15000 });
        } catch (e) {
            result.errors.push(`${no}R: ${e.message}`);
            log(`${no}R 失敗 ${e.message}`);
            // 一覧へ戻れなかったときは、開催の一覧を開き直して次のレースへ進む
            try {
                if (!(await page.locator('div.tanpuku a').first().isVisible().catch(() => false))) {
                    await page.goto('https://www.jra.go.jp/', { waitUntil: 'domcontentloaded', timeout: 30000 });
                    await page.getByRole('link', { name: 'オッズ', exact: true }).first().click();
                    await page.locator('a', { hasText: kaisaiLabel }).first().click();
                    await page.waitForSelector('div.tanpuku a', { timeout: 15000 });
                }
            } catch (e2) {
                result.errors.push(`一覧へ戻れません: ${e2.message}`);
                log(`一覧へ戻れません ${e2.message}`);
                break;
            }
        }
    }
} catch (e) {
    result.errors.push(e.message);
    log(`失敗 ${e.message}`);
} finally {
    result.timing_sec.total = sec();
    log(`終了 取れた=${Object.keys(result.races).join(',') || 'なし'} 合計${result.timing_sec.total}秒`);
    if (browser) await browser.close().catch(() => {});
    logStream.end();
}
console.log(JSON.stringify(result));
