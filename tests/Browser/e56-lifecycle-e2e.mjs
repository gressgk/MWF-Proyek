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
    process.env.LOCALAPPDATA ? path.join(process.env.LOCALAPPDATA, 'Vivaldi', 'Application', 'vivaldi.exe') : null,
    'C:\\Program Files\\Vivaldi\\Application\\vivaldi.exe',
].filter(Boolean);

const BROWSER_PATH = BROWSER_CANDIDATES.find((p) => fs.existsSync(p));
if (!BROWSER_PATH) {
    throw new Error('No Chromium/Edge/Chrome executable found for E5.6-D browser E2E verification.');
}

fs.mkdirSync(ARTIFACT_SCREENSHOT_DIR, { recursive: true });

class CdpClient {
    constructor(wsUrl) {
        this.wsUrl = wsUrl;
        this.ws = null;
        this.nextId = 1;
        this.pending = new Map();
        this.eventHandlers = new Map();
    }

    async connect() {
        await new Promise((resolve, reject) => {
            const ws = new WebSocket(this.wsUrl);
            this.ws = ws;
            ws.addEventListener('open', () => resolve());
            ws.addEventListener('error', (err) => reject(err));
            ws.addEventListener('message', (evt) => {
                const msg = JSON.parse(evt.data);
                if (msg.id) {
                    const p = this.pending.get(msg.id);
                    if (p) {
                        this.pending.delete(msg.id);
                        if (msg.error) {
                            p.reject(new Error(`${msg.error.code}: ${msg.error.message}`));
                        } else {
                            p.resolve(msg.result);
                        }
                    }
                } else if (msg.method) {
                    const key = `${msg.sessionId || ''}:${msg.method}`;
                    const handlers = this.eventHandlers.get(key) || [];
                    handlers.forEach((h) => h(msg.params));
                }
            });
        });
    }

    on(method, handler, sessionId = '') {
        const key = `${sessionId}:${method}`;
        const list = this.eventHandlers.get(key) || [];
        list.push(handler);
        this.eventHandlers.set(key, list);
    }

    send(method, params = {}, sessionId = undefined) {
        const id = this.nextId++;
        const payload = { id, method, params };
        if (sessionId) {
            payload.sessionId = sessionId;
        }
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.ws.send(JSON.stringify(payload));
        });
    }

    close() {
        if (this.ws) {
            this.ws.close();
        }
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

function serveStatic(reqPath, res) {
    const cleanRel = reqPath.replace(/^\/+/, '').replace(/\.\./g, '');
    const fullPath = path.join(REPO_ROOT, 'public', cleanRel);
    if (!fullPath.startsWith(path.join(REPO_ROOT, 'public')) || !fs.existsSync(fullPath)) {
        res.writeHead(404);
        res.end('Not found');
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
}

async function runSuite() {
    let browserProc = null;
    let browserExitPromise = null;
    let browserExited = false;
    let tempProfileDir = null;
    let cdp = null;
    let server = null;

    let currentMockHandler = null;
    let requestsLog = [];
    let blockedExternalRequests = [];
    let pageErrors = [];
    let consoleErrors = [];

    try {
        server = http.createServer(async (req, res) => {
            const urlObj = new URL(req.url, `http://${req.headers.host}`);
            const pathname = urlObj.pathname;

            if (pathname === '/favicon.ico') {
                res.writeHead(204);
                res.end();
                return;
            }

            if (pathname.startsWith('/css/') || pathname.startsWith('/js/') || pathname.startsWith('/img/')) {
                serveStatic(pathname, res);
                return;
            }

            if (pathname === '/donatur/settings' && req.method === 'GET') {
                const baseUrl = `http://${req.headers.host}`;
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
                res.end(renderBlade('settings-e56-lifecycle', baseUrl));
                return;
            }

            let rawBody = '';
            req.on('data', (chunk) => { rawBody += chunk; });
            await new Promise((resolve) => req.on('end', resolve));

            requestsLog.push({ method: req.method, pathname, body: rawBody });
            if (currentMockHandler) {
                const handled = currentMockHandler(req, pathname, res);
                if (handled) return;
            }

            res.writeHead(404, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ success: false, message: 'Unhandled mock route: ' + pathname }));
        });

        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const { port } = server.address();
        const BASE_URL = `http://127.0.0.1:${port}`;

        tempProfileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'wecare-e56d-browser-'));
        const debugPort = port + 1001;
        browserProc = spawn(BROWSER_PATH, [
            '--headless=new',
            '--disable-gpu',
            '--no-sandbox',
            `--remote-debugging-port=${debugPort}`,
            `--user-data-dir=${tempProfileDir}`,
            'about:blank',
        ], { stdio: 'ignore' });
        browserExitPromise = new Promise((resolve) => {
            browserProc.once('exit', () => {
                browserExited = true;
                resolve();
            });
        });

        let wsUrl = null;
        for (let i = 0; i < 40; i += 1) {
            try {
                const listRes = await fetch(`http://127.0.0.1:${debugPort}/json/list`);
                const targets = await listRes.json();
                const pageTarget = targets.find((t) => t.type === 'page') || targets[0];
                if (pageTarget?.webSocketDebuggerUrl) {
                    wsUrl = pageTarget.webSocketDebuggerUrl;
                    break;
                }
            } catch {
                // wait
            }
            await sleep(150);
        }
        assert.ok(wsUrl, 'CDP debugger WebSocket must be reachable');

        cdp = new CdpClient(wsUrl);
        await cdp.connect();

        const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });
        await cdp.send('Page.enable', {}, sessionId);
        await cdp.send('Runtime.enable', {}, sessionId);
        await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] }, sessionId);

        cdp.on('Fetch.requestPaused', async (evt) => {
            const reqUrl = evt.request.url || '';
            const isLocal = reqUrl.startsWith(BASE_URL)
                || reqUrl.startsWith('https://cdn.jsdelivr.net/')
                || reqUrl.startsWith('data:')
                || reqUrl.startsWith('about:');
            if (!isLocal) {
                blockedExternalRequests.push(reqUrl);
                await cdp.send('Fetch.failRequest', { requestId: evt.requestId, errorReason: 'BlockedByClient' }, sessionId);
                return;
            }
            await cdp.send('Fetch.continueRequest', { requestId: evt.requestId }, sessionId);
        }, sessionId);

        cdp.on('Runtime.exceptionThrown', (evt) => {
            pageErrors.push(evt.exceptionDetails?.text || 'Runtime error');
        }, sessionId);

        cdp.on('Runtime.consoleAPICalled', (evt) => {
            if (evt.type === 'error') {
                consoleErrors.push(evt.args?.map((a) => a.value || a.description).join(' ') || 'console.error');
            }
        }, sessionId);

        const evalJs = async (expression) => {
            const out = await cdp.send('Runtime.evaluate', {
                expression,
                awaitPromise: true,
                returnByValue: true,
            }, sessionId);
            if (out.exceptionDetails) {
                throw new Error('Eval failed: ' + (out.exceptionDetails.text || JSON.stringify(out.exceptionDetails)));
            }
            return out.result?.value;
        };

        const scenarioResults = [];
        const recordScenario = (name) => scenarioResults.push({ name, passed: true });

        await cdp.send('Page.navigate', { url: `${BASE_URL}/donatur/settings` }, sessionId);
        await sleep(500);

        const stateSnapshot = () => evalJs(`(() => {
            const cards = {};
            document.querySelectorAll('.wc-sub-item[data-subscription-id]').forEach((el) => {
                cards[el.dataset.subscriptionId] = {
                    badge: el.querySelector('[data-role="status-badge"]')?.textContent?.trim(),
                    sched: el.querySelector('[data-role="schedule-text"]')?.textContent?.trim(),
                    actions: Array.from(el.querySelectorAll('button[data-sub-action]')).map((b) => ({
                        action: b.dataset.subAction,
                        text: b.textContent.trim(),
                        disabled: b.disabled,
                    })),
                    text: el.textContent,
                };
            });
            return {
                cards,
                feedback: document.getElementById('subscriptionFeedback')?.textContent?.trim() || '',
            };
        })()`);

        const init = await stateSnapshot();

        // Scenario 1, 2, 3: Completed subscription shows Selesai, no upcoming charge, no actions
        assert.equal(init.cards['901'].badge, 'Selesai');
        recordScenario('1. Completed subscription renders Selesai label');
        assert.equal(init.cards['901'].sched, 'Tidak ada penagihan otomatis berikutnya.');
        assert.equal(init.cards['901'].text.includes('6 Desember'), false);
        recordScenario('2. Completed subscription has no upcoming billing display');
        assert.equal(init.cards['901'].actions.length, 0);
        recordScenario('3. Completed subscription exposes no Pause, Resume, or Cancel action');

        // Scenario 4: Active confirmed upcoming schedule
        assert.equal(init.cards['902'].badge, 'Aktif');
        assert.equal(init.cards['902'].sched, 'Jadwal terakhir tercatat: 26 Desember 2026, 13:00:00 WIB');
        assert.deepEqual(init.cards['902'].actions.map((a) => a.action), ['pause', 'cancel']);
        recordScenario('4. Active subscription displays newly confirmed upcoming schedule');

        // Scenario 5: Stale & past schedules do not appear as guaranteed future billing + offer Periksa Status
        assert.equal(init.cards['903'].sched, 'Jadwal menunggu verifikasi.');
        assert.deepEqual(init.cards['903'].actions.map((a) => a.action), ['reconcile', 'pause', 'cancel']);
        assert.equal(init.cards['904'].sched, 'Jadwal menunggu verifikasi.');
        assert.deepEqual(init.cards['904'].actions.map((a) => a.action), ['reconcile', 'pause', 'cancel']);
        recordScenario('5. Stale and past schedules do not appear as guaranteed future billing');

        // Scenario 7, 8, 9: Initial load had ZERO automatic reconcile POSTs; Paused, Cancelled, Reconciliation correct
        assert.equal(requestsLog.length, 0, 'Page load must perform zero automatic AJAX/reconcile calls');
        assert.equal(init.cards['905'].badge, 'Dijeda');
        assert.deepEqual(init.cards['905'].actions.map((a) => a.action), ['resume', 'cancel']);
        assert.equal(init.cards['906'].badge, 'Dibatalkan');
        assert.equal(init.cards['906'].actions.length, 0);
        assert.equal(init.cards['907'].badge, 'Menunggu Verifikasi');
        assert.deepEqual(init.cards['907'].actions.map((a) => a.action), ['reconcile']);
        assert.equal(init.cards['908'].badge, 'Aktif');
        assert.equal(init.cards['908'].sched, 'Jadwal menunggu verifikasi.');
        assert.deepEqual(init.cards['908'].actions.map((a) => a.action), ['reconcile', 'pause', 'cancel']);
        recordScenario('8. Existing paused, cancelled, and awaiting_verification behavior remains correct');
        recordScenario('9. Ambiguous operation state remains protected');

        // Scenario 7: Ordinary list refresh (Muat Ulang) calls ONLY GET /donatur/subscriptions (zero reconcile POSTs)
        const baseList = JSON.parse(await evalJs(`document.getElementById('subscriptionInitialData').textContent`)).items;
        currentMockHandler = (req, pathname, res) => {
            if (req.method === 'GET' && pathname === '/donatur/subscriptions') {
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ success: true, subscriptions: baseList }));
                return true;
            }
            return false;
        };

        await evalJs(`document.getElementById('refreshSubscriptionsBtn').click()`);
        await sleep(300);
        assert.deepEqual(requestsLog.map((r) => `${r.method} ${r.pathname}`), ['GET /donatur/subscriptions']);
        recordScenario('7. Ordinary list refresh does not auto-reconcile unrelated subscriptions');

        // Scenario 6 & 10: Click Periksa Status on 903 -> POST /donatur/subscriptions/903/reconcile -> updates to Selesai
        requestsLog = [];
        let reconciled = false;
        currentMockHandler = (req, pathname, res) => {
            if (req.method === 'POST' && pathname === '/donatur/subscriptions/903/reconcile') {
                reconciled = true;
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({
                    success: true,
                    status: 'inactive',
                    management_state: 'completed',
                    operation_in_progress: false,
                    message: 'Sinkronisasi selesai; kontrak donasi rutin telah selesai secara terverifikasi.',
                }));
                return true;
            }
            if (req.method === 'GET' && pathname === '/donatur/subscriptions') {
                const updated = baseList.map((item) => {
                    if (Number(item.id) !== 903 || !reconciled) return item;
                    return {
                        ...item,
                        status: 'inactive',
                        management_state: 'completed',
                        next_execution_at: null,
                        schedule: {
                            status: 'completed_no_upcoming_charge',
                            next_execution_at_utc: null,
                            display_timezone: 'Asia/Jakarta',
                            is_upcoming_billing_guaranteed: false,
                            freshness: 'completed',
                            is_past: false,
                            is_displayable_upcoming: false,
                            display_wib: null,
                        },
                    };
                });
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ success: true, subscriptions: updated }));
                return true;
            }
            return false;
        };

        await evalJs(`document.querySelector('.wc-sub-item[data-subscription-id="903"] button[data-sub-action="reconcile"]').click()`);
        await sleep(400);

        const afterSync = await stateSnapshot();
        assert.equal(afterSync.cards['903'].badge, 'Selesai');
        assert.equal(afterSync.cards['903'].sched, 'Tidak ada penagihan otomatis berikutnya.');
        assert.equal(afterSync.cards['903'].actions.length, 0);
        assert.deepEqual(
            requestsLog.map((r) => `${r.method} ${r.pathname}`),
            ['POST /donatur/subscriptions/903/reconcile', 'GET /donatur/subscriptions']
        );
        recordScenario('6. Explicit lifecycle reconciliation updates displayed subscription state to Selesai');

        // Scenario 10: Repeated verification on already-completed 903 not even possible in UI (0 actions) & refresh emits only GET
        requestsLog = [];
        await evalJs(`document.getElementById('refreshSubscriptionsBtn').click()`);
        await sleep(300);
        assert.deepEqual(requestsLog.map((r) => `${r.method} ${r.pathname}`), ['GET /donatur/subscriptions']);
        recordScenario('10. Subsequent refresh/verification produces zero financial or mutation requests');

        // Save sanitized screenshot
        const { data: shotBase64 } = await cdp.send('Page.captureScreenshot', { format: 'png' }, sessionId);
        fs.writeFileSync(path.join(ARTIFACT_SCREENSHOT_DIR, 'e56d-lifecycle-settings-mocked.png'), Buffer.from(shotBase64, 'base64'));

        assert.equal(blockedExternalRequests.length, 0, 'Zero external network requests allowed');
        assert.equal(pageErrors.length, 0, 'Zero uncaught page errors allowed');

        console.log(JSON.stringify({
            browserPath: BROWSER_PATH,
            totalScenarios: scenarioResults.length,
            passedScenarios: scenarioResults.length,
            blockedExternalRequests: blockedExternalRequests.length,
            pageErrors: pageErrors.length,
            consoleErrorsCount: consoleErrors.length,
            scenarios: scenarioResults,
        }, null, 2));
    } finally {
        if (cdp) {
            try {
                await Promise.race([cdp.send('Browser.close'), sleep(1000)]);
            } catch {}
            cdp.close();
        }
        if (browserProc && !browserExited && browserExitPromise) {
            await Promise.race([browserExitPromise, sleep(1500)]);
            if (!browserExited) {
                try { browserProc.kill(); } catch {}
                await Promise.race([browserExitPromise, sleep(2000)]);
            }
        }
        if (server) server.close();
        if (tempProfileDir && fs.existsSync(tempProfileDir)) {
            for (let attempt = 0; attempt < 5; attempt += 1) {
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

runSuite().catch((err) => {
    console.error(err);
    process.exit(1);
});
