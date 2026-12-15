// node tests/ui/publication-editorial.integration.cjs
// Изолированный HTTP-тест. База, сессии, файлы и порт создаются для одного запуска.
const { chromium, expect } = require('@playwright/test');
const { execFileSync, spawn } = require('node:child_process');
const { mkdtempSync, rmSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { once } = require('node:events');
const assert = require('node:assert/strict');

function localAddress(server) {
  return new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error('PHP не запустился')), 5000);
    server.once('error', reject);
    server.once('exit', () => reject(new Error('PHP завершил работу при запуске')));
    server.stderr.on('data', data => {
      const match = data.toString().match(/http:\/\/127\.0\.0\.1:\d+/);
      if (match) { clearTimeout(timeout); resolve(match[0]); }
    });
  });
}

async function checkForms(page, version, owner, changedEmail = false) {
  await page.goto('/pages/submit-publication.php');
  const consent = page.locator('#editorialConsent');
  const note = page.locator('#editorialCabinetNote');
  await page.selectOption('#publication_type', '1');
  if (owner) {
    await expect(consent).toBeVisible();
    await expect(consent).not.toBeChecked();
    await consent.check();
    assert.equal(await page.locator('#publicationForm').evaluate(f => new FormData(f).get('editorial_consent')), version);
  } else {
    await expect(consent).toHaveCount(0);
    await expect(note).toBeVisible();
  }
  await page.selectOption('#publication_type', '2');
  await expect(page.locator('#articleConsentBlock')).toBeHidden();
  assert.equal(await page.locator('#publicationForm').evaluate(f => new FormData(f).get('editorial_consent')), null);
  await page.selectOption('#publication_type', '1');
  if (owner) await expect(consent).not.toBeChecked();

  // Настоящие страницы и скрипты. Подменяем только операции сохранения и генерации.
  await page.route('**/ajax/save-generator-step.php', route => route.fulfill({ json: { success: true, session_token: 'fixture' } }));
  await page.route('**/ajax/generate-article.php', route => route.fulfill({ json: { success: true, title: 'Пример', sections: [] } }));
  await page.route('**/ajax/publish-generated-article.php', route => route.fulfill({ json: { success: true } }));
  await page.goto('/pages/article-generator.php');
  await page.click('#startGeneratorBtn');
  if (changedEmail) await page.fill('#gen_email', 'other@example.test');
  if (!owner) {
    await page.fill('#gen_email', 'u@example.test');
    await page.fill('#gen_author_name', 'Автор');
    await page.fill('#gen_organization', 'Школа');
  }
  await page.click('#step1Form button[type=submit]');
  await page.fill('#gen_topic', 'Урок');
  await page.fill('#gen_description', 'План урока');
  await page.click('#step2Form button[type=submit]');
  await page.click('#confirmArticleBtn');
  if (owner && !changedEmail) {
    await expect(consent).toBeVisible();
    await expect(consent).not.toBeChecked();
    await consent.check();
    await expect(page.locator('#publishBtn')).toBeDisabled();
    await page.click('[data-step="5"] .wizard-back-btn');
    await page.click('#confirmArticleBtn');
    await expect(consent).not.toBeChecked();
    await consent.check();
  } else {
    await expect(consent).toBeHidden();
    await expect(note).toBeVisible();
  }
  await page.check('#agreePublish');
  const submitted = page.waitForRequest('**/ajax/publish-generated-article.php');
  await page.click('#publishBtn');
  assert.equal(new URLSearchParams((await submitted).postData()).get('editorial_consent'), owner && !changedEmail ? version : '');
}

async function checkPreview(page) {
  await expect(page.locator('.edition-preview img')).toHaveCount(2);
  for (const width of [390, 1440]) {
    await page.setViewportSize({ width, height: 844 });
    await page.locator('figure').scrollIntoViewIfNeeded();
    await page.evaluate(() => Promise.all(Array.from(document.images, img => img.decode())));
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    const sizes = await page.locator('.edition-preview img').evaluateAll(imgs =>
      imgs.map(i => [i.naturalWidth, i.naturalHeight, i.clientWidth, i.clientHeight]));
    assert.deepEqual(sizes.map(([w,h]) => [w,h]), [[1200,675],[1200,800]]);
    for (const [w,h,cw,ch] of sizes) assert(cw > 0 && Math.abs(ch - cw*h/w) <= 1);
  }
}

(async () => {
  const cwd = mkdtempSync(join(tmpdir(), 'journal-ui-'));
  const fixture = action => JSON.parse(execFileSync('php', [join(__dirname, 'publication-editorial-fixture.php'), action], { cwd, encoding:'utf8' }));
  let server, browser;
  try {
    const { id, hash, version, sessions, cover, inline } = fixture('setup');
    server = spawn('php', ['-d', 'session.save_path=' + cwd, '-S', '127.0.0.1:0', '-t', 'web'], {
      cwd, env: { PATH: process.env.PATH }, stdio: ['ignore', 'ignore', 'pipe'],
    });
    const baseURL = await localAddress(server);
    browser = await chromium.launch();
    const errors = [];
    async function as(role) {
      const ctx = await browser.newContext({ baseURL, locale:'ru-RU', serviceWorkers:'block' });
      await ctx.route('**/*', route => new URL(route.request().url()).origin === baseURL ? route.continue() : route.abort());
      if (role) await ctx.addCookies([{ name:'PHPSESSID', value:sessions[role], url:baseURL }]);
      const page = await ctx.newPage();
      page.setDefaultTimeout(5000);
      page.on('pageerror', err => errors.push(err.message));
      return page;
    }
    const guest = await as(), owner = await as('owner'), other = await as('other'), admin = await as('admin');
    await checkForms(guest, version, false);
    await checkForms(owner, version, true);
    await checkForms(owner, version, true, true);
    console.log('OK: обе формы, гость, подтверждённый автор, смена почты');

    const dashboard = '/admin/publication-editorial/';
    const preview = '/pages/publication-editorial.php?id=' + id;
    const get = async (page, path) => page.request.get(path, { maxRedirects:0 });
    const post = async (page, path, form) => page.request.post(path, { form, maxRedirects:0 });
    assert.equal((await get(owner, dashboard)).status(), 302);
    assert.equal((await get(owner, preview)).status(), 404);
    await admin.goto(dashboard);
    await expect(admin.locator('body')).toContainText('91%');
    await expect(admin.locator('button[value=start]')).toHaveCount(0);
    assert.equal((await post(admin, dashboard, { action:'pause', csrf_token:'bad' })).status(), 403);
    await admin.locator('a[href="?id=' + id + '"]').click();
    await expect(admin.locator('body')).toContainText('Служебное заключение');
    await checkPreview(admin);
    await admin.locator('form:has(button[value=approve]) [name=confirm]').check();
    await admin.click('button[value=approve]');
    await expect(admin.locator('[role=status]')).toContainText('Пилот одобрен');
    await admin.goto(dashboard);
    await admin.click('button[value=start]');
    await expect(admin.locator('[role=status]')).toContainText('Очередь включена');
    assert.equal(fixture('state').status, 'waiting_consent');
    console.log('OK: пилот, админка, запуск очереди');

    for (const page of [guest,other]) assert.equal((await get(page, preview)).status(), 404);
    const response = await owner.goto(preview);
    assert.match(response.headers()['cache-control'], /no-store/);
    await expect(owner.locator('body')).not.toContainText('Служебное заключение');
    await owner.locator('summary').click();
    await expect(owner.locator('.edition-original')).toHaveText('Исходник');
    await checkPreview(owner);
    for (const role of ['cover','inline']) {
      const url = preview + '&image=' + role + '&v=' + hash;
      const image = await get(owner, url);
      assert.equal(image.headers()['content-type'], 'image/webp');
      assert.match(image.headers()['cache-control'], /no-store/);
      assert.equal((await get(guest, url)).status(), 404);
      assert.equal((await get(other, url)).status(), 404);
      assert.equal((await get(owner, url + 'x')).status(), 404);
    }
    for (const path of [cover,inline]) assert.equal((await get(guest, path)).status(), 404);
    const form = { csrf_token:await owner.locator('[name=csrf_token]').inputValue(), consent:version, package_hash:hash };
    await other.goto('/pages/submit-publication.php');
    const otherToken = await other.locator('[name=csrf_token]').inputValue();
    assert.equal((await post(other, preview, {...form, csrf_token:otherToken})).status(), 409);
    assert.equal((await post(owner, preview, {...form, csrf_token:'bad'})).status(), 403);
    assert.equal((await post(owner, preview, {...form, consent:''})).status(), 400);
    assert.equal((await post(owner, preview, {...form, package_hash:'a'.repeat(64)})).status(), 409);
    await owner.check('[name=consent]');
    await owner.click('button[type=submit]');
    await owner.waitForURL('**/kabinet/?tab=events');
    assert.equal((await post(owner, preview, form)).status(), 409);
    assert.equal((await get(owner, preview + '&image=inline&v=' + hash)).status(), 404);
    assert.deepEqual(fixture('state'), {status:'ready', content:'<p>Исходник</p>', consents:1});
    console.log('OK: изображения, права, CSRF, привязка согласия к версии, сохранность оригинала');

    assert.equal(fixture('apply').status, 'applied');
    for (const path of [cover,inline]) assert.equal((await get(guest, path)).status(), 200);
    await admin.goto(dashboard + '?id=' + id);
    await admin.getByText('Восстановить прежнюю версию', {exact:true}).click();
    await admin.locator('form:has(button[value=rollback]) [name=confirm]').check();
    await admin.click('button[value=rollback]');
    await expect(admin.locator('[role=status]')).toContainText('Восстановлена');
    assert.deepEqual(fixture('state'), {status:'rolled_back', content:'<p>Исходник</p>', consents:1});
    assert.deepEqual(errors, []);
    console.log('OK: выпуск и откат только во временной SQLite');
  } finally {
    if (browser) await browser.close();
    if (server && server.exitCode === null && server.kill()) await once(server, 'exit');
    rmSync(cwd, {force:true, recursive:true});
  }
})().catch(err => { console.error(err); process.exitCode = 1; });
