<?php
// Include sebelum form pembayaran. Caller wajib menetapkan $prbBanRequestId.
require_once __DIR__ . '/prb_ban_finance_common.php';
$prbBanStatus = null;
$prbBanReady = false;
try {
    if (empty($prbBanRequestId) || (int)$prbBanRequestId <= 0) {
        throw new RuntimeException('ID PRB tidak valid.');
    }
    $prbBanStatus = prbBanFinanceStatus($koneksi, (int)$prbBanRequestId);
    $prbBanReady = $prbBanStatus['ready'];
} catch (Throwable $e) {
    error_log('PRB ban finance panel: '.$e->getMessage());
}
?>
<?php if ($prbBanStatus === null): ?>
<div class="alert alert-danger mt-2 mb-2">Validasi kelengkapan PRB gagal. Pembayaran dikunci; refresh halaman atau hubungi administrator.</div>
<?php elseif ($prbBanStatus['total'] > 0): ?>
<div class="alert alert-<?= $prbBanReady ? 'success' : 'warning' ?> mt-2 mb-2">
    <strong>Kelengkapan Ban Luar</strong>
    <div>Stok ban bekas: <?= $prbBanStatus['stok'] ?> / <?= $prbBanStatus['total'] ?> detail lengkap</div>
    <div>Pemasangan ban baru: <?= $prbBanStatus['pasang'] ?> / <?= $prbBanStatus['total'] ?> detail lengkap</div>
    <?php if ($prbBanReady): ?>
        <div class="fw-bold">Kelengkapan terpenuhi. Pembayaran dapat diproses.</div>
    <?php else: ?>
        <div class="fw-bold">Pembayaran terkunci — menunggu kelengkapan user ban luar.</div>
        <?php foreach ($prbBanStatus['issues'] as $prbBanIssue): ?>
            <div class="small"><?= htmlspecialchars($prbBanIssue, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php endif; ?>
