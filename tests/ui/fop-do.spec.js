const { test, expect } = require('@playwright/test');
const { readFile } = require('node:fs/promises');

const base = '/materialy/fop-do/';

test.beforeEach(async ({ page, baseURL }) => {
  // Упражняем только навигацию и чтение, без аналитики и запуска генерации.
  await page.route('**/*', route => {
    const url = new URL(route.request().url());
    return url.origin === new URL(baseURL).origin && route.request().method() === 'GET'
      && !/^\/(ajax|api)\//.test(url.pathname) ? route.continue() : route.abort();
  });
});

async function downloadDoc(page, file) {
  const attachment = page.waitForEvent('download');
  await page.locator('.fop a[download][href*="file=' + file + '"]').click();
  const doc = await attachment;
  expect(doc.suggestedFilename()).toMatch(/\.docx$/);
  const bytes = await readFile(await doc.path());
  expect(bytes.subarray(0, 2).toString()).toBe('PK');
  expect(bytes.includes(Buffer.from('word/document.xml'))).toBe(true);
}

test('Календарь учитывает учебный год, выбор дня и печать', async ({ page }) => {
  await page.goto(base + '?age=5&month=12');
  await expect(page.locator('.fop-nav a')).toHaveCount(5);
  const year = Number(await page.locator('.fop [name=year]').inputValue());
  await page.locator('.fop-shift').last().click();
  await expect(page.locator('.fop-calendar h2')).toHaveText('Январь ' + (year + 1));
  await page.locator('[name=month]').selectOption('10');
  await expect(page.locator('.fop-calendar h2')).toHaveText('Октябрь ' + year);
  const link = page.locator('.fop-grid a').last();
  const id = new URL(await link.getAttribute('href'), page.url()).hash;
  await link.click();
  await expect(page.locator(id)).toHaveAttribute('open', '');
  await expect(page.locator(id + ' .fop-cards span')).toHaveCount(3);
  await page.emulateMedia({media:'print'});
  await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
  await expect(page.locator('.fop-event[open]')).toHaveCount(await page.locator('.fop-event').count());
  await expect(page.locator('.fop-nav')).toBeHidden();
  await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
});

test('Смена режима и загрузка таблицы', async ({ page }) => {
  await page.goto(base + 'rezhim-dnya/?age=0&season=warm&duration=540');
  await expect(page.locator('.fop-routine')).toContainText('Второй дневной сон');
  await expect(page.locator('.fop-routine tbody tr:last-child')).toContainText('16:00');
  await page.locator('[name=duration]').selectOption('720');
  await expect(page.locator('.fop-routine tbody tr:last-child')).toContainText('19:00');
  await downloadDoc(page, 'schedule');
  await page.locator('.fop-nav a').first().click();
  await expect(page.locator('[name=age]')).toHaveValue('1');
});

test('Чтение, поиск по автору и жанру, ё и е', async ({ page }) => {
  await page.goto(base + 'chtenie/');
  await expect(page.locator('.fop-books tbody tr:visible')).toHaveCount(30);
  await page.locator('.fop-more').click();
  await expect(page.locator('.fop-books tbody tr:visible')).toHaveCount(60);
  await page.locator('[name=age]').selectOption('1');
  await page.locator('[name=author]').selectOption('Сутеев В. Г.');
  await page.locator('[name=genre]').selectOption('Проза');
  await page.locator('.fop [name=q]').fill('цыпленок');
  await page.locator('.fop-apply').click();
  await expect(page.locator('.fop-books tbody tr')).toHaveCount(1);
  await expect(page.locator('.fop-books tbody')).toContainText('Цыплёнок и утёнок');
  await page.locator('.fop [name=q]').fill('0');
  await page.locator('.fop-apply').click();
  await expect(page.locator('.fop-note')).toContainText('ничего не нашлось');
});

test('В результатах есть наблюдения и советы семье без шкалы оценок', async ({ page }) => {
  await page.goto(base + 'rezultaty/?age=0');
  await expect(page.locator('.fop-observations h2')).toHaveText('К одному году');
  await page.locator('[name=age]').selectOption('6');
  await expect(page.locator('.fop-observations h2')).toHaveText('К концу дошкольного возраста');
  await expect(page.locator('.fop-observation')).toHaveCount(5);
  await expect(page.locator('.fop-observation').first()).toContainText('Дома с родителями');
  await expect(page.locator('.fop-observations input')).toHaveCount(0);
});

test('Оба DOCX и перенос темы в генератор без отправки', async ({ page }) => {
  await page.goto(base + 'rabochaya-programma/?age=5&month=1');
  await downloadDoc(page, 'template');
  await downloadDoc(page, 'example');
  await page.locator('.fop-month-example .fop-btn').click();
  const form = page.locator('#generator-form');
  await expect(form.locator('[name=class]')).toHaveValue(/5–6 лет/);
  await expect(form.locator('[name=program]')).toHaveValue('ФОП ДО');
  await expect(form.locator('[name=subject]')).toHaveValue(/развитие/);
  await expect(form.locator('[name=topic]')).toHaveValue(/Январь.*Следы на снегу/);
  await expect(form.locator('[name=stage_rules]')).toHaveCount(0);
});
