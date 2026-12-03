const { test, expect, request } = require('@playwright/test');
const { randomBytes } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const root = '/admin/personnel-documents';
const fixture = process.env.UI_PERSONNEL_FIXTURES
    ? JSON.parse(fs.readFileSync(process.env.UI_PERSONNEL_FIXTURES, 'utf8')) : null;

function key() {
    return randomBytes(24).toString('hex');
}

function account(record) {
    return { email: record.email, password: record.password, next: root };
}

function download(document) {
    return `${root}/${document}/download`;
}

async function signIn(api, credentials) {
    const response = await api.post('/admin/login', { form: account(credentials), maxRedirects: 0 });
    expect(response.status()).toBe(302);
    expect(response.headers().location).toBe(root);
}

async function csrf(api, url = root) {
    const response = await api.get(url);
    expect(response.status()).toBe(200);
    expect(response.headers()['cache-control']).toContain('no-store');
    const token = (await response.text()).match(/name="csrf_token"\s+value="([0-9a-f]{64})"/);
    expect(token).not.toBeNull();
    return token[1];
}

function scratchSql(sql) {
    if (!fixture || !/^\/var\/tmp\/timeapp-personnel-http-[0-9a-f]{12}$/.test(fixture.scratchRoot)
        || !/^timeapp_personnel_http_[0-9a-f]{12}$/.test(fixture.database)) {
        throw new Error('Expected a disposable personnel fixture database.');
    }
    return execFileSync('mariadb', ['--no-defaults', `--socket=${fixture.scratchRoot}/mariadb.sock`, '--user=root',
        '--batch', '--skip-column-names', fixture.database, '-e', sql], { encoding: 'utf8' }).trim();
}

function numeric(value) {
    const id = Number(value);
    if (!Number.isSafeInteger(id) || id < 1) throw new Error('Invalid synthetic id.');
    return id;
}

function png(shade = 40) {
    return execFileSync('php', ['-r', 'require "bootstrap/autoload.php"; echo Tests\\Support\\PersonnelFileTestFixture::png((int)$argv[1]);', String(shade)]);
}

async function upload(api, document, token, bytes, id, predecessor, mimeType = 'image/png', name = 'synthetic.png', revision = predecessor + 1) {
    return api.post(`${root}/${document}/upload`, {
        headers: { Accept: 'application/json', 'X-CSRF-Token': token },
        multipart: { csrf_token: token, request_id: id, expected_predecessor: String(predecessor), expected_revision: String(revision),
            file: { name, mimeType, buffer: bytes } },
        maxRedirects: 0,
    });
}

test.beforeEach(() => {
    expect(fixture, 'Run through tests/Support/run-personnel-admin-ui.sh').not.toBeNull();
});

for (const interveningRead of ['overview', 'head']) {
    test(`correction confirmation survives an intervening ${interveningRead} request`, async ({ request: api }) => {
        await signIn(api, fixture.admin);
        let token = await csrf(api, `${root}/users/${numeric(fixture.employee.id)}`);
        const created = await api.post(`${root}/users/${numeric(fixture.employee.id)}/documents`, {
            form: { csrf_token: token, request_id: key(), document_type_id: String(numeric(fixture.type)) },
            maxRedirects: 0,
        });
        expect(created.status()).toBe(303);
        const original = created.headers().location;
        expect(original).toMatch(/^\/admin\/personnel-documents\/\d+$/);
        token = await csrf(api, original);
        const corrected = await api.post(`${original}/correct`, {
            form: { csrf_token: token, request_id: key(), expected_revision: '1', confirm: '1',
                reason: 'incorrect_assignment', replacement_employee_id: String(numeric(fixture.foreign.id)),
                document_type_id: String(numeric(fixture.type)) },
            maxRedirects: 0,
        });
        expect(corrected.status()).toBe(303);
        const destination = corrected.headers().location;
        expect(destination).toMatch(/^\/admin\/personnel-documents\/\d+$/);
        expect(destination).not.toBe(original);
        const notice = 'Die neue Zuordnung wurde angelegt';
        const intervening = interveningRead === 'head' ? await api.head(destination) : await api.get(root);
        expect(intervening.status()).toBe(200);
        expect((await intervening.text()).includes(notice), 'An unrelated response must not display the confirmation').toBe(false);
        const target = await api.get(destination);
        expect(target.status()).toBe(200);
        expect((await target.text()).includes(notice), 'Only the redirected document GET consumes its confirmation').toBe(true);
        const refreshed = await api.get(destination);
        expect((await refreshed.text()).includes(notice), 'Confirmation remains single-use').toBe(false);
        const source = await api.get(original);
        expect(source.status()).toBe(200);
        expect((await source.text()).includes('Archiviert')).toBe(true);
    });
}

test('disabled mode and failed synthetic boundaries cannot expose private or fallback routes', async ({ request: api, baseURL }) => {
    const anonymous = await api.get(root, { maxRedirects: 0 });
    expect(anonymous.status()).toBe(302);
    expect(anonymous.headers().location).toBe('/admin/login?next=%2Fadmin%2Fpersonnel-documents');
    expect(anonymous.headers()['cache-control']).toContain('no-store');
    expect(process.env.UI_PERSONNEL_DISABLED_BASE_URL).toBeTruthy();
    const disabled = await request.newContext({ baseURL: process.env.UI_PERSONNEL_DISABLED_BASE_URL });
    try {
        const response = await disabled.get(`${root}?mode=synthetic`, { headers: { 'X-Personnel-Mode': 'synthetic' } });
        expect(response.status()).toBe(404);
    } finally {
        await disabled.dispose();
    }
    await signIn(api, fixture.admin);
    for (const headers of [{ 'X-Forwarded-For': '127.0.0.1' }, { Host: `localhost:${new URL(baseURL).port}` }]) {
        expect((await api.get(root, { headers })).status()).toBe(404);
        expect((await api.get('/admin/login', { headers })).status()).toBe(404);
        expect((await api.post('/admin/settings/database', { headers })).status()).toBe(404);
        expect((await api.post('/api/v1/settings/database', { headers })).status()).toBe(404);
    }
    expect((await api.get('/api/v1/personnel/documents')).status()).toBe(404);
    expect((await api.get(`/app/personnel-documents/${fixture.document}`)).status()).toBe(404);
    expect((await api.post('/admin/settings/database', { form: { database: 'should-not-change' } })).status()).toBe(404);
    expect((await api.post('/api/v1/settings/database', { data: { database: 'should-not-change' } })).status()).toBe(404);

    const fixtureId = fixture.database.match(/^timeapp_personnel_http_([a-f0-9]{12})$/)[1];
    const principal = `'timeapp_ph_${fixtureId}'@'localhost'`;
    const schema = '`' + fixture.database.replaceAll('_', '\\_') + '`.*';
    scratchSql(`REVOKE DELETE ON ${schema} FROM ${principal}`);
    try {
        expect((await api.get(root)).status()).toBe(404);
        expect((await api.get('/admin/login')).status()).toBe(404);
    } finally {
        scratchSql(`GRANT DELETE ON ${schema} TO ${principal}`);
    }
    expect((await api.get(root)).status()).toBe(200);
});

test('viewer is scoped, foreign and missing links are indistinguishable, and sensitive responses do not cache', async ({ request: api }) => {
    await signIn(api, fixture.viewer);
    const index = await api.get(root);
    const body = await index.text();
    expect(body).toContain(fixture.employee.name);
    expect(body).not.toContain(fixture.foreign.name);
    expect(body).not.toContain(fixture.foreign.number);
    expect(index.headers()['referrer-policy']).toBe('strict-origin');
    expect(index.headers()['x-content-type-options']).toBe('nosniff');
    const token = await csrf(api, `${root}/${fixture.document}`);
    const denied = [];
    for (const url of [`${root}/users/${fixture.foreign.id}`, `${root}/users/999999998`, `${root}/${fixture.foreignDocument}`, `${root}/999999998`]) {
        const response = await api.get(url);
        expect(response.status()).toBe(404);
        denied.push(await response.text());
    }
    expect(new Set(denied).size).toBe(1);
    const render = await api.get(`${root}/${fixture.document}`);
    const detail = await render.text();
    expect(detail).not.toContain('storage_key');
    expect(detail).not.toContain(fixture.scratchRoot);
    expect(detail).not.toContain('name="expected_predecessor"');
    for (const version of [fixture.foreignVersion, 999999998]) {
        const response = await api.post(download(fixture.document), { form: { csrf_token: token, version_id: version } });
        expect(response.status()).toBe(404);
        expect(await response.text()).toBe(denied[0]);
    }
    expect((await api.get(download(fixture.document))).status()).toBe(404);
    expect((await upload(api, fixture.document, token, png(), key(), 1)).status()).toBe(403);
    const allowed = await api.post(download(fixture.document), { form: { csrf_token: token, version_id: fixture.version } });
    expect(allowed.ok()).toBe(true);
    expect(allowed.headers()['content-disposition']).toMatch(/^attachment; filename="personalunterlage\.(pdf|jpg|png)"$/);
    expect(allowed.headers()['content-type']).toBe('application/octet-stream');
    expect(allowed.headers()['cache-control']).toContain('no-store');
    expect(allowed.headers()['x-content-type-options']).toBe('nosniff');

    scratchSql(`CREATE TRIGGER deny_fixture_access_audit BEFORE INSERT ON employee_document_access_log FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='private fixture failure marker'`);
    try {
        const refused = await api.post(download(fixture.document), { form: { csrf_token: token, version_id: fixture.version } });
        expect(refused.status()).toBe(503);
        expect(refused.headers()['content-disposition']).toBeUndefined();
        expect(await refused.text()).not.toContain('private fixture failure marker');
    } finally {
        scratchSql('DROP TRIGGER deny_fixture_access_audit');
    }
});

test('explicit personnel permission, session-context CSRF and supported content type are mandatory', async ({ request: api, baseURL }) => {
    await signIn(api, fixture.outsider);
    expect((await api.get(root)).status()).toBe(403);
    await signIn(api, fixture.viewer);
    const staleToken = await csrf(api);
    await signIn(api, fixture.manager);
    const token = await csrf(api, `${root}/${fixture.document}`);
    expect(token).not.toBe(staleToken);
    const fields = { csrf_token: token, version_id: fixture.version };
    expect((await api.post(download(fixture.document), { form: { version_id: fixture.version } })).status()).toBe(403);
    expect((await api.post(download(fixture.document), { form: { ...fields, csrf_token: staleToken } })).status()).toBe(403);
    expect((await api.post(download(fixture.document), {
        form: fields, headers: { Origin: 'https://outside.example.test', 'Sec-Fetch-Site': 'cross-site' },
    })).status()).toBe(403);
    expect((await api.post(download(fixture.document), { data: fields, headers: { Origin: baseURL } })).status()).toBe(415);
    const createUrl = `${root}/users/${fixture.employee.id}/documents`;
    const values = { csrf_token: token, request_id: key(), document_type_id: fixture.type };
    expect((await api.post(createUrl, { form: { ...values, actor_id: fixture.admin.id }, maxRedirects: 0 })).status()).toBe(422);
    expect((await api.post(createUrl, { form: { ...values, document_type_id: 999999998 }, maxRedirects: 0 })).status()).toBe(422);
    const signOut = await api.post('/admin/logout', { maxRedirects: 0 });
    expect(signOut.status()).toBe(302);
    const expired = await upload(api, fixture.document, token, png(), key(), 1);
    expect(expired.status()).toBe(401);
});

test('scope and role revocation take effect during the active session and denials record no target', async ({ request: api }) => {
    await signIn(api, fixture.viewer);
    const token = await csrf(api, `${root}/${fixture.document}`);
    const viewer = numeric(fixture.viewer.id);
    const employee = numeric(fixture.employee.id);
    const actor = numeric(fixture.admin.id);
    const role = numeric(scratchSql(`SELECT role_id FROM user_roles WHERE user_id=${viewer} LIMIT 1`));
    const previousDenials = Number(scratchSql(`SELECT COUNT(*) FROM employee_document_access_log WHERE actor_user_id=${viewer} AND outcome='denied'`));
    const scope = (granted) => scratchSql(`INSERT INTO employee_personnel_scope_events
        (employee_user_id,grantee_user_id,changed_by_user_id,is_granted,reason_code)
        VALUES (${employee},${viewer},${actor},${granted},'fixture_test')`);
    try {
        scope(0);
        expect((await api.post(download(fixture.document), { form: { csrf_token: token, version_id: fixture.version } })).status()).toBe(404);
        expect((await api.get(`${root}/users/${employee}/audit`)).status()).toBe(404);
        scope(1);
        scratchSql(`DELETE FROM user_roles WHERE user_id=${viewer} AND role_id=${role}`);
        expect((await api.get(root)).status()).toBe(403);
    } finally {
        scope(1);
        scratchSql(`INSERT IGNORE INTO user_roles (user_id,role_id) VALUES (${viewer},${role})`);
    }
    expect(Number(scratchSql(`SELECT COUNT(*) FROM employee_document_access_log WHERE actor_user_id=${viewer} AND outcome='denied'`))).toBeGreaterThanOrEqual(previousDenials + 2);
    expect(scratchSql(`SELECT COUNT(*) FROM employee_document_access_log WHERE actor_user_id=${viewer} AND outcome='denied'
        AND (employee_user_id IS NOT NULL OR document_id IS NOT NULL OR document_version_id IS NOT NULL)`)).toBe('0');
});

test('upload enforces actual content, readiness and byte limits and arbitrates competing writes', async ({ request: api, baseURL }) => {
    await signIn(api, fixture.manager);
    const token = await csrf(api, `${root}/users/${fixture.employee.id}`);
    const created = await api.post(`${root}/users/${fixture.employee.id}/documents`, {
        form: { csrf_token: token, request_id: key(), document_type_id: fixture.type }, maxRedirects: 0,
    });
    expect(created.status()).toBe(303);
    const document = numeric(created.headers().location.split('/').at(-1));
    const first = png();
    expect((await upload(api, document, token, first, key(), 0, 'image/jpeg', 'synthetic.jpg')).status()).toBe(422);
    const unlisted = await upload(api, document, token, png(250), key(), 0);
    expect(unlisted.status()).toBe(422);
    expect((await unlisted.json()).message).toContain('vorbereitete synthetische Dateien');
    const malware = fs.readFileSync(fixture.files['synthetic-malware.png']);
    const rejected = await upload(api, document, token, malware, key(), 0);
    expect(rejected.status()).toBe(422);
    expect(await rejected.json()).toEqual({ ok: false, message: 'Die Schadsoftwareprüfung hat die Datei nicht freigegeben.' });
    expect(scratchSql(`SELECT COUNT(*) FROM employee_document_versions WHERE document_id=${document}`)).toBe('0');
    expect(scratchSql(`SELECT COUNT(*) FROM employee_document_audit WHERE document_id=${document} AND action='file_version_created'`)).toBe('0');
    expect((await upload(api, document, token, first, key(), 0, 'image/png', 'synthetic.png', 2)).status()).toBe(409);
    expect((await upload(api, document, token, Buffer.alloc(16 * 1024 * 1024 + 1), key(), 0)).status()).toBe(413);

    const fileKey = path.join(fixture.scratchRoot, 'file-keys.json');
    const hiddenFileKey = `${fileKey}.test-offline`;
    fs.renameSync(fileKey, hiddenFileKey);
    try {
        expect((await upload(api, document, token, first, key(), 0)).status()).toBe(503);
    } finally {
        fs.renameSync(hiddenFileKey, fileKey);
    }
    const scanner = fixture.scannerSocket;
    const fixtureId = path.basename(fixture.scratchRoot).slice('timeapp-personnel-http-'.length);
    expect(scanner).toBe(`/tmp/timeapp-personnel-clamd-${fixtureId}/clamd.sock`);
    const hiddenScanner = `${scanner}.test-offline`;
    fs.renameSync(scanner, hiddenScanner);
    try {
        expect((await upload(api, document, token, first, key(), 0)).status()).toBe(503);
    } finally {
        fs.renameSync(hiddenScanner, scanner);
    }
    expect(scratchSql(`SELECT COUNT(*) FROM employee_document_versions WHERE document_id=${document}`)).toBe('0');

    const other = await request.newContext({ baseURL });
    try {
        await signIn(other, fixture.admin);
        const otherToken = await csrf(other, `${root}/${document}`);
        const attempts = [{ api, token, id: key(), bytes: first }, { api: other, token: otherToken, id: key(), bytes: png(180) }];
        const responses = await Promise.all(attempts.map((a) => upload(a.api, document, a.token, a.bytes, a.id, 0)));
        expect(responses.map((r) => r.status()).sort()).toEqual([200, 409]);
        const winner = attempts[responses.findIndex((r) => r.status() === 200)];
        expect((await upload(winner.api, document, winner.token, winner.bytes, winner.id, 0)).status()).toBe(200);
        expect((await upload(winner.api, document, winner.token, png(220), winner.id, 0)).status()).toBe(409);
        expect(scratchSql(`SELECT COUNT(*) FROM employee_document_versions WHERE document_id=${document}`)).toBe('1');
        const version = numeric(scratchSql(`SELECT id FROM employee_document_versions WHERE document_id=${document}`));
        const objectKey = scratchSql(`SELECT storage_key FROM employee_document_versions WHERE id=${version}`);
        expect(/^[a-f0-9]{64}$/.test(objectKey)).toBe(true);
        const ciphertext = fs.readFileSync(path.join(fixture.scratchRoot, 'private-store', 'objects', objectKey));
        expect(ciphertext.subarray(0, 8).toString()).toBe('TAPPPS1\n');
        expect(ciphertext.includes(winner.bytes)).toBe(false);
        const detail = await api.get(`${root}/${document}`);
        expect(detail.status()).toBe(200);
        expect((await detail.text()).includes(objectKey)).toBe(false);
        const file = await api.post(download(document), { form: { csrf_token: token, version_id: version } });
        expect(file.ok()).toBe(true);
        expect(await file.body()).toEqual(winner.bytes);
        const actor = numeric(fixture.manager.id);
        const employee = numeric(fixture.employee.id);
        expect(scratchSql(`SELECT COUNT(*) FROM employee_document_access_log WHERE document_id=${document} AND document_version_id=${version}
            AND actor_user_id=${actor} AND employee_user_id=${employee} AND action='document.download_file' AND outcome='allowed'`)).toBe('1');
    } finally {
        await other.dispose();
    }
});
