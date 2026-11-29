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
const ARTIFACT_SCREENSHOT_DIR = process.env.E56E_SCREENSHOT_DIR
    || 'C:\\Users\\Nosh\\Backups\\wecare_dev\\E5.6-E\\browser-screenshots';

const BROWSER_CANDIDATES = [
    process.env.E53_BROWSER_PATH,
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
].filter(Boolean);

const BROWSER_PATH = BROWSER_CANDIDATES.find((p) => fs.existsSync(p));
if (!BROWSER_PATH) {
    throw new Error('No Chromium/Edge executable found for E5.6-E retired checkout browser verification.');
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

    once(method, handler, sessionId = '') {
        const key = `${sessionId}:${method}`;
        const wrapper = (params) => {
            this.handlers.set(key, (this.handlers.get(key) || []).filter((h) => h !== wrapper));
            handler(params);
        };
        this.on(method, wrapper, sessionId);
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

function parseMultipartFormData(rawBody, contentType) {
    const m = /boundary=([^\s;]+)/i.exec(contentType || '');
    if (!m) return {};
    const boundary = m[1].replace(/^"|"$/g, '');
    const parts = rawBody.split(`--${boundary}`);
    const fields = {};
    for (const part of parts) {
        const nameMatch = /name="([^"]+)"/.exec(part);
        if (!nameMatch) continue;
        const valStart = part.indexOf('\r\n\r\n');
        if (valStart === -1) continue;
        fields[nameMatch[1]] = part.slice(valStart + 4).replace(/\r\n$/, '');
    }
    return fields;
}

async function run() {
    let browserProc = null;
    let tempProfileDir = null;
    let cdp = null;
    let server = null;

    const posts = [];
    const alerts = [];
    const pageErrors = [];
    const blockedExternal = [];
    let mockTokenCalls = 0;

    try {
        server = http.createServer(async (req, res) => {
            const urlObj = new URL(req.url, `http://${req.headers.host}`);
            const pathname = urlObj.pathname;

            if (pathname === '/favicon.ico') {
                res.writeHead(204);
                res.end();
                return;
            }

            if (pathname === '/mock-midtrans-3ds.js') {
                mockTokenCalls++;
                res.writeHead(200, { 'Content-Type': 'application/javascript; charset=utf-8' });
                res.end(`
                    window.MidtransNew3ds = {
                        clientKey: 'TEST_ONLY_CLIENT_KEY_BROWSER',
                        getCardToken: function(cardData, opts) {
                            opts.onSuccess({ token_id: 'TEST_ONLY_ORDINARY_TOK' });
                        },
                        authenticate: function(url, opts) { opts.onPending(); }
                    };
                `);
                return;
            }

            if (pathname === '/donatur/riwayat') {
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(`<html><body><h1 id="riwayatPage">Riwayat</h1></body></html>`);
                return;
            }

            if (req.method === 'GET' && pathname === '/donatur/donasi/campaign-checkout-e56-retired/uang') {
                const html = renderBlade('checkout-e56-retired', `http://${req.headers.host}`);
                res.writeHead(410, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(html);
                return;
            }

            if (req.method === 'GET' && pathname === '/donatur/donasi/campaign-checkout-sintetis/uang') {
                let html = renderBlade('checkout-recurring', `http://${req.headers.host}`);
                html = html.replace(
                    'https://api.sandbox.midtrans.com/v2/assets/js/midtrans-new-3ds.min.js',
                    `http://${req.headers.host}/mock-midtrans-3ds.js`
                );
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(html);
                return;
            }

            if (req.method === 'POST' && pathname === '/donatur/donasi/campaign-checkout-sintetis/uang') {
                const chunks = [];
                for await (const c of req) chunks.push(c);
                const rawBody = Buffer.concat(chunks).toString('utf8');
                const parsed = parseMultipartFormData(rawBody, req.headers['content-type']);
                posts.push({ rawBody, parsed });

                res.writeHead(201, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({
                    success: true,
                    subscription_id: 'sub-ordinary-browser-001',
                    status: 'active',
                }));
                return;
            }

            res.writeHead(404, { 'Content-Type': 'text/plain' });
            res.end('Not found');
        });

        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const baseUrl = `http://127.0.0.1:${server.address().port}`;
        tempProfileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'wecare-e56e-retired-'));

        browserProc = spawn(BROWSER_PATH, [
            `--user-data-dir=${tempProfileDir}`,
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            '--no-default-browser-check',
            '--remote-debugging-port=0',
            'about:blank',
        ], { stdio: ['ignore', 'ignore', 'pipe'] });

        const wsEndpoint = await new Promise((resolve, reject) => {
            const t = setTimeout(() => reject(new Error('DevTools timeout')), 15000);
            let buf = '';
            browserProc.stderr.on('data', (d) => {
                buf += d.toString();
                const m = buf.match(/DevTools listening on (ws:\/\/[^\s]+)/);
                if (m) { clearTimeout(t); resolve(m[1]); }
            });
        });

        cdp = new CdpClient(wsEndpoint);
        await cdp.connect();
        const { browserContextId } = await cdp.send('Target.createBrowserContext');
        const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank', browserContextId });
        const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });

        await cdp.send('Page.enable', {}, sessionId);
        await cdp.send('Runtime.enable', {}, sessionId);
        await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] }, sessionId);

        cdp.on('Fetch.requestPaused', async (p) => {
            const u = p.request.url;
            const allowed = u.startsWith(baseUrl)
                || u.startsWith('https://cdn.jsdelivr.net/')
                || u.startsWith('data:')
                || u.startsWith('about:');
            if (!allowed) {
                blockedExternal.push(u);
                await cdp.send('Fetch.failRequest', { requestId: p.requestId, errorReason: 'Aborted' }, sessionId).catch(() => {});
                return;
            }
            await cdp.send('Fetch.continueRequest', { requestId: p.requestId }, sessionId).catch(() => {});
        }, sessionId);

        cdp.on('Page.javascriptDialogOpening', async (p) => {
            alerts.push(p.message);
            await cdp.send('Page.handleJavaScriptDialog', { accept: true }, sessionId);
        }, sessionId);

        cdp.on('Runtime.exceptionThrown', (p) => {
            pageErrors.push(p.exceptionDetails?.text || 'Runtime error');
        }, sessionId);

        async function navigate(url) {
            const p = new Promise((res) => cdp.once('Page.loadEventFired', res, sessionId));
            await cdp.send('Page.navigate', { url }, sessionId);
            await p;
            await sleep(100);
        }

        async function evalJs(expr) {
            const r = await cdp.send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true }, sessionId);
            return r.result?.value;
        }

        const results = [];

        // 1-5: Retired checkout blocks without form, replacement key, tokenization, or automatic redirect
        await navigate(`${baseUrl}/donatur/donasi/campaign-checkout-e56-retired/uang`);
        assert.equal(await evalJs(`document.getElementById('e56SandboxRetiredNotice') !== null`), true);
        assert.equal(await evalJs(`document.getElementById('e56SandboxRetiredNotice').dataset.reason`), 'e56_sandbox_override_retired');
        assert.equal(await evalJs(`document.getElementById('formDonasiUang') === null`), true);
        assert.equal(await evalJs(`document.getElementById('submitBtn') === null`), true);
        assert.equal(await evalJs(`document.querySelector('input[name="idempotency_key"]') === null`), true);
        assert.equal(await evalJs(`document.getElementById('midtrans-script') === null`), true);
        assert.equal(await evalJs(`location.pathname`), '/donatur/donasi/campaign-checkout-e56-retired/uang');
        assert.equal(mockTokenCalls, 0);

        const { data: retiredShot } = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'e56e-retired-checkout.png'), Buffer.from(retiredShot, 'base64'));
        results.push('1-5. Retired checkout renders blocked notice without form, key, tokenization, or redirect');

        // 6-7: Explicit normal URL renders ordinary checkout & enforces ordinary recurring_consent
        await navigate(`${baseUrl}/donatur/donasi/campaign-checkout-sintetis/uang`);
        assert.equal(await evalJs(`document.getElementById('formDonasiUang') !== null`), true);
        assert.equal(await evalJs(`document.querySelector('input[name="e56_sandbox_consent"]') === null`), true);
        assert.equal(await evalJs(`document.getElementById('recurringConsent').name`), 'recurring_consent');
        assert.equal(await evalJs(`document.getElementById('recurringConsent').checked`), false);

        await evalJs(`
            document.getElementById('nominalInput').value = '50000';
            document.getElementById('rutin').click();
            document.getElementById('card_number_input').value = '4811111111111114';
            document.getElementById('card_exp_month_input').value = '01';
            document.getElementById('card_exp_year_input').value = '29';
            document.getElementById('card_cvv_input').value = '123';
            document.getElementById('submitBtn').click();
        `);
        await sleep(100);
        assert.equal(posts.length, 0);
        assert.equal(alerts.length, 1);

        await evalJs(`
            document.getElementById('recurringConsent').checked = true;
            document.getElementById('submitBtn').click();
        `);
        for (let i = 0; i < 20 && posts.length < 1; i += 1) await sleep(50);
        assert.equal(posts.length, 1);
        assert.equal(posts[0].parsed.recurring_consent, 'accepted');
        assert.equal(posts[0].parsed.nominal, '50000');
        assert.equal('e56_sandbox_consent' in posts[0].parsed, false);
        assert.equal(posts[0].rawBody.includes('4811111111111114'), false);
        results.push('6-7. Explicit ordinary URL enforces ordinary consent and posts ordinary checkout safely');

        assert.equal(blockedExternal.length, 0, `Unexpected external requests: ${blockedExternal.join(', ')}`);
        assert.equal(pageErrors.length, 0, `Page errors: ${pageErrors.join(' | ')}`);

        console.log(JSON.stringify({
            browserPath: BROWSER_PATH,
            passed: 7,
            total: 7,
            blockedExternalRequests: blockedExternal.length,
            pageErrors: pageErrors.length,
            scenarios: results,
        }, null, 2));
    } finally {
        const exitPromise = browserProc
            ? new Promise((resolve) => {
                if (browserProc.exitCode !== null) resolve();
                else browserProc.once('exit', () => resolve());
            })
            : Promise.resolve();
        if (cdp) {
            await Promise.race([cdp.send('Browser.close'), sleep(800)]).catch(() => {});
            cdp.close();
        }
        await Promise.race([exitPromise, sleep(1200)]);
        if (browserProc && browserProc.exitCode === null) {
            try { browserProc.kill(); } catch {}
            await Promise.race([exitPromise, sleep(1500)]);
        }
        if (server) server.close();
        if (tempProfileDir && fs.existsSync(tempProfileDir)) {
            for (let attempt = 0; attempt < 6; attempt += 1) {
                try {
                    fs.rmSync(tempProfileDir, { recursive: true, force: true });
                    break;
                } catch {
                    await sleep(250);
                }
            }
        }
    }
}

run().catch((err) => {
    console.error(err);
    process.exit(1);
});
