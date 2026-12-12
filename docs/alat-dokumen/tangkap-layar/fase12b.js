// Lanjutan fase12.js: tindakan yang mengubah data (tunda order, catat hasil, timpa kategori, hitung ulang, sesuaikan peringkat,
// notifikasi, pengaturan wajib lengkap). Jalankan tepat sesudah fase12.js pada data yang sama.
const { chromium } = require('playwright-core');
const path = require('path');
const { BASE, OUT, opsiPeramban } = require('./lingkungan');

const hasil = [];

async function foto(page, nama, tunggu = 1500, penuh = false) {
  await page.waitForTimeout(tunggu);
  await page.screenshot({ path: path.join(OUT, nama + '.png'), fullPage: penuh });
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

async function menuBaris(page, indeks) {
  await page.locator('tbody tr').nth(indeks).locator('.fi-ta-actions button, .fi-dropdown-trigger button').first().click();
  await page.waitForTimeout(600);
}

(async () => {
  const browser = await chromium.launch(opsiPeramban());
  const m = await masuk(browser, 'manajer@spk.test');
  const p = m.page;

  // Tunda order pertama (ORD-2026-0013, Antri)
  await p.goto(BASE + '/admin/production-orders');
  await p.waitForTimeout(2000);
  await menuBaris(p, 0);
  await p.getByText('Tunda', { exact: true }).first().click();
  await p.waitForTimeout(1200);
  await foto(p, '140-tunda-order', 600);
  await p.locator('textarea').first().fill('Menunggu persetujuan contoh dari pelanggan');
  await p.getByRole('button', { name: /Tunda order|Simpan|Tunda/ }).last().click();
  await p.waitForTimeout(2500);
  const sesudahTunda = await teks(p);
  cek('Order ditunda tampil sebagai Ditunda', sesudahTunda.includes('Ditunda'));
  await foto(p, '141-order-ditunda', 500);

  // Lanjutkan order itu
  await p.goto(BASE + '/admin/production-orders');
  await p.waitForTimeout(2500);
  const baris = p.locator('tbody tr', { hasText: 'Ditunda' }).first();
  if (await baris.count()) {
    await baris.locator('.fi-ta-actions button, .fi-dropdown-trigger button').first().click();
    await p.waitForTimeout(600);
    await foto(p, '142-menu-lanjutkan', 300);
    await p.getByText('Lanjutkan', { exact: true }).first().click();
    await p.waitForTimeout(1200);
    await p.getByRole('button', { name: /Lanjutkan|Simpan/ }).last().click();
    await p.waitForTimeout(2500);
    cek('Order dilanjutkan', !(await teks(p)).includes('Menunggu persetujuan contoh'));
  } else {
    cek('Order ditunda ditemukan untuk dilanjutkan', false);
  }

  // Catat hasil harian untuk order pertama
  await p.goto(BASE + '/admin/hasil-harian');
  await p.waitForTimeout(2500);
  await p.getByRole('button', { name: 'Catat hasil' }).first().click().catch(async () => {
    await p.getByText('Catat hasil').first().click();
  });
  await p.waitForTimeout(1500);
  await p.getByLabel('Stitching').first().fill('40');
  await p.getByLabel('Strobel').first().fill('30');
  await foto(p, '143-catat-hasil-isi', 600);
  await p.getByRole('button', { name: 'Simpan' }).last().click();
  await p.waitForTimeout(3000);
  cek('Hasil harian tersimpan', (await teks(p)).includes('30 / 90') || (await teks(p)).includes('30 / 220') || (await teks(p)).includes('tersimpan'));
  await foto(p, '144-hasil-harian-sesudah', 500);

  // Timpa kategori pelanggan
  await p.goto(BASE + '/admin/customers');
  await p.waitForTimeout(2500);
  await menuBaris(p, 1);
  await p.locator('.fi-dropdown-panel:visible').getByText('Timpa kategori', { exact: true }).click();
  await p.waitForTimeout(1200);
  await p.locator('.fi-modal textarea').first().fill('Pelanggan baru dengan kontrak besar tahun depan');
  await foto(p, '145-timpa-kategori', 600);
  await p.getByRole('button', { name: 'Simpan penimpaan' }).click();
  await p.waitForTimeout(2500);
  cek('Kategori ditimpa tampil', (await teks(p)).includes('Ditimpa: Pelanggan baru dengan kontrak'));
  await foto(p, '146-kategori-ditimpa', 500);

  // Hitung ulang dan lihat perkiraan selesai
  await p.goto(BASE + '/admin/jalankan-perhitungan');
  await p.waitForTimeout(2500);
  await foto(p, '147-jalankan-perhitungan', 300);
  const tombol = p.getByRole('button', { name: /Jalankan perhitungan/i }).first();
  await tombol.click();
  await p.waitForTimeout(2000);
  const konfirmasi = p.getByRole('button', { name: /Tetap jalankan|Jalankan tetap|Ya, jalankan|Jalankan/ });
  await foto(p, '148-konfirmasi-hitung', 300);
  if (await p.locator('.fi-modal-window').count()) {
    await p.locator('.fi-modal-window button.fi-color-primary, .fi-modal-window button[type=submit]').last().click().catch(() => {});
  }
  await p.waitForTimeout(6000);
  console.log('alamat sesudah hitung:', p.url());

  await p.goto(BASE + '/admin/evaluations');
  await p.waitForTimeout(2500);
  await p.locator('tbody tr').first().locator('a').first().click().catch(() => {});
  await p.waitForTimeout(3500);
  console.log('alamat detail:', p.url());
  const detail = await teks(p);
  cek('Detail evaluasi memuat ringkasan perkiraan', detail.includes('hari kerja sampai semua order selesai'));
  await foto(p, '149-evaluasi-perkiraan', 500);

  // Sesuaikan peringkat
  const barisUbah = p.locator('tbody tr').nth(7);
  await barisUbah.scrollIntoViewIfNeeded();
  await barisUbah.locator('.fi-ta-actions button').first().click();
  await p.waitForTimeout(1200);
  const modal = p.locator('.fi-modal-window:visible');
  if (await modal.count()) {
    await modal.locator('input').first().fill('6');
    await modal.locator('textarea').first().fill('Pelanggan mendesak, diminta Pimpinan');
    await foto(p, '150-sesuaikan-peringkat', 600);
    await modal.getByRole('button', { name: 'Simpan peringkat' }).click();
    await p.waitForTimeout(3000);
    cek('Peringkat disesuaikan', (await teks(p)).includes('disesuaikan'));
    await foto(p, '151-perkiraan-berubah', 500);
  }

  // Dasbor dan lonceng
  await p.goto(BASE + '/admin');
  await p.setViewportSize({ width: 1600, height: 2300 });
  await foto(p, '152-dasbor-perkiraan-telat', 3500);
  await p.setViewportSize({ width: 1600, height: 900 });
  await p.goto(BASE + '/admin');
  await p.waitForTimeout(2500);
  await p.locator('.fi-topbar-database-notifications-btn, [x-on\\:click*="database-notifications"]').first().click().catch(() => {});
  await foto(p, '153-notifikasi', 2500);
  const lonceng = await teks(p);
  cek('Notifikasi perkiraan telat', lonceng.includes('diperkirakan telat'));
  cek('Notifikasi stok di bawah minimum', lonceng.includes('Stok bahan di bawah minimum'));

  // Admin: pengaturan wajib lengkap
  const a = await masuk(browser, 'admin@spk.test', { width: 1600, height: 1400 });
  await a.page.goto(BASE + '/admin/pengaturan');
  await a.page.waitForTimeout(2500);
  await foto(a.page, '154-pengaturan-wajib-lengkap', 300);

  await browser.close();
  const gagal = hasil.filter((h) => !h[1]).length;
  console.log(gagal === 0 ? 'SEMUA PEMERIKSAAN LOLOS' : gagal + ' pemeriksaan gagal');
})();
