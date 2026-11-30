import { execFile } from 'node:child_process';
import { mkdtemp, readFile, rm, rmdir, stat, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import test from 'node:test';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('../../', import.meta.url));
const php = process.env.TIMEAPP_CONNECT_TEST_PHP || 'php';
const ini = process.env.TIMEAPP_CONNECT_TEST_PHP_INI;
const phpArgs = ini ? ['-c', ini] : [];
const run = promisify(execFile);

async function probe(origin = '', statusDirectory = '', reminderWorkers = '') {
    const { stdout } = await run(php, [...phpArgs, '-r',
        '$probe = require "ops/connect/probe.php"; echo json_encode($probe(), JSON_THROW_ON_ERROR);'],
    {
        cwd: root,
        env: {
            ...process.env,
            TIMEAPP_CONNECT_APP_ORIGIN: origin,
            TIMEAPP_CONNECT_WORKER_STATUS_DIR: statusDirectory,
            TIMEAPP_CONNECT_REMINDER_WORKERS: reminderWorkers,
        },
        timeout: 5000,
        windowsHide: true,
    });

    return JSON.parse(stdout);
}

test('TimeApp emits bounded app, database and worker signals', async () => {
    const statusDirectory = await mkdtemp(path.join(os.tmpdir(), 'timeapp-connect-health-'));
    const evidence = path.join(statusDirectory, 'worktime.json');
    let responseCode = 200;
    let responseBody = '<body data-app-route="/app/login"><div id="appRoot"></div></body>';
    let requests = 0;
    const app = createServer((request, response) => {
        requests += 1;
        assert.equal(request.url, '/app/login');
        assert.equal(request.headers.cookie, undefined);
        assert.equal(request.headers.authorization, undefined);
        response.writeHead(responseCode, responseCode === 302 ? { Location: '/redirected/' } : {});
        response.end(responseBody);
    });
    try {
        await new Promise(resolve => app.listen(0, '127.0.0.1', resolve));
        const origin = 'http://127.0.0.1:' + app.address().port;
        assert.deepEqual(await probe(), { checks: [], capabilities: [] });
        assert.deepEqual(await probe(origin + '/unexpected'), { checks: { app: 'unknown' }, capabilities: ['app'] });
        assert.equal(requests, 0);
        assert.deepEqual(await probe(origin, statusDirectory), {
            checks: { app: 'ok', db: 'unknown', time_worker: 'unknown', scheduler: 'unknown' },
            capabilities: ['app', 'db', 'time_worker', 'scheduler'],
        });

        responseCode = 302;
        assert.equal((await probe(origin)).checks.app, 'error');
        assert.equal(requests, 2);
        responseCode = 200;
        responseBody = '<html>Another app</html>';
        assert.equal((await probe(origin)).checks.app, 'error');
        responseBody = '<body data-app-route="/app/login"><div id="appRoot"></div>' + 'x'.repeat(17000);
        assert.equal((await probe(origin)).checks.app, 'error');

        const now = Math.floor(Date.now() / 1000);
        for (const status of ['ok', 'error', 'not_applicable']) {
            await writeFile(evidence, JSON.stringify({ observed_at: now, status }));
            assert.equal((await probe('', statusDirectory)).checks.time_worker, status);
        }
        await writeFile(evidence, JSON.stringify({ observed_at: now - 181, status: 'ok' }));
        assert.equal((await probe('', statusDirectory)).checks.time_worker, 'warning');
        await writeFile(evidence, JSON.stringify({ observed_at: now + 600, status: 'ok' }));
        assert.equal((await probe('', statusDirectory)).checks.time_worker, 'unknown');
        await writeFile(evidence, JSON.stringify({ observed_at: now, status: 'ok', extra: 'internal detail' }));
        assert.equal((await probe('', statusDirectory)).checks.time_worker, 'unknown');
        await writeFile(evidence, ' '.repeat(256) + JSON.stringify({ observed_at: now, status: 'ok' }));
        assert.equal((await probe('', statusDirectory)).checks.time_worker, 'unknown');

        const dbEvidence = path.join(statusDirectory, 'db.json');
        const pushEvidence = path.join(statusDirectory, 'push-reminders.json');
        const personnelEvidence = path.join(statusDirectory, 'personnel-reminders.json');
        try {
            await writeFile(dbEvidence, JSON.stringify({ observed_at: now, status: 'ok' }));
            await writeFile(evidence, JSON.stringify({ observed_at: now, status: 'not_applicable' }));
            let checks = (await probe(origin, statusDirectory, 'disabled')).checks;
            assert.equal(checks.db, 'ok');
            assert.equal(checks.scheduler, 'ok');
            assert.equal(checks.time_worker, 'not_applicable');
            assert.equal(checks.reminders, 'not_applicable');

            await writeFile(dbEvidence, JSON.stringify({ observed_at: now, status: 'error' }));
            assert.equal((await probe(origin, statusDirectory)).checks.db, 'error');
            await writeFile(evidence, JSON.stringify({ observed_at: now - 190, status: 'ok' }));
            assert.equal((await probe(origin, statusDirectory)).checks.scheduler, 'warning');

            await writeFile(pushEvidence, JSON.stringify({ observed_at: now, status: 'ok' }));
            assert.equal((await probe(origin, statusDirectory, 'push')).checks.reminders, 'ok');
            assert.equal((await probe(origin, statusDirectory, 'push,personnel')).checks.reminders, 'unknown');
            await writeFile(personnelEvidence, JSON.stringify({ observed_at: now, status: 'error' }));
            assert.equal((await probe(origin, statusDirectory, 'push,personnel')).checks.reminders, 'error');
            await writeFile(personnelEvidence, JSON.stringify({ observed_at: now - 172810, status: 'ok' }));
            assert.equal((await probe(origin, statusDirectory, 'push,personnel')).checks.reminders, 'warning');
            assert.equal((await probe(origin, statusDirectory, 'push,unregistered')).checks.reminders, 'unknown');
        } finally {
            await Promise.all([dbEvidence, pushEvidence, personnelEvidence].map(file => rm(file, { force: true })));
        }

        if (process.platform === 'linux') {
            // The recorder uses a private Linux directory and atomic replacement.
            const command = String.raw`
                require 'src/Infrastructure/Monitoring/ConnectStatusEvidence.php';
                App\Infrastructure\Monitoring\ConnectStatusEvidence::write($argv[1], 'worktime', 'ok', time());
            `;
            for (let attempt = 0; attempt < 2; attempt += 1) {
                await run(php, [...phpArgs, '-r', command, '--', statusDirectory],
                    { cwd: root, timeout: 5000 });
                const recorded = JSON.parse(await readFile(evidence, 'utf8'));
                assert.deepEqual(Object.keys(recorded), ['observed_at', 'status']);
                assert.equal(recorded.status, 'ok');
                assert.equal((await stat(evidence)).mode & 0o777, 0o640);
                assert.equal((await probe('', statusDirectory)).checks.time_worker, 'ok');
            }
        }
    } finally {
        await new Promise(resolve => app.close(resolve));
        await rm(evidence, { force: true });
        await rmdir(statusDirectory);
    }
});
