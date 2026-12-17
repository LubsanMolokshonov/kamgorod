const { test, expect } = require('@playwright/test');

const root = '/fgos/shkola/';
const math = root + 'ooo/fop/matematika/';

test.beforeEach(async ({ page, baseURL }) => {
  const local = new URL(baseURL);
  test.skip(!['localhost', '127.0.0.1'].includes(local.hostname), 'Только изолированный стенд');
  await page.route('**/*', route => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.origin !== local.origin) return route.abort();
    if (url.pathname === '/ajax/fgos-ask.php' && req.postData()?.includes('mode=search')) return route.continue();
    if (/^\/(ajax|api)\//.test(url.pathname)) return route.abort();
    return route.continue();
  });
});

test('От класса к программе и материалам углублённого уровня', async ({ page, baseURL }) => {
  await page.goto('/fgos/');
  await page.locator('.school-entry').click();
  const picker = page.locator('.school-picker');
  await expect(picker.locator('[name=level]')).toBeHidden();
  await picker.getByLabel('1 класс', { exact:true }).check();
  await expect(picker.locator('[value="literaturnoe-chtenie"]')).toHaveCount(1);
  await expect(picker.locator('[value="istoriya"]')).toHaveCount(0);
  await picker.getByLabel('7 класс', { exact:true }).check();
  await picker.locator('[name=subject]').selectOption('fizika');
  await expect(picker.locator('.school-availability a')).toBeHidden();
  await picker.getByLabel('Только с комплектом Word').check();
  await expect(picker.locator('[name=subject] option')).toHaveCount(4);
  await picker.locator('[name=subject]').selectOption('matematika');
  await picker.locator('[name=level]').selectOption('advanced');
  await expect(picker.locator('.school-availability a')).toHaveAttribute('href',math+'?grade=7&level=advanced#lesson');
  await expect(page.locator('#fg-context')).toContainText('7 класс · Математика · Углублённый');
  await picker.locator('button').click();
  await expect(page).toHaveURL(new URL(math + '?grade=7&level=advanced',baseURL).href);
  await expect(page.locator('link[rel=canonical]')).toHaveAttribute('href',new URL(math,baseURL).href);
  await expect(page.locator('#result')).toContainText('7 класс');
  await expect(page.locator('#result')).toContainText('Геометрия');
  await page.locator('.fg-banner a[href="#lesson"]').click();
  await expect(page.locator('#lesson')).toContainText('Алгоритм Евклида');
  await expect(page.locator('#lesson .school-answer')).toHaveCount(6);
  await page.locator('.school-answer summary').first().click();
  await expect(page.locator('.school-answer p').first()).toBeVisible();
  await expect(page.locator('#files a[download]')).toHaveCount(4);
  for (const suffix of ['plan.docx','list.docx','proverka.docx','komplekt.zip']) {
    const [download] = await Promise.all([
      page.waitForEvent('download'), page.locator('#files [data-file="' + suffix + '"]').click(),
    ]);
    expect(download.suggestedFilename()).toBe('07-matematika-advanced-' + suffix);
    expect(await download.failure()).toBeNull();
  }
  await page.locator('#choose [data-grade="5"]').click();
  await expect(page.locator('#lesson')).toContainText('Сравнение обыкновенных дробей');
  await page.reload();
  await expect(page.locator('#choose [aria-current]')).toHaveText('5 класс');
});

test('Библиотека с фильтрами и бесплатный общий архив', async ({ page }) => {
  await page.goto(root + 'komplekty/');
  await expect(page.locator('.school-kit')).toHaveCount(49);
  const [download] = await Promise.all([
    page.waitForEvent('download'), page.locator('[data-file="all.zip"]').click(),
  ]);
  expect(download.suggestedFilename()).toBe('vse-49-komplektov.zip');
  expect(await download.failure()).toBeNull();
  await page.selectOption('#library [name=level]','advanced');
  await page.locator('#library button').click();
  await expect(page.locator('.school-kit')).toHaveCount(5);
  await page.selectOption('#library [name=grade]','1');
  await page.locator('#library button').click();
  await expect(page.locator('.school-kit')).toHaveCount(0);
  await page.locator('#library').getByText('Показать все темы').click();
  await expect(page.locator('.school-kit')).toHaveCount(49);
});

test('Завуч, проверка пункта и лист для печати', async ({ page }) => {
  await page.goto(root);
  await page.locator('.fg-actions [href$="/zavuch/"]').click();
  await page.getByRole('link',{name:'10–11 классы',exact:true}).first().click();
  await expect(page.locator('#print')).toContainText('Проверка ООП СОО');
  await page.locator('#print .fg-ref').first().click();
  await expect(page.locator('#fg-dialog details').first()).toContainText('ФГОС СОО');
  await page.locator('#fg-dialog button').click();
  const check = page.locator('#print input').first();
  await check.check();
  await page.emulateMedia({media:'print'});
  await expect(check).toBeChecked();
  await expect(page.locator('#print')).toBeVisible();
  await expect(page.locator('.fg-assistant')).toBeHidden();
  await expect(page.locator('.fg-print')).toBeHidden();
});

test('Поиск в рамках класса, уточнение ступени и переход на № 414', async ({ page }) => {
  await page.goto(root);
  await page.locator('.school-picker').getByLabel('7 класс',{exact:true}).check();
  await page.locator('.school-picker [name=level]').selectOption('advanced');
  await page.locator('.fg-banner [data-mode=search]').click();
  await page.fill('#fg-text','Предметные результаты по алгебре');
  await page.locator('#fg-question [type=submit]').click();
  await expect(page.locator('.fg-turn details').first()).toContainText('Математика');
  await expect(page.locator('.fg-turn a[href*="grade=7"]')).toHaveCount(1);
  await page.selectOption('#fg-stage','soo');
  await expect(page.locator('.fg-turn')).toHaveCount(0);
  await page.fill('#fg-text','ФГОС СОО № 414, 10 класс');
  await page.locator('#fg-question [type=submit]').click();
  await page.locator('.fg-turn a').click();
  await expect(page.locator('#now')).toContainText('2027/28');
});

test('Навигация без JavaScript', async ({ browser, baseURL }) => {
  const ctx = await browser.newContext({ baseURL, javaScriptEnabled:false });
  try {
    const tab = await ctx.newPage();
    await tab.route('**/*', r => r.request().url().startsWith(new URL(baseURL).origin + '/') ? r.continue() : r.abort());
    await tab.goto(root);
    await tab.locator('.school-picker button').click();
    await expect(tab.locator('#files [download]')).toHaveCount(4);
    await tab.locator('a[href$="/fop/#subjects"]').click();
    await expect(tab.locator('#languages')).toBeVisible();
    await tab.locator('#subjects a[href*="/fizika/"]').first().click();
    await expect(tab.locator('#result blockquote')).toBeVisible();
    await expect(tab.locator('#files')).toHaveCount(0);
  } finally { await ctx.close(); }
});

test('Компактная вёрстка, микроразметка, неверные адреса', async ({ page }) => {
  await page.setViewportSize({width:320,height:640});
  for (const path of ['', 'noo/', 'ooo/fop/', 'soo/fop/obzr/', 'komplekty/', 'izmeneniya/?stage=soo','zavuch/']) {
    const response = await page.goto(root+path);
    expect(response.status()).toBe(200);
    await page.evaluate(() => document.fonts.ready);
    await expect(page.locator('h1')).toHaveCount(1);
    await expect(page.locator('.fg-ready')).toHaveCount(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), path).toBe(true);
    const schema = await page.locator('script[type="application/ld+json"]').evaluateAll(
      items => items.map(el => JSON.parse(el.textContent)['@type']));
    expect(schema.filter(t=>t==='BreadcrumbList')).toHaveLength(1);
    expect(schema).toContain(['','ooo/fop/','komplekty/'].includes(path) ? 'CollectionPage' : 'Article');
  }
  await page.goto(math + '?grade=5&level=advanced');
  await expect(page.locator('#choose [role=alert]')).toBeVisible();
  await expect(page.locator('#files')).toHaveCount(0);
  expect((await page.goto(root + 'ooo/fop/unknown/')).status()).toBe(404);
});
