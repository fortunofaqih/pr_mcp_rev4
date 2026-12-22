<?php
/** Mencatat pembayaran PRB. Saat lunas, catat item ke Buku Realisasi tanpa mutasi stok. */
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

function kembaliFinance($msg) {
    header('Location: finance_prb_pembayaran.php?pesan=' . urlencode($msg));
    exit;
}

if (($_SESSION['status'] ?? '') !== 'login' || !in_array($_SESSION['role'] ?? '', ['finance', 'administrator'], true)) {
    http_response_code(403);
    exit('Akses ditolak.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('POST wajib.');
}
$token = $_POST['csrf_prb_finance'] ?? '';
if (!is_string($token) || empty($_SESSION['csrf_prb_finance']) || !hash_equals($_SESSION['csrf_prb_finance'], $token)) {
    kembaliFinance('Token keamanan tidak valid. Refresh halaman.');
}
$id = filter_var($_POST['id_request'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$referensi = $_POST['referensi_bayar'] ?? '';
$catatan = $_POST['catatan'] ?? '';
if (!$id || !is_string($referensi) || trim($referensi) === '' || strlen(trim($referensi)) > 150 || !is_string($catatan)) {
    kembaliFinance('Cash / Transfer wajib diisi dengan referensi yang valid.');
}
$referensi = trim($referensi);
$catatan = trim($catatan);
$username = trim((string)($_SESSION['username'] ?? ''));
if ($username === '') {
    kembaliFinance('Username Finance tidak tersedia. Silakan login kembali.');
}

// Semua SQL variabel numerik divalidasi, sedangkan teks diikat ke prepared statement.
function prbFinanceQuery($db, $sql) {
    $result = mysqli_query($db, $sql);
    if ($result === false) {
        throw new RuntimeException(mysqli_error($db));
    }
    return $result;
}

$transactionOpen = false;
try {
    if (!mysqli_begin_transaction($koneksi)) {
        throw new RuntimeException('Gagal memulai transaksi pembayaran.');
    }
    $transactionOpen = true;
    prbFinanceQuery($koneksi, "SELECT id_request FROM tr_prb_pembayaran WHERE id_request=$id FOR UPDATE");
    $q = prbFinanceQuery($koneksi, "SELECT b.*, r.status_request, r.void_by, r.status_approval, r.kategori_pr, r.nama_pembeli, r.jenis_prb, r.metode_bayar_prb, r.nominal_dp_prb
        FROM tr_prb_pembayaran b JOIN tr_request r ON r.id_request=b.id_request
        WHERE b.id_request=$id FOR UPDATE");
    $b = mysqli_fetch_assoc($q);
    if (!$b) {
        throw new DomainException('Tagihan tidak ditemukan.');
    }
    if ($b['kategori_pr'] !== 'BESAR' || $b['status_approval'] !== 'APPROVED' ||
        $b['status_request'] !== 'PROSES' || !empty($b['void_by'])) {
        throw new DomainException('PR tidak valid untuk pembayaran.');
    }
    $stage = $_POST['expected_status'] ?? '';
    if (!in_array($stage,['MENUNGGU_FINANCE','DP_TERBAYAR'],true)||$stage!==$b['status_bayar']) throw new DomainException('Antrean berubah. Muat ulang halaman.');
   require_once __DIR__ . '/../transaksi/prb_alur_common.php';
    $total = (int)round((float)$b['total_tagihan'] * 100);
    $paid = (int)round((float)$b['total_terbayar'] * 100);
    if ($stage==='DP_TERBAYAR') {
        if ($paid<=0 || $paid >= $total || ($b['jenis_prb']!==null && $b['metode_bayar_prb']!=='DP')) throw new DomainException('Data DP tidak valid.');
        $jenis='PELUNASAN'; $jumlah=$total-$paid;
    } else {
        $jenis=$b['jenis_disetujui']; $jumlah=(int)round((float)$b['nominal_disetujui']*100);
        if (!in_array($jenis,['DP','LUNAS','PELUNASAN'],true)) throw new DomainException('Jenis pembayaran tidak valid.');
    }
    if (number_format($jumlah/100,2,'.','') !== ($_POST['expected_nominal'] ?? '')) throw new DomainException('Nominal berubah. Muat ulang halaman.');
    if ($jumlah <= 0 || $paid < 0 || $paid + $jumlah > $total) {
        throw new DomainException('Nominal pembayaran tidak valid.');
    }
    $lunas = ($paid + $jumlah === $total);
    if ($jenis === 'DP' && $lunas) {
        throw new DomainException('DP tidak boleh sekaligus lunas.');
    }
    if ($jenis !== 'DP' && !$lunas) {
        throw new DomainException('Nominal pelunasan tidak mencukupi.');
    }

    // Paket 3: semua pembayaran PRB ban wajib lolos validasi operasional.
    // Header pembayaran sudah terkunci; Paket 2 memakai urutan lock yang sama.
    $ban = ['total'=>0, 'ids'=>[], 'ready'=>true, 'issues'=>[]];
    $cekBan = prbFinanceQuery($koneksi, "SELECT id_detail FROM tr_request_detail
        WHERE id_request=$id AND is_ban=1 AND COALESCE(status_item,'') <> 'REJECTED' FOR UPDATE");
    if (mysqli_num_rows($cekBan) > 0) {
        if (!is_file(__DIR__ . '/prb_ban_finance_common.php') ||
            !is_file(__DIR__ . '/../ban/ban_luar_operasional_common.php')) {
            throw new DomainException('File pendukung validasi ban luar belum lengkap. Hubungi administrator.');
        }
        require_once __DIR__ . '/prb_ban_finance_common.php';
        $ban = prbBanFinanceStatus($koneksi, $id, true);
    }
    if (!$ban['ready']) {
        throw new DomainException('Kelengkapan ban luar belum terpenuhi. ' . implode('; ', $ban['issues']));
    }

    $jumlahBarisBaru = 0;
    $idUserBeli = null;

    $newpaid = number_format(($paid + $jumlah) / 100, 2, '.', '');
    $newstatus = $lunas ? 'LUNAS' : 'DP_TERBAYAR';
    $logaksi = 'BAYAR_' . $jenis;
    $amount = number_format($jumlah / 100, 2, '.', '');
    $stmt = mysqli_prepare($koneksi, "UPDATE tr_prb_pembayaran SET total_terbayar=?, status_bayar=?,
        nominal_disetujui=0, jenis_disetujui=NULL, last_paid_by=?, last_paid_at=NOW()
        WHERE id_request=? AND status_bayar=?");
    if (!$stmt || !mysqli_stmt_bind_param($stmt, 'sssis', $newpaid, $newstatus, $username, $id, $stage) ||
        !mysqli_stmt_execute($stmt) || mysqli_stmt_affected_rows($stmt) !== 1) {
        throw new RuntimeException('Gagal memperbarui status pembayaran.');
    }
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($koneksi, "INSERT INTO tr_prb_pembayaran_log
        (id_request, aksi, nominal, catatan, referensi_bayar, actor) VALUES (?, ?, ?, ?, ?, ?)");
    if (!$stmt || !mysqli_stmt_bind_param($stmt, 'isssss', $id, $logaksi, $amount, $catatan, $referensi, $username) ||
        !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Gagal menyimpan riwayat pembayaran.');
    }
    mysqli_stmt_close($stmt);
    if ($lunas) $jumlahBarisBaru=prbFinalize($koneksi,$id);
    if (!mysqli_commit($koneksi)) {
        throw new RuntimeException('Gagal menyelesaikan transaksi pembayaran.');
    }
    $transactionOpen = false;
    kembaliFinance($lunas
        ? ($b['jenis_prb']==='BARANG' && empty($b['gudang_verified_at']) ? 'Lunas tercatat. Menunggu verifikasi penerimaan Gudang.' : 'Lunas tercatat. Buku Realisasi: '.$jumlahBarisBaru.' item baru.')
        : 'DP tercatat; sisa tagihan dapat dilunasi langsung oleh Finance.');
} catch (Throwable $e) {
    if ($transactionOpen) {
        try { mysqli_rollback($koneksi); } catch (Throwable $ignored) {}
    }
    if (!$e instanceof DomainException) {
        error_log('PRB finance error id=' . $id . ': ' . $e->getMessage());
    }
    kembaliFinance('Pembayaran tidak disimpan: ' . ($e instanceof DomainException
        ? $e->getMessage() : 'Gagal mencatat pembayaran atau Buku Realisasi. Hubungi administrator.'));
}