// Pemeriksaan peramban untuk Fase 12: membuka setiap halaman baru atau yang berubah sebagai tiap peran, mencari
// galat, memastikan halaman tidak kosong, dan menyimpan tangkapan layar ke folder sementara (bukan ke gambar panduan).
// Jalankan sesudah php artisan migrate:fresh --seed dan php artisan evaluation:run-scheduled --force.
//   node tangkap-layar/periksa-fase12.js
const { chromium } = require('playwright-core');
const fs = require('fs');
const path = require('path');
const { BASE, opsiPeramban } = require('./lingkungan');

const KELUAR = process.env.KELUAR || path.resolve(__dirname, '..', 'periksa-fase12');
fs.mkdirSync(KELUAR, { recursive: true });

const HALAMAN = [
  // [peran, alamat, teks yang harus ada, nama berkas]
  ['manajer@spk.test', '/admin', ['Diperkirakan telat'], 'manajer-dasbor'],
  ['manajer@spk.test', '/admin/production-orders', ['Perkiraan selesai', 'ORD-'], 'manajer-order'],
  ['manajer@spk.test', '/admin/production-orders', ['Perkiraan selesai'], 'manajer-order-1366', 1366],
  ['manajer@spk.test', '/admin/evaluations', ['Evaluasi'], 'manajer-evaluasi'],
  ['manajer@spk.test', '/admin/evaluations/EVAL', ['Perkiraan selesai', 'hari kerja sampai semua order selesai'], 'manajer-evaluasi-detail'],
  ['manajer@spk.test', '/admin/evaluations/EVAL', ['Perkiraan selesai'], 'manajer-evaluasi-detail-1366', 1366],
  ['manajer@spk.test', '/admin/weight-surveys/1', ['Hasil survei', 'Responden'], 'manajer-survei-detail'],
  ['manajer@spk.test', '/admin/materials/1', ['Kebutuhan order terbuka'], 'manajer-bahan-detail'],
  ['manajer@spk.test', '/admin/weight-surveys', ['Survei bobot contoh'], 'manajer-survei'],
  ['manajer@spk.test', '/admin/materials', ['Kulit', 'Stok'], 'manajer-bahan'],
  ['manajer@spk.test', '/admin/hasil-harian', ['Catat hasil'], 'manajer-hasil-harian'],
  ['manajer@spk.test', '/admin/stage-attendances', ['Stitching'], 'manajer-kehadiran'],
  ['manajer@spk.test', '/admin/customers', ['Kategori'], 'manajer-pelanggan'],
  ['manajer@spk.test', '/admin/criteria', ['Kepentingan'], 'manajer-kriteria'],
  ['manajer@spk.test', '/admin/penilaian-order', ['C3'], 'manajer-penilaian'],
  ['manajer@spk.test', '/admin/products', ['PRD-001'], 'manajer-produk'],
  ['manajer@spk.test', '/admin/laporan', ['Laporan'], 'manajer-laporan'],
  ['manajer@spk.test', '/admin/jalankan-perhitungan', ['Perhitungan'], 'manajer-jalankan'],
  ['pimpinan@spk.test', '/admin', ['Diperkirakan telat'], 'pimpinan-dasbor'],
  ['pimpinan@spk.test', '/admin/weight-surveys', ['Survei bobot contoh'], 'pimpinan-survei'],
  ['pimpinan@spk.test', '/admin/weight-surveys/1', ['Hasil survei'], 'pimpinan-survei-detail'],
  ['supervisor@spk.test', '/admin/weight-surveys', [], 'supervisor-survei-dilarang', 0, 403],
  ['supervisor@spk.test', '/admin', ['Diperkirakan telat'], 'supervisor-dasbor'],
  ['supervisor@spk.test', '/admin/production-orders', ['Perkiraan selesai'], 'supervisor-order'],
  ['supervisor@spk.test', '/admin/hasil-harian', ['Catat hasil'], 'supervisor-hasil-harian'],
  ['supervisor@spk.test', '/admin/stage-attendances', ['Stitching'], 'supervisor-kehadiran'],
  ['admin@spk.test', '/admin', ['Dasbor'], 'admin-dasbor'],
  ['admin@spk.test', '/admin/materials', ['Kulit'], 'admin-bahan'],
  ['admin@spk.test', '/admin/pengaturan', ['Wajib lengkap sebelum diajukan', 'Jam kerja'], 'admin-pengaturan'],
];

const GALAT = /Server Error|Whoops|ErrorException|QueryException|TypeError|Undefined (variable|array key|property)|Call to undefined|Attempt to read property|SQLSTATE|Internal Server Error/i;

async function masuk(browser, email) {
  const context = await browser.newContext({ viewport: { width: 1600, height: 1000 }, locale: 'id-ID' });
  const page = await context.newPage();
  await page.goto(BASE + '/admin/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await page.click('button[type=submit]');
  await page.waitForURL(/\/admin$/);
  return { context, page };
}

(async () => {
  const browser = await chromium.launch(opsiPeramban());
  const sesi = {};
  let gagal = 0;

  for (const [email, alamat0, harusAda, nama, lebarLayar = 1600, statusDiharapkan = 200] of HALAMAN) {
    const alamat = alamat0.replace('EVAL', process.env.EVAL_ID || '1');
    if (!sesi[email]) {
      sesi[email] = await masuk(browser, email);
      await sesi[email].page.waitForTimeout(500);
    }
    const page = sesi[email].page;
    const galatKonsol = [];
    const dengar = (m) => { if (m.type() === 'error') galatKonsol.push(m.text()); };
    page.on('console', dengar);
    await page.setViewportSize({ width: lebarLayar || 1600, height: 1000 });
    const respons = await page.goto(BASE + alamat, { waitUntil: 'load' });
    await page.waitForTimeout(2500);
    page.off('console', dengar);

    const badan = await page.locator('body').innerText();
    const masalah = [];
    if (!respons || respons.status() !== statusDiharapkan) masalah.push('status ' + (respons ? respons.status() : 'tidak ada') + ', seharusnya ' + statusDiharapkan);
    if (statusDiharapkan === 200 && GALAT.test(badan)) masalah.push('teks galat: ' + (badan.match(GALAT) || [''])[0]);
    for (const teks of harusAda) {
      if (!badan.includes(teks)) masalah.push('tidak ada teks "' + teks + '"');
    }
    const lebar = await page.evaluate(() => ({ s: document.documentElement.scrollWidth, c: document.documentElement.clientWidth }));
    if (lebar.s > lebar.c + 2) masalah.push('melebihi lebar layar ' + lebar.s + ' > ' + lebar.c);
    const kosong = badan.replace(/\s+/g, ' ').trim().length < 80;
    if (kosong && statusDiharapkan === 200) masalah.push('halaman nyaris kosong');

    await page.screenshot({ path: path.join(KELUAR, nama + '.png'), fullPage: false });
    console.log(masalah.length ? 'GAGAL' : 'ok   ', email.split('@')[0].padEnd(10), alamat.padEnd(32), masalah.join(' | '));
    if (galatKonsol.length) console.log('       konsol:', galatKonsol.slice(0, 3).join(' || ').slice(0, 300));
    if (masalah.length) gagal++;
  }

  await browser.close();
  console.log(gagal === 0 ? 'SEMUA HALAMAN LOLOS' : gagal + ' halaman bermasalah');
  process.exit(gagal === 0 ? 0 : 1);
})();
