// Tangkapan layar dan uji peramban untuk Fase 12 (revisi hasil review dosen).
// Jalankan sesudah:
//   php artisan migrate:fresh --seed
//   php artisan evaluation:run-scheduled --force
//   php artisan serve --port=8001
// Skrip ini mengubah data demo (menunda order, menerapkan survei, mencatat hasil), jadi ulangi migrate:fresh sebelum dijalankan lagi.
const { chromium } = require('playwright-core');
const path = require('path');
const { BASE, OUT, opsiPeramban } = require('./lingkungan');

const hasil = [];

async function foto(page, nama, tunggu = 1500) {
  await page.waitForTimeout(tunggu);
  await page.screenshot({ path: path.join(OUT, nama + '.png') });
  console.log('foto', nama);
}

function cek(label, kondisi, rinci = '') {
  hasil.push([label, !!kondisi]);
  console.log(kondisi ? 'ok   ' : 'GAGAL', label, rinci);
}

async function masuk(browser, email, viewport = { width: 1600, height: 900 }) {
  const context = await browser.newContext({ viewport, locale: 'id-ID' });
  const page = await context.newPage();
  await page.goto(BASE + '/admin/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await page.click('button[type=submit]');
  await page.waitForURL(/\/admin$/);
  return { context, page };
}

async function teks(page) {
  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
}

async function menuBaris(page, barisIndex) {
  await page.locator('tbody tr').nth(barisIndex).locator('.fi-ta-actions button, .fi-dropdown-trigger button').first().click();
  await page.waitForTimeout(600);
}

(async () => {
  const browser = await chromium.launch(opsiPeramban());
  const m = await masuk(browser, 'manajer@spk.test');
  const p = m.page;

  // Bahan baku dan stok
  await p.goto(BASE + '/admin/materials');
  await foto(p, '120-bahan-daftar', 2500);
  cek('Daftar bahan memuat kondisi', (await teks(p)).includes('Kondisi'));

  await p.goto(BASE + '/admin/materials/1');
  await foto(p, '121-bahan-detail', 3000);

  await p.goto(BASE + '/admin/materials');
  await p.waitForTimeout(1500);
  await menuBaris(p, 0);
  await p.getByText('Terima stok', { exact: true }).first().click();
  await p.waitForTimeout(1200);
  await foto(p, '122-terima-stok', 800);
  await p.keyboard.press('Escape');

  // Kehadiran dan hasil harian
  await p.goto(BASE + '/admin/stage-attendances');
  await foto(p, '123-kehadiran', 2500);
  await p.goto(BASE + '/admin/hasil-harian');
  await foto(p, '124-hasil-harian', 2500);
  await p.locator('tbody tr').first().locator('button, a').filter({ hasText: 'Catat hasil' }).first().click().catch(async () => {
    await p.getByRole('button', { name: 'Catat hasil' }).first().click();
  });
  await p.waitForTimeout(1500);
  await foto(p, '125-catat-hasil', 800);
  await p.keyboard.press('Escape');

  // Penilaian order: rincian C3
  await p.goto(BASE + '/admin/penilaian-order');
  await foto(p, '126-penilaian-order', 3000);

  // Pelanggan dan kategori
  await p.goto(BASE + '/admin/customers');
  await foto(p, '127-pelanggan-kategori', 2500);
  await menuBaris(p, 0);
  await foto(p, '128-pelanggan-menu', 600);
  await p.keyboard.press('Escape');

  // Tunda dan lanjutkan order
  await p.goto(BASE + '/admin/production-orders');
  await p.waitForTimeout(2000);
  await menuBaris(p, 0);
  await foto(p, '129-order-menu', 600);
  await p.keyboard.press('Escape');

  // Survei bobot
  await p.goto(BASE + '/admin/weight-surveys');
  await foto(p, '130-survei-daftar', 2000);
  await p.goto(BASE + '/admin/weight-surveys/1');
  await foto(p, '131-survei-detail', 3000);
  await p.getByRole('button', { name: 'Tambah responden' }).click();
  await p.waitForTimeout(1500);
  await foto(p, '132-survei-responden', 800);
  await p.keyboard.press('Escape');
  await p.getByRole('button', { name: 'Terapkan ke kriteria' }).click();
  await p.waitForTimeout(1000);
  await foto(p, '133-survei-terapkan', 600);
  await p.getByRole('button', { name: 'Terapkan', exact: true }).click();
  await p.waitForTimeout(2500);
  cek('Survei diterapkan', (await teks(p)).includes('Sudah diterapkan'));
  await foto(p, '134-survei-diterapkan', 800);
  await p.goto(BASE + '/admin/criteria');
  await foto(p, '135-kriteria-hasil-survei', 2500);
  const kriteria = await teks(p);
  cek('Bobot C1 menjadi 0,2021', kriteria.includes('0,2021'));

  // Hitung ulang dan lihat perkiraan selesai
  await p.goto(BASE + '/admin/jalankan-perhitungan');
  await foto(p, '136-jalankan', 2500);

  await browser.close();
  const gagal = hasil.filter((h) => !h[1]).length;
  console.log(gagal === 0 ? 'SEMUA PEMERIKSAAN LOLOS' : gagal + ' pemeriksaan gagal');
})();
