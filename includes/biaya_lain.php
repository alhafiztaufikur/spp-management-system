<?php
require_once __DIR__.'/other_fee_optional.php';
require_once __DIR__.'/other_fee_billing.php';

require_once __DIR__ . '/kelas.php';

function other_fee_master_version(array $master): string {
    return hash('sha256',json_encode(array_map(static fn($key)=>(string)($master[$key]??''),['id','unit_id','nama','nominal','jenis_pembayaran','is_active','legacy_tariff_pending','updated_at']),JSON_THROW_ON_ERROR));
}
function other_fee_publish_eligible(string $alias = ''): string {
    $prefix = $alias === '' ? '' : $alias.'.';
    return "{$prefix}is_active=1 AND {$prefix}legacy_pending=0 AND {$prefix}KELAS NOT IN ('CUSTOM','OUT')";
}

function other_fee_publish_students(mysqli $db, string $target = 'all', array $ids = [], bool $lock = false): array {
    require_once __DIR__.'/migrated_history.php';
    $source = mh_students_source($db);
    $filter = $target === 'all' ? '' : ' AND '.($target === 'rombel' ? 's.master_kelas_id' : 's.id').' IN ('.implode(',', $ids).')';
    $join = $lock ? ' JOIN siswa current_student ON current_student.id=s.id AND current_student.unit_id=s.unit_id' : '';
    $locking = $lock ? ' FOR UPDATE OF current_student' : '';
    $sql = "SELECT s.id,s.NO_INDUK,s.NAMA,s.master_kelas_id,s.KELAS,mk.tingkat,mk.kode_rombel,mk.is_placeholder,
        mk.jenis,mk.nama_custom,mk.legacy_kind,mk.graduation_year FROM $source s$join
        LEFT JOIN master_kelas mk ON mk.id=s.master_kelas_id AND mk.unit_id=s.unit_id
        WHERE ".other_fee_publish_eligible('s')."$filter ORDER BY s.id$locking";
    return $lock ? lf_rows($db, $sql) : hp_rows($db, $sql);
}
function other_fee_target_ids(array $ids, string $error): array {
    foreach ($ids as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)) {
            throw new DomainException($error);
        }
    }
    return array_values(array_unique(array_map('intval',$ids)));
}

/** Caller owns transaction; lock master before students, matching deletion and payment rules. */
function other_fee_publish(mysqli $db,int $masterId,string $target,array $ids,string $expected,?array $expectedStudents=null): array {
    if(!in_array(unit_active_id(),[1,2,3],true)||!operational_role())throw new RuntimeException('Pilih satu unit operasional.');
    require_once __DIR__.'/legacy_finance.php';
    if(!in_array($target,['all','rombel','siswa'],true))throw new RuntimeException('Sasaran penerbitan tidak valid.');
    $ids=other_fee_target_ids($ids,'Pilihan sasaran tidak valid.');
    if($target!=='all'&&!$ids)throw new RuntimeException('Pilih sasaran penerbitan.');
    $s=$db->prepare('SELECT * FROM master_biaya_lain WHERE id=? FOR UPDATE');$s->bind_param('i',$masterId);$s->execute();$master=$s->get_result()->fetch_assoc();$s->close();
    if($master && lf_reserved_master($db,$masterId))throw new RuntimeException('Tunggakan Legacy hanya diterbitkan melalui pengesahan per siswa.');
    if(!$master||!(int)$master['is_active']||$master['jenis_pembayaran']!=='tidak_berulang'||!empty($master['legacy_tariff_pending'])||ofb_cents($master['nominal'])<=0)throw new RuntimeException('Hanya master aktif Tidak Berulang dengan tarif positif yang dapat diterbitkan.');
    if(!hash_equals(other_fee_master_version($master),$expected))throw new RuntimeException('Master berubah. Muat ulang sebelum menerbitkan.');
    if ($target === 'rombel') {
        $requestedClasses = lf_rows($db, 'SELECT * FROM master_kelas WHERE id IN ('.implode(',',$ids).') AND is_active=1 ORDER BY id FOR UPDATE');
        $eligibleClasses = array_filter($requestedClasses, static fn($row) => in_array(class_kind($row), ['reguler','psb'], true));
        if (count($eligibleClasses) !== count($ids)) throw new RuntimeException('Rombel sasaran tidak aktif atau berbeda unit.');
    }
    $students=other_fee_publish_students($db,$target,$ids,true);
    // Refresh the effective roster after taking the physical student locks.
    $currentStudents=other_fee_publish_students($db,$target,$ids);
    if ($students !== $currentStudents) throw new RuntimeException('Sasaran siswa berubah sejak pratinjau. Muat ulang dan tinjau kembali.');
    if(!$students)throw new RuntimeException('Tidak ada siswa aktif yang sesuai sasaran.');
    if($expectedStudents!==null){$expectedIds=other_fee_target_ids($expectedStudents,'Pratinjau sasaran tidak valid.');sort($expectedIds);$actualIds=array_map('intval',array_column($students,'id'));sort($actualIds);if($actualIds!==$expectedIds)throw new RuntimeException('Sasaran siswa berubah sejak pratinjau. Muat ulang dan tinjau kembali.');}
    if($target==='siswa'&&count($students)!==count($ids))throw new RuntimeException('Siswa sasaran berubah atau berada di unit lain.');

    $existing = array_column(lf_rows($db, "SELECT id,no_induk,status,nominal_tagihan FROM tagihan_biaya_lain
        WHERE master_biaya_lain_id=? AND occurrence_key='once' FOR UPDATE", [$masterId]), null, 'no_induk');
    $newStudents = array_values(array_filter($students, static fn($student) => !isset($existing[$student['NO_INDUK']])));
    $skipped = ['open'=>0,'paid'=>0,'cancelled'=>0];
    $paid = $existing ? ofb_paid_totals($db) : [];
    foreach ($students as $student) {
        $bill = $existing[$student['NO_INDUK']] ?? null;
        if (!$bill) continue;
        $state = $bill['status'] === 'cancelled' ? 'cancelled' : (($paid[$bill['id']] ?? 0) >= ofb_cents($bill['nominal_tagihan']) ? 'paid' : 'open');
        $skipped[$state]++;
    }
    $created = count($newStudents);
    $tariff = ofb_cents($master['nominal']);
    $actor = (int)$_SESSION['admin_id'];
    $amount = ofb_money($tariff);
    foreach (array_chunk($newStudents, 100) as $chunk) {
        $arguments = [];
        foreach ($chunk as $student) {
            array_push($arguments, $masterId, $student['NO_INDUK'], $student['master_kelas_id'], $master['nama'], $amount, class_label($student), $actor);
        }
        ofb_write($db, 'INSERT INTO tagihan_biaya_lain(master_biaya_lain_id,no_induk,master_kelas_id,
            nama_snapshot,nominal_tagihan,kelas_rombel_snapshot,created_by) VALUES '.implode(',',array_fill(0,count($chunk),'(?,?,?,?,?,?,?)')), $arguments);
    }
    if ($created) {
        if ($target === 'all') {
            other_fee_write_audit($db,$masterId,$target,null,$created,$tariff);
        } else {
            $newPerTarget = array_count_values(array_column($newStudents,$target === 'siswa'?'id':'master_kelas_id'));
            // Each existing audit row can store 100 characters. Preserve every selected ID.
            foreach (array_chunk($ids, 9) as $group) {
                $count = array_sum(array_intersect_key($newPerTarget,array_fill_keys($group,true)));
                other_fee_write_audit($db,$masterId,$target,implode(',',$group),$count,$tariff);
            }
        }
    }
    return ['created'=>$created,'skipped'=>array_sum($skipped),'existing'=>$skipped,'total'=>$created*(float)$master['nominal']];
}

/** Caller owns the transaction and the master row lock. */
function other_fee_update_issued_tariff(mysqli $db, int $masterId, int $unit, int $tariff): array {
    $amount = ofb_money($tariff);
    $bills = lf_rows($db, "SELECT t.id, t.nominal_tagihan FROM tagihan_biaya_lain t
        WHERE t.unit_id=? AND t.master_biaya_lain_id=? AND t.origin='issued'
          AND t.occurrence_key='once' AND t.status='open' AND t.nominal_tagihan<>?
          AND NOT EXISTS (SELECT 1 FROM legacy_debts d WHERE d.unit_id=t.unit_id AND d.bill_id=t.id)
          AND NOT EXISTS (SELECT 1 FROM legacy_op_obligations o WHERE o.unit_id=t.unit_id AND o.bill_id=t.id)
        ORDER BY t.id FOR UPDATE", [$unit, $masterId, $amount]);
    $result = ['updated'=>0, 'skipped'=>0];
    if (!$bills) return $result;

    $paidByBill = array_fill_keys(array_column($bills,'id'),0);
    foreach (ofb_credits($db) as $credit) {
        $id = (int)$credit['bill_id'];
        if (isset($paidByBill[$id])) $paidByBill[$id] += ofb_cents($credit['amount']);
    }
    foreach (array_chunk(array_keys($paidByBill),250) as $ids) {
        $in = implode(',',array_map('intval',$ids));
        $details = lf_rows($db,"SELECT tagihan_biaya_lain_id,nominal_snapshot FROM bayar_biaya_lain
            WHERE unit_id=? AND tagihan_biaya_lain_id IN ($in) ORDER BY id FOR UPDATE",[$unit]);
        foreach ($details as $detail) $paidByBill[$detail['tagihan_biaya_lain_id']] += ofb_cents($detail['nominal_snapshot']);
    }
    foreach ($bills as $bill) {
        $billId = (int)$bill['id'];
        $paid = $paidByBill[$billId];
        if ($paid >= ofb_cents($bill['nominal_tagihan'])) continue;
        if ($paid > $tariff) {
            $result['skipped']++;
            continue;
        }
        ofb_write($db, 'UPDATE tagihan_biaya_lain SET nominal_tagihan=? WHERE id=? AND unit_id=?', [$amount, $billId, $unit]);
        ofb_audit($db, $billId, 'issued_tariff_updated', ['nominal_tagihan'=>$bill['nominal_tagihan']], [
            'nominal_tagihan'=>$amount, 'master_id'=>$masterId, 'terbayar'=>ofb_money($paid),
        ]);
        $result['updated']++;
    }
    return $result;
}

function other_fee_lock_payment_masters(mysqli $db, array $source): void {
    $choices = $source['biaya_lain_tagihan_id'] ?? [];
    if (!is_array($choices)) throw new DomainException('Pilihan Biaya Lain tidak valid.');
    $masters = [];
    $bills = [];
    foreach ($choices as $choice) {
        if (!is_scalar($choice) || !preg_match('/^(?:(master:)?([0-9]+))?$/D', (string)$choice, $parts)) {
            throw new DomainException('Pilihan Biaya Lain tidak valid.');
        }
        if (empty($parts[2])) continue;
        if ($parts[1] === 'master:') $masters[(int)$parts[2]] = true;
        else $bills[(int)$parts[2]] = true;
    }
    foreach (array_chunk(array_keys($bills), 250) as $ids) {
        foreach (hp_rows($db,'SELECT DISTINCT master_biaya_lain_id FROM tagihan_biaya_lain WHERE id IN ('.implode(',',$ids).')') as $row) {
            $masters[(int)$row['master_biaya_lain_id']] = true;
        }
    }
    if (!$masters) return;
    $ids = array_keys($masters);
    sort($ids, SORT_NUMERIC);
    foreach (array_chunk($ids, 250) as $chunk) {
        lf_rows($db, 'SELECT id FROM master_biaya_lain WHERE id IN ('.implode(',',$chunk).') ORDER BY id FOR UPDATE');
    }
}

function other_fee_bill_find(mysqli $db, int $billId, string $noInduk, bool $forUpdate = false): ?array {
    if ($forUpdate) {
        $stmt = $db->prepare('SELECT t.*,m.is_active AS master_active FROM tagihan_biaya_lain t
            JOIN master_biaya_lain m ON m.id=t.master_biaya_lain_id AND m.unit_id=t.unit_id
            WHERE t.id=? AND t.no_induk=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('is', $billId, $noInduk);
        $stmt->execute();
        $bill = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$bill) return null;
        $bill['nominal_tagihan'] = (float)$bill['nominal_tagihan'];
        $bill['terbayar'] = other_fee_paid_for_bill($db, $billId, 0, true);
        $bill['sisa'] = max(0.0, $bill['nominal_tagihan'] - $bill['terbayar']);
        return $bill;
    }
    $stmt = $db->prepare("SELECT t.*, COALESCE(SUM(d.nominal_snapshot), 0) AS terbayar
        FROM tagihan_biaya_lain t
        LEFT JOIN bayar_biaya_lain d ON d.tagihan_biaya_lain_id = t.id
        WHERE t.id = ? AND t.no_induk = ?
        GROUP BY t.id
        LIMIT 1");
    $stmt->bind_param('is', $billId, $noInduk);
    $stmt->execute();
    $bill = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if ($bill) {
        $bill['nominal_tagihan'] = (float)$bill['nominal_tagihan'];
        $bill['terbayar'] = ofb_paid($db,$billId);
        $bill['sisa'] = max(0.0, $bill['nominal_tagihan'] - $bill['terbayar']);
    }
    return $bill;
}

/** Detail ditarik dengan current read agar dua kasir tidak melihat snapshot pembayaran lama. */
function other_fee_paid_for_bill(mysqli $db, int $billId, int $excludePaymentId = 0, bool $forUpdate = false): float {
    return ofb_paid($db,$billId,$excludePaymentId,$forUpdate);
}

function other_fee_open_bills(mysqli $db, string $noInduk, int $excludePaymentId = 0, bool $includeEdited = false): array {
    $includeEdited = $includeEdited && $excludePaymentId > 0;
    $isSelectable = "m.is_active=1 AND t.status='open' AND t.origin<>'purchase'";
    $edited = $includeEdited ? ' OR EXISTS (SELECT 1 FROM bayar_biaya_lain d
        WHERE d.unit_id=t.unit_id AND d.tagihan_biaya_lain_id=t.id AND d.bayar_id=?)' : '';
    $rows = hp_rows($db,"SELECT t.id,t.master_biaya_lain_id,t.nama_snapshot AS nama,
        t.nominal_tagihan AS nominal,t.status,t.origin,($isSelectable) AS selectable
        FROM tagihan_biaya_lain t JOIN master_biaya_lain m ON m.id=t.master_biaya_lain_id AND m.unit_id=t.unit_id
        WHERE t.no_induk=? AND (($isSelectable)$edited) ORDER BY t.nama_snapshot,t.id",
        $includeEdited ? [$noInduk,$excludePaymentId] : [$noInduk]);
    $paidByBill = ofb_paid_totals($db, $excludePaymentId, array_column($rows, 'id'));
    foreach ($rows as &$row) {
        $row['nominal'] = (float)$row['nominal'];
        $row['terbayar'] = ($paidByBill[(int)$row['id']] ?? 0) / 100.0;
        $row['sisa'] = max(0.0, $row['nominal'] - $row['terbayar']);
        $row['historical'] = !(bool)$row['selectable'];
    }
    unset($row);
    return $rows;
}

function other_fee_payment_choices(mysqli $db, string $nis, bool $alumni, int $editId = 0, ?array $bills = null): array {
    $choices = $alumni ? [] : other_fee_optional_choices($db);
    foreach ($bills ?? other_fee_open_bills($db, $nis, $editId) as $bill) {
        if ($bill['sisa'] <= .001 || $bill['historical']) continue;
        $choices[] = ['id'=>(int)$bill['id'],'master_id'=>(int)$bill['master_biaya_lain_id'],
            'nama'=>$bill['nama'],'nominal'=>$bill['nominal'],'paid'=>$bill['terbayar'],'sisa'=>$bill['sisa'],'optional'=>false];
    }
    return $choices;
}

function other_fee_write_audit(
    mysqli $db,
    int $masterId,
    string $target,
    ?string $targetValue,
    int $count,
    int $tariff
): void {
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    $adminName = (string)($_SESSION['admin_nama'] ?? $_SESSION['admin_username'] ?? 'system');
    $action = 'terbitkan_tagihan';
    $stmt = $db->prepare('INSERT INTO tagihan_biaya_lain_audit_log
        (master_biaya_lain_id, aksi, target, target_value, affected_count, total_nominal, admin_id, admin_name)
        VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, 0), ?)');
    $limit = intdiv(999999999999999999, $tariff); // DECIMAL(18,2), in cents.
    do {
        $batchCount = min($count, $limit);
        $total = ofb_money($batchCount * $tariff);
        $stmt->bind_param('isssisis', $masterId, $action, $target, $targetValue, $batchCount, $total, $adminId, $adminName);
        $stmt->execute();
        $count -= $batchCount;
    } while ($count > 0);
    $stmt->close();
}
