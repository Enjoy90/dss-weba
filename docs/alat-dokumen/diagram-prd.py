# Menggambar lima diagram PRD DSS (hitam putih) untuk disisipkan ke docx.
import os

import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt
from matplotlib.patches import FancyArrowPatch, FancyBboxPatch, Ellipse, Polygon

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'gambar-prd')
os.makedirs(OUT, exist_ok=True)

INK = '#1a1a1a'
GRAY = '#6b6b6b'
FILL = '#f2f2f2'
WHITE = '#ffffff'
plt.rcParams['font.family'] = 'DejaVu Sans'


def box(ax, cx, cy, w, h, text, title=None, fill=WHITE, fs=9, align='center'):
    ax.add_patch(FancyBboxPatch((cx - w / 2, cy - h / 2), w, h, boxstyle='round,pad=0.02,rounding_size=0.06',
                                linewidth=1.1, edgecolor=INK, facecolor=fill, zorder=2))
    if title:
        ax.plot([cx - w / 2, cx + w / 2], [cy + h / 2 - 0.34, cy + h / 2 - 0.34], color=INK, lw=0.9, zorder=3)
        ax.text(cx, cy + h / 2 - 0.17, title, ha='center', va='center', fontsize=fs + 0.5, fontweight='bold', color=INK, zorder=3)
        ax.text(cx, cy + h / 2 - 0.34 - (h - 0.34) / 2, text, ha=('left' if align == 'left' else 'center'),
                va='center', fontsize=fs, color=INK, zorder=3,
                x_=None) if False else ax.text(cx if align == 'center' else cx - w / 2 + 0.12, cy + h / 2 - 0.34 - (h - 0.34) / 2,
                                                text, ha=align, va='center', fontsize=fs, color=INK, zorder=3)
    else:
        ax.text(cx if align == 'center' else cx - w / 2 + 0.12, cy, text, ha=align, va='center', fontsize=fs, color=INK, zorder=3)


def oval(ax, cx, cy, w, h, text, fs=9, fill=WHITE):
    ax.add_patch(Ellipse((cx, cy), w, h, linewidth=1.1, edgecolor=INK, facecolor=fill, zorder=2))
    ax.text(cx, cy, text, ha='center', va='center', fontsize=fs, color=INK, zorder=3)


def diamond(ax, cx, cy, w, h, text, fs=8.5):
    ax.add_patch(Polygon([(cx, cy + h / 2), (cx + w / 2, cy), (cx, cy - h / 2), (cx - w / 2, cy)],
                         closed=True, linewidth=1.1, edgecolor=INK, facecolor=FILL, zorder=2))
    ax.text(cx, cy, text, ha='center', va='center', fontsize=fs, color=INK, zorder=3)


def arrow(ax, x1, y1, x2, y2, label=None, style='-|>', color=INK, ls='-', rad=0.0, fs=8):
    ax.add_patch(FancyArrowPatch((x1, y1), (x2, y2), arrowstyle=style, mutation_scale=12,
                                 linewidth=1.0, color=color, linestyle=ls, zorder=1,
                                 connectionstyle=f'arc3,rad={rad}'))
    if label:
        ax.text((x1 + x2) / 2, (y1 + y2) / 2, label, ha='center', va='center', fontsize=fs,
                color=color, zorder=4, bbox=dict(boxstyle='round,pad=0.12', fc=WHITE, ec='none'))


def line(ax, x1, y1, x2, y2, label=None, color=GRAY, fs=8):
    ax.plot([x1, x2], [y1, y2], color=color, lw=0.9, zorder=1)
    if label:
        ax.text((x1 + x2) / 2, (y1 + y2) / 2, label, ha='center', va='center', fontsize=fs,
                color=INK, zorder=4, bbox=dict(boxstyle='round,pad=0.1', fc=WHITE, ec='none'))


def actor(ax, cx, cy, label):
    ax.add_patch(plt.Circle((cx, cy + 0.42), 0.12, fill=False, ec=INK, lw=1.1, zorder=3))
    ax.plot([cx, cx], [cy + 0.3, cy - 0.12], color=INK, lw=1.1, zorder=3)
    ax.plot([cx - 0.2, cx + 0.2], [cy + 0.16, cy + 0.16], color=INK, lw=1.1, zorder=3)
    ax.plot([cx, cx - 0.16], [cy - 0.12, cy - 0.4], color=INK, lw=1.1, zorder=3)
    ax.plot([cx, cx + 0.16], [cy - 0.12, cy - 0.4], color=INK, lw=1.1, zorder=3)
    ax.text(cx, cy - 0.56, label, ha='center', va='center', fontsize=9, fontweight='bold', color=INK, zorder=3)


def save(fig, name):
    fig.savefig(os.path.join(OUT, name), dpi=200, bbox_inches='tight', facecolor=WHITE, pad_inches=0.15)
    plt.close(fig)


def new(w, h):
    fig, ax = plt.subplots(figsize=(w, h))
    ax.set_xlim(0, 10)
    ax.set_aspect('equal')
    ax.axis('off')
    return fig, ax


# ---------------------------------------------------------------- 1. Flowchart
def flowchart():
    fig, ax = plt.subplots(figsize=(7.8, 15))
    ax.set_xlim(0, 10)
    ax.set_ylim(0, 29)
    ax.set_aspect('auto')
    ax.axis('off')
    xc = 4.2
    bw, bh, dw, dh = 4.6, 1.15, 3.6, 1.35
    steps = [
        ('o', 'Mulai'),
        ('p', 'Input atau impor data order'),
        ('p', 'Lengkapi nilai penilaian order\n(otomatis: C1, C2, C6, C7; manual: C3, C4, C5)'),
        ('d', 'Total bobot = 1 ?'),
        ('d', 'Ada order aktif ?'),
        ('p', 'Konversi nilai asli ke skala 1..5'),
        ('p', 'Normalisasi: r = x / maks kolom'),
        ('p', 'Hitung skor V = jumlah (bobot x r)'),
        ('p', 'Urutkan skor, lalu susun peringkat akhir:\nterkunci, eskalasi, biasa'),
        ('p', 'Simpan sebagai Evaluasi (tidak dapat diubah)'),
        ('d', 'Penyesuaian manual ?'),
        ('d', 'Persetujuan Pimpinan wajib ?'),
        ('p', 'Terapkan prioritas:\nN order Antri teratas = Prioritas Utama'),
        ('p', 'Tampil di dasbor, cetak / unduh laporan'),
        ('o', 'Selesai'),
    ]
    gap = 1.95
    pos = {}
    y = 28
    for i, (kind, text) in enumerate(steps):
        pos[i] = y
        if kind == 'o':
            oval(ax, xc, y, 2.4, 1.0, text)
        elif kind == 'p':
            box(ax, xc, y, bw, bh, text, fs=8.5)
        else:
            diamond(ax, xc, y, dw, dh, text, fs=8.5)
        y -= gap

    def half(i):
        return 0.5 if steps[i][0] == 'o' else (bh / 2 if steps[i][0] == 'p' else dh / 2)

    for i in range(len(steps) - 1):
        arrow(ax, xc, pos[i] - half(i), xc, pos[i + 1] + half(i + 1))
    # label ya pada jalur utama setelah dua diamond
    ax.text(xc + 0.33, (pos[3] - half(3) + pos[4] + half(4)) / 2, 'ya', fontsize=8, ha='left', color=INK)
    ax.text(xc + 0.33, (pos[4] - half(4) + pos[5] + half(5)) / 2, 'ya', fontsize=8, ha='left', color=INK)
    ax.text(xc + 0.33, (pos[10] - half(10) + pos[11] + half(11)) / 2, 'tidak', fontsize=8, ha='left', color=INK)
    ax.text(xc + 0.33, (pos[11] - half(11) + pos[12] + half(12)) / 2, 'tidak', fontsize=8, ha='left', color=INK)
    # cabang: bobot tidak -> perbaiki -> loop ke Lengkapi
    box(ax, 8.4, pos[3], 2.6, 0.95, 'Perbaiki /\nnormalisasi bobot', fs=8)
    arrow(ax, xc + dw / 2, pos[3], 8.4 - 1.3, pos[3], 'tidak')
    arrow(ax, 8.4, pos[3] + 0.48, 8.4, pos[2], color=GRAY)
    arrow(ax, 8.4, pos[2], xc + bw / 2, pos[2], color=GRAY)
    # order aktif tidak -> berhenti
    box(ax, 8.4, pos[4], 2.5, 0.9, 'Berhenti, beri pesan', fs=8)
    arrow(ax, xc + dw / 2, pos[4], 8.4 - 1.25, pos[4], 'tidak')
    # penyesuaian manual ya -> ubah peringkat, kembali ke persetujuan
    box(ax, 8.4, pos[10], 2.6, 0.95, 'Ubah peringkat\n+ alasan', fs=8)
    arrow(ax, xc + dw / 2, pos[10], 8.4 - 1.3, pos[10], 'ya')
    # persetujuan ya -> pimpinan setujui
    box(ax, 8.4, pos[11], 2.6, 0.95, 'Pimpinan setujui\natau tolak', fs=8)
    arrow(ax, xc + dw / 2, pos[11], 8.4 - 1.3, pos[11], 'ya')
    save(fig, 'flowchart.png')


# ------------------------------------------------------------- 2. Deployment
def deployment():
    fig, ax = new(7.6, 8.2)
    ax.set_ylim(0, 13)
    box(ax, 5, 12, 6.4, 1.1, 'PC / Laptop / Ponsel  +  Peramban\n(Chrome, Edge, Firefox)', title='Pengguna', fs=8.5)
    arrow(ax, 5, 11.45, 5, 10.7, 'HTTPS (443)')
    # server boundary
    ax.add_patch(FancyBboxPatch((0.6, 1.1), 8.8, 9.3, boxstyle='round,pad=0.02,rounding_size=0.1',
                                linewidth=1.3, edgecolor=INK, facecolor='#fbfbfb', zorder=0))
    ax.text(5, 10.05, 'Server Hosting cPanel', ha='center', va='center', fontsize=10, fontweight='bold', color=INK)
    box(ax, 5, 8.6, 7.2, 1.15, 'public_html/  ->  index.php, aset publik', title='Web server (LiteSpeed / Apache)', fs=8.5)
    arrow(ax, 5, 8.0, 5, 7.25, 'memanggil')
    box(ax, 5, 6.1, 7.2, 1.3, 'Aplikasi Laravel + Filament\nfolder aplikasi dan .env di luar folder publik', title='PHP 8.3', fs=8.5)
    arrow(ax, 3.4, 5.45, 3.4, 4.35, 'koneksi lokal')
    box(ax, 3.4, 3.7, 3.8, 1.1, 'MySQL / MariaDB', title='Basis data', fs=8.5)
    box(ax, 7.0, 3.7, 3.4, 1.3, 'Setiap hari 06.00\nphp artisan schedule:run', title='Cron Job cPanel', fs=8)
    arrow(ax, 7.0, 4.35, 7.0, 5.45, 'evaluasi terjadwal', color=GRAY)
    ax.text(5, 1.7, 'APP_DEBUG mati  |  migrasi lewat Cron  |  tanpa akses terminal', ha='center', va='center',
            fontsize=8, style='italic', color=GRAY)
    save(fig, 'deployment.png')


# ------------------------------------------------------------- 3. Use case
def usecase():
    fig, ax = plt.subplots(figsize=(8.4, 11))
    ax.set_xlim(0, 12)
    ax.set_ylim(0, 24)
    ax.set_aspect('auto')
    ax.axis('off')
    ax.add_patch(FancyBboxPatch((3.1, 0.6), 5.8, 22.8, boxstyle='round,pad=0.02', linewidth=1.3,
                                edgecolor=INK, facecolor='#fcfcfc', zorder=0))
    ax.text(6.0, 22.9, 'SPK Prioritas Produksi', ha='center', fontsize=10.5, fontweight='bold', color=INK)
    uc = [
        ('UC01 Masuk', 'ALL'), ('UC02 Ubah Profil', 'ALL'),
        ('UC03 Kelola Pengguna', 'A'), ('UC20 Lihat Log', 'A'), ('UC21 Pengaturan', 'A'),
        ('UC04 Kelola Pelanggan', 'M'), ('UC05 Kelola Produk', 'M'), ('UC06 Kelola Order', 'M'),
        ('UC08 Impor Order', 'M'), ('UC09 Kriteria & Bobot', 'M'), ('UC10 Skala Nilai', 'M'),
        ('UC11 Isi Penilaian', 'M'), ('UC12 Jalankan SAW', 'M'), ('UC14 Sesuaikan Peringkat', 'M'),
        ('UC16 Terapkan Prioritas', 'M'), ('UC17 Bandingkan Evaluasi', 'M'),
        ('UC23 Kunci / Lepas Kunci', 'M'), ('UC24 Pantau Order Tertahan', 'M'),
        ('UC07 Perbarui Progres', 'S'), ('UC13 Tinjau Hasil', 'S'), ('UC18 Lihat Dasbor', 'S'),
        ('UC19 Laporan', 'S'), ('UC15 Setujui / Tolak', 'P'), ('UC22 Terima Notifikasi', 'P'),
    ]
    n = len(uc)
    top, bot = 22.0, 1.4
    ys = [top - (top - bot) * i / (n - 1) for i in range(n)]
    pos = {}
    for (name, _), yy in zip(uc, ys):
        oval(ax, 6.0, yy, 3.3, 0.82, name, fs=7.6)
        pos[name] = yy
    actors = {
        'A': ('Admin', 1.2, 20.5), 'M': ('Manajer\nProduksi', 1.2, 12), 'S': ('Supervisor', 1.2, 4.5),
        'P': ('Pimpinan', 10.8, 10), 'SYS': ('Sistem\n(penjadwal)', 10.8, 3.0),
    }
    apos = {}
    for k, (lbl, x, yy) in actors.items():
        actor(ax, x, yy, lbl)
        apos[k] = (x, yy)
    side = {'A': 'L', 'M': 'L', 'S': 'L', 'P': 'R', 'SYS': 'R'}
    for name, owner in uc:
        yy = pos[name]
        targets = []
        if owner == 'ALL':
            targets = ['M']
        else:
            targets = [owner]
        for t in targets:
            ax_, ay = apos[t]
            ex = 6.0 - 1.65 if side[t] == 'L' else 6.0 + 1.65
            line(ax, ax_ + (0.25 if side[t] == 'L' else -0.25), ay, ex, yy)
    # extra: UC12 to Sistem, UC15/UC09/UC14/UC16/UC13/UC18/UC19/UC22 to Pimpinan
    line(ax, apos['S'][0] + 0.25, apos['S'][1], 6.0 - 1.65, pos['UC24 Pantau Order Tertahan'], color='#b0b0b0')
    for name in ['UC12 Jalankan SAW']:
        line(ax, apos['SYS'][0] - 0.25, apos['SYS'][1], 6.0 + 1.65, pos[name], color='#b0b0b0')
    for name in ['UC09 Kriteria & Bobot', 'UC14 Sesuaikan Peringkat', 'UC16 Terapkan Prioritas',
                 'UC13 Tinjau Hasil', 'UC18 Lihat Dasbor', 'UC19 Laporan',
                 'UC23 Kunci / Lepas Kunci', 'UC24 Pantau Order Tertahan']:
        line(ax, apos['P'][0] - 0.25, apos['P'][1], 6.0 + 1.65, pos[name], color='#b0b0b0')
    save(fig, 'usecase.png')


# ------------------------------------------------------------------ 4. ERD dan 5. LRS
# Satu rancangan tata letak dipakai untuk keduanya: (kolom, baris) di kisi, judul dan isi untuk ERD dan LRS.
ENTITAS = {
    'cust': ((0, 0), 'PELANGGAN', ['id (PK)', 'kode', 'nama', 'kategori urgensi', 'aktif'], 'customers', ['PK id', 'code', 'name', 'urgency_level', 'urgency_overridden'], False),
    'order': ((1, 0), 'ORDER PRODUKSI', ['id (PK)', 'nomor', 'jumlah', 'tenggat', 'status'], 'production_orders', ['PK id', 'number', 'FK customer_id', 'FK product_id', 'deadline_date', 'status'], True),
    'hasil': ((2, 0), 'HASIL PRODUKSI', ['id (PK)', 'tanggal', 'jumlah pasang'], 'production_outputs', ['PK id', 'FK production_order_id', 'FK production_stage_id', 'output_date', 'quantity'], True),
    'tahap': ((3, 0), 'TAHAP PRODUKSI', ['id (PK)', 'kode', 'nama', 'urutan'], 'production_stages', ['PK id', 'code', 'name', 'sort'], False),
    'hadir': ((4, 0), 'KEHADIRAN TAHAP', ['id (PK)', 'tanggal', 'jumlah hadir'], 'stage_attendances', ['PK id', 'FK production_stage_id', 'work_date', 'workers_present'], False),
    'prod': ((1, 1), 'PRODUK', ['id (PK)', 'kode', 'nama', 'harga', 'aktif'], 'products', ['PK id', 'code', 'name', 'unit_price'], False),
    'wb': ((2, 1), 'WAKTU BAKU', ['id (PK)', 'menit per pasang'], 'product_stage_times', ['PK id', 'FK product_id', 'FK production_stage_id', 'minutes_per_unit'], False),
    'item': ((1, -1), 'ITEM EVALUASI', ['id (PK)', 'skor', 'peringkat', 'perkiraan selesai'], 'evaluation_items', ['PK id', 'FK evaluation_id', 'FK production_order_id', 'score', 'final_rank', 'estimate'], True),
    'ev': ((2, -1), 'EVALUASI', ['id (PK)', 'nama', 'waktu', 'pemicu', 'status'], 'evaluations', ['PK id', 'name', 'status', 'FK evaluated_by', 'FK approved_by'], False),
    'penil': ((0, 1), 'PENILAIAN', ['id (PK)', 'nilai asli', 'sumber', 'waktu'], 'assessments', ['PK id', 'FK production_order_id', 'FK criterion_id', 'raw_value'], True),
    'krit': ((0, 2), 'KRITERIA', ['id (PK)', 'kode', 'nama', 'arah', 'bobot'], 'criteria', ['PK id', 'code', 'value_source', 'importance', 'weight'], False),
    'skala': ((0, 3), 'SKALA KRITERIA', ['id (PK)', 'skor 1..5', 'batas bawah', 'batas atas'], 'criterion_scales', ['PK id', 'FK criterion_id', 'score', 'lower_bound', 'upper_bound'], False),
    'dbahan': ((1, 2), 'DAFTAR BAHAN', ['id (PK)', 'jumlah per pasang'], 'product_materials', ['PK id', 'FK product_id', 'FK material_id', 'FK production_stage_id', 'quantity_per_unit'], False),
    'bahan': ((2, 2), 'BAHAN BAKU', ['id (PK)', 'kode', 'nama', 'lead time', 'stok minimum'], 'materials', ['PK id', 'code', 'lead_time_days', 'minimum_stock', 'stock_quantity'], False),
    'mutasi': ((3, 2), 'MUTASI STOK', ['id (PK)', 'jenis', 'jumlah', 'tanggal'], 'material_movements', ['PK id', 'FK material_id', 'FK production_output_id', 'type', 'quantity'], False),
    'jaw': ((1, 3), 'JAWABAN SURVEI', ['id (PK)', 'kepentingan 1..5'], 'weight_survey_answers', ['PK id', 'FK respondent_id', 'FK criterion_id', 'importance'], False),
    'resp': ((2, 3), 'RESPONDEN', ['id (PK)', 'nama', 'jabatan'], 'weight_survey_respondents', ['PK id', 'FK weight_survey_id', 'name', 'position'], False),
    'survei': ((3, 3), 'SURVEI BOBOT', ['id (PK)', 'nama', 'tanggal', 'status'], 'weight_surveys', ['PK id', 'name', 'survey_date', 'status'], False),
}

# (sisi satu, sisi banyak, label)
HUBUNGAN = [
    ('cust', 'order', ''), ('prod', 'order', ''), ('order', 'penil', ''), ('krit', 'penil', ''),
    ('krit', 'skala', ''), ('ev', 'item', ''), ('order', 'item', ''), ('order', 'hasil', ''), ('tahap', 'hasil', ''),
    ('tahap', 'hadir', ''), ('prod', 'wb', ''), ('tahap', 'wb', ''), ('prod', 'dbahan', ''), ('bahan', 'dbahan', ''),
    ('bahan', 'mutasi', ''), ('hasil', 'mutasi', ''), ('survei', 'resp', ''), ('resp', 'jaw', ''), ('krit', 'jaw', ''),
]


def kisi(lrs_mode):
    fig, ax = new(13.5, 12.5)
    gx, gy = 5.6, 3.6
    ax.set_xlim(-2.4, 4 * gx + 2.4)
    ax.set_ylim(-3 * gy - 2.2, gy + 2.2)
    kotak = {}
    for kunci, (pos, judul_e, isi_e, judul_l, isi_l, tebal) in ENTITAS.items():
        judul, isi = (judul_l, isi_l) if lrs_mode else (judul_e, isi_e)
        w = 4.2 if lrs_mode else 3.7
        h = 0.5 + 0.32 * len(isi) + 0.4
        cx, cy = pos[0] * gx, -pos[1] * gy
        box(ax, cx, cy, w, h, '\n'.join(isi), title=judul, fill=FILL if tebal else WHITE, fs=7.1, align='left')
        kotak[kunci] = (cx, cy, w, h)

    def tepi(k, tx, ty):
        cx, cy, w, h = kotak[k]
        dx, dy = tx - cx, ty - cy
        skala = min((w / 2) / abs(dx) if dx else 1e9, (h / 2) / abs(dy) if dy else 1e9)
        return cx + dx * skala, cy + dy * skala

    for satu, banyak, label in HUBUNGAN:
        a, b = kotak[satu], kotak[banyak]
        x1, y1 = tepi(satu, b[0], b[1])
        x2, y2 = tepi(banyak, a[0], a[1])
        ax.plot([x1, x2], [y1, y2], color=GRAY, lw=0.9, zorder=1)
        panjang = max(((x2 - x1) ** 2 + (y2 - y1) ** 2) ** 0.5, 1e-6)
        ux, uy = (x2 - x1) / panjang, (y2 - y1) / panjang
        for (px, py, t) in ((x1 + ux * 0.38, y1 + uy * 0.38, '1'), (x2 - ux * 0.38, y2 - uy * 0.38, 'M')):
            ax.text(px, py, t, fontsize=8, ha='center', va='center', color=INK, zorder=5,
                    bbox=dict(boxstyle='round,pad=0.08', fc=WHITE, ec='none'))
        if label:
            ax.text((x1 + x2) / 2, (y1 + y2) / 2, label, fontsize=7.5, ha='center', va='center', color=INK, zorder=4,
                    bbox=dict(boxstyle='round,pad=0.1', fc=WHITE, ec='none'))
    return fig


def erd():
    save(kisi(False), 'erd.png')


def lrs():
    save(kisi(True), 'lrs.png')


flowchart()
deployment()
usecase()
erd()
lrs()
print('selesai:', sorted(os.listdir(OUT)))
