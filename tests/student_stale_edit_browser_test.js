const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.SPP_PLAYWRIGHT_CORE || 'playwright-core');

const base = process.env.SPP_TEST_BASE_URL;
assert.match(base, /^http:\/\/(localhost|127\.0\.0\.1):\d+$/);
assert.equal(process.env.SPP_TEST_ALLOW_MUTATION, '1');
const manifestPath = process.env.SPP_TEST_ISOLATED_INSTANCE;
const manifest = manifestPath ? JSON.parse(fs.readFileSync(manifestPath, 'utf8').replace(/^\uFEFF/, '')) : null;
if (manifest) {
  assert.equal(manifest.isolated_test, true);
  assert.notEqual(manifest.server_uuid, manifest.source_server_uuid);
  assert.notEqual(Number(manifest.port), 3306);
} else {
  assert.match(process.env.SPP_DB_NAME, /^db_spp_audit_[a-z0-9_]+$/);
}

async function submit(page) {
  await Promise.all([page.waitForNavigation(), page.locator('#student-submit-form').click()]);
  return (await page.locator('#flash-msg').textContent()).trim();
}

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 960 } });
    const page = await context.newPage();
    const identity = await (await page.request.get(base + '/tests/browser_clone_identity.php')).json();
    assert.equal(identity.database, process.env.SPP_DB_NAME);
    if (manifest) {
      assert.equal(identity.server_uuid, manifest.server_uuid);
      assert.equal(identity.port, Number(manifest.port));
    }
    await page.goto(base + '/login.php');
    await page.locator('#username').fill('superadmin');
    await page.locator('#password').fill(fs.readFileSync(process.env.SPP_TEST_ADMIN_PASSWORD_FILE, 'utf8').trim());
    await Promise.all([page.waitForNavigation(), page.locator('#btn-login').click()]);
    await page.goto(base + '/siswa/daftar.php');
    const unit = page.locator('#sidebar-unit-select');
    if (await unit.inputValue() !== '1') {
      await Promise.all([page.waitForNavigation(), unit.selectOption('1')]);
    }
    const nis = String(9700000000 + Math.floor(Math.random() * 99999999));
    await page.locator('#nis-baru').fill(nis);
    await page.locator('#nama-baru').fill('QA Versi Edit Siswa');
    await page.locator('[data-class-picker-button]').click();
    await page.locator('[data-class-picker-option][data-label="2A"]').click();
    await page.locator('#student-komite-start').selectOption('10');
    await page.locator('#student-pomg').fill('15000.50');
    await page.locator('#nama-baru').focus();
    assert.match(await page.locator('#student-pomg').inputValue(), /^15\.000,50?$/);
    assert.match(await submit(page), /berhasil ditambahkan/);
    await page.goto(base + '/siswa/daftar.php?q=' + nis);
    const editPath = await page.locator('tr[data-student-id]').getAttribute('data-edit-url');
    const editUrl = new URL(editPath, page.url()).href;
    await page.goto(editUrl);
    assert.equal(await page.locator('#student-pomg').inputValue(), '15.000,50');

    const other = await context.newPage();
    await other.goto(editUrl);
    await page.locator('#student-pomg').fill('16250.75');
    assert.match(await submit(page), /berhasil diperbarui/);
    await other.locator('#nama-baru').fill('QA Formulir Lama');
    assert.match(await submit(other), /Data siswa sudah berubah/);
    assert.equal(await other.locator('#student-pomg').inputValue(), '16.250,75');
    assert.equal(await other.locator('#nama-baru').inputValue(), 'QA Versi Edit Siswa');

    await other.goto(editUrl);
    await other.locator('#nama-baru').fill('QA Edit Setelah Muat Ulang');
    assert.match(await submit(other), /berhasil diperbarui/);
    await other.goto(editUrl);
    assert.equal(await other.locator('#student-pomg').inputValue(), '16.250,75');
    assert.equal(await other.locator('#nama-baru').inputValue(), 'QA Edit Setelah Muat Ulang');
    console.log('PASS decimal entry and stale edit prevention in two desktop tabs.');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
