const { test, expect } = require('@playwright/test');

const pages = {
  '/fgos/': 2, '/fgos/do/': 2, '/fgos/fop-do/': 25,
  '/fgos/kak-stat-vospitatelem/': 64,
  '/fgos/do/rpps/': 17, '/fgos/do/diagnostika/': 2,
  '/fgos/do/planirovanie/': 25, '/fgos/do/rabota-s-roditelyami/': 5,
};

// Только локальная база с пятью активными программами. Не отправляем события и запросы к модели.
test.beforeEach(async ({ page, baseURL }) => {
  const local = new URL(baseURL);
  test.skip(!['localhost', '127.0.0.1'].includes(local.hostname), 'Только изолированный стенд');
  await page.route('**/*', route => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.origin !== local.origin) return route.abort();
    if (url.pathname === '/ajax/fgos-ask.php' && req.postData()?.includes('mode=search')) return route.continue();
    if (url.pathname.startsWith('/ajax/') || url.pathname.startsWith('/api/')) return route.abort();
    return route.continue();
  });
});

test('Страницы справочника и пять листов для печати', async ({ page }) => {
  await page.goto('/fgos/');
  const footer = page.locator('footer a[href="/fgos/"]');
  await expect(footer).toBeVisible();
  await expect(footer).toHaveText('ФГОС и ФОП — справочник и ИИ-помощник');
  await expect(page.locator('footer a[href="/materialy/fop-do/"]')).toBeVisible();
  await expect(page.locator('a.rd-mm-link[href="/fgos/"]')).toBeAttached();
  await expect(page.locator('a.rd-nav-link[href="/fgos/"]')).toBeAttached();
  const titles = new Set();
  let sheets = 0;
  for (const [path, course] of Object.entries(pages)) {
    const response = await page.goto(path);
    expect(response.status()).toBe(200);
    await expect(page.locator('.fg-ready')).toHaveCount(1);
    expect(await page.locator('link[rel="canonical"]').getAttribute('href')).toBe(page.url());
    await expect(page.locator('h1')).toHaveCount(1);
    titles.add(await page.title());
    await expect(page.locator('#ai-consultant-root')).toHaveCount(0);
    await expect(page.locator('[data-course="' + course + '"] a')).toHaveAttribute('href', /^\/kursy\/[^?]+\/$/);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const schema = await page.locator('script[type="application/ld+json"]').evaluateAll(
      items => items.map(el => JSON.parse(el.textContent)['@type']));
    expect(schema.filter(t => t === 'BreadcrumbList')).toHaveLength(1);
    expect(schema).toContain(path === '/fgos/' ? 'CollectionPage' : 'Article');
    if (await page.locator('#print').count()) {
      sheets++;
      await page.emulateMedia({media:'print'});
      await expect(page.locator('#print')).toBeVisible();
      await expect(page.locator('.fg-course')).toBeHidden();
      await expect(page.locator('.fg-print')).toBeHidden();
      await page.emulateMedia({media:'screen'});
    }
  }
  expect(sheets).toBe(5);
  expect(titles.size).toBe(Object.keys(pages).length);
  expect((await page.goto('/fgos/missing/')).status()).toBe(404);
});

test('От выбора профессии к программе и списку документов', async ({ page }) => {
  await page.goto('/fgos/');
  await page.getByRole('link', {name: /Как стать воспитателем детского сада/}).click();
  await expect(page.locator('h1')).toHaveText('Как стать воспитателем детского сада');
  await expect(page.locator('.fg-article section > h2')).toHaveCount(6);
  await expect(page.locator('[href="/kursy/povyshenie-kvalifikatsii/vospitatel/"]')).toBeAttached();
  await page.locator('.fg-banner [href="#course"]').click();
  const course = page.locator('[data-course="64"]');
  await expect(course).toBeInViewport();
  await expect(course).toContainText('620 часов');
  await expect(course.locator('a')).toHaveAttribute('href', '/kursy/soderzhanie-i-metodika-sovremennogo-doshkolnogo-obrazovaniya-v-deyatelnosti-vospitatelya/');
  await expect(page.locator('#choice a[href$="#page=8"]')).toContainText('пункт 164');
  await page.locator('.fg-banner [href="#print"]').click();
  const passport = page.getByRole('checkbox', {name: /Паспорт/});
  await passport.check();
  await page.emulateMedia({media:'print'});
  await expect(passport).toBeChecked();
  await expect(page.locator('#choice')).toBeHidden();
  await expect(page.locator('.fg-assistant')).toBeHidden();
});

test('Справочник помещается на узком экране', async ({ page }) => {
  await page.setViewportSize({width:320, height:640});
  for (const path of ['/fgos/', '/fgos/kak-stat-vospitatelem/']) {
    await page.goto(path);
    await page.evaluate(() => document.fonts.ready);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  }
});

test('ФОП ДО — все 35 сочетаний, якорь и найденная выдержка', async ({ page }) => {
  await page.goto('/fgos/fop-do/');
  if (page.viewportSize().width <= 960) {
    await expect(page.locator('.fg-toc a').first()).toBeHidden();
    await page.locator('.fg-toc summary').click();
    await expect(page.locator('.fg-toc a').first()).toBeVisible();
    await page.locator('.fg-toc summary').click();
  }
  for (let area = 18; area <= 22; area++) {
    await page.selectOption('#fg-area', String(area));
    for (let age = 1; age <= 7; age++) {
      await page.selectOption('#fg-age', String(age));
      await expect(page.locator('.fg-example:visible')).toHaveCount(1);
      const current = page.locator('#fop-' + area + '-' + age);
      await expect(current).toBeVisible();
      await expect(current.locator('.fg-ref').first()).toHaveAttribute('data-point', area + '.' + age + '.1');
    }
  }
  await page.reload();
  await expect(page.locator('#fop-22-7')).toBeVisible();
  await page.locator('#fop-22-7 .fg-ref').first().click();
  await expect(page.locator('#fg-dialog details').first()).toContainText('22.7.1');
  await page.locator('#fg-dialog button').click();
  await expect(page.locator('#fg-dialog')).not.toBeVisible();
});

test('Поиск и переключение режимов, уточнение, исчерпание квоты', async ({ page }) => {
  await page.goto('/fgos/');
  await page.locator('.fg-banner [data-mode=search]').click();
  await page.fill('#fg-text', 'ФГОС ДО, п. 3.2.3');
  await page.locator('#fg-question [type=submit]').click();
  await expect(page.locator('.fg-turn details').first()).toContainText('индивидуального развития');
  await page.locator('.fg-modes [data-mode=ask]').click();
  const inputs = [];
  await page.route('**/ajax/fgos-ask.php', async route => {
    inputs.push(new URLSearchParams(route.request().postData()));
    await route.fulfill({ json: inputs.length === 1 ? {
      success:true, mode:'answer', answer:'Короткий ответ [1]', example:'Пример игры', remaining:2,
      sources:[{id:'fgos:3.2.3',doc:'fgos',point:'3.2.3',text:'Выдержка',url:'https://fgosreestr.edsoo.ru/',edition:'08.11.2022'}]
    } : {success:true,mode:'limit',sources:[],message:'Вопросы закончились',remaining:0,login:true} });
  });
  for (const q of ['Что записать после наблюдения?', 'А для младшей группы?']) {
    await page.fill('#fg-text', q);
    await page.locator('#fg-question [type=submit]').click();
    await expect(page.locator('.fg-turn').last()).toContainText(q);
  }
  expect(inputs[1].get('previous')).toBe(inputs[0].get('question'));
  expect(inputs[1].get('source_ids')).toBe('fgos:3.2.3');
  await expect(page.locator('#fg-login')).toBeVisible();
  await page.locator('#fg-reset').click();
  await expect(page.locator('.fg-turn')).toHaveCount(0);
});
