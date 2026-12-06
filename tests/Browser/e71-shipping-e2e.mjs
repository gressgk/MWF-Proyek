import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '../..');
const ARTIFACT_SCREENSHOT_DIR = process.env.E71D_SCREENSHOT_DIR
    || process.env.E71C_SCREENSHOT_DIR
    || 'C:\\Users\\Nosh\\Backups\\wecare_dev\\E7.1-D\\browser-screenshots';

const BROWSER_CANDIDATES = [
    process.env.E53_BROWSER_PATH,
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
].filter(Boolean);

const BROWSER_PATH = BROWSER_CANDIDATES.find((p) => fs.existsSync(p));
if (!BROWSER_PATH) {
    throw new Error('No Chromium/Edge executable found for E7.1-C browser verification.');
}

fs.mkdirSync(ARTIFACT_SCREENSHOT_DIR, { recursive: true });

class CdpClient {
    constructor(wsUrl) {
        this.ws = new WebSocket(wsUrl);
        this.nextId = 1;
        this.pending = new Map();
        this.handlers = new Map();
    }

    async connect() {
        await new Promise((resolve, reject) => {
            this.ws.addEventListener('open', resolve);
            this.ws.addEventListener('error', reject);
            this.ws.addEventListener('message', (evt) => {
                const msg = JSON.parse(evt.data);
                if (msg.id) {
                    const p = this.pending.get(msg.id);
                    if (p) {
                        this.pending.delete(msg.id);
                        if (msg.error) p.reject(new Error(`${msg.error.code}: ${msg.error.message}`));
                        else p.resolve(msg.result);
                    }
                } else if (msg.method) {
                    const key = `${msg.sessionId || ''}:${msg.method}`;
                    for (const h of this.handlers.get(key) || []) h(msg.params);
                }
            });
        });
    }

    on(method, handler, sessionId = '') {
        const key = `${sessionId}:${method}`;
        const list = this.handlers.get(key) || [];
        list.push(handler);
        this.handlers.set(key, list);
    }

    send(method, params = {}, sessionId = undefined) {
        const id = this.nextId++;
        const payload = { id, method, params };
        if (sessionId) payload.sessionId = sessionId;
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.ws.send(JSON.stringify(payload));
        });
    }

    close() {
        this.ws.close();
    }
}

function sleep(ms) {
    return new Promise((r) => setTimeout(r, ms));
}

function renderBlade(scenario, baseUrl) {
    return execFileSync('php', [path.join(__dirname, 'render-fixtures.php'), scenario, baseUrl], {
        cwd: REPO_ROOT,
        encoding: 'utf8',
    });
}

async function run() {
    let browserProc = null;
    let tempProfileDir = null;
    let cdp = null;
    let server = null;

    const checks = [];
    const recordCheck = (name, ok) => {
        assert.equal(ok, true, `Browser check failed: ${name}`);
        checks.push({ name, passed: true });
    };

    const pageErrors = [];
    const blockedExternal = [];
    const apiLog = [];
    let quoteDelayMs = 0;
    let quoteMode = 'normal';
    let locationMode = 'normal';
    let locationDelays = {};
    let quoteDelays = {};

    try {
        server = http.createServer(async (req, res) => {
            const urlObj = new URL(req.url, `http://${req.headers.host}`);
            const pathname = urlObj.pathname;

            if (pathname === '/favicon.ico') {
                res.writeHead(204);
                res.end();
                return;
            }

            if (req.method === 'POST' && pathname === '/__mock/config') {
                const chunks = [];
                for await (const c of req) chunks.push(c);
                const cfg = JSON.parse(Buffer.concat(chunks).toString('utf8'));
                if (cfg.quoteDelayMs !== undefined) quoteDelayMs = cfg.quoteDelayMs;
                if (cfg.quoteMode !== undefined) quoteMode = cfg.quoteMode;
                if (cfg.locationMode !== undefined) locationMode = cfg.locationMode;
                if (cfg.locationDelays !== undefined) locationDelays = cfg.locationDelays;
                if (cfg.quoteDelays !== undefined) quoteDelays = cfg.quoteDelays;
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ ok: true }));
                return;
            }

            if (pathname.startsWith('/css/') || pathname.startsWith('/js/') || pathname.startsWith('/img/')) {
                const cleanRel = pathname.replace(/^\/+/, '').replace(/\.\./g, '');
                const fullPath = path.join(REPO_ROOT, 'public', cleanRel);
                if (!fullPath.startsWith(path.join(REPO_ROOT, 'public')) || !fs.existsSync(fullPath)) {
                    res.writeHead(204);
                    res.end();
                    return;
                }
                const ext = path.extname(fullPath).toLowerCase();
                const mime = {
                    '.css': 'text/css; charset=utf-8',
                    '.js': 'application/javascript; charset=utf-8',
                    '.png': 'image/png',
                    '.jpg': 'image/jpeg',
                    '.svg': 'image/svg+xml',
                }[ext] || 'application/octet-stream';
                res.writeHead(200, { 'Content-Type': mime });
                fs.createReadStream(fullPath).pipe(res);
                return;
            }

            if (pathname === '/donatur/donasi/campaign-selimut-sintetis/barang') {
                const scenario = urlObj.searchParams.get('scenario') || 'donasi-barang-shipping';
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(renderBlade(scenario, `http://${req.headers.host}`));
                return;
            }

            if (pathname === '/mitra/campaign/tambah') {
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(renderBlade('campaign-form-create', `http://${req.headers.host}`));
                return;
            }

            if (pathname === '/mitra/campaign/7201/edit') {
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(renderBlade('campaign-form-edit-goods', `http://${req.headers.host}`));
                return;
            }

            if (pathname === '/donatur/donasi/campaign-selimut-sintetis/barang/shipping/locations'
                || pathname === '/mitra/campaign/shipping/locations'
                || pathname === '/mitra/campaign/7201/shipping/locations') {
                const q = urlObj.searchParams.get('q') || '';
                const dMs = locationDelays[q] || 0;
                apiLog.push({ type: 'location', pathname, q, delayMs: dMs });

                if (dMs > 0) {
                    await sleep(dMs);
                }

                if (locationMode === 'unavailable') {
                    res.writeHead(503, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: false,
                        error_code: 'selection_store_unavailable',
                        message: 'Layanan penyimpanan pilihan lokasi sedang tidak tersedia. Anda tetap dapat mengirim donasi secara manual.',
                        items: [],
                    }));
                    return;
                }

                if (q === 'xss') {
                    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: true,
                        error_code: null,
                        message: null,
                        items: [{
                            selection_token: 'tok-xss-' + 'a'.repeat(56),
                            id: 31555,
                            label: '<img src=x onerror="window.__xssTriggered=true"> KEMAYORAN',
                        }],
                    }));
                    return;
                }

                if (q === 'slowloc') {
                    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: true,
                        error_code: null,
                        message: null,
                        items: [{
                            selection_token: 'tok-slowloc-' + 's'.repeat(52),
                            id: 31555,
                            label: 'SLOWLOC LAMA, JAKARTA PUSAT, 10620',
                        }],
                    }));
                    return;
                }

                if (q === 'fastloc') {
                    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: true,
                        error_code: null,
                        message: null,
                        items: [{
                            selection_token: 'tok-fastloc-' + 'f'.repeat(52),
                            id: 31556,
                            label: 'FASTLOC BARU, BANDUNG WETAN, 40115',
                        }],
                    }));
                    return;
                }

                res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                res.end(JSON.stringify({
                    ok: true,
                    error_code: null,
                    message: null,
                    items: [{
                        selection_token: 'tok-loc-' + 'a'.repeat(56),
                        id: 31555,
                        label: 'KEMAYORAN, JAKARTA PUSAT, DKI JAKARTA, 10620',
                    }],
                }));
                return;
            }

            if (req.method === 'POST' && pathname === '/donatur/donasi/campaign-selimut-sintetis/barang/shipping/quotes') {
                const chunks = [];
                for await (const c of req) chunks.push(c);
                const body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
                const specificDelay = quoteDelays[String(body.weight_grams)] ?? quoteDelays[body.origin_selection_token] ?? quoteDelayMs;
                apiLog.push({ type: 'quote', body, quoteMode, delayMs: specificDelay });

                if (specificDelay > 0) {
                    await sleep(specificDelay);
                }

                if (quoteMode === 'store_unavailable') {
                    res.writeHead(503, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: false,
                        error_code: 'quote_store_unavailable',
                        message: 'Layanan penyimpanan estimasi ongkos kirim sedang tidak tersedia.',
                        quotes: [],
                    }));
                    return;
                }

                if (quoteMode === 'unavailable') {
                    res.writeHead(503, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: false,
                        error_code: 'provider_unavailable',
                        message: 'Penyedia layanan pengiriman sedang mengalami gangguan sementara.',
                        quotes: [],
                    }));
                    return;
                }

                if (quoteMode === 'empty') {
                    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                    res.end(JSON.stringify({
                        ok: true,
                        error_code: null,
                        message: 'Tidak ada layanan pengiriman tersedia untuk rute dan berat tersebut.',
                        quotes: [],
                    }));
                    return;
                }

                res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
                const tag = `${body.weight_grams}g-${body.origin_selection_token === ('tok-fastloc-' + 'f'.repeat(52)) ? 'FAST' : 'MAIN'}`;
                res.end(JSON.stringify({
                    ok: true,
                    error_code: null,
                    message: null,
                    destination_label: 'BANDUNG WETAN, BANDUNG, JAWA BARAT',
                    quotes: [
                        {
                            quote_token: 'tok-quote-reg-' + tag + '-' + 'b'.repeat(40),
                            courier: body.courier || 'JNE',
                            courier_code: 'jne',
                            service: 'REG',
                            description: '<img src=x onerror="window.__xssTriggered=true"> Layanan Reguler ' + tag,
                            cost_idr: 18000,
                            etd: '2-3',
                        },
                        {
                            quote_token: 'tok-quote-yes-' + tag + '-' + 'c'.repeat(40),
                            courier: body.courier || 'JNE',
                            courier_code: 'jne',
                            service: 'YES',
                            description: 'Yakin Esok Sampai ' + tag,
                            cost_idr: 32000,
                            etd: '1-1',
                        },
                    ],
                }));
                return;
            }

            res.writeHead(404);
            res.end('Not Found');
        });

        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const port = server.address().port;
        const baseUrl = `http://127.0.0.1:${port}`;

        tempProfileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'e71c-browser-'));
        browserProc = spawn(BROWSER_PATH, [
            '--headless=new',
            '--disable-gpu',
            '--no-sandbox',
            `--user-data-dir=${tempProfileDir}`,
            '--remote-debugging-port=0',
            'about:blank',
        ], { stdio: ['ignore', 'pipe', 'pipe'] });

        const wsUrl = await new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Browser CDP timeout')), 15000);
            const onData = (chunk) => {
                const m = /DevTools listening on (ws:\/\/[^\s]+)/.exec(chunk.toString('utf8'));
                if (m) {
                    clearTimeout(timeout);
                    resolve(m[1]);
                }
            };
            browserProc.stderr.on('data', onData);
            browserProc.stdout.on('data', onData);
        });

        cdp = new CdpClient(wsUrl);
        await cdp.connect();
        const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });

        await cdp.send('Page.enable', {}, sessionId);
        await cdp.send('Runtime.enable', {}, sessionId);
        await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] }, sessionId);

        cdp.on('Fetch.requestPaused', async (ev) => {
            const reqUrl = ev.request.url;
            const allowed = reqUrl.startsWith(baseUrl)
                || reqUrl.startsWith('https://cdn.jsdelivr.net/')
                || reqUrl.startsWith('data:')
                || reqUrl.startsWith('blob:')
                || reqUrl.startsWith('about:');
            if (!allowed) {
                blockedExternal.push(reqUrl);
                await cdp.send('Fetch.failRequest', { requestId: ev.requestId, errorReason: 'BlockedByClient' }, sessionId).catch(() => {});
                return;
            }
            await cdp.send('Fetch.continueRequest', { requestId: ev.requestId }, sessionId).catch(() => {});
        }, sessionId);

        cdp.on('Runtime.exceptionThrown', (ev) => {
            pageErrors.push(ev.exceptionDetails?.text || 'Runtime exception');
        }, sessionId);

        const evalJs = async (expression) => {
            const r = await cdp.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
            if (r.exceptionDetails) {
                throw new Error(`Eval exception: ${JSON.stringify(r.exceptionDetails)}`);
            }
            return r.result?.value;
        };

        const goto = async (url) => {
            const loaded = new Promise((resolve) => {
                const h = () => resolve();
                cdp.on('Page.loadEventFired', h, sessionId);
            });
            await cdp.send('Page.navigate', { url }, sessionId);
            await loaded;
            await sleep(150);
        };

        // -----------------------------------------------------------------
        // 1. Load Donasi Barang form & check initial self-shipping state
        // -----------------------------------------------------------------
        await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false }, sessionId);
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang`);

        const initial = await evalJs(`(() => {
            const text = document.body.innerText;
            const selfSec = document.getElementById('shippingSelfSection');
            const destInput = document.getElementById('tujuanPengirimanDisplay');
            return {
                hasSection: !selfSec.classList.contains('d-none'),
                noHardcodedKomship: !text.includes('Rp25.000 - Rp45.000') && !text.includes('Estimasi Ongkir (Komship)'),
                destReadOnly: destInput.readOnly === true && destInput.value.includes('BANDUNG WETAN'),
            };
        })()`);
        recordCheck('1. Self-shipping section visible initially', initial.hasSection);
        recordCheck('16. No hardcoded Komship price placeholder remains', initial.noHardcodedKomship);
        recordCheck('9. Campaign destination remains read-only to donor', initial.destReadOnly);

        // 2 & 3. Direct delivery hides/disables controls & repeated clicks remain deterministic
        await evalJs(`document.getElementById('diantarLangsung').click();`);
        await evalJs(`document.getElementById('diantarLangsung').click();`);
        const directState = await evalJs(`(() => {
            const selfSec = document.getElementById('shippingSelfSection');
            return {
                hidden: selfSec.classList.contains('d-none'),
                ekspedisiDisabled: document.getElementById('ekspedisiSelect').disabled,
                noResiRequired: document.getElementById('noResiInput').required,
            };
        })()`);
        recordCheck('2. Direct delivery hides and disables shipping controls', directState.hidden && directState.ekspedisiDisabled && !directState.noResiRequired);

        await evalJs(`document.getElementById('kirimSendiri').click();`);
        await evalJs(`document.getElementById('kirimSendiri').click();`);
        const selfAgain = await evalJs(`!document.getElementById('shippingSelfSection').classList.contains('d-none') && !document.getElementById('ekspedisiSelect').disabled`);
        recordCheck('3. Repeated method switching remains deterministic', selfAgain);

        // 4. Location input debounce (400ms)
        apiLog.length = 0;
        await evalJs(`(() => {
            const el = document.getElementById('originSearchInput');
            el.value = 'ke';
            el.dispatchEvent(new Event('input'));
            el.value = 'kem';
            el.dispatchEvent(new Event('input'));
            el.value = 'kemayoran';
            el.dispatchEvent(new Event('input'));
        })()`);
        await sleep(150);
        recordCheck('4a. Debounce suppresses immediate search before 400ms', apiLog.filter((x) => x.type === 'location').length === 0);
        await sleep(450);
        const locCalls = apiLog.filter((x) => x.type === 'location');
        recordCheck('4b. Debounce fires single search for final query', locCalls.length === 1 && locCalls[0].q === 'kemayoran');

        // 5. Location search selection works
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        const selectedOrigin = await evalJs(`document.getElementById('originSelectionTokenInput').value`);
        recordCheck('5. Origin location selection sets opaque token', selectedOrigin.startsWith('tok-loc-'));

        // 10 & 11 & 17. Quote calculation, multiple service options, XSS-safe rendering, token selection
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '1000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(200);
        const quoteDom = await evalJs(`(() => {
            const opts = document.querySelectorAll('#quoteOptionsList input[type="radio"]');
            if (opts.length === 2) { opts[0].click(); }
            return {
                count: opts.length,
                token: document.getElementById('shippingQuoteTokenInput').value,
                layanan: document.getElementById('layananKurirInput').value,
                summary: document.getElementById('selectedQuoteSummary').textContent,
                xssTriggered: Boolean(window.__xssTriggered),
                safeLiteralRendered: document.getElementById('quoteOptionsList').textContent.includes('<img src=x'),
            };
        })()`);
        recordCheck('10. Multiple service options display correctly', quoteDom.count === 2);
        recordCheck('11. Selected quotation produces correct token submission state', quoteDom.token.startsWith('tok-quote-reg-') && quoteDom.layanan === 'REG');
        recordCheck('17. Unsafe provider text renders as literal text without XSS execution', !quoteDom.xssTriggered && quoteDom.safeLiteralRendered);

        // Save desktop screenshot of selected quote
        const shot1 = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'donasi-barang-quoted.png'), Buffer.from(shot1.data, 'base64'));

        // 6, 7, 8. Changing origin, weight, or courier invalidates quote
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '2000';
            w.dispatchEvent(new Event('input'));
        })()`);
        recordCheck('7. Changing parcel weight invalidates quotation', await evalJs(`document.getElementById('shippingQuoteTokenInput').value === ''`));

        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        await evalJs(`document.querySelector('#quoteOptionsList input[type="radio"]').click();`);
        await evalJs(`(() => {
            const e = document.getElementById('ekspedisiSelect');
            e.value = 'SiCepat';
            e.dispatchEvent(new Event('change'));
        })()`);
        recordCheck('8. Changing courier invalidates quotation', await evalJs(`document.getElementById('shippingQuoteTokenInput').value === ''`));

        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        await evalJs(`document.querySelector('#quoteOptionsList input[type="radio"]').click();`);
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'band';
            o.dispatchEvent(new Event('input'));
        })()`);
        recordCheck('6. Changing selected location invalidates quotation', await evalJs(`document.getElementById('shippingQuoteTokenInput').value === '' && document.getElementById('originSelectionTokenInput').value === ''`));
        await sleep(500);

        async function waitForCondition(jsExpr, timeoutMs = 2500) {
            const deadline = Date.now() + timeoutMs;
            while (Date.now() < deadline) {
                const ok = await evalJs(`Boolean(${jsExpr})`);
                if (ok) return true;
                await sleep(50);
            }
            return false;
        }

        async function waitForSelector(selector, timeoutMs = 2500) {
            const found = await waitForCondition(`document.querySelector(${JSON.stringify(selector)})`, timeoutMs);
            if (!found) {
                throw new Error(`Timed out waiting for selector: ${selector}`);
            }
        }

        // Re-select origin for stale response & direct-delivery abort tests
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#originSearchResults button');
        await evalJs(`document.querySelector('#originSearchResults button').click();`);

        // 12. Stale quotation response cannot overwrite newer selection/change
        quoteDelayMs = 300;
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(50);
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '3000';
            w.dispatchEvent(new Event('input'));
        })()`);
        await sleep(400);
        const afterStale = await evalJs(`document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('shippingQuoteTokenInput').value === ''`);
        recordCheck('12. Stale quotation response cannot overwrite newer parameter change', afterStale);

        // 13. Switching to direct delivery during pending request discards response
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(50);
        await evalJs(`document.getElementById('diantarLangsung').click();`);
        await sleep(400);
        const afterDirectAbort = await evalJs(`document.getElementById('shippingSelfSection').classList.contains('d-none') && document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('shippingQuoteTokenInput').value === ''`);
        recordCheck('13. Switching to direct delivery during pending request discards response', afterDirectAbort);
        quoteDelayMs = 0;

        // 14 & 15. Provider unavailable & empty result feedback permit manual continuation
        await evalJs(`document.getElementById('kirimSendiri').click();`);
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#originSearchResults button');
        await evalJs(`document.querySelector('#originSearchResults button').click();`);

        quoteMode = 'unavailable';
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        const unavailOk = await evalJs(`document.getElementById('quoteStatusBox').textContent.includes('gangguan sementara') && !document.getElementById('submitDonasiBarangBtn').disabled`);
        recordCheck('14. Provider unavailable permits manual continuation', unavailOk);

        quoteMode = 'empty';
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        const emptyOk = await evalJs(`document.getElementById('quoteStatusBox').textContent.includes('Tidak ada layanan') && !document.getElementById('submitDonasiBarangBtn').disabled`);
        recordCheck('15. Valid empty result displays feedback and allows continuation', emptyOk);
        quoteMode = 'normal';

        // 21. Validation failure does not silently restore an invalid quote
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang?scenario=donasi-barang-validation-error`);
        const valRecovery = await evalJs(`(() => ({
            nama: document.getElementById('namaBarangInput').value,
            quoteToken: document.getElementById('shippingQuoteTokenInput').value,
            originToken: document.getElementById('originSelectionTokenInput').value,
        }))()`);
        recordCheck('21. Validation failure does not silently restore invalid quote token', valRecovery.nama === 'Selimut Tebal' && valRecovery.quoteToken === '' && valRecovery.originToken === '');

        // 22. Mobile viewport usability (375x812)
        await cdp.send('Emulation.setDeviceMetricsOverride', { width: 375, height: 812, deviceScaleFactor: 2, mobile: true }, sessionId);
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang`);
        const mobileOk = await evalJs(`document.documentElement.scrollWidth <= window.innerWidth + 1 && document.getElementById('submitDonasiBarangBtn').getBoundingClientRect().height > 30`);
        recordCheck('22. Mobile layout remains usable without horizontal overflow', mobileOk);
        const shotMobile = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'donasi-barang-mobile.png'), Buffer.from(shotMobile.data, 'base64'));

        // -----------------------------------------------------------------
        // 18, 19, 20. Recipient Campaign Form (Create & Edit)
        // -----------------------------------------------------------------
        await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false }, sessionId);
        await goto(`${baseUrl}/mitra/campaign/tambah`);
        const createMoneyHidden = await evalJs(`document.getElementById('targetBarangFields').classList.contains('d-none')`);
        recordCheck('18. Money-only recipient campaign hides destination selection', createMoneyHidden);

        await evalJs(`(() => {
            const sel = document.querySelector('select[name="tipe_bantuan"]');
            sel.value = 'barang';
            toggleTargetFields('barang');
            sel.dispatchEvent(new Event('change'));
        })()`);
        const createGoodsShown = await evalJs(`!document.getElementById('targetBarangFields').classList.contains('d-none') && !document.getElementById('campaignDestinationPickerRoot').classList.contains('d-none')`);
        recordCheck('19. Goods-capable recipient campaign displays destination selection', createGoodsShown);

        await goto(`${baseUrl}/mitra/campaign/7201/edit`);
        const editPreserved = await evalJs(`document.getElementById('campaignDestinationSelectedLabel').textContent.includes('BANDUNG WETAN')`);
        recordCheck('20. Campaign edit preserves existing destination display', editPreserved);

        const shot2 = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'campaign-form-edit-destination.png'), Buffer.from(shot2.data, 'base64'));

        // -----------------------------------------------------------------
        // C-02. Controlled Stale-Response, Unselected Invalidation, Loading
        // Ownership, Detached Radio Safety & Token Store Failure Checks
        // -----------------------------------------------------------------
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang`);

        // Select origin & request quotes WITHOUT clicking any radio option
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#originSearchResults button');
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '1000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(200);

        // C-02 #1: Unselected options displayed -> weight changes -> options cleared immediately
        recordCheck('C02-01a. Unselected quote options displayed initially', await evalJs(`document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 2 && document.getElementById('shippingQuoteTokenInput').value === ''`));
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '1500';
            w.dispatchEvent(new Event('input'));
        })()`);
        recordCheck('C02-01b. Unselected quote options cleared immediately when weight changes', await evalJs(`document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('quoteOptionsList').classList.contains('d-none')`));

        // C-02 #2: Unselected options displayed -> courier changes -> options cleared immediately
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        await evalJs(`(() => {
            const e = document.getElementById('ekspedisiSelect');
            e.value = 'SiCepat';
            e.dispatchEvent(new Event('change'));
        })()`);
        recordCheck('C02-02. Unselected quote options cleared immediately when courier changes', await evalJs(`document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('shippingQuoteTokenInput').value === ''`));

        // C-02 #10: Detached / obsolete radio option cannot restore tokens after invalidation
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(200);
        const detachedSafety = await evalJs(`(() => {
            const staleRadio = document.querySelector('#quoteOptionsList input[type="radio"]');
            // Change weight so current quoteGen invalidates staleRadio
            const w = document.getElementById('beratGramInput');
            w.value = '1800';
            w.dispatchEvent(new Event('input'));
            // Dispatch change event directly on the detached staleRadio
            staleRadio.checked = true;
            staleRadio.dispatchEvent(new Event('change'));
            return {
                token: document.getElementById('shippingQuoteTokenInput').value,
                layanan: document.getElementById('layananKurirInput').value,
                summaryHidden: document.getElementById('selectedQuoteSummary').classList.contains('d-none'),
            };
        })()`);
        recordCheck('C02-10. Detached obsolete quote radio cannot restore token or service', detachedSafety.token === '' && detachedSafety.layanan === '' && detachedSafety.summaryHidden);

        // Install fetch wrapper that strips AbortSignal when window.__stripSignal === true
        // so slow responses are actually delivered and generation checks are genuinely exercised!
        await evalJs(`(() => {
            const origFetch = window.fetch.bind(window);
            window.fetch = function (url, opts) {
                if (window.__stripSignal && opts && opts.signal) {
                    const clone = Object.assign({}, opts);
                    delete clone.signal;
                    return origFetch(url, clone);
                }
                return origFetch(url, opts);
            };
        })()`);

        // C-02 #4 & #5: Origin text change & different origin selection while quotation is pending
        quoteDelayMs = 450;
        await evalJs(`window.__stripSignal = true; document.getElementById('cekOngkirBtn').click();`);
        await sleep(60);
        // Edit origin text during in-flight quote (even though signal is stripped, old response must be ignored!)
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'fastloc';
            o.dispatchEvent(new Event('input'));
        })()`);
        await sleep(550);
        const originEditWhilePending = await evalJs(`document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('shippingQuoteTokenInput').value === '' && document.querySelectorAll('#originSearchResults button').length === 1`);
        recordCheck('C02-04. Origin text edit while quotation pending rejects stale delivered response', originEditWhilePending);

        // Select new origin ('fastloc') while old quote request is still pending (test #5)
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        quoteDelays = {};
        quoteDelayMs = 500;
        await evalJs(`document.getElementById('beratGramInput').value = '1000'; document.getElementById('beratGramInput').dispatchEvent(new Event('input'));`);
        // Kick off slow quote for main token? Let's test selecting slowloc then fastloc directly during quote
        await evalJs(`(() => {
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(60);
        // Change origin search & pick kemayoran while quote for fastloc is pending
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await sleep(460);
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        await sleep(200);
        const diffOriginWhilePending = await evalJs(`document.getElementById('originSelectionTokenInput').value.startsWith('tok-loc-') && document.querySelectorAll('#quoteOptionsList input[type="radio"]').length === 0 && document.getElementById('shippingQuoteTokenInput').value === ''`);
        recordCheck('C02-05. Selecting different origin while old quote pending prevents old quote restore', diffOriginWhilePending);
        quoteDelayMs = 0;

        // C-02 #6: Old location response arrives during NEW 400ms debounce window (strip signal!)
        locationDelays = { slowloc: 300, fastloc: 10 };
        await evalJs(`(() => {
            window.__stripSignal = true;
            const o = document.getElementById('originSearchInput');
            o.value = 'slowloc';
            o.dispatchEvent(new Event('input'));
        })()`);
        await sleep(460); // slowloc debounced & sent at ~400ms, completes at ~700ms
        // At 460ms (while slowloc fetch is in-flight), user edits to 'fastloc' starting a NEW 400ms debounce window
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'fastloc';
            o.dispatchEvent(new Event('input'));
        })()`);
        await sleep(340); // total elapsed during debounce ~340ms: slowloc HTTP has ALREADY finished at ~700ms (240ms into new debounce)!
        const duringDebounce = await evalJs(`document.getElementById('originSearchResults').textContent`);
        recordCheck('C02-06a. Stale location response arriving during new debounce window is rejected', !duringDebounce.includes('SLOWLOC LAMA'));
        await waitForSelector('#originSearchResults button'); // fastloc debounce fires and resolves
        const afterNewLoc = await evalJs(`document.getElementById('originSearchResults').textContent`);
        recordCheck('C02-06b. Newer location search renders cleanly after debounce', afterNewLoc.includes('FASTLOC BARU'));
        locationDelays = {};

        // Select fastloc
        await evalJs(`document.querySelector('#originSearchResults button').click();`);

        // C-02 #7, #8, #9: Out-of-order quote responses + loading/button ownership
        quoteDelays = { '1000': 450, '2000': 30 };
        await evalJs(`(() => {
            window.__stripSignal = true;
            const w = document.getElementById('beratGramInput');
            w.value = '1000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(60); // Req1 (1000g, 450ms delay) is in-flight
        // User edits weight to 2000g (invalidates Req1, re-enables button) and starts Req2 (2000g, 30ms delay) — WAIT: test both Req1 finishing BEFORE Req2 finishes AND Req1 finishing AFTER Req2!
        quoteDelays = { '1000': 250, '2000': 550 };
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '1000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(40); // ReqA (250ms delay) in flight
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '2000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(320); // ReqA (250ms) has completed BEFORE ReqB (550ms)!
        const whileReqBInFlight = await evalJs(`(() => ({
            loadingVisible: !document.getElementById('quoteLoading').classList.contains('d-none'),
            btnDisabled: document.getElementById('cekOngkirBtn').disabled,
            optionsText: document.getElementById('quoteOptionsList').textContent,
        }))()`);
        recordCheck('C02-08. Older request completion does NOT hide newer request loading indicator', whileReqBInFlight.loadingVisible);
        recordCheck('C02-09. Older request completion does NOT re-enable newer request Cek Ongkir button', whileReqBInFlight.btnDisabled);
        recordCheck('C02-07a. Older request response does NOT populate options while newer request runs', !whileReqBInFlight.optionsText.includes('1000g'));
        await sleep(350); // ReqB completes
        const afterReqBComplete = await evalJs(`(() => ({
            loadingHidden: document.getElementById('quoteLoading').classList.contains('d-none'),
            btnEnabled: !document.getElementById('cekOngkirBtn').disabled,
            optionsText: document.getElementById('quoteOptionsList').textContent,
        }))()`);
        recordCheck('C02-07b. Newer request completes, populates options, hides loading, and re-enables button', afterReqBComplete.loadingHidden && afterReqBComplete.btnEnabled && afterReqBComplete.optionsText.includes('2000g'));

        // Now reverse: ReqC (1000g, 500ms) starts first, ReqD (2000g, 40ms) starts second & finishes FIRST, then ReqC arrives LATE!
        quoteDelays = { '1000': 500, '2000': 40 };
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '1000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(40);
        await evalJs(`(() => {
            const w = document.getElementById('beratGramInput');
            w.value = '2000';
            w.dispatchEvent(new Event('input'));
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(150); // ReqD (40ms) done; click option 0
        await evalJs(`document.querySelector('#quoteOptionsList input[type="radio"]').click();`);
        await sleep(450); // Late ReqC arrives!
        const lateReqCArrived = await evalJs(`(() => ({
            token: document.getElementById('shippingQuoteTokenInput').value,
            optionsText: document.getElementById('quoteOptionsList').textContent,
        }))()`);
        recordCheck('C02-07c. Late slower older quotation cannot overwrite newer selected 2000g quote', lateReqCArrived.token.includes('2000g-') && !lateReqCArrived.optionsText.includes('1000g'));
        quoteDelays = {};

        // C-02 #12: Switching back to self-shipping does not restore stale quote state
        await evalJs(`document.getElementById('diantarLangsung').click();`);
        await evalJs(`document.getElementById('kirimSendiri').click();`);
        const afterBackSelf = await evalJs(`(() => ({
            quoteToken: document.getElementById('shippingQuoteTokenInput').value,
            originToken: document.getElementById('originSelectionTokenInput').value,
            optionsCount: document.querySelectorAll('#quoteOptionsList input[type="radio"]').length,
            summaryHidden: document.getElementById('selectedQuoteSummary').classList.contains('d-none'),
        }))()`);
        recordCheck('C02-12. Switching direct -> self-shipping does not restore stale quote or origin state', afterBackSelf.quoteToken === '' && afterBackSelf.originToken === '' && afterBackSelf.optionsCount === 0 && afterBackSelf.summaryHidden);

        // C-02 #18 & #19: Token storage unavailable state (location & quote 503) still keeps manual submit available
        locationMode = 'unavailable';
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForCondition(`document.getElementById('originStatusBox').textContent.includes('tidak tersedia')`);
        const locStoreFail = await evalJs(`document.getElementById('originStatusBox').textContent.includes('tidak tersedia') && !document.getElementById('submitDonasiBarangBtn').disabled`);
        recordCheck('C02-18a. Selection store failure shows unavailable message and preserves manual submit', locStoreFail);
        locationMode = 'normal';

        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#originSearchResults button');
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        quoteMode = 'store_unavailable';
        await evalJs(`document.getElementById('cekOngkirBtn').click();`);
        await sleep(350);
        const quoteStoreFail = await evalJs(`document.getElementById('quoteStatusBox').textContent.includes('tidak tersedia') && !document.getElementById('submitDonasiBarangBtn').disabled`);
        recordCheck('C02-18b. Quote store failure shows unavailable message and preserves manual submit', quoteStoreFail);
        quoteMode = 'normal';

        // C-02 #13-#17: Recipient destination picker state & debounce race checks
        await goto(`${baseUrl}/mitra/campaign/7201/edit`);
        await evalJs(`(() => {
            const origFetch = window.fetch.bind(window);
            window.fetch = function (url, opts) {
                if (window.__stripSignal && opts && opts.signal) {
                    const clone = Object.assign({}, opts);
                    delete clone.signal;
                    return origFetch(url, clone);
                }
                return origFetch(url, opts);
            };
        })()`);

        // Recipient stale response during debounce (#14)
        locationDelays = { slowloc: 300, fastloc: 10 };
        await evalJs(`(() => {
            window.__stripSignal = true;
            const el = document.getElementById('campaignDestinationSearchInput');
            el.value = 'slowloc';
            el.dispatchEvent(new Event('input'));
        })()`);
        await sleep(460);
        await evalJs(`(() => {
            const el = document.getElementById('campaignDestinationSearchInput');
            el.value = 'fastloc';
            el.dispatchEvent(new Event('input'));
        })()`);
        await sleep(340);
        const recipDuringDebounce = await evalJs(`document.getElementById('campaignDestinationResults').textContent`);
        recordCheck('C02-14. Recipient stale location response during debounce window is rejected', !recipDuringDebounce.includes('SLOWLOC LAMA'));
        await waitForSelector('#campaignDestinationResults button');
        locationDelays = {};

        // Select unsaved destination then edit search text -> pending token cleared, saved BANDUNG WETAN preserved (#13, #15)
        await evalJs(`document.querySelector('#campaignDestinationResults button').click();`);
        const recipSelected = await evalJs(`document.getElementById('campaignDestinationTokenInput').value.startsWith('tok-fastloc-') && document.getElementById('campaignDestinationSelectedLabel').textContent.includes('FASTLOC BARU')`);
        await evalJs(`(() => {
            const el = document.getElementById('campaignDestinationSearchInput');
            el.value = 'jakarta';
            el.dispatchEvent(new Event('input'));
        })()`);
        const recipEditedAfterSelect = await evalJs(`(() => ({
            token: document.getElementById('campaignDestinationTokenInput').value,
            clearFlag: document.getElementById('clearShippingDestinationInput').value,
            badge: document.getElementById('campaignDestinationSelectedLabel').textContent,
        }))()`);
        recordCheck('C02-13. Recipient editing search text invalidates unsaved pending token', recipSelected && recipEditedAfterSelect.token === '');
        recordCheck('C02-15. Saved campaign destination remains intact when search edited without replacement or remove', recipEditedAfterSelect.clearFlag === '0' && recipEditedAfterSelect.badge.includes('BANDUNG WETAN'));

        // Explicit removal & replacement reset (#16)
        await evalJs(`document.getElementById('clearCampaignDestinationBtn').click();`);
        const afterClearBtn = await evalJs(`document.getElementById('clearShippingDestinationInput').value === '1' && document.getElementById('campaignDestinationTokenInput').value === '' && document.getElementById('campaignDestinationSelectedLabel').textContent.includes('Belum ada tujuan')`);
        await evalJs(`(() => {
            const el = document.getElementById('campaignDestinationSearchInput');
            el.value = 'kemayoran';
            el.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#campaignDestinationResults button');
        await evalJs(`document.querySelector('#campaignDestinationResults button').click();`);
        const afterReplacement = await evalJs(`document.getElementById('clearShippingDestinationInput').value === '0' && document.getElementById('campaignDestinationTokenInput').value.startsWith('tok-loc-')`);
        recordCheck('C02-16. Explicit destination removal coherent and reset upon selecting valid replacement', afterClearBtn && afterReplacement);

        // Money-only <-> goods-capable switching does not keep stale pending token (#17)
        await evalJs(`(() => {
            const sel = document.querySelector('select[name="tipe_bantuan"]');
            sel.value = 'uang';
            toggleTargetFields('uang');
            sel.dispatchEvent(new Event('change'));
        })()`);
        const whileUang = await evalJs(`document.getElementById('campaignDestinationTokenInput').value === ''`);
        await evalJs(`(() => {
            const sel = document.querySelector('select[name="tipe_bantuan"]');
            sel.value = 'keduanya';
            toggleTargetFields('keduanya');
            sel.dispatchEvent(new Event('change'));
        })()`);
        const backToGoods = await evalJs(`document.getElementById('campaignDestinationTokenInput').value === '' && document.getElementById('campaignDestinationSelectedLabel').textContent.includes('BANDUNG WETAN')`);
        recordCheck('C02-17. Switching money-only <-> goods clears pending token without corrupting saved display', whileUang && backToGoods);

        // E7.1-D: Optional JNE verification field, privacy, courier/method clearing, quotes independence, and mobile layout
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang?scenario=donasi-barang-tracking-enabled`);
        const jneInitial = await evalJs(`(() => {
            const grp = document.getElementById('jneRecipientPhoneGroup');
            const inp = document.getElementById('recipientPhoneLast5Input');
            return {
                visible: !grp.classList.contains('d-none'),
                enabled: !inp.disabled,
                type: inp.type,
                inputMode: inp.inputMode,
                required: inp.required,
                value: inp.value,
            };
        })()`);
        recordCheck('E71D-01. JNE self-shipping displays optional text/numeric verification input when ready', jneInitial.visible && jneInitial.enabled && jneInitial.type === 'text' && jneInitial.inputMode === 'numeric');
        recordCheck('E71D-03. JNE verification input is optional (not required) for manual donation', !jneInitial.required && jneInitial.value === '');

        // Leading zero "01234" preserved as string & present in FormData
        const jneLeadingZero = await evalJs(`(() => {
            const inp = document.getElementById('recipientPhoneLast5Input');
            inp.value = '01234';
            const fd = new FormData(inp.closest('form'));
            return { val: inp.value, fdVal: fd.get('recipient_phone_last5') };
        })()`);
        recordCheck('E71D-02. JNE verification preserves "01234" as string and submits in FormData', jneLeadingZero.val === '01234' && jneLeadingZero.fdVal === '01234');

        // Switching to J&T hides, disables, clears value, and omits from FormData
        await evalJs(`(() => {
            const sel = document.getElementById('ekspedisiSelect');
            sel.value = 'J&T Express';
            sel.dispatchEvent(new Event('change'));
        })()`);
        const jntState = await evalJs(`(() => {
            const grp = document.getElementById('jneRecipientPhoneGroup');
            const inp = document.getElementById('recipientPhoneLast5Input');
            const fd = new FormData(inp.closest('form'));
            return { hidden: grp.classList.contains('d-none'), disabled: inp.disabled, val: inp.value, hasFd: fd.has('recipient_phone_last5') };
        })()`);
        recordCheck('E71D-04. J&T Express hides, disables, clears, and omits JNE verification', jntState.hidden && jntState.disabled && jntState.val === '' && !jntState.hasFd);
        recordCheck('E71D-06. Changing courier clears previous verification', jntState.val === '');

        // Switching back to JNE does NOT restore previous sensitive value
        await evalJs(`(() => {
            const sel = document.getElementById('ekspedisiSelect');
            sel.value = 'JNE';
            sel.dispatchEvent(new Event('change'));
        })()`);
        const backToJne = await evalJs(`(() => {
            const grp = document.getElementById('jneRecipientPhoneGroup');
            const inp = document.getElementById('recipientPhoneLast5Input');
            return { visible: !grp.classList.contains('d-none'), enabled: !inp.disabled, val: inp.value };
        })()`);
        recordCheck('E71D-08a. Switching back to JNE does not restore previous verification value', backToJne.visible && backToJne.enabled && backToJne.val === '');

        // SiCepat hides & disables JNE verification
        await evalJs(`(() => {
            const sel = document.getElementById('ekspedisiSelect');
            sel.value = 'SiCepat';
            sel.dispatchEvent(new Event('change'));
        })()`);
        const sicepatState = await evalJs(`(() => {
            const grp = document.getElementById('jneRecipientPhoneGroup');
            const inp = document.getElementById('recipientPhoneLast5Input');
            return { hidden: grp.classList.contains('d-none'), disabled: inp.disabled };
        })()`);
        recordCheck('E71D-05. SiCepat hides and disables JNE verification', sicepatState.hidden && sicepatState.disabled);

        // Direct delivery hides, disables, clears verification; switching back to self-shipping does not restore it
        await evalJs(`(() => {
            const sel = document.getElementById('ekspedisiSelect');
            sel.value = 'JNE';
            sel.dispatchEvent(new Event('change'));
            document.getElementById('recipientPhoneLast5Input').value = '05678';
            document.getElementById('diantarLangsung').click();
        })()`);
        const jneDirectState = await evalJs(`(() => {
            const grp = document.getElementById('jneRecipientPhoneGroup');
            const inp = document.getElementById('recipientPhoneLast5Input');
            return { hidden: grp.classList.contains('d-none'), disabled: inp.disabled, val: inp.value };
        })()`);
        await evalJs(`document.getElementById('kirimSendiri').click();`);
        const afterBackFromDirect = await evalJs(`document.getElementById('recipientPhoneLast5Input').value`);
        recordCheck('E71D-07. Direct delivery hides, disables, and clears JNE verification', jneDirectState.hidden && jneDirectState.disabled && jneDirectState.val === '');
        recordCheck('E71D-08b. Switching back from direct delivery does not restore verification', afterBackFromDirect === '');

        // JNE quotation works cleanly WITHOUT entering verification digits (quote payload independent of phone)
        const apiCountBeforeJneQuote = apiLog.length;
        await evalJs(`(() => {
            const o = document.getElementById('originSearchInput');
            o.value = 'kemayoran';
            o.dispatchEvent(new Event('input'));
        })()`);
        await waitForSelector('#originSearchResults button');
        await evalJs(`document.querySelector('#originSearchResults button').click();`);
        await evalJs(`(() => {
            document.getElementById('beratGramInput').value = '1000';
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(400);
        await evalJs(`document.querySelector('#quoteOptionsList input[type="radio"]').click();`);
        const jneQuoteOk = await evalJs(`(() => ({
            quoteToken: document.getElementById('shippingQuoteTokenInput').value,
            service: document.getElementById('layananKurirInput').value,
            summary: document.getElementById('selectedQuoteSummary').textContent,
        }))()`);
        const quoteReqBody = apiLog.slice(apiCountBeforeJneQuote).find((x) => x.type === 'quote')?.body || {};
        recordCheck('E71D-11. JNE quotation options and token selection still work with tracking phone UI present', jneQuoteOk.quoteToken.startsWith('tok-quote-') && jneQuoteOk.service !== '' && jneQuoteOk.summary.includes('Rp'));
        recordCheck('E71D-12. Quotation calculation does not depend on or transmit recipient_phone_last5', !Object.prototype.hasOwnProperty.call(quoteReqBody, 'recipient_phone_last5'));

        // E71D-13: C-02 stale quote & loading ownership preserved on tracking-enabled form while courier switch clears JNE phone
        quoteDelayMs = 300;
        await evalJs(`(() => {
            document.getElementById('recipientPhoneLast5Input').value = '01234';
            document.getElementById('cekOngkirBtn').click();
        })()`);
        await sleep(50);
        await evalJs(`(() => {
            const sel = document.getElementById('ekspedisiSelect');
            sel.value = 'J&T Express';
            sel.dispatchEvent(new Event('change'));
        })()`);
        await sleep(350);
        const c02WithTracking = await evalJs(`(() => ({
            quoteToken: document.getElementById('shippingQuoteTokenInput').value,
            optionsCount: document.querySelectorAll('#quoteOptionsList input[type="radio"]').length,
            loadingHidden: document.getElementById('quoteLoading').classList.contains('d-none'),
            btnEnabled: !document.getElementById('cekOngkirBtn').disabled,
            phoneCleared: document.getElementById('recipientPhoneLast5Input').value === '',
            phoneDisabled: document.getElementById('recipientPhoneLast5Input').disabled,
        }))()`);
        quoteDelayMs = 0;
        recordCheck('E71D-13. C-02 stale quote invalidation and loading ownership remain intact while courier change clears JNE verification', c02WithTracking.quoteToken === '' && c02WithTracking.optionsCount === 0 && c02WithTracking.loadingHidden && c02WithTracking.btnEnabled && c02WithTracking.phoneCleared && c02WithTracking.phoneDisabled);

        // Disabled tracking preserves manual donation and hides/disables verification
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang?scenario=donasi-barang-tracking-disabled`);
        const disabledTracking = await evalJs(`(() => ({
            hidden: document.getElementById('jneRecipientPhoneGroup').classList.contains('d-none'),
            disabled: document.getElementById('recipientPhoneLast5Input').disabled,
            submitEnabled: !document.getElementById('submitDonasiBarangBtn').disabled,
        }))()`);
        recordCheck('E71D-09. Disabled tracking hides/disables verification while preserving manual donation', disabledTracking.hidden && disabledTracking.disabled && disabledTracking.submitEnabled);

        // Validation rerender does not restore sensitive verification through old input
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang?scenario=donasi-barang-tracking-validation-error`);
        const valRerender = await evalJs(`(() => ({
            nama: document.getElementById('namaBarangInput').value,
            resi: document.getElementById('noResiInput').value,
            phone: document.getElementById('recipientPhoneLast5Input').value,
            quoteToken: document.getElementById('shippingQuoteTokenInput').value,
        }))()`);
        recordCheck('E71D-10. Validation rerender preserves non-sensitive old input and never restores verification value', valRerender.nama === 'Selimut Tebal' && valRerender.resi === 'RESI-ERR-01' && valRerender.phone === '' && valRerender.quoteToken === '');

        // Mobile viewport layout check on enabled JNE tracking form (with empty verification field)
        await goto(`${baseUrl}/donatur/donasi/campaign-selimut-sintetis/barang?scenario=donasi-barang-tracking-enabled`);
        await cdp.send('Emulation.setDeviceMetricsOverride', {
            width: 390,
            height: 844,
            deviceScaleFactor: 2,
            mobile: true,
        }, sessionId);
        await sleep(150);
        const mobileJneLayout = await evalJs(`(() => {
            const inp = document.getElementById('recipientPhoneLast5Input');
            const rect = inp.getBoundingClientRect();
            return {
                width: rect.width,
                height: rect.height,
                noOverflow: document.documentElement.scrollWidth <= window.innerWidth + 2,
            };
        })()`);
        recordCheck('E71D-14. Mobile layout keeps JNE verification input usable without horizontal overflow', mobileJneLayout.width > 200 && mobileJneLayout.height >= 30 && mobileJneLayout.noOverflow);
        const shotJneMobile = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'donasi-barang-jne-tracking-mobile.png'), Buffer.from(shotJneMobile.data, 'base64'));
        await cdp.send('Emulation.clearDeviceMetricsOverride', {}, sessionId);

        assert.equal(pageErrors.length, 0, `Page runtime errors: ${pageErrors.join('; ')}`);
        assert.equal(blockedExternal.length, 0, `Unexpected external network calls attempted: ${blockedExternal.join('; ')}`);

        console.log(JSON.stringify({
            suite: 'tests/Browser/e71-shipping-e2e.mjs',
            passed: checks.length,
            total: checks.length,
            failed: 0,
            blocked_external_requests: blockedExternal.length,
            page_errors: pageErrors.length,
            checks,
        }, null, 2));
    } finally {
        if (cdp) cdp.close();
        if (browserProc && !browserProc.killed) browserProc.kill('SIGKILL');
        if (server) server.close();
        if (tempProfileDir) {
            await sleep(200);
            try {
                fs.rmSync(tempProfileDir, { recursive: true, force: true });
            } catch {
                // Ignore transient Windows file lock on headless profile cleanup.
            }
        }
    }
}

run().catch((err) => {
    console.error(err);
    process.exit(1);
});
