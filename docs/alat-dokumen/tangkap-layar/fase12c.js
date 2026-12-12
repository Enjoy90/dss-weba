// Tangkapan layar tambahan Fase 12: tahap produksi, waktu baku, daftar bahan produk, detail order, laporan peringkat.
// Jalankan sesudah fase12.js dan fase12b.js (data demo sudah berubah, tidak apa-apa untuk halaman ini).
const { chromium } = require('playwright-core');
const path = require('path');
const { BASE, OUT, opsiPeramban } = require('./lingkungan');

async function foto(page, nama, tunggu = 1500) {
  await page.waitForTimeout(tunggu);
  await page.screenshot({ path: path.join(OUT, nama + '.png') });
  console.log('foto', nama);
}

(async () => {
  const browser = await chromium.launch(opsiPeramban());
  const context = await browser.newContext({ viewport: { width: 1600, height: 900 }, locale: 'id-ID' });
  const p = await context.newPage();
  await p.goto(BASE + '/admin/login');
  await p.fill('input[type=email]', 'manajer@spk.test');
  await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]');
  await p.waitForURL(/\/admin$/);

  await p.goto(BASE + '/admin/production-stages');
  await foto(p, '160-tahap-produksi', 2500);

  await p.goto(BASE + '/admin/products');
  await p.waitForTimeout(2000);
  await p.locator('tbody tr').first().locator('.fi-ta-actions button, .fi-dropdown-trigger button').first().click();
  await p.waitForTimeout(600);
  await p.locator('.fi-dropdown-panel:visible').getByText('Waktu baku', { exact: true }).click();
  await foto(p, '161-waktu-baku', 1500);
  await p.keyboard.press('Escape');
  await p.waitForTimeout(800);
  await p.locator('tbody tr').first().locator('.fi-ta-actions button, .fi-dropdown-trigger button').first().click();
  await p.waitForTimeout(600);
  await p.locator('.fi-dropdown-panel:visible').getByText('Daftar bahan', { exact: true }).click();
  await foto(p, '162-daftar-bahan-produk', 1500);
  await p.keyboard.press('Escape');

  await p.goto(BASE + '/admin/production-orders/5');
  await p.waitForTimeout(3500);
  console.log('alamat detail order:', p.url());
  await foto(p, '163-detail-order', 1500);
  await p.setViewportSize({ width: 1600, height: 2500 });
  await foto(p, '164-detail-order-hasil', 2500);
  await p.setViewportSize({ width: 1600, height: 900 });

  await p.goto(BASE + '/admin/laporan');
  await foto(p, '165-laporan', 2500);

  await browser.close();
})();
