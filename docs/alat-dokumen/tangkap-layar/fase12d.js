// Memotret ulang dasbor penuh (gambar 152) tanpa mengulang seluruh fase12b.
const { chromium } = require('playwright-core');
const path = require('path');
const { BASE, OUT, opsiPeramban } = require('./lingkungan');

(async () => {
  const browser = await chromium.launch(opsiPeramban());
  const context = await browser.newContext({ viewport: { width: 1600, height: 2300 }, locale: 'id-ID' });
  const p = await context.newPage();
  await p.goto(BASE + '/admin/login');
  await p.fill('input[type=email]', 'manajer@spk.test');
  await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]');
  await p.waitForURL(/\/admin$/);
  await p.waitForTimeout(4000);
  console.log('widget terlihat:', (await p.locator('body').innerText()).includes('Diperkirakan telat'));
  await p.screenshot({ path: path.join(OUT, '152-dasbor-perkiraan-telat.png') });
  await browser.close();
})();
