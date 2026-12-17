const { test, expect } = require('@playwright/test');

test.use({ javaScriptEnabled: false });
test.beforeEach(async ({ page, baseURL }) => {
  // Достаточно HTML, CSS, шрифтов и обложек с проверяемого сайта.
  const origin = new URL(baseURL).origin;
  await page.route('**/*', route =>
    new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
});

async function checkPage(page, path) {
  const response = await page.goto(path);
  expect(response.status()).toBe(200);
  await page.evaluate(() => document.fonts.ready);
  await expect(page.locator('h1')).toHaveCount(1);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  const canonical = await page.locator('link[rel="canonical"]').getAttribute('href');
  expect(new URL(canonical).pathname).toBe(path);
  const schema = (await page.locator('script[type="application/ld+json"]').allTextContents()).map(s => JSON.parse(s));
  const crumbs = schema.filter(node => node['@type'] === 'BreadcrumbList');
  expect(crumbs).toHaveLength(1);
  expect(crumbs[0].itemListElement.at(-1).item).toBe(canonical);
  return schema;
}

test('Лента, рубрики и редакция доступны без JavaScript', async ({ page }) => {
  const schema = await checkPage(page, '/novosti/');
  expect(schema.some(node => node['@type'] === 'CollectionPage')).toBe(true);
  await expect(page.locator('.news-topics a')).toHaveCount(9);
  await expect(page.locator('link[type="application/rss+xml"]')).toHaveAttribute('href', /\/novosti\/rss\.xml$/);
  const category = await page.locator('.news-topics a[href*="/rubrika/"]').first().getAttribute('href');
  await checkPage(page, category);
  await expect(page.locator('.news-topics a[aria-current]')).toHaveAttribute('href', category);
  await checkPage(page, '/novosti/redakciya/');
  await expect(page.locator('.news-story a[href^="mailto:"]')).toBeVisible();
});

test('Заголовок, лид и обложка опубликованной новости', async ({ page }) => {
  await page.goto('/novosti/');
  const story = page.locator('.news-row .news-link').first();
  test.skip(!(await story.count()), 'В тестовой базе нет опубликованных новостей');
  const path = await story.getAttribute('href');
  const title = await story.locator('h2').textContent();
  const schema = await checkPage(page, path);
  const article = schema.find(node => node['@type'] === 'NewsArticle');
  expect(article.headline).toBe(title);
  expect(article.datePublished).toBe(await page.locator('.news-meta time').getAttribute('datetime'));
  await expect(page.locator('h1')).toHaveText(title);
  await expect(page.locator('.news-lead')).toHaveText(article.description);
  await expect(page.locator('.news-source').first()).toHaveAttribute('href', /^https:\/\//);
  await expect(page.locator('.news-notes')).not.toContainText('ChatGPT');
  await expect(page.locator('.news-notes').getByRole('link', { name: 'Сообщить об ошибке' }))
    .toHaveAttribute('href', '/novosti/redakciya/#ispravleniya');
  expect(await page.locator('.news-cover').evaluate(img => img.naturalWidth === 1200 && img.naturalHeight === 630)).toBe(true);
  for (const [width, height] of [[360, 640], [1024, 768], [1391, 800]]) {
    await page.setViewportSize({ width, height });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const lead = await page.locator('.news-lead').boundingBox();
    expect(lead.y + 30).toBeLessThan(height);
    if (width === 1391) expect((await page.locator('#rdSearchInput').boundingBox()).width).toBeGreaterThan(80);
  }
});

test('Недоступные рубрики, страницы и новости не индексируются', async ({ request }) => {
  for (const path of ['rubrika/unknown-topic/', 'page/999999/', 'not-an-actual-story/']) {
    const response = await request.get('/novosti/' + path);
    expect(response.status()).toBe(404);
  }
});
