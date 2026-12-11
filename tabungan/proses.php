<?php
session_start();
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__.'/../koneksi.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/financial_request.php';
require_once __DIR__.'/../includes/savings_notes.php';
require_once __DIR__.'/../includes/savings_authorization.php';
require_once __DIR__.'/../includes/savings_owners.php';
require_once __DIR__.'/../includes/transaction_entry_date.php';
require_once __DIR__.'/../includes/savings_entry_return.php';
requireRole(['admin', 'kasir']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: masuk.php');
    exit;
}

$action = $_POST['aksi'] ?? null;
$kind = $action === 'keluar' ? 'keluar' : 'masuk';
$context = savings_entry_context($_POST, 'entry_');
$identity = savings_entry_identity($_POST);
$csrf = $_POST['csrf_token'] ?? null;
if (!is_string($csrf) || empty($_SESSION['csrf_savings']) || !hash_equals($_SESSION['csrf_savings'], $csrf)) {
    savings_entry_redirect($kind, $identity, $context, 'error',
        'Permintaan tabungan tidak valid atau sesi telah kedaluwarsa. Muat ulang formulir.');
}
$actor = (int)$_SESSION['admin_id'];
$inTransaction = false;
try {
    if (!in_array($action, ['masuk', 'keluar'], true)) {
        throw new DomainException('Jenis transaksi tabungan tidak valid.');
    }
    $target = so_resolve($koneksi, $_POST, true);
    $identity = $target['owner_type'] === 'account' ? ['owner_id'=>$target['owner_id']] : ['student_id'=>$target['student_id']];
    $rawAmount = $_POST['nominal'] ?? null;
    if (!is_string($rawAmount)) throw new DomainException('Isi nominal setoran atau penarikan.');
    $amount = so_amount($rawAmount);
    $cents = lf_cents($amount);
    $note = $_POST['keterangan'] ?? '';
    if (!is_string($note) || mb_strlen(trim($note)) > 255) throw new DomainException('Keterangan maksimal 255 karakter.');
    $note = trim($note);
    $requestKey = $_POST['request_key'] ?? null;
    if (!is_string($requestKey) || !preg_match('/^[a-f0-9]{32}$/D', $requestKey)) {
        throw new DomainException('Kunci transaksi tidak valid. Muat ulang formulir.');
    }

    if ($target['owner_type'] === 'account') {
        require_once __DIR__.'/../includes/legacy_operational_bank.php';
        $requestTime = $_POST['request_time'] ?? null;
        if (!is_string($requestTime)) throw new DomainException('Waktu formulir tidak valid. Muat ulang formulir.');
        $timestamp = transaction_entry_timestamp($_POST['tanggal'] ?? null, $requestTime);
        lop_bank_new($koneksi, $actor, unit_active_id(), (int)$target['owner_id'], [
            'amount'=>$amount, 'direction'=>$kind==='masuk'?'in':'out', 'date'=>$timestamp, 'note'=>$note,
        ], hash('sha256', 'entry:'.$requestKey));
        $message = 'Transaksi tabungan berhasil disimpan.';
    } else {
        $timestamp = transaction_entry_timestamp($_POST['tanggal'] ?? null);
        if (!savings_notes_ready($koneksi)) {
            throw new RuntimeException('Penyimpanan keterangan tabungan belum tersedia. Hubungi administrator sistem.');
        }
        $nis = $target['identity'];
        $koneksi->begin_transaction();
        $inTransaction = true;
        financial_request_reserve($koneksi, $requestKey, 'tabungan_'.$kind, $actor);
        $ledger = savings_locked_ledger($koneksi, $nis, false);
        require_once __DIR__.'/../includes/student_out.php';
        sout_assert_student($koneksi, $nis);
        if ((int)$ledger['student']['id'] !== (int)$target['student_id']) {
            throw new RuntimeException('Identitas rekening berubah.');
        }
        if ($kind === 'keluar' && $ledger['balance'] <= 0) {
            throw new DomainException('Saldo tabungan kosong. Penarikan tidak bisa diproses.');
        }
        if ($kind === 'keluar' && $cents > $ledger['balance']) {
            throw new DomainException('Nominal penarikan melebihi saldo tabungan! Saldo: '.savings_money($ledger['balance']/100));
        }
        $balance = null;
        if ($kind === 'keluar') {
            $limit = savings_student_withdrawal_limit($ledger['rows'], $ledger['opening'], $ledger['balance'], $timestamp);
            if ($cents > $limit) {
                throw new DomainException('Saldo berjalan pada tanggal yang dipilih tidak mencukupi. Maksimum penarikan: '.savings_money($limit/100).'.');
            }
            $balance = $ledger['balance'] - $cents;
        }

        $table = $kind==='masuk' ? 'transaksi_m' : 'transaksi_k';
        $incoming = $kind==='masuk' ? $amount : '0.00';
        $outgoing = $kind==='keluar' ? $amount : '0.00';
        $operator = (string)$actor;
        $stmt = $koneksi->prepare("INSERT INTO $table (NO_INDUK,TANGGAL,MASUK,KELUAR,user_id,keterangan) VALUES (?,?,?,?,?,?)");
        $stmt->bind_param('ssssss', $nis, $timestamp, $incoming, $outgoing, $operator, $note);
        $journalId = transaction_entry_insert($koneksi, $timestamp, static fn() => $stmt->execute());
        $stmt->close();
        $newRow = ['id'=>$journalId, 'unit_id'=>unit_active_id(), 'NO_INDUK'=>$nis, 'TANGGAL'=>$timestamp,
            'MASUK'=>(float)$incoming, 'KELUAR'=>(float)$outgoing, 'user_id'=>$operator, 'keterangan'=>$note, 'jenis'=>$kind];
        $balance ??= savings_ledger_balance(array_merge($ledger['rows'], [$newRow]), true, $ledger['opening']);
        savings_store_balance($koneksi, $nis, $balance);
        if (savings_authorization_ready($koneksi)) {
            savings_event($koneksi, $newRow, 'created', $actor, null, savings_snapshot($newRow, $ledger['student'])['data'],
                'created:'.$kind.':'.$journalId);
        }
        financial_request_complete($koneksi, $requestKey, $journalId);
        $koneksi->commit();
        $inTransaction = false;
        $message = 'Tabungan '.$kind.' '.savings_money($cents/100).' berhasil disimpan!';
    }
    unset($_SESSION['savings_print_prompt']);
    savings_entry_redirect($kind, $identity, $context, 'success', $message, ['tanggal'=>substr($timestamp,0,10)]);
} catch (Throwable $error) {
    if ($inTransaction) $koneksi->rollback();
    if ($error instanceof mysqli_sql_exception) {
        error_log('Gagal menyimpan tabungan: kode database '.$error->getCode());
    }
    $message = $error instanceof mysqli_sql_exception
        ? 'Tabungan gagal disimpan. Periksa data dan hubungi administrator jika masalah berulang.'
        : $error->getMessage();
    $draft = $error instanceof FinancialRequestReplayException ? [] : $_POST;
    savings_entry_redirect($kind, $identity, $context, 'error', $message, $draft);
}
