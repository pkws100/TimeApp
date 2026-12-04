const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');

test.use({ serviceWorkers: 'block', locale: 'de-DE', timezoneId: 'Europe/Berlin' });

const projectRoot = path.join(__dirname, '../..');
const appShell = execFileSync('php', ['-r',
  'require "bootstrap/autoload.php"; echo (new \\App\\Presentation\\App\\AppView("Arbeitszeit Test"))->render("/app/heute", ["app_name"=>"Arbeitszeit Test"]);'
], { cwd: projectRoot, encoding: 'utf8' });
const template = {
  id: 7,
  name: 'Spätschicht & "Abend"',
  description: 'Beginn um Mittag\nWechsel <nach Bedarf>',
  is_active: true,
  versions: [{
    revision: 2,
    policy: {
      windows: {
        1: [{ start: '12:00', end: '15:00' }, { start: '16:00', end: '20:00' }],
        2: [],
        3: [{ start: '12:30', end: '19:00' }],
        4: [],
        5: [{ start: '13:00', end: '20:00' }],
        6: [],
        7: [{ start: '22:00', end: '05:00' }]
      },
      early_check_in_mode: 'presence_only',
      checkout_mode: 'manual',
      checkout_delay_minutes: 20,
      outside_window_delay_minutes: 12,
      outside_window_notifications_enabled: true,
      notify_employee_push: true,
      notify_employee_sms: false,
      notify_supervisor_push: true,
      notify_supervisor_sms: false
    }
  }, { revision: 1, policy: { windows: { 1: [{ start: '08:00', end: '16:00' }] } } }]
};

function renderTemplateForm(selectedId = 0) {
  return execFileSync('php', ['-r',
    'require "bootstrap/autoload.php"; $r = new ReflectionClass(\\App\\Http\\Controllers\\AdminWorkTimeController::class); '
    + 'echo $r->getMethod("templateForm")->invoke($r->newInstanceWithoutConstructor(), json_decode($argv[1], true), (int) $argv[2], "test-token");',
    JSON.stringify([template]), String(selectedId)
  ], { cwd: projectRoot, encoding: 'utf8' });
}

async function mockWorkTimeApp(page, options = {}) {
  const app = {
    enabled: options.enabled !== false,
    reads: 0,
    statusReads: 0,
    unexpected: [],
    mutations: [],
    entry: options.entry || null,
    dayUnavailable: false,
    pendingMutation: null,
    pendingStatus: null,
    workTime: {
      enabled: true,
      csrf_token: 'work-time-csrf',
      policy: options.noPolicy ? null : {
        early_check_in_mode: options.presence ? 'presence_only' : 'work_started',
        checkout_mode: options.checkoutMode || 'manual',
        windows: { 1: [{ start: '08:00', end: '16:00' }] }
      },
      preview: { actual_work_minutes: 503, accountable_work_minutes: 450, outside_pending_minutes: 53, rows: [{ timesheet_id: 9 }] },
      presence_session: options.presenceSession || null,
      active_work_entry: options.activeWorkEntry || null,
      active_work_entry_conflict: !!options.activeWorkConflict,
      automatic_checkout: null,
      checkout_proposals: options.proposals || []
    }
  };
  const user = { id: 7, display_name: 'Max Beispiel', email: 'max@example.test', permissions: ['timesheets.create', 'timesheets.view_own'] };
  const flags = { show_geo_section: false, show_project_files: false, show_timesheet_files: false, show_personnel_overview: false };
  const todayState = () => ({ status: app.entry && !app.entry.end_time ? 'working' : 'not_started', is_missing: false, booking_required: false, work_entry: app.entry, status_entry: null, current_break: null });
  await page.addInitScript(() => {
    localStorage.setItem('app.checkInProjectId.user.7', '1');
  });
  // All network requests are intercepted; these tests never touch a live API or DB.
  await page.route('**/*', async (route) => {
    const request = route.request();
    const pathname = new URL(request.url()).pathname;
    const json = (data, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(data) });
    if (pathname === '/assets/js/app.js' || pathname === '/assets/css/app.css') return route.fulfill({ contentType: pathname.endsWith('.js') ? 'application/javascript' : 'text/css', body: fs.readFileSync(path.join(projectRoot, 'public', pathname)) });
    if (pathname === '/app' || pathname.startsWith('/app/')) return route.fulfill({ contentType: 'text/html', body: appShell });
    if (pathname === '/api/v1/auth/session') return json({ authenticated: true, bootstrap_required: false, user });
    if (pathname === '/api/v1/app/me/day') {
      app.reads += 1;
      if (app.dayUnavailable) return json({ ok: false, message: 'Tagesdaten vorübergehend nicht verfügbar.' }, 503);
      return json({ data: {
        today: '2026-11-16', server_time: '2026-11-16T17:00:00+01:00', work_time_windows_enabled: app.enabled,
        user: { ...user, roles: [], time_tracking_required: false, app_ui_settings: flags }, app_ui_settings: flags,
        projects: [{ id: 1, project_number: 'TEST-1', name: 'Testbaustelle' }, { id: 2, project_number: 'TEST-2', name: 'Andere Baustelle' }], today_state: todayState(),
        booking_overlap: !!app.entry?.booking_overlap,
        active_work_entry_conflict: app.workTime.active_work_entry_conflict,
        historical_open_work_entry_count: options.historicalOpenWorkEntryCount || 0,
        project_day_summaries: app.entry ? [{ project_id: app.entry.project_id, project_name: app.entry.project_name, status: app.entry.end_time ? 'completed' : 'working', work_entry: app.entry, start_time: app.entry.start_time, end_time: app.entry.end_time, total_break_minutes: 0, total_net_minutes: app.entry.booking_overlap ? 0 : app.entry.net_minutes || 0, breaks_today: [] }] : [], attachments: [], breaks_today: [], current_break: null,
        company: {}, geo_policy: { enabled: false }, personnel_events: [], personnel_labels: []
      } });
    }
    if (pathname === '/api/v1/app/me/work-time') {
      app.statusReads += 1;
      const body = JSON.stringify({ ok: true, data: app.workTime });
      const pending = app.pendingStatus;
      app.pendingStatus = null;
      if (pending) await pending;
      return route.fulfill({ contentType: 'application/json', body });
    }
    if (pathname === '/api/v1/app/me/timesheets' && options.historyItems) return json({ data: { items: options.historyItems } });
    if (pathname === '/api/v1/settings/company') return json({ data: { company_name: 'Testfirma' } });
    if (pathname === '/api/v1/app/push/status') return json({ data: { enabled: false, can_subscribe: false, devices: [] } });
    if (request.method() === 'POST' && (pathname === '/api/v1/app/timesheets/sync' || pathname.includes('/work-time/proposals/'))) {
      const payload = request.postDataJSON();
      app.mutations.push({ pathname, payload });
      if (app.pendingMutation) await app.pendingMutation;
      if (options.mutate) return options.mutate({ app, pathname, payload, json });
      return json({ ok: true, data: { message: 'Gespeichert' } });
    }
    if (pathname.startsWith('/api/')) {
      app.unexpected.push(pathname);
      return json({ ok: false, message: 'Unexpected mocked endpoint' }, 501);
    }
    return route.fulfill({ status: 204, body: '' });
  });
  await page.goto('/app/heute');
  await expect(page.getByRole('heading', { name: 'Tagesstatus', exact: true })).toBeVisible();
  await page.waitForLoadState('networkidle');
  return app;
}

const workingEntry = () => ({ id: 9, user_id: 7, project_id: 1, project_name: 'Testbaustelle', entry_type: 'work', work_date: '2026-11-16', start_time: '08:00:00', end_time: null, gross_minutes: 0, break_minutes: 0, net_minutes: 0, attachments: [] });
const proposal = () => ({ id: 5, timesheet_id: 9, proposed_end_at: '2026-11-16 16:00:00', status: 'pending' });

test('disabled feature leaves the app unchanged and makes no work-time API requests', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { enabled: false });
  await expect(page.getByRole('heading', { name: 'Kernarbeitszeit', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_in"]')).toBeVisible();
  expect(app.statusReads).toBe(0);
  expect(app.unexpected).toEqual([]);
});

test('employees without an assignment get no new workflow or provisional labels', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { noPolicy: true });
  await expect(page.getByRole('heading', { name: 'Kernarbeitszeit', exact: true })).toHaveCount(0);
  await expect(page.getByText('Fensteranrechnung (unverbindliche Vorschau)', { exact: true })).toHaveCount(0);
  expect(app.mutations).toEqual([]);
});

test('presence check-in never displays invented work while the request is pending', async ({ page }) => {
  let release;
  const app = await mockWorkTimeApp(page, { presence: true, mutate: async ({ app, json }) => {
    app.workTime.presence_session = { id: 2, work_date: '2026-11-16', started_at: '2026-11-16 07:30:00', project_id: 1 };
    return json({ ok: true, data: { status: 'presence_only', timesheet: null } });
  } });
  app.pendingMutation = new Promise((resolve) => { release = resolve; });
  await page.locator('[data-action="check_in"]').click();
  await expect.poll(() => app.mutations.length).toBe(1);
  await expect(page.locator('[data-live-start-time]')).toHaveText('--:--');
  await expect(page.locator('[data-action="check_out"]')).toHaveCount(0);
  release();
  await expect(page.getByText('Außerhalb der Kernarbeitszeit anwesend', { exact: true })).toBeVisible();
  await expect(page.locator('[data-action="check_out"]')).toHaveCount(0);
  expect(app.mutations[0].payload.csrf_token).toBe('work-time-csrf');
  expect(app.unexpected).toEqual([]);
});

test('confirmed presence work-start sends the actual calendar date across midnight', async ({ page }) => {
  const app = await mockWorkTimeApp(page, {
    presence: true,
    presenceSession: { id: 2, work_date: '2026-11-15', started_at: '2026-11-15 21:00:00', project_id: 1 },
    mutate: async ({ app, payload, json }) => {
      app.workTime.presence_session = null;
      app.entry = { ...workingEntry(), work_date: payload.work_date, start_time: payload.start_time + ':00' };
      return json({ ok: true, data: { status: 'work_started', timesheet: app.entry } });
    }
  });
  await page.locator('#workTimeActualStart').fill('2026-11-16T00:10');
  await page.getByRole('button', { name: 'Ich beginne zu arbeiten', exact: true }).click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'work_start', work_date: '2026-11-16', start_time: '00:10', project_id: 1 });
  await expect(page.locator('#workTimeActualStart')).toHaveCount(0);
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
});

test('pure attendance has its own status and blocks ordinary time writes on today and times', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { presence: true,
    presenceSession: { id: 2, work_date: '2026-11-16', started_at: '2026-11-16 07:30:00', project_id: 1 }
  });
  for (const routeName of ['heute', 'zeiten']) {
    if (routeName === 'zeiten') {
      await page.evaluate(() => {
        window.history.pushState({}, '', '/app/zeiten');
        window.dispatchEvent(new PopStateEvent('popstate'));
      });
      await expect(page.getByRole('heading', { name: 'Arbeitszeiten', exact: true })).toBeVisible();
    }
    await expect(page.locator('[data-live-topbar-status]')).toHaveText('Anwesend');
    await expect(page.locator('[data-live-status]')).toHaveText('Anwesend (Arbeitsbeginn offen)');
    await expect(page.locator('#saveUpsert')).toBeDisabled();
    await expect(page.locator('[data-action="check_in"]')).toHaveCount(0);
    await expect(page.locator('[data-action="check_out"]')).toHaveCount(0);
    await expect(page.locator('[data-live-work-duration]').first()).toHaveText('00:00');
    await expect(page.getByRole('button', { name: 'Ich beginne zu arbeiten', exact: true })).toBeVisible();
  }
  expect(app.mutations).toEqual([]);
});

test('an old presence without a current assignment is explicitly shown as historical', async ({ page }) => {
  await mockWorkTimeApp(page, { noPolicy: true,
    presenceSession: { id: 2, work_date: '2026-11-15', started_at: '2026-11-15 21:00:00', project_id: 1 }
  });
  await expect(page.locator('.app-worktime')).toContainText('Heute keine aktive Kernarbeitszeitregel.');
  await expect(page.locator('.app-worktime')).toContainText('früher gültigen Regel');
  await expect(page.locator('.app-worktime')).not.toContainText('Nur für Sie aktivierte Regel.');
  await expect(page.locator('[data-live-topbar-status]')).toHaveText('Anwesend');
});

test('an assigned overnight session can be explicitly ended before any proposal exists', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-16T02:30:00+01:00') });
  const app = await mockWorkTimeApp(page, { noPolicy: true,
    activeWorkEntry: { id: 42, user_id: 7, work_date: '2026-11-15', start_time: '22:00:00', project_id: 1, current_break: null },
    mutate: async ({ app, payload, json }) => {
      app.workTime.active_work_entry = null;
      return json({ ok: true, data: { message: 'Tatsächliches Ende gespeichert' } });
    }
  });
  await expect(page.getByRole('heading', { name: 'Laufender Einsatz vom 15.11.2026', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Neuen Einsatz zur Prüfung stempeln', exact: true })).toBeEnabled();
  await expect(page.locator('[data-action="check_in"]')).toHaveCount(0);
  await expect(page.locator('#saveUpsert')).toBeDisabled();
  expect(app.mutations).toEqual([]);
  await page.getByRole('button', { name: 'Jetzt beenden', exact: true }).click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'check_out', work_date: '2026-11-15', expected_timesheet_id: 42, expected_start_time: '22:00:00', end_time: '02:30', actual_end_at: '2026-11-16T02:30' });
  await expect(page.getByRole('region', { name: 'Laufender Einsatz aus früherem Tag', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_in"]')).toBeVisible();
});

test('an overnight pause requires its own confirmation before closing the session', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-16T02:30:00+01:00') });
  const app = await mockWorkTimeApp(page, {
    activeWorkEntry: { id: 42, user_id: 7, work_date: '2026-11-15', start_time: '22:00:00', project_id: 1, current_break: { id: 12, break_started_at: '2026-11-16 02:00:00', break_ended_at: null } },
    mutate: async ({ app, json }) => {
      app.workTime.active_work_entry.current_break = null;
      return json({ ok: true, data: { message: 'Tatsächliches Pausenende gespeichert' } });
    }
  });
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toBeDisabled();
  await page.getByRole('button', { name: 'Pause des laufenden Einsatzes beenden', exact: true }).click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'pause_end', work_date: '2026-11-15', expected_timesheet_id: 42, break_ended_at: '2026-11-16T02:30:00' });
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toBeEnabled();
});

test('overnight controls cannot appear when the feature is disabled', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { enabled: false,
    activeWorkEntry: { id: 42, user_id: 7, work_date: '2026-11-15', start_time: '22:00:00', project_id: 1 }
  });
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_in"]')).toBeVisible();
  await expect(page.locator('#saveUpsert')).toBeEnabled();
  expect(app.statusReads).toBe(0);
});

test('an overlong session cannot be closed with an ambiguous legacy end date', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-16T17:00:00+01:00') });
  const app = await mockWorkTimeApp(page, {
    activeWorkEntry: { id: 42, user_id: 7, work_date: '2026-11-15', start_time: '08:00:00', project_id: 1, current_break: null }
  });
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toBeDisabled();
  await expect(page.locator('.app-worktime [role="alert"]')).toContainText('Bitte im Büro');
  await expect(page.locator('[data-action="check_in"]')).toHaveCount(0);
  expect(app.mutations).toEqual([]);
});

test('multiple live sessions keep both stamps for review without inventing a work interval', async ({ page, context }) => {
  await page.clock.install({ time: new Date('2026-11-16T17:00:00+01:00') });
  const app = await mockWorkTimeApp(page, {
    noPolicy: true,
    activeWorkConflict: true,
    mutate: async ({ payload, json }) => json({ ok: true, data: {
      status: 'pending_review', action: 'record_work_punch',
      punch: { stamp_at: payload.work_date + ' ' + payload.punch_time + ':00' },
      message: 'Stempelung gespeichert und zur Prüfung vorgemerkt.'
    } })
  });
  await expect(page.locator('.app-worktime [role="alert"]')).toContainText('Mehrere offene Einsätze');
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_in"]')).toHaveCount(0);
  await expect(page.locator('#saveUpsert')).toBeDisabled();
  await page.getByRole('button', { name: 'Kommen zur Prüfung stempeln', exact: true }).click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({
    action: 'record_work_punch', punch_action: 'check_in', work_date: '2026-11-16', punch_time: '17:00', project_id: 1
  });
  expect(app.mutations[0].payload).not.toHaveProperty('expected_timesheet_id');
  await expect(page.getByText('Stempelung gespeichert und zur Prüfung vorgemerkt.', { exact: true })).toBeVisible();
  await expect(page.locator('[data-live-start-time]')).toHaveText('--:--');

  await context.setOffline(true);
  await page.clock.setFixedTime(new Date('2026-11-17T00:05:00+01:00'));
  await page.getByRole('button', { name: 'Gehen zur Prüfung stempeln', exact: true }).click();
  await expect(page.getByText('Stempelung auf diesem Gerät gespeichert.', { exact: false })).toBeVisible();
  await expect(page.locator('[data-live-end-time]')).toHaveText('--:--');
  expect(app.mutations).toHaveLength(1);
  await context.setOffline(false);
  await expect.poll(() => app.mutations.length).toBe(2);
  expect(app.mutations[1].payload).toMatchObject({
    action: 'record_work_punch', punch_action: 'check_out', work_date: '2026-11-17', punch_time: '00:05'
  });
  expect(app.mutations[1].payload).not.toHaveProperty('expected_timesheet_id');
  expect(app.mutations[1].payload).not.toHaveProperty('project_id');
  expect(app.mutations[1].payload.client_request_id).not.toBe(app.mutations[0].payload.client_request_id);
  await expect(page.locator('[data-live-end-time]')).toHaveText('--:--');
});

test('historical open work remains visible while current work can be stamped', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-16T17:00:00+01:00') });
  const app = await mockWorkTimeApp(page, {
    noPolicy: true,
    historicalOpenWorkEntryCount: 2,
    mutate: async ({ app, payload, json }) => {
      if (payload.action === 'check_in') {
        app.entry = { ...workingEntry(), start_time: payload.start_time + ':00' };
      } else if (payload.action === 'check_out') {
        app.entry = { ...app.entry, end_time: payload.end_time + ':00' };
      }
      return json({ ok: true, data: { timesheet: app.entry, message: 'Gespeichert' } });
    }
  });
  const historyNotice = page.getByRole('status').filter({ hasText: 'Frühere Einsätze zur Klärung' });
  await expect(historyNotice).toContainText('Bei 2 früheren Einsätzen fehlt die Endzeit.');
  await expect(page.getByRole('button', { name: 'Jetzt beenden', exact: true })).toHaveCount(0);
  await page.locator('[data-action="check_in"]').click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'check_in', work_date: '2026-11-16', start_time: '17:00' });
  await expect(historyNotice).toBeVisible();
  await expect(page.locator('[data-action="pause"]')).toBeEnabled();
  await expect(page.locator('[data-action="check_out"]')).toBeEnabled();

  await page.clock.setFixedTime(new Date('2026-11-16T17:10:00+01:00'));
  await page.locator('[data-action="check_out"]').click();
  await expect.poll(() => app.mutations.length).toBe(2);
  expect(app.mutations[1].payload).toMatchObject({ action: 'check_out', work_date: '2026-11-16', expected_timesheet_id: 9, end_time: '17:10' });
  await expect(page.locator('[data-action="check_in"]')).toBeEnabled();
  await expect(historyNotice).toBeVisible();
});

test('competing live bookings do not inflate Today when work-time windows are disabled', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-16T17:00:00+01:00') });
  await mockWorkTimeApp(page, { entry: workingEntry(), enabled: false, activeWorkConflict: true });
  await expect(page.getByRole('alert')).toContainText('Mehrere offene Einsätze');
  await expect(page.locator('[data-live-today-duration]')).toHaveText('00:00');
  await expect(page.locator('[data-live-work-duration]')).toHaveText('Zu klären');
  await expect(page.locator('[data-action="check_in"]')).toHaveCount(0);
});

test('unplaced pauses are clearly unresolved and never rendered as zero accountable time', async ({ page }) => {
  const app = await mockWorkTimeApp(page);
  app.workTime.preview = { actual_work_minutes: 503, accountable_work_minutes: null, outside_pending_minutes: null, rows: [{ timesheet_id: 9 }], calculation_status: 'needs_clarification' };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.locator('.app-worktime .app-stat-row').filter({ hasText: 'Fensteranrechnung (unverbindliche Vorschau)' }).locator('strong')).toHaveText('klärungsbedürftig');
  await expect(page.locator('.app-worktime')).toContainText('keine genaue Zuordnung möglich');
  expect(app.mutations).toEqual([]);
});

test('a running session is kept separate from completed work in the window preview', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry() });
  app.workTime.preview = { actual_work_minutes: 20, accountable_work_minutes: null, outside_pending_minutes: null, rows: [
    { timesheet_id: 9, calculation: { calculation_status: 'open', actual_work_minutes: 0, accountable_work_minutes: null, outside_pending_minutes: null } },
    { timesheet_id: 8, calculation: { calculation_status: 'pending', actual_work_minutes: 20, accountable_work_minutes: 10, outside_pending_minutes: 10 } }
  ] };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.locator('.app-worktime')).toContainText('Laufender Einsatz: siehe Timer.');
  await expect(page.locator('.app-worktime .app-stat-row').filter({ hasText: 'Tatsächliche Arbeit (abgeschlossen)' }).locator('strong')).toHaveText('00:20');
  await expect(page.locator('.app-worktime .app-stat-row').filter({ hasText: 'Fensteranrechnung (unverbindliche Vorschau)' }).locator('strong')).toHaveText('00:10');
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
});

test('a running session does not cause the window preview to sum disputed legacy rows', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry() });
  app.workTime.preview = { booking_overlap: true, actual_work_minutes: null, accountable_work_minutes: null, outside_pending_minutes: null, rows: [
    { timesheet_id: 9, calculation: { calculation_status: 'open', actual_work_minutes: null, accountable_work_minutes: null, outside_pending_minutes: null } },
    { timesheet_id: 8, booking_overlap: true, calculation: { calculation_status: 'needs_clarification', actual_work_minutes: null, accountable_work_minutes: null, outside_pending_minutes: null } },
    { timesheet_id: 7, calculation: { calculation_status: 'complete', actual_work_minutes: 60, accountable_work_minutes: 60, outside_pending_minutes: 0 } },
  ] };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect(page.locator('.app-worktime').getByText('Überlappende Buchungen.', { exact: true })).toBeVisible();
  await expect(page.locator('.app-worktime .app-stat-row').filter({ hasText: 'Tatsächliche Arbeit (abgeschlossen)' }).locator('strong')).toHaveText('01:00');
});

test('continuing a checkout proposal preserves the live session and does not queue a checkout', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry(), proposals: [proposal()], mutate: async ({ app, payload, json }) => {
    expect(payload.action).toBe('continue');
    app.workTime.checkout_proposals = [];
    return json({ ok: true, data: { message: 'Weiterarbeit dokumentiert' } });
  } });
  await page.getByRole('button', { name: 'Ich arbeite weiter', exact: true }).click();
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
  expect(app.entry.end_time).toBeNull();
  expect(app.mutations).toHaveLength(1);
  expect(app.mutations[0].pathname).toBe('/api/v1/app/work-time/proposals/5/respond');
});

for (const enabled of [true, false]) {
  test('normal checkout is bound to its work session with work-time windows ' + (enabled ? 'enabled' : 'disabled'), async ({ page }) => {
    const app = await mockWorkTimeApp(page, { enabled, entry: workingEntry(), mutate: async ({ app, payload, json }) => {
      app.entry.end_time = payload.end_time;
      return json({ ok: true, data: { timesheet: app.entry } });
    } });
    await page.locator('[data-action="check_out"]').click();
    await expect.poll(() => app.mutations.length).toBe(1);
    expect(app.mutations[0].payload).toMatchObject({ action: 'check_out', expected_timesheet_id: 9, expected_start_time: '08:00:00' });
    expect(app.unexpected).toEqual([]);
  });
}

test('a confirmed proposal permits a new independent check-in on the same day', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry(), proposals: [proposal()], mutate: async ({ app, payload, json }) => {
    if (payload.action === 'confirm') {
      app.workTime.checkout_proposals = [];
      app.entry.end_time = '16:00:00';
    } else {
      expect(payload.action).toBe('check_in');
      app.entry = { ...workingEntry(), id: 10, start_time: payload.start_time + ':00' };
    }
    return json({ ok: true, data: { timesheet: app.entry } });
  } });
  await page.getByRole('button', { name: 'Ich habe um 16:00 Uhr aufgehört', exact: true }).click();
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  await page.locator('[data-action="check_in"]').click();
  await expect.poll(() => app.mutations.length).toBe(2);
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
  expect(app.entry.id).toBe(10);
  expect(app.mutations[0].payload.action).toBe('confirm');
  expect(app.mutations[1].payload.action).toBe('check_in');
});

test('worker checkout ends the visible shift and another project starts only by explicit check-in', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { checkoutMode: 'automatic', entry: workingEntry(), mutate: ({ app, payload, json }) => {
    app.entry = { ...workingEntry(), id: 10, project_id: payload.project_id, project_name: 'Andere Baustelle', start_time: payload.start_time + ':00' };
    app.workTime.automatic_checkout = null;
    return json({ ok: true, data: { timesheet: app.entry } });
  } });
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
  app.entry = { ...app.entry, end_time: '16:00:00', net_minutes: 450 };
  app.workTime.automatic_checkout = { timesheet_id: 9, ended_at: '2026-11-16 16:00:00' };
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));

  await expect(page.getByText('Automatisch ausgecheckt', { exact: true })).toBeVisible();
  await expect(page.getByText(/16:00 Uhr\. Für Überstunden bitte erneut einchecken/)).toBeVisible();
  await expect(page.locator('[data-action="check_out"]')).toHaveCount(0);
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen' })).toHaveCount(0);
  expect(app.mutations).toEqual([]);

  await page.locator('#projectSelect').selectOption('2');
  await page.locator('[data-action="check_in"]').click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'check_in', project_id: 2 });
  await expect(page.locator('[data-action="check_out"]')).toBeVisible();
  await expect(page.getByText('Automatisch ausgecheckt', { exact: true })).toHaveCount(0);
  expect(app.unexpected).toEqual([]);
});

test('disputed work stays visible while Today and history omit its minutes', async ({ page }) => {
  const disputed = { ...workingEntry(), booking_overlap: true, end_time: '16:00:00', net_minutes: 450 };
  const valid = { ...workingEntry(), id: 10, start_time: '17:00:00', end_time: '18:00:00', net_minutes: 60 };
  await mockWorkTimeApp(page, { entry: disputed, historyItems: [disputed, valid] });

  await expect(page.getByText('Überlappende Buchungen.', { exact: true })).toBeVisible();
  await expect(page.locator('[data-live-today-duration]')).toHaveText('00:00');
  await expect(page.locator('[data-live-work-duration]')).toHaveText('Zu klären');

  await page.evaluate(() => {
    window.history.pushState({}, '', '/app/historie');
    window.dispatchEvent(new PopStateEvent('popstate'));
  });
  await expect(page.getByRole('heading', { name: 'Monatshistorie' })).toBeVisible();
  await expect(page.getByText('Überlappende Buchungen.', { exact: true })).toBeVisible();
  await expect(page.locator('.app-history-metric').filter({ hasText: 'Arbeitszeit' }).locator('strong')).toHaveText('01:00');
  await expect(page.locator('.app-history-entry').filter({ hasText: 'Zu klären' })).toHaveCount(1);
});

for (const action of ['upsert', 'check_out']) {
  test('a rejected overlapping ' + action + ' cannot leave its optimistic hours visible after a failed refresh', async ({ page }) => {
    const app = await mockWorkTimeApp(page, { entry: workingEntry(), mutate: ({ app, payload, json }) => {
      app.dayUnavailable = true;
      expect(payload.action).toBe(action);
      return json({ ok: false, code: 'overlapping_work_session', message: 'Die Arbeitsbuchungen überschneiden sich.' }, 409);
    } });
    await page.evaluate(() => {
      window.history.pushState({}, '', '/app/zeiten');
      window.dispatchEvent(new PopStateEvent('popstate'));
    });
    await expect(page.getByRole('heading', { name: 'Arbeitszeiten', exact: true })).toBeVisible();
    await page.waitForLoadState('networkidle');
    await page.locator('#manualEndTime').fill('17:00');
    await page.locator(action === 'upsert' ? '#saveUpsert' : '[data-action="check_out"]').click();

    const conflicts = page.getByRole('region', { name: 'Zeitbuchungen zur Prüfung', exact: true });
    await expect(conflicts).toContainText('Die Arbeitsbuchungen überschneiden sich.');
    await expect(page.getByText('Der aktuelle Buchungsstand muss online geprüft werden.', { exact: true })).toBeVisible();
    await expect(page.locator('[data-live-end-time]')).toHaveText('--:--');
    await expect(page.locator('#saveUpsert')).toBeDisabled();
    expect(app.mutations).toHaveLength(1);
  });
}

test('corrected proposal keeps the draft through refresh and sends an explicit actual end', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry(), proposals: [proposal()], mutate: async ({ app, payload, json }) => {
    app.workTime.checkout_proposals = [];
    app.entry.end_time = '17:20:00';
    return json({ ok: true, data: { message: 'Tatsächliches Arbeitsende dokumentiert' } });
  } });
  await page.locator('[data-worktime-end="5"]').fill('2026-11-16T17:20');
  const previousReads = app.statusReads;
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect.poll(() => app.statusReads).toBeGreaterThan(previousReads);
  await expect(page.locator('[data-worktime-end="5"]')).toHaveValue('2026-11-16T17:20');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBeTruthy();
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: test.info().outputPath('work-time-mobile.png'), fullPage: true });
  await page.getByRole('button', { name: 'Ich habe länger gearbeitet', exact: true }).click();
  await expect.poll(() => app.mutations.length).toBe(1);
  expect(app.mutations[0].payload).toMatchObject({ action: 'correct', actual_end_at: '2026-11-16T17:20', csrf_token: 'work-time-csrf' });
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  await expect(page.locator('[data-action="check_in"]')).toBeVisible();
});

test('offline proposals cannot produce an end and are revalidated after reconnect', async ({ page, context }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry(), proposals: [proposal()] });
  await context.setOffline(true);
  await expect(page.getByRole('button', { name: 'Ich habe um 16:00 Uhr aufgehört', exact: true })).toBeDisabled();
  await expect(page.locator('.app-worktime')).toContainText('Offline:');
  app.workTime.checkout_proposals = [];
  const reads = app.statusReads;
  await context.setOffline(false);
  await expect.poll(() => app.statusReads).toBeGreaterThan(reads);
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  expect(app.mutations).toEqual([]);
  expect(app.entry.end_time).toBeNull();
});

test('a superseded status response cannot resurrect a proposal after navigation', async ({ page }) => {
  const app = await mockWorkTimeApp(page, { entry: workingEntry(), proposals: [proposal()] });
  let release;
  app.pendingStatus = new Promise((resolve) => { release = resolve; });
  const initialReads = app.statusReads;
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await expect.poll(() => app.statusReads).toBeGreaterThan(initialReads);
  app.workTime.checkout_proposals = [];
  await page.evaluate(() => {
    window.history.pushState({}, '', '/app/zeiten');
    window.dispatchEvent(new PopStateEvent('popstate'));
  });
  await expect.poll(() => app.statusReads).toBeGreaterThan(initialReads + 1);
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  release();
  await page.waitForLoadState('networkidle');
  await page.locator('#appMenuToggle').click();
  await expect(page.getByRole('region', { name: 'Arbeitsende bestätigen', exact: true })).toHaveCount(0);
  expect(app.mutations).toEqual([]);
});

test('work-time template loads the latest revision and supersedes an earlier preview', async ({ page }) => {
  let release;
  let requested = 0;
  const pending = new Promise((resolve) => { release = resolve; });
  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    if (pathname === '/admin/work-time') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<meta charset="utf-8">' + renderTemplateForm(Number(url.searchParams.get('template_id'))) + '<script src="/assets/js/admin-work-time.js"></script>' });
    if (pathname === '/assets/js/admin-work-time.js') return route.fulfill({ contentType: 'application/javascript', body: fs.readFileSync(path.join(projectRoot, 'public/assets/js/admin-work-time.js')) });
    if (pathname === '/admin/work-time/preview') {
      requested += 1;
      if (requested === 1) await pending;
      return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, data: { actual_work_minutes: 503, inside_window_minutes: 450, outside_before_minutes: 18, outside_after_minutes: 35, outside_pending_minutes: 53, accountable_work_minutes: 450, calculation_status: 'pending' }, preview_token: 'preview-' + requested }) });
    }
    return route.fulfill({ status: 204, body: '' });
  });
  await page.goto('/admin/work-time');
  const field = (name) => page.locator(`[name="${name}"]`);
  const selector = field('template_id');
  await expect(field('checkout_mode')).toHaveValue('automatic');
  await field('example_start').fill('09:30');
  await expect(selector.locator('option[value="7"]')).toHaveText(template.name + ' · Revision 2');
  await page.locator('[data-worktime-preview]').click();
  await expect.poll(() => requested).toBe(1);
  await selector.selectOption('7');
  release();
  await expect(field('name')).toHaveValue(template.name);
  await expect(field('description')).toHaveValue(template.description);
  await expect(field('name')).not.toBeEditable();
  await expect(field('description')).not.toBeEditable();
  const windows = ['12:00-15:00, 16:00-20:00', '', '12:30-19:00', '', '13:00-20:00', '', '22:00-05:00'];
  for (const [index, window] of windows.entries()) {
    await expect(field('window_' + (index + 1))).toHaveValue(window);
  }
  await expect(field('early_check_in_mode')).toHaveValue('presence_only');
  await expect(field('checkout_mode')).toHaveValue('manual');
  await expect(field('checkout_delay_minutes')).toHaveValue('20');
  await expect(field('outside_window_delay_minutes')).toHaveValue('12');
  for (const name of ['outside_window_notifications_enabled', 'notify_employee_push', 'notify_supervisor_push']) {
    await expect(field(name)).toBeChecked();
  }
  for (const name of ['notify_employee_sms', 'notify_supervisor_sms']) {
    await expect(field(name)).not.toBeChecked();
  }
  await expect(page.locator('[data-worktime-save]')).toBeDisabled();
  await expect(field('preview_token')).toHaveValue('');
  await page.locator('[data-worktime-preview]').click();
  await expect(page.locator('[data-worktime-save]')).toBeEnabled();
  await expect(page.locator('[data-worktime-result]')).toContainText('Offene Außenzeit: 53 Min.');
  await selector.selectOption('');
  await expect(field('name')).toBeEditable();
  await expect(field('name')).toHaveValue('');
  await expect(field('description')).toHaveValue('');
  await expect(field('window_1')).toHaveValue('08:00-16:00');
  await expect(field('window_7')).toHaveValue('');
  await expect(field('checkout_mode')).toHaveValue('automatic');
  await expect(field('notify_employee_push')).not.toBeChecked();
  await expect(field('example_start')).toHaveValue('09:30');
  await expect(page.locator('[data-worktime-save]')).toBeDisabled();
  await expect(field('preview_token')).toHaveValue('');

  await page.goto('/admin/work-time?saved=1&template_id=7');
  await expect(selector).toHaveValue('7');
  await expect(field('window_1')).toHaveValue(windows[0]);
});

test('a saved historical assignment retains edits entered while the request was pending', async ({ page }) => {
  let finishSave;
  const pendingSave = new Promise((resolve) => { finishSave = resolve; });
  await page.route('**/*', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const json = (data) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(data) });
    if (pathname === '/admin/work-time') {
      return route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: '<form data-worktime-form method="post" action="/admin/work-time/assignments">'
          + '<label>Begründung <input name="reason" required></label><input name="preview_token" type="hidden">'
          + '<label data-worktime-confirm hidden><input name="confirm_impact" type="checkbox" value="1">Bestätigen</label>'
          + '<button type="button" data-worktime-preview>Auswirkungen prüfen</button>'
          + '<button type="submit" data-worktime-save disabled>Speichern</button>'
          + '<output data-worktime-result></output></form><script src="/assets/js/admin-work-time.js"></script>'
      });
    }
    if (pathname === '/assets/js/admin-work-time.js') {
      return route.fulfill({ contentType: 'application/javascript', path: path.join(projectRoot, 'public', pathname) });
    }
    if (pathname === '/admin/work-time/preview') {
      return json({ ok: true, data: { preview_token: 'preview', historical: true, overlaps: [], rows: [] } });
    }
    if (pathname === '/admin/work-time/assignments') {
      await pendingSave;
      return json({ ok: true, location: '/admin/work-time?saved=1' });
    }
    return route.fulfill({ status: 204, body: '' });
  });

  await page.goto('/admin/work-time');
  const reason = page.getByLabel('Begründung');
  const preview = page.getByRole('button', { name: 'Auswirkungen prüfen' });
  const save = page.getByRole('button', { name: 'Speichern' });
  await reason.fill('Erste Begründung');
  await preview.click();
  await page.getByLabel('Bestätigen').check();
  await save.click();
  await expect(preview).toBeDisabled();
  await reason.fill('Neue Begründung');
  finishSave();

  await expect(page.locator('[data-worktime-result]')).toContainText('Die gesendete Zuordnung wurde gespeichert.');
  await expect(page).toHaveURL(/\/admin\/work-time$/);
  await expect(reason).toHaveValue('Neue Begründung');
  await expect(reason).toBeFocused();
  await expect(preview).toBeEnabled();
  await expect(save).toBeDisabled();
});
