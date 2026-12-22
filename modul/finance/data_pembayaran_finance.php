<?php
/**
 * Riwayat transaksi pembayaran PRB — Finance.
 * Satu baris per log BAYAR_DP / BAYAR_PELUNASAN / BAYAR_LUNAS.
 * Edit hanya referensi_bayar dan catatan; tidak mengulang proses_bayar.php.
 */
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

$role = $_SESSION['role'] ?? '';
if (($_SESSION['status'] ?? '') !== 'login' ||
    !in_array($role, ['finance', 'administrator', 'manager'], true)) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$bolehEdit = in_array($role, ['finance', 'administrator'], true);
if (empty($_SESSION['csrf_prb_history'])) {
    $_SESSION['csrf_prb_history'] = bin2hex(random_bytes(32));
}

function phEsc($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function phText($v) {
    return is_string($v) ? trim($v) : '';
}
function phDate($v) {
    $v = phText($v);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m)) return '';
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 1000 ? $v : '';
}
function phLen($v) {
    return function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : strlen($v);
}
function phStmt($db, $sql, $types = '', $values = []) {
    $stmt = mysqli_prepare($db, $sql);
    if (!$stmt) throw new RuntimeException(mysqli_error($db));
    if ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) {
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Gagal mengikat parameter.');
    }
    if (!mysqli_stmt_execute($stmt)) {
        $message = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        throw new RuntimeException($message);
    }
    return $stmt;
}
function phRows($db, $sql, $types = '', $values = []) {
    $stmt = phStmt($db, $sql, $types, $values);
    $result = mysqli_stmt_get_result($stmt);
    if (!$result) {
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Gagal mengambil data.');
    }
    $rows = [];
    while ($row = mysqli_fetch_assoc($result)) $rows[] = $row;
    mysqli_free_result($result);
    mysqli_stmt_close($stmt);
    return $rows;
}
function phVersion($row) {
    // Cegah penimpaan perubahan user lain dari form yang sudah lama terbuka.
    return hash('sha256', serialize([
        (string)$row['id_log'], $row['referensi_bayar'], $row['catatan']
    ]));
}
function phEditable($row, $bolehEdit) {
    return $bolehEdit && $row['status_request'] !== 'BATAL' &&
           empty($row['void_by']);
}
function phLink($filters, $extra = []) {
    $query = http_build_query(array_merge($filters, $extra));
    return 'data_pembayaran_finance.php' . ($query !== '' ? '?' . $query : '');
}
function phRedirect($filters, $message, $type = 'success', $extra = []) {
    $_SESSION['prb_history_flash'] = ['message' => $message, 'type' => $type];
    header('Location: ' . phLink($filters, $extra), true, 303);
    exit;
}
function phLabel($aksi) {
    return ['BAYAR_DP'=>'DP', 'BAYAR_PELUNASAN'=>'PELUNASAN', 'BAYAR_LUNAS'=>'FULL BAYAR'][$aksi] ?? $aksi;
}
function phTime($v) {
    $t = $v ? strtotime($v) : false;
    return $t !== false ? date('d/m/Y H:i', $t) : '-';
}

$keyword = phText($_GET['keyword'] ?? '');
if (strlen($keyword) > 400) $keyword = '';
$tglMin = phDate($_GET['tgl_min'] ?? '');
$tglMax = phDate($_GET['tgl_max'] ?? '');
$aksi = phText($_GET['aksi'] ?? '');
$paymentActions = ['BAYAR_DP', 'BAYAR_PELUNASAN', 'BAYAR_LUNAS'];
if (!in_array($aksi, $paymentActions, true)) $aksi = '';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]) ?: 1;
$filters = ['keyword'=>$keyword, 'tgl_min'=>$tglMin, 'tgl_max'=>$tglMax, 'aksi'=>$aksi, 'page'=>$page];

$logSelect = "SELECT l.id_log, l.id_request, l.aksi, l.nominal, l.catatan,
              l.referensi_bayar, l.actor, l.created_at,
              r.no_request, r.status_request, r.void_by,
              r.jenis_prb, po.no_po, ms.nama_supplier, b.status_bayar,
              CASE WHEN UPPER(COALESCE(r.keterangan,'')) LIKE '%USD%'
                OR EXISTS (SELECT 1 FROM tr_request_detail d
                      WHERE d.id_request=r.id_request
                        AND UPPER(COALESCE(d.keterangan,'')) LIKE '%USD%')
                THEN 'USD' ELSE 'Rp' END AS mata_uang
              FROM tr_prb_pembayaran_log l
              JOIN tr_request r ON r.id_request=l.id_request
              LEFT JOIN tr_prb_pembayaran b ON b.id_request=l.id_request
              LEFT JOIN tr_purchase_order po ON po.id_po=(
                  SELECT MAX(px.id_po) FROM tr_purchase_order px WHERE px.id_request=r.id_request
              )
              LEFT JOIN master_supplier ms ON ms.id_supplier=po.id_supplier";
$baseWhere = "r.kategori_pr='BESAR' AND l.aksi IN ('BAYAR_DP','BAYAR_PELUNASAN','BAYAR_LUNAS')";

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$bolehEdit) { http_response_code(403); exit('Akses ditolak.'); }
    $token = $_POST['csrf_prb_history'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_prb_history'], $token)) {
        phRedirect($filters, 'Token keamanan tidak valid. Muat ulang halaman.', 'danger');
    }
    $id = filter_var($_POST['id_log'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $version = $_POST['version'] ?? '';
    $refRaw = $_POST['referensi_bayar'] ?? null;
    $noteRaw = $_POST['catatan'] ?? null;
    $actor = phText($_SESSION['username'] ?? '');
    if (!$id || !is_string($version) || !is_string($refRaw) ||
        !is_string($noteRaw) || $actor === '') {
        phRedirect($filters, 'Data koreksi tidak valid.', 'danger');
    }
    $ref = trim($refRaw);
    $note = trim($noteRaw);
    if (phLen($ref) > 150 || strlen($note) > 65535 ||
        !preg_match('//u', $ref) || !preg_match('//u', $note)) {
        phRedirect($filters, 'Referensi maksimal 150 karakter dan catatan maksimal 65.535 byte UTF-8.', 'danger', ['edit'=>$id]);
    }
    $transaction = false;
    try {
        if (!mysqli_begin_transaction($koneksi)) throw new RuntimeException('Gagal memulai transaksi.');
        $transaction = true;
        // Tidak mengunci/mengubah saldo pembayaran: hanya log dan status PRB untuk izin edit.
        $rows = phRows($koneksi,
            "SELECT l.id_log,l.id_request,l.aksi,l.referensi_bayar,l.catatan,
                    r.status_request,r.void_by
             FROM tr_prb_pembayaran_log l
             JOIN tr_request r ON r.id_request=l.id_request
             WHERE l.id_log=? AND $baseWhere FOR UPDATE", 'i', [$id]);
        $row = $rows[0] ?? null;
        if (!$row || !phEditable($row, $bolehEdit)) {
            throw new DomainException('Transaksi tidak ditemukan atau PRB sudah dibatalkan/void.');
        }
        if (!hash_equals(phVersion($row), $version)) {
            throw new DomainException('Data sudah diubah user lain. Periksa nilai terbaru sebelum menyimpan.');
        }
        // Data lama yang memang belum mempunyai referensi tetap boleh dilengkapi catatannya.
        // Referensi yang sebelumnya terisi tidak boleh dikosongkan.
        if ($ref === '' && trim((string)$row['referensi_bayar']) !== '') {
            throw new DomainException('Referensi Cash / Transfer tidak boleh dikosongkan.');
        }
        $changed = [];
        if ($ref !== (string)$row['referensi_bayar']) $changed[] = 'referensi_bayar';
        if ($note !== (string)$row['catatan']) $changed[] = 'catatan';
        if ($changed) {
            $stmt = phStmt($koneksi,
                "UPDATE tr_prb_pembayaran_log
                 SET referensi_bayar=?, catatan=?
                 WHERE id_log=? AND aksi IN ('BAYAR_DP','BAYAR_PELUNASAN','BAYAR_LUNAS')",
                'ssi', [$ref, $note, $id]);
            $affected = mysqli_stmt_affected_rows($stmt);
            mysqli_stmt_close($stmt);
            if ($affected !== 1) throw new RuntimeException('Log tidak berhasil diperbarui.');
        }
        if (!mysqli_commit($koneksi)) throw new RuntimeException('Gagal menyimpan koreksi.');
        $transaction = false;
        if ($changed) {
            // Jejak operasional pada PHP error log. Tidak menyalin isi catatan/referensi sensitif.
            error_log('PRB payment metadata edited: ' . json_encode([
                'id_log'=>$id, 'id_request'=>$row['id_request'], 'actor'=>$actor,
                'fields'=>$changed, 'edited_at'=>date('c')
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        phRedirect($filters, $changed ? 'Catatan / referensi pembayaran berhasil disimpan.' : 'Tidak ada perubahan.');
    } catch (Throwable $e) {
        if ($transaction) {
            try { mysqli_rollback($koneksi); } catch (Throwable $ignored) {}
        }
        if (!($e instanceof DomainException)) {
            error_log('PRB payment history edit id_log=' . $id . ': ' . $e->getMessage());
        }
        phRedirect($filters, $e instanceof DomainException ? $e->getMessage() :
            'Koreksi tidak disimpan. Hubungi administrator.', 'danger', ['edit'=>$id]);
    }
}

$flash = $_SESSION['prb_history_flash'] ?? null;
unset($_SESSION['prb_history_flash']);
$rows = [];
$edit = null;
$loadError = '';
$hasNext = false;
$pageSize = 50;
try {
    $where = $baseWhere;
    $types = '';
    $values = [];
    if ($tglMin !== '') { $where .= ' AND l.created_at >= ?'; $types .= 's'; $values[] = $tglMin . ' 00:00:00'; }
    if ($tglMax !== '') { $where .= ' AND l.created_at <= ?'; $types .= 's'; $values[] = $tglMax . ' 23:59:59'; }
    if ($aksi !== '') { $where .= ' AND l.aksi=?'; $types .= 's'; $values[] = $aksi; }
    if ($keyword !== '') {
        $where .= " AND (r.no_request LIKE ? OR po.no_po LIKE ? OR ms.nama_supplier LIKE ?
                         OR l.referensi_bayar LIKE ? OR l.catatan LIKE ? OR l.actor LIKE ?)";
        $types .= 'ssssss';
        $values = array_merge($values, array_fill(0, 6, '%' . $keyword . '%'));
    }
    if ($tglMin !== '' && $tglMax !== '' && $tglMin > $tglMax) {
        $loadError = 'Tanggal mulai tidak boleh melebihi tanggal akhir.';
    } else {
        $rows = phRows($koneksi, "$logSelect WHERE $where ORDER BY l.created_at DESC,l.id_log DESC LIMIT ? OFFSET ?",
            $types . 'ii', array_merge($values, [$pageSize + 1, ($page-1)*$pageSize]));
        $hasNext = count($rows) > $pageSize;
        if ($hasNext) array_pop($rows);
    }
    $editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($editId && $bolehEdit) {
        $found = phRows($koneksi, "$logSelect WHERE $baseWhere AND l.id_log=?", 'i', [$editId]);
        if ($found && phEditable($found[0], $bolehEdit)) $edit = $found[0];
        else $loadError = 'Transaksi tidak ditemukan atau tidak dapat diedit.';
    }
} catch (Throwable $e) {
    error_log('PRB payment history load: ' . $e->getMessage());
    $rows = [];
    $edit = null;
    $loadError = 'Gagal memuat data pembayaran. Hubungi administrator.';
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Data Pembayaran PRB — Finance</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
body{background:#f4f6f9;font-family:system-ui,sans-serif;color:#263247}
.bar{background:#1e3a8a;color:#fff}
.card{border:0;border-radius:12px;box-shadow:0 4px 16px #0001}
.table th{font-size:.78rem;white-space:nowrap;background:#edf2ff;color:#1e3a8a;position:sticky;top:0;z-index:1}
.table td{font-size:.85rem;vertical-align:top}
.cell-note{min-width:210px;max-width:340px;white-space:pre-wrap;overflow-wrap:anywhere}
.cell-ref{min-width:150px;max-width:230px;overflow-wrap:anywhere}
.cell-supplier{min-width:180px}
.table-frame{max-height:70vh;overflow:auto}
.money{white-space:nowrap;font-variant-numeric:tabular-nums}
</style>
</head>
<body>
<header class="bar px-3 py-3 mb-4">
<div class="container-fluid d-flex flex-wrap align-items-center justify-content-between gap-2">
<strong><i class="fas fa-wallet me-2"></i>FINANCE — DATA PEMBAYARAN PRB</strong>
<div class="d-flex gap-2 flex-wrap">
<a class="btn btn-light btn-sm" href="finance_prb_pembayaran.php"><i class="fas fa-list me-1"></i>Antrean Pembayaran</a>
<a class="btn btn-outline-light btn-sm" href="../../index.php">Kembali</a>
</div>
</div>
</header>
<main class="container-fluid px-3 px-lg-4 pb-4">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
<div><h1 class="h4 mb-1 fw-bold">Riwayat Pembayaran</h1>
<div class="text-muted small">Catatan transaksi DP, pelunasan, dan pembayaran penuh.</div></div>
<?php if (!$bolehEdit): ?><span class="badge bg-secondary">Akses baca saja</span><?php endif; ?>
</div>
<?php if ($flash): ?>
<div role="alert" class="alert alert-<?= ($flash['type'] ?? '') === 'danger' ? 'danger' : 'success' ?>"><?= phEsc($flash['message'] ?? '') ?></div>
<?php endif; ?>
<?php if ($loadError !== ''): ?><div class="alert alert-danger" role="alert"><?= phEsc($loadError) ?></div><?php endif; ?>

<?php if ($edit): ?>
<section class="card mb-3" id="edit-pembayaran">
<div class="card-body p-3 p-lg-4">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
<h2 class="h5 mb-0">Edit Catatan Pembayaran</h2>
<a class="btn btn-outline-secondary btn-sm" href="<?= phEsc(phLink($filters)) ?>">Batal</a>
</div>
<div class="row g-2 small bg-light rounded p-3 mb-3">
<div class="col-md-3"><b>No. PRB</b><div><?= phEsc($edit['no_request']) ?></div></div>
<div class="col-md-3"><b>Jenis Pembayaran</b><div><?= phEsc(phLabel($edit['aksi'])) ?></div></div>
<div class="col-md-3"><b>Nominal (tidak dapat diedit)</b><div class="money"><?= phEsc($edit['mata_uang']) ?> <?= number_format((float)$edit['nominal'],2,',','.') ?></div></div>
<div class="col-md-3"><b>Tanggal / Finance</b><div><?= phEsc(phTime($edit['created_at'])) ?> · <?= phEsc($edit['actor']) ?></div></div>
</div>
<form method="POST" action="<?= phEsc(phLink($filters, ['edit'=>$edit['id_log']])) ?>">
<input type="hidden" name="csrf_prb_history" value="<?= phEsc($_SESSION['csrf_prb_history']) ?>">
<input type="hidden" name="id_log" value="<?= phEsc($edit['id_log']) ?>">
<input type="hidden" name="version" value="<?= phEsc(phVersion($edit)) ?>">
<div class="mb-3"><label for="referensi_bayar" class="form-label fw-semibold">Cash / Transfer</label>
<input id="referensi_bayar" name="referensi_bayar" class="form-control" maxlength="150" <?= trim((string)$edit['referensi_bayar']) !== '' ? 'required' : '' ?>
value="<?= phEsc($edit['referensi_bayar']) ?>"></div>
<div class="mb-3"><label for="catatan" class="form-label fw-semibold">Catatan Finance</label>
<textarea id="catatan" name="catatan" class="form-control" rows="4" maxlength="16000"><?= phEsc($edit['catatan']) ?></textarea></div>
<p class="small text-muted mb-3">Koreksi tidak mengubah nominal, status, tanggal pembayaran asli, stok, atau Buku Pembelian.</p>
<button class="btn btn-primary" type="submit"><i class="fas fa-save me-1"></i>Simpan Perubahan</button>
</form>
</div>
</section>
<?php endif; ?>

<section class="card mb-3">
<div class="card-body">
<form method="GET" action="data_pembayaran_finance.php" class="row g-2 align-items-end">
<div class="col-12 col-lg-4"><label for="keyword" class="form-label small fw-semibold">Pencarian</label>
<input id="keyword" name="keyword" class="form-control form-control-sm" value="<?= phEsc($keyword) ?>" placeholder="No. PRB, PO, supplier, referensi, catatan, petugas" maxlength="100"></div>
<div class="col-6 col-lg-2"><label for="tgl_min" class="form-label small fw-semibold">Tanggal mulai</label>
<input type="date" id="tgl_min" name="tgl_min" class="form-control form-control-sm" value="<?= phEsc($tglMin) ?>"></div>
<div class="col-6 col-lg-2"><label for="tgl_max" class="form-label small fw-semibold">Tanggal akhir</label>
<input type="date" id="tgl_max" name="tgl_max" class="form-control form-control-sm" value="<?= phEsc($tglMax) ?>"></div>
<div class="col-12 col-lg-2"><label for="aksi" class="form-label small fw-semibold">Jenis pembayaran</label>
<select id="aksi" name="aksi" class="form-select form-select-sm">
<option value="">Semua</option>
<?php foreach ($paymentActions as $opt): ?>
<option value="<?= phEsc($opt) ?>" <?= $aksi === $opt ? 'selected' : '' ?>><?= phEsc(phLabel($opt)) ?></option>
<?php endforeach; ?>
</select></div>
<div class="col-12 col-lg-2 d-flex gap-2">
<button class="btn btn-primary btn-sm flex-fill" type="submit">Filter</button>
<a class="btn btn-outline-secondary btn-sm" href="data_pembayaran_finance.php">Reset</a>
</div>
</form>
</div>
</section>

<section class="card">
<div class="table-frame">
<table class="table table-hover table-bordered mb-0">
<thead><tr>
<th>TANGGAL BAYAR</th><th>NO. PRB / PO</th><th>SUPPLIER</th><th>JENIS BAYAR</th>
<th class="text-end">NOMINAL</th><th>STATUS BAYAR SAAT INI</th>
<th>CASH / TRANSFER</th><th>CATATAN FINANCE</th><th>PETUGAS FINANCE</th>
<?php if ($bolehEdit): ?><th>AKSI</th><?php endif; ?>
</tr></thead>
<tbody>
<?php if (!$rows): ?>
<tr><td colspan="<?= $bolehEdit ? 10 : 9 ?>" class="text-center text-muted py-5">Tidak ada data pembayaran sesuai filter.</td></tr>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
<tr>
<td class="text-nowrap"><?= phEsc(phTime($r['created_at'])) ?></td>
<td class="text-nowrap"><strong class="text-primary"><?= phEsc($r['no_request']) ?></strong><div class="text-muted"><?= phEsc($r['no_po'] ?: '-') ?></div></td>
<td class="cell-supplier"><?= phEsc($r['nama_supplier'] ?: '-') ?></td>
<td><span class="badge <?= $r['aksi'] === 'BAYAR_DP' ? 'bg-warning text-dark' : 'bg-success' ?>"><?= phEsc(phLabel($r['aksi'])) ?></span></td>
<td class="text-end money fw-semibold"><?= phEsc($r['mata_uang']) ?> <?= number_format((float)$r['nominal'],2,',','.') ?></td>
<td><?= phEsc($r['status_bayar'] ?: '-') ?><?php if ($r['status_request']==='BATAL' || !empty($r['void_by'])): ?><div class="text-danger small">PRB dibatalkan/void</div><?php endif; ?></td>
<td class="cell-ref"><?= trim((string)$r['referensi_bayar']) !== '' ? phEsc($r['referensi_bayar']) : '—' ?></td>
<td class="cell-note"><?php if (trim((string)$r['catatan']) === ''): ?><span class="text-muted">Belum diisi</span><?php else: ?><?= phEsc($r['catatan']) ?><?php endif; ?></td>
<td><?= phEsc($r['actor'] ?: '-') ?></td>
<?php if ($bolehEdit): ?><td>
<?php if (phEditable($r, $bolehEdit)): ?>
<a class="btn btn-outline-primary btn-sm text-nowrap" href="<?= phEsc(phLink($filters, ['edit'=>$r['id_log']])) ?>#edit-pembayaran"><i class="fas fa-pen me-1"></i>Edit</a>
<?php else: ?><span class="text-muted">—</span><?php endif; ?>
</td><?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<div class="card-body py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
<small class="text-muted">Halaman <?= $page ?> · <?= count($rows) ?> transaksi ditampilkan</small>
<div class="d-flex gap-2">
<?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= phEsc(phLink($filters, ['page'=>$page-1])) ?>">Sebelumnya</a><?php endif; ?>
<?php if ($hasNext): ?><a class="btn btn-outline-primary btn-sm" href="<?= phEsc(phLink($filters, ['page'=>$page+1])) ?>">Berikutnya</a><?php endif; ?>
</div>
</div>
</section>
</main>
</body>
</html>
