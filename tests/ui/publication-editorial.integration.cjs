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

async function checkForms(page, owner) {
  await page.goto('/pages/submit-publication.php');
  const notice = page.locator('.publication-editorial-notice');
  await page.selectOption('#publication_type', '1');
  await expect(notice).toBeVisible();
  await expect(notice).toContainText('ИИ');
  await expect(notice).toContainText('автоматически');
  await expect(page.locator('#agreement')).toHaveJSProperty('required', true);
  await expect(page.locator('#agreement')).not.toBeChecked();
  await expect(page.locator('[name=editorial_consent]')).toHaveCount(0);
  const terms = await notice.getAttribute('data-version');
  assert(terms && terms !== 'on');
  await expect(page.locator('#agreement')).toHaveValue(terms);
  await page.check('#agreement');
  await page.selectOption('#publication_type', '2');
  await expect(notice).toBeHidden();
  await expect(page.locator('#agreement')).toHaveValue('on');
  await expect(page.locator('#agreement')).not.toBeChecked();
  await page.check('#agreement');
  await page.selectOption('#publication_type', '1');
  await expect(notice).toBeVisible();
  await expect(page.locator('#agreement')).not.toBeChecked();
  await expect(page.locator('#agreement')).toHaveValue(terms);
  const uploadNotice = await notice.innerText();

  // Настоящие страницы и скрипты. Подменяем только операции сохранения и генерации.
  await page.route('**/ajax/save-generator-step.php', route => route.fulfill({ json: { success: true, session_token: 'fixture' } }));
  await page.route('**/ajax/generate-article.php', route => route.fulfill({ json: { success: true, title: 'Пример', sections: [] } }));
  await page.route('**/ajax/publish-generated-article.php', route => route.fulfill({ json: { success: true } }));
  await page.goto('/pages/article-generator.php');
  await page.click('#startGeneratorBtn');
  await page.fill('#gen_topic', 'Урок');
  await page.fill('#gen_description', 'План урока');
  await page.click('#step1Form button[type=submit]');
  if (!owner) {
    await page.fill('#gen_email', 'u@example.test');
    await page.fill('#gen_author_name', 'Автор');
    await page.fill('#gen_organization', 'Школа');
  }
  await page.click('#step2Form button[type=submit]');
  await page.click('#confirmArticleBtn');
  await expect(notice).toBeVisible();
  await expect(notice).toHaveText(uploadNotice);
  await expect(page.locator('[name=editorial_consent]')).toHaveCount(0);
  await expect(page.locator('#publishBtn')).toBeDisabled();
  await page.check('#agreePublish');
  await expect(page.locator('#publishBtn')).toBeEnabled();
  await page.click('[data-step="5"] .wizard-back-btn');
  await page.click('#confirmArticleBtn');
  await expect(page.locator('#agreePublish')).not.toBeChecked();
  await expect(page.locator('#publishBtn')).toBeDisabled();
  await page.check('#agreePublish');
  const submitted = page.waitForRequest('**/ajax/publish-generated-article.php');
  await page.click('#publishBtn');
  const data = new URLSearchParams((await submitted).postData());
  assert.equal(data.get('editorial_consent'), null);
  assert.equal(data.get('agreement'), terms);
}

async function checkGeneratorRetry(page) {
  const author = { author_name: 'Тестовый Автор', email: 'u@example.test', organization: 'Школа', topic: 'Урок' };
  const draft = { success: true, fields: author, revision: 'v1', generation_count: 1, title: 'План урока',
    sections: [{ id: 'section-1', heading: 'Задание', html: '<p>Работа в парах</p>' }] };
  let saves = 0, refreshes = 0, generations = 0, publications = 0;
  let savedData = draft;
  await page.setViewportSize({ width: 375, height: 812 });
  await page.route('**/ajax/save-generator-step.php*', route => {
    if (route.request().method() === 'GET') {
      refreshes++;
      return route.fulfill({ json: { csrf_token: 'fresh' } });
    }
    const form = new URLSearchParams(route.request().postData());
    if (form.get('step') === 'restore') {
      assert.equal(form.get('session_token'), 'fixture');
      return route.fulfill({ json: savedData });
    }
    saves++;
    if (saves === 1) return route.fulfill({ status: 403, json: { success: false, code: 'csrf' } });
    assert.equal(form.get('csrf_token'), 'fresh');
    assert.equal(form.get('topic'), author.topic);
    return route.fulfill({ json: { success: true, session_token: 'fixture' } });
  });
  await page.route('**/ajax/generate-article.php', route => {
    const form = new URLSearchParams(route.request().postData());
    assert.equal(form.get('generation_count'), String(generations++));
    if (generations === 1) return route.abort();
    return route.fulfill({ status: 503, json: { success: false, message: 'Повторите позже' } });
  });
  await page.route('**/ajax/edit-article-section.php', route => {
    assert.equal(new URLSearchParams(route.request().postData()).get('revision'), 'v1');
    savedData = { ...draft, revision: 'v2', sections: [{ ...draft.sections[0], html: '<p>Диалог по ролям</p>' }] };
    return route.abort();
  });
  await page.route('**/ajax/publish-generated-article.php', route => {
    assert.equal(new URLSearchParams(route.request().postData()).get('revision'), 'v2');
    publications++;
    savedData = { success: true, publication_id: 1, publication_url: '/test/', certificate_url: '/test-certificate/' };
    return route.abort();
  });
  await page.goto('/pages/article-generator.php');
  await page.click('#startGeneratorBtn');
  await page.fill('#gen_topic', author.topic);
  await page.click('#step1Form button[type=submit]');
  for (const [field, value] of Object.entries(author)) {
    if (field !== 'topic') await page.fill('#gen_' + field, value);
  }
  await page.evaluate(() => {
    const form = document.getElementById('step2Form');
    form.requestSubmit();
    form.requestSubmit();
  });
  await expect(page.locator('.section-content')).toContainText('Работа в парах');
  assert.equal(saves, 2);
  assert.equal(refreshes, 1);
  assert.equal(generations, 1);
  await page.reload();
  await page.click('#resumeGeneratorBtn');
  await expect(page.locator('.section-content')).toContainText('Работа в парах');
  page.once('dialog', dialog => dialog.accept());
  await page.click('#regenerateBtn');
  await expect(page.locator('#generatorMessage')).toContainText('Повторите позже');
  await expect(page.locator('.section-content')).toContainText('Работа в парах');
  await page.click('.btn-edit-section');
  await page.fill('.edit-instructions', 'Добавить пример');
  await page.click('.apply-edit-btn');
  await expect(page.locator('.section-content')).toContainText('Диалог по ролям');
  assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await page.click('#confirmArticleBtn');
  await expect(page.locator('#confirmAuthor')).toContainText(author.author_name);
  await page.check('#agreePublish');
  await page.click('#publishBtn');
  await expect(page.locator('#getCertificateLink')).toHaveAttribute('href', '/test-certificate/');
  assert.equal(publications, 1);
  assert.equal(generations, 2);
  await page.context().close();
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
    const { id, hash, sessions, cover, inline } = fixture('setup');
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
    await checkForms(guest, false);
    await checkForms(owner, true);
    await checkGeneratorRetry(await as());
    console.log('OK: мобильный генератор, двойное нажатие, обновление CSRF, восстановление после потери ответа');
    console.log('OK: уведомление в обеих формах, тип материала, общее согласие с условиями');

    const dashboard = '/admin/publication-editorial/';
    const preview = dashboard + '?id=' + id;
    const formerPreview = '/pages/publication-editorial.php?id=' + id;
    const get = async (page, path) => page.request.get(path, { maxRedirects:0 });
    const post = async (page, path, form) => page.request.post(path, { form, maxRedirects:0 });
    for (const page of [guest, owner, other]) {
      for (const path of [dashboard, preview]) {
        const response = await get(page, path);
        assert.equal(response.status(), 302);
        assert.equal(response.headers().location, '/admin/login.php');
      }
    }
    await admin.goto(dashboard);
    await expect(admin.locator('body')).toContainText('91%');
    await expect(admin.locator('th')).toHaveCount(3);
    await expect(admin.locator('body')).not.toContainText('согласия автора');
    await expect(admin.locator('button[value=start]')).toHaveCount(0);
    assert.equal((await post(admin, dashboard, { action:'pause', csrf_token:'bad' })).status(), 403);
    const [response] = await Promise.all([
      admin.waitForResponse(baseURL + preview),
      admin.locator('a[href="?id=' + id + '"]').click(),
    ]);
    assert.match(response.headers()['cache-control'], /no-store/);
    await expect(admin.locator('body')).toContainText('Служебное заключение');
    await admin.getByText('Сравнить с исходным текстом', {exact:true}).click();
    await expect(admin.locator('.edition-original').first()).toHaveText('Исходник');
    await checkPreview(admin);
    const form = {
      action:'approve', confirm:'publish', package_hash:hash,
      csrf_token:await admin.locator('form:has(button[value=approve]) [name=csrf_token]').inputValue(),
    };
    assert.equal((await post(admin, preview, {...form, csrf_token:'bad'})).status(), 403);
    assert.equal((await post(admin, preview, {...form, confirm:''})).status(), 400);
    assert.equal((await post(admin, preview, {...form, confirm:'yes'})).status(), 400);
    assert.equal((await post(admin, preview, {...form, package_hash:'a'.repeat(64)})).status(), 303);
    for (const page of [guest, owner, other]) assert.equal((await post(page, preview, form)).status(), 302);
    assert.equal(fixture('state').status, 'review');
    await admin.reload();
    await expect(admin.locator('[role=alert]')).toContainText('Не удалось выполнить действие');
    await admin.locator('form:has(button[value=approve]) [name=confirm]').check();
    await admin.click('button[value=approve]');
    await expect(admin.locator('[role=status]')).toContainText('Пилот одобрен');
    await admin.goto(dashboard);
    await admin.click('button[value=start]');
    await expect(admin.locator('[role=status]')).toContainText('Очередь включена');
    assert.deepEqual(fixture('state'), {status:'ready', content:'<p>Исходник</p>'});
    console.log('OK: пилот, админка, запуск очереди, версия, CSRF, сохранность оригинала');

    for (const page of [guest, owner, other, admin]) {
      const closed = await get(page, formerPreview);
      assert.equal(closed.status(), 404);
      assert.match(closed.headers()['cache-control'], /no-store/);
      assert.equal((await post(page, formerPreview, form)).status(), 404);
    }
    for (const role of ['cover','inline']) {
      const params = '&image=' + role + '&v=' + hash;
      const image = await get(admin, preview + params);
      assert.equal(image.headers()['content-type'], 'image/webp');
      assert.match(image.headers()['cache-control'], /no-store/);
      assert.equal((await get(admin, preview + params + 'x')).status(), 404);
      for (const page of [guest, owner, other]) {
        assert.equal((await get(page, formerPreview + params)).status(), 404);
        assert.equal((await get(page, preview + params)).status(), 302);
      }
    }
    for (const path of [cover,inline]) assert.equal((await get(guest, path)).status(), 404);
    console.log('OK: до выпуска текст и изображения видит только администратор');

    assert.equal(fixture('apply').status, 'applied');
    for (const path of [cover,inline]) assert.equal((await get(guest, path)).status(), 200);
    await admin.goto(preview);
    await admin.getByText('Восстановить прежнюю версию', {exact:true}).click();
    await admin.locator('form:has(button[value=rollback]) [name=confirm]').check();
    await admin.click('button[value=rollback]');
    await expect(admin.locator('[role=status]')).toContainText('Восстановлена');
    assert.deepEqual(fixture('state'), {status:'rolled_back', content:'<p>Исходник</p>'});
    assert.deepEqual(errors, []);
    console.log('OK: выпуск и откат только во временной SQLite');
  } finally {
    if (browser) await browser.close();
    if (server && server.exitCode === null && server.kill()) await once(server, 'exit');
    rmSync(cwd, {force:true, recursive:true});
  }
})().catch(err => { console.error(err); process.exitCode = 1; });
