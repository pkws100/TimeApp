const { test, expect } = require('@playwright/test');
const { mkdir } = require('node:fs/promises');
const { join } = require('node:path');

const root = '/admin/accounting/payroll';
const month = process.env.UI_TEST_PAYROLL_MONTH;
const detail = (userId) => root + '/users/' + userId + '?month=' + month;

async function reviewScreenshot(page, locator, fileName, viewport) {
  const directory = process.env.UI_PAYROLL_REVIEW_DIR;
  if (!directory) return;
  await mkdir(directory, { recursive: true, mode: 0o700 });
  const previous = page.viewportSize();
  await page.setViewportSize(viewport);
  try {
    await locator.screenshot({ path: join(directory, fileName), animations: 'disabled' });
  } finally {
    if (previous) await page.setViewportSize(previous);
  }
}

async function login(page) {
  await page.goto('/admin/login');
  await page.getByLabel('E-Mail').fill(process.env.UI_TEST_ADMIN_EMAIL);
  await page.getByLabel('Passwort').fill(process.env.UI_TEST_ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Anmelden', exact: true }).click();
  await expect(page).toHaveURL(/\/admin$/);
}

function formStep(page) {
  return page.getByRole('region', { name: /Stunden behandeln/ });
}

async function prepare(page, decision, hours) {
  const form = formStep(page);
  await form.getByRole('radio', { name: decision, exact: true }).check();
  await form.getByRole('spinbutton', { name: 'Stunden', exact: true }).fill(String(hours));
  await form.getByRole('textbox', { name: 'Begründung', exact: true }).fill('Synthetische Prüfung der Lohnstelle');
  await form.getByRole('button', { name: 'Ausgleich prüfen', exact: true }).click();
  const preview = page.getByRole('region', { name: /Prüfen und übernehmen/ });
  await preview.getByRole('checkbox', { name: /Zulässigkeit und genehmigte Stunden/ }).check();
  if (decision === 'Minusstunden in der Lohnabrechnung abziehen') {
    await reviewScreenshot(page, preview, 'teilabzug-vorschau.png', { width: 1440, height: 900 });
  }
  await preview.getByRole('button', { name: 'Für Lohnabrechnung vorbereiten', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Für die Lohnabrechnung vorbereitet.' })).toBeVisible();
}

async function confirmPayroll(page, reference) {
  const actions = page.getByRole('region', { name: 'Abrechnung übernehmen oder korrigieren' });
  const confirmation = actions.locator('details').filter({ has: page.getByText('Externe Lohnabrechnung bestätigen', { exact: true }) });
  await confirmation.getByLabel('Externe Referenz oder Belegnummer').fill(reference);
  await confirmation.getByRole('textbox', { name: 'Begründung', exact: true }).fill('Externe Abrechnung anhand Testbeleg abgeglichen');
  await confirmation.getByRole('button', { name: 'Vorgang prüfen', exact: true }).click();
  const preview = page.getByRole('region', { name: /Prüfen und übernehmen/ });
  await preview.getByRole('checkbox', { name: /gesetzlichen Voraussetzungen geprüft/ }).check();
  // Two synchronously dispatched actions simulate a fast double click without racing navigation.
  await preview.getByRole('button', { name: 'Lohnausgleich bestätigen', exact: true }).evaluate((button) => {
    button.click();
    button.click();
  });
  await expect(page.getByRole('status').filter({ hasText: 'Ausgleich bestätigt.' })).toBeVisible();
}

async function manualPreview(page, direction, hours, minutes, reason) {
  const editor = page.locator('#zeitkonto-korrigieren');
  if (!(await editor.evaluate((element) => element.open))) {
    await editor.getByText('Zeitkonto korrigieren', { exact: true }).click();
  }
  await editor.getByRole('radio', { name: direction, exact: true }).check();
  await editor.getByRole('spinbutton', { name: 'Stunden', exact: true }).fill(String(hours));
  await editor.getByRole('spinbutton', { name: 'Minuten', exact: true }).fill(String(minutes));
  await editor.getByRole('textbox', { name: 'Begründung', exact: true }).fill(reason);
  await editor.getByRole('button', { name: 'Korrektur prüfen', exact: true }).click();
  const preview = page.getByRole('region', { name: /Prüfen und übernehmen/ });
  await preview.getByRole('checkbox', { name: 'Ich bestätige die angezeigte Korrekturbuchung.' }).check();
  return preview.getByRole('button', { name: 'Zeitkontokorrektur buchen', exact: true });
}

test.describe('real payroll preparation', () => {
  test.describe.configure({ timeout: 90000, retries: 0 });
  test.skip(process.env.REAL_ACCOUNT_UI !== '1' || process.env.UI_ISOLATED_ACCOUNT_RUNNER !== '1', 'requires the isolated MariaDB UI runner');

  test('deducts and pays parts of two employees’ monthly balances after external confirmation', async ({ page }) => {
    await login(page);
    const employeeId = process.env.UI_TEST_PAYROLL_DEDUCTION_ID;
    const withoutCsrf = await page.request.post(root + '/users/' + employeeId + '/transition?month=' + month, {
      form: { intent: 'draft', decision: 'carry', request_id: 'test-missing-csrf' },
    });
    expect(withoutCsrf.status()).toBe(419);
    await page.goto('/admin/accounting?period=' + month);
    await page.getByRole('link', { name: 'Lohnvorbereitung', exact: true }).first().click();
    await expect(page.getByLabel('Monat', { exact: true })).toHaveValue(month);
    await page.getByLabel('Name oder Personalnummer').fill('UI-PAYROLL');
    await page.getByRole('button', { name: 'Monat anzeigen', exact: true }).click();
    const employee = page.getByRole('article', { name: 'UI Lohnabzug', exact: true });
    await expect(employee).toContainText('−18:00 h');
    await reviewScreenshot(page, page.locator('[data-payroll-page]'), 'monatsuebersicht.png', { width: 1440, height: 900 });
    await employee.getByRole('link', { name: /Abrechnung prüfen/ }).click();
    await expect(page).toHaveURL(detail(process.env.UI_TEST_PAYROLL_DEDUCTION_ID));

    await prepare(page, 'Minusstunden in der Lohnabrechnung abziehen', 10);
    await confirmPayroll(page, 'TEST-Lohnabzug-0310');
    await expect(page.locator('#payroll-times')).toContainText('−8:00 h');
    await page.getByRole('link', { name: 'Zurück zur Monatsübersicht', exact: true }).click();
    await expect(page.getByLabel('Monat', { exact: true })).toHaveValue(month);
    const payout = page.getByRole('article', { name: 'UI Lohnzahlung', exact: true });
    await expect(payout).toContainText('+12:00 h');
    await payout.getByRole('link', { name: /Abrechnung prüfen/ }).click();

    await prepare(page, 'Genehmigte Stunden auszahlen', 7);
    await confirmPayroll(page, 'TEST-Auszahlung-0307');
    await expect(page.locator('#payroll-times')).toContainText('+5:00 h');
    await page.getByRole('link', { name: 'Nachweis ansehen', exact: true }).last().click();
    await expect(page.getByRole('heading', { name: 'Gespeicherter Lohnnachweis', exact: true })).toBeVisible();
    await expect(page.locator('#lohnnachweis')).toContainText('TEST-Auszahlung-0307');
    const revisionId = new URL(page.url()).searchParams.get('revision_id');
    expect(revisionId).toBeTruthy();
    const wrongEmployee = await page.request.get(detail(employeeId) + '&revision_id=' + revisionId);
    expect(wrongEmployee.status()).toBe(404);
    expect(await wrongEmployee.text()).not.toContain('TEST-Auszahlung-0307');

    const finalization = page.getByRole('region', { name: 'Abrechnung übernehmen oder korrigieren' })
      .locator('details').filter({ has: page.getByText('Lohnnachweis festschreiben', { exact: true }) });
    await finalization.locator('summary').click();
    await finalization.getByRole('button', { name: 'Vorgang prüfen', exact: true }).click();
    const preview = page.getByRole('region', { name: /Prüfen und übernehmen/ });
    await preview.getByRole('checkbox', { name: /bestätige die Festschreibung/ }).check();
    await preview.getByRole('button', { name: 'Lohnnachweis festschreiben', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Lohnnachweis festgeschrieben.' })).toBeVisible();
    const evidence = page.locator('#lohnnachweis');
    await expect(evidence).toContainText('TEST-Auszahlung-0307');
    const pdf = await page.request.get(await evidence.getByRole('link', { name: 'PDF', exact: true }).getAttribute('href'));
    expect(pdf.headers()['content-type']).toBe('application/pdf');
    expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-');
    const csvLink = await evidence.getByRole('link', { name: 'Lohnposition (CSV)', exact: true }).getAttribute('href');
    const csv = await page.request.get(csvLink);
    expect(csv.ok()).toBe(true);
    const csvBody = await csv.text();
    expect(csvBody).toContain('7,000000');
    expect(await (await page.request.get(csvLink)).text()).toBe(csvBody);
  });

  test('retains a draft through booking correction, rejects stale input and books corrections without signed fields', async ({ page, context }) => {
    const url = detail(process.env.UI_TEST_PAYROLL_BLOCKER_ID);
    await login(page);
    await page.goto(url);
    await expect(page.getByRole('region', { name: 'Klärungsbedarf' })).toContainText('03.03.2025');
    const draftReason = 'Zur Prüfung vorgemerkt';
    const requestId = formStep(page).locator('input[name="request_id"]');
    const savedRequestId = await requestId.inputValue();
    await formStep(page).getByRole('textbox', { name: 'Begründung', exact: true }).fill(draftReason);
    await formStep(page).getByRole('button', { name: 'Als Entwurf speichern', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Entwurf gespeichert.' })).toBeVisible();
    await expect(requestId).not.toHaveValue(savedRequestId);
    await page.getByRole('link', { name: 'Offene Buchung prüfen', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/bookings\?/);
    const modal = page.locator('[data-booking-modal]:not([hidden])');
    await expect(modal).toBeVisible();
    await modal.getByLabel('Ende', { exact: true }).fill('16:30');
    await modal.locator('[data-booking-reason]').fill('Ende anhand Tagesnachweis ergänzt');
    await modal.getByRole('button', { name: /Speichern/ }).click();
    await expect(modal).toBeHidden();
    await page.getByRole('link', { name: /Zurück zur Lohnvorbereitung/ }).click();
    await expect(page).toHaveURL(url);
    await expect(formStep(page).getByRole('textbox', { name: 'Begründung', exact: true })).toHaveValue(draftReason);
    await expect(page.getByRole('link', { name: 'Offene Buchung prüfen', exact: true })).toHaveCount(0);

    await formStep(page).getByRole('button', { name: 'Ausgleich prüfen', exact: true }).click();
    await page.getByRole('button', { name: 'Entscheidung vorbereiten', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Entscheidung vorbereitet.' })).toBeVisible();
    const carry = page.locator('details').filter({ has: page.getByText('Stundenbehandlung bestätigen', { exact: true }) });
    await expect(carry.getByLabel('Externe Referenz oder Belegnummer')).toHaveCount(0);
    await carry.getByRole('button', { name: 'Vorgang prüfen', exact: true }).click();
    await page.getByRole('checkbox', { name: /bestätige diese Behandlung der Stunden/ }).check();
    await page.getByRole('button', { name: 'Ausgleich bestätigen', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Ausgleich bestätigt.' })).toBeVisible();

    const book = await manualPreview(page, 'Stunden hinzufügen', 1, 15, 'Ursprüngliche Korrektur');
    const other = await context.newPage();
    try {
      await other.goto(url);
      await (await manualPreview(other, 'Stunden hinzufügen', 0, 15, 'Geänderter Kontostand im zweiten Tab')).click();
      await expect(other.getByRole('status').filter({ hasText: 'Zeitkontokorrektur gebucht.' })).toBeVisible();
    } finally {
      await other.close();
    }
    await book.click();
    await expect(page.getByRole('alert')).toContainText(/Vorschau|Stand|erneut/);
    await expect(page.locator('#zeitkonto-korrigieren').getByRole('textbox', { name: 'Begründung', exact: true })).toHaveValue('Ursprüngliche Korrektur');
    await (await manualPreview(page, 'Stunden abziehen', 0, 15, 'Ausgleich der Testkorrektur')).click();
    await expect(page.getByRole('status').filter({ hasText: 'Zeitkontokorrektur gebucht.' })).toBeVisible();

    await page.getByRole('button', { name: 'Dunkel', exact: true }).press('Enter');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await reviewScreenshot(page, page.locator('#payroll-times'), 'mitarbeiterzeiten-mobil-dunkel.png', { width: 390, height: 844 });
    for (const width of [390, 768]) {
      await page.setViewportSize({ width, height: 844 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    }
    await page.getByRole('button', { name: 'Hell', exact: true }).press('Enter');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

    const correction = page.getByRole('region', { name: 'Abrechnung übernehmen oder korrigieren' })
      .locator('details').filter({ has: page.getByText('Stundenbehandlung berichtigen', { exact: true }) });
    await correction.locator('summary').click();
    await correction.getByRole('textbox', { name: 'Begründung', exact: true }).fill('Übertrag im Test erneut geprüft');
    await correction.getByRole('button', { name: 'Vorgang prüfen', exact: true }).click();
    const preview = page.getByRole('region', { name: /Prüfen und übernehmen/ });
    await preview.getByRole('checkbox', { name: /Berichtigung der dokumentierten Stundenbehandlung/ }).check();
    await preview.getByRole('button', { name: 'Stundenbehandlung berichtigen', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Ausgleich berichtigt.' })).toBeVisible();
    await expect(page.locator('#lohnnachweis').getByRole('link', { name: 'Lohnposition (CSV)', exact: true })).toHaveCount(0);

    const currentMonth = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Berlin' }).slice(0, 7);
    await page.goto(root + '?month=' + currentMonth);
    await expect(page.getByText(/Dieser Monat ist noch offen/)).toBeVisible();
  });
});
