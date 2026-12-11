const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.SPP_PLAYWRIGHT_CORE || 'playwright-core');

const base = process.env.SPP_TEST_BASE_URL;
assert.match(base, /^http:\/\/(localhost|127\.0\.0\.1):\d+$/);
assert.equal(process.env.SPP_TEST_ALLOW_MUTATION, '1');
const manifest = JSON.parse(fs.readFileSync(process.env.SPP_TEST_ISOLATED_INSTANCE, 'utf8').replace(/^\uFEFF/, ''));
assert.equal(manifest.isolated_test, true);
assert.notEqual(manifest.server_uuid, manifest.source_server_uuid);
assert.notEqual(Number(manifest.port), 3306);

async function scrollPage(page, delta) {
  const before = await page.evaluate(() => scrollY);
  await page.mouse.wheel(0, delta);
  await page.waitForFunction(({ before, delta }) => delta > 0 ? scrollY > before : scrollY < before, { before, delta });
}

async function scrollToEdge(page, delta) {
  for (let step = 0; step < 30; step++) {
    const remaining = await page.evaluate(delta => {
      const root = document.scrollingElement;
      return delta > 0 ? root.scrollHeight - root.clientHeight - root.scrollTop : root.scrollTop;
    }, delta);
    if (remaining <= 1) return;
    await scrollPage(page, delta);
  }
  assert.fail('Wheel scrolling did not reach the page edge.');
}

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  try {
    const page = await browser.newPage({ viewport: { width: 1512, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const identity = await (await page.request.get(base + '/tests/browser_clone_identity.php')).json();
    assert.equal(identity.database, manifest.database);
    assert.equal(identity.server_uuid, manifest.server_uuid);
    assert.equal(identity.port, Number(manifest.port));
    await page.addInitScript(() => {
      const Observer = ResizeObserver;
      window.observedStudentHistories = 0;
      window.ResizeObserver = class extends Observer {
        observe(element, options) {
          if (element.matches('.student-class-history-panel')) window.observedStudentHistories++;
          return super.observe(element, options);
        }
      };
    });
    await page.goto(base + '/login.php');
    await page.locator('#username').fill('superadmin');
    await page.locator('#password').fill(fs.readFileSync(process.env.SPP_TEST_ADMIN_PASSWORD_FILE, 'utf8').trim());
    await Promise.all([page.waitForNavigation(), page.locator('#btn-login').click()]);

    const list = base + '/siswa/daftar.php?per_page=50';
    await page.goto(list);
    const unit = page.locator('#sidebar-unit-select');
    if (await unit.inputValue() !== '1') {
      await Promise.all([page.waitForNavigation(), unit.selectOption('1')]);
      await page.goto(list);
    }
    assert.equal(await page.locator('tr[data-student-id]').count(), 50);
    assert.equal(await page.evaluate(() => getComputedStyle(document.documentElement).scrollBehavior), 'auto');
    assert.equal(await page.evaluate(() => window.observedStudentHistories), 0);

    await page.mouse.move(1200, 430);
    await scrollToEdge(page, 500);
    await scrollToEdge(page, -500);

    await page.locator('.student-filter-bar [data-control="status"] .spp-select-trigger').click();
    const statusPanel = page.locator('.spp-multi-panel[data-spp-floating-open]');
    await statusPanel.hover();
    assert.equal(await statusPanel.evaluate(panel => panel.scrollHeight - panel.clientHeight), 0);
    await scrollPage(page, 300);
    await page.keyboard.press('Escape');

    await page.locator('[data-class-picker-button]').click();
    const classPanel = page.locator('[data-class-picker-panel][data-spp-floating-open]');
    await classPanel.evaluate(panel => { panel.scrollTop = 0; });
    await classPanel.hover();
    const pageBefore = await page.evaluate(() => scrollY);
    await page.mouse.wheel(0, 240);
    await page.waitForFunction(() => document.querySelector('[data-class-picker-panel]').scrollTop > 0);
    assert.equal(await page.evaluate(() => scrollY), pageBefore);
    await classPanel.evaluate(panel => { panel.scrollTop = panel.scrollHeight; });
    // Start a new wheel gesture at the bottom of the menu.
    await page.waitForTimeout(300);
    await scrollPage(page, 360);
    await page.keyboard.press('Escape');

    const histories = page.locator('.student-class-history-toggle');
    await histories.nth(0).click();
    await histories.nth(1).click();
    assert.equal(await histories.nth(0).getAttribute('aria-expanded'), 'false');
    assert.equal(await histories.nth(1).getAttribute('aria-expanded'), 'true');
    assert.equal(await page.evaluate(() => window.observedStudentHistories), 0);

    const openHistory = page.locator('.student-class-history-row:not([hidden])');
    await page.setViewportSize({ width: 390, height: 820 });
    await page.waitForFunction(() => document.querySelector('.student-class-history-row:not([hidden])')?.style.height.endsWith('px'));
    assert.equal(await page.evaluate(() => window.observedStudentHistories), 1);
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.waitForFunction(() => document.querySelector('.student-class-history-row:not([hidden])')?.style.height === '');
    assert.equal(await openHistory.count(), 1);

    const editUrl = await page.locator('tr[data-student-id]').first().getAttribute('data-edit-url');
    await page.evaluate(() => localStorage.setItem('spp_theme', 'dark'));
    await page.goto(new URL(editUrl, page.url()).href);
    assert.equal(await page.locator('html').getAttribute('data-theme'), 'dark');
    assert.equal(await page.locator('#form-master-siswa [name="aksi"]').inputValue(), 'update');
    await page.mouse.move(1080, 360);
    await scrollToEdge(page, 380);
    await scrollToEdge(page, -380);
    assert.deepEqual(errors, []);
    console.log('PASS desktop wheel scrolling through the student list, dropdowns and edit form.');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
