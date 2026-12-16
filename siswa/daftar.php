<?php
session_start();
require_once __DIR__.'/../includes/student_out.php';
if (!isset($_SESSION['admin_id'])) { header('Location: ../login.php'); exit; }
require_once '../koneksi.php';
require_once '../includes/auth.php';
require_once '../includes/daftar_ulang.php';
require_once '../includes/kelas.php';
require_once '../includes/master_workspace_ui.php';
require_once '../includes/pagination.php';
require_once '../includes/migrated_history.php';
require_once '../includes/student_tariff_consistency.php';
require_once '../includes/tagihan_sekali.php';
require_once '../includes/spp_billing.php';
require_once '../includes/psb_spp.php';
require_once '../includes/student_class_transition.php';
require_once '../includes/student_alumni.php';
require_once '../includes/intake_billing.php';
requireRole(['admin', 'kasir']);

if (empty($_SESSION['csrf_student'])) {
    $_SESSION['csrf_student'] = bin2hex(random_bytes(32));
}

function find_student(mysqli $db, int $id, bool $forUpdate = false): ?array {
    $stmt = $db->prepare('SELECT * FROM siswa WHERE id = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if ($student && !empty($student['legacy_pending']) && $forUpdate) throw new RuntimeException('Gunakan Aktivasi Legacy; Pulihkan/Edit biasa tidak diizinkan.');
    return $student;
}

function student_snapshot(array $student): array {
    $keys = [
        'id', 'NO_INDUK', 'NAMA', 'KELAS', 'master_kelas_id', 'SPP_PERBULAN', 'potongan_spp_nominal', 'potongan_psb_nominal', 'PSB',
        'asal_psb', 'POMG', 'DAFTAR_ULANG', 'NO_induk_diknas',
        'tot_du', 'potong_du', 'is_active'
    ];
    return array_intersect_key($student, array_flip($keys));
}

function student_is_active_regular(?array $student): bool {
    $grade = (string)($student['KELAS'] ?? '');
    return !empty($student['is_active']) && ctype_digit($grade) && (int)$grade > 0;
}

function student_edit_version(mysqli $db, array $student, ?array $placement): string {
    return hash('sha256', json_encode([
        $student['unit_id'], du_current_academic_year(), student_snapshot($student), $placement,
        intake_billing_student_settings($db,$student['NO_INDUK']),
    ], JSON_THROW_ON_ERROR));
}

function write_student_audit(mysqli $db, int $studentId, string $noInduk, string $action, ?array $before, ?array $after): void {
    $beforeJson = $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $afterJson = $after ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    $adminName = (string)($_SESSION['admin_nama'] ?? 'Administrator');
    $stmt = $db->prepare("
        INSERT INTO siswa_audit_log
          (siswa_id, no_induk_snapshot, aksi, before_data, after_data, admin_id, admin_name)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param('issssis', $studentId, $noInduk, $action, $beforeJson, $afterJson, $adminId, $adminName);
    $stmt->execute();
    $stmt->close();
}

function student_redirect(string $location = 'daftar.php'): void {
    header('Location: ' . $location);
    exit;
}

function fail_student(string $message, array $oldInput, string $location, bool $inline = false): void {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => $message, 'inline' => $inline];
    $_SESSION['student_old_input'] = array_map(static fn($value)=>is_scalar($value)?(string)$value:'',$oldInput);
    student_redirect($location);
}

function student_default_psb_class(mysqli $db, ?array $student): int {
    if (!$student || !empty($student['master_kelas_id']) || !in_array($student['KELAS'], ['0', 'PSB'], true)) return 0;
    $class = hp_one($db, "SELECT id FROM master_kelas WHERE unit_id=? AND tingkat=0 AND jenis='psb' AND kode_rombel='PSB' AND is_active=1", [(int)$student['unit_id']]);
    return (int)($class['id'] ?? 0);
}

function validate_student_identity(mysqli $db, array $source, ?array $current = null): array {
    $noInduk = trim((string)($source['no_induk'] ?? ''));
    $name = trim((string)($source['nama'] ?? ''));
    $classId = (int)($source['master_kelas_id'] ?? 0) ?: student_default_psb_class($db, $current);
    if (!preg_match('/^[0-9]{1,10}$/', $noInduk) && (!$current || $noInduk !== (string)$current['NO_INDUK'])) {
        throw new RuntimeException('Nomor induk wajib berupa 1 sampai 10 digit.');
    }
    if ($name === '' || mb_strlen($name) > 100) {
        throw new RuntimeException('Nama siswa wajib diisi dan maksimal 100 karakter.');
    }
    $class = class_find($db, $classId, true, true);
    if(!$class&&(int)($source['id']??0)>0){
        $current??=find_student($db,(int)$source['id']);
        if($current&&(int)$current['master_kelas_id']===$classId)$class=class_find($db,$classId,false,true);
    }
    if (!$class) throw new RuntimeException('Pilih kelas/rombel aktif dari Master Kelas.');
    return [$noInduk, $name, class_student_code($class), $classId];
}

class StudentNominalException extends DomainException {}
class StudentStaleEditException extends DomainException {}

function student_optional_nominal(mixed $value, string $label): ?string {
    if ($value === null || (is_string($value) && trim($value) === '')) return null;
    try {
        return sct_amount($value);
    } catch (DomainException $error) {
        throw new StudentNominalException('Nominal ' . $label . ' tidak sah. ' . $error->getMessage());
    }
}

function reject_removed_student_components(array $source): void {
    $removed = [
        'pangkal'=>'Uang Pangkal', 'potong_pangkal'=>'Potongan Pangkal', 'tot_pangkal'=>'Total Pangkal', 'potongan_spp_persen'=>'Potongan persen lama',
        'bangunan'=>'Uang Bangunan', 'seragam'=>'Uang Seragam', 'kegiatan'=>'Uang Kegiatan',
        'makan'=>'Uang Makan', 'sorga'=>'Uang Sorga', 'surga'=>'Uang Surga', 'infaq'=>'Uang Infaq',
        'pangkal_bayar'=>'Saldo awal Pangkal', 'bangunan_bayar'=>'Saldo awal Bangunan',
        'seragam_bayar'=>'Saldo awal Seragam', 'kegiatan_bayar'=>'Saldo awal Kegiatan',
    ];
    foreach ($removed as $field => $label) {
        if (array_key_exists($field, $source)) {
            throw new RuntimeException($label . ' sudah tidak didukung pada Master Siswa.');
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$oldInput = $_SESSION['student_old_input'] ?? [];
unset($_SESSION['student_old_input']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['aksi'] ?? '';
    $returnLocation = 'daftar.php';
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['csrf_student'], $postedToken)) {
        fail_student('Permintaan tidak valid atau sesi telah kedaluwarsa.', $_POST, $returnLocation);
    }

    try {
        if ($action === 'terbitkan_spp_masuk') {
            $id = (int)($_POST['id'] ?? 0);
            $returnLocation = 'daftar.php?edit='.$id;
            $koneksi->begin_transaction();
            promotion_actor_lock($koneksi);
            $student = find_student($koneksi, $id, true);
            $placement = $student ? student_latest_placement($koneksi, $student['NO_INDUK'], true) : null;
            if (!student_is_active_regular($student) || !$placement || $placement['status'] !== 'aktif'
                || $placement['label'] !== du_current_academic_year()
                || !intake_billing_setting($koneksi, $id, $placement['label'], true)) {
                throw new DomainException('Tempatkan siswa PSB atau Pindahan di rombel aktif tahun berjalan sebelum menerbitkan tagihan.');
            }
            if (!is_string($_POST['student_version'] ?? null)
                || !hash_equals(student_edit_version($koneksi,$student,$placement), $_POST['student_version'])) {
                throw new StudentStaleEditException('Data siswa sudah berubah. Periksa kembali sebelum menerbitkan tagihan.');
            }
            lb_scope_locked_student($koneksi,$student['NO_INDUK'],(int)$student['unit_id']);
            $master = spp_master_ensure_year($koneksi, $placement['label'], true);
            spp_publish_students($koneksi, (int)$master['id'], [$student['NO_INDUK']], intakeOnly: true);
            $koneksi->commit();
            $_SESSION['flash'] = ['type'=>'success','msg'=>'Tagihan SPP dan Komite tersedia mulai '.spp_month_label($placement['komite_mulai_bulan']).'.'];
            student_redirect($returnLocation);
        }
        if ($action === 'tambah' || $action === 'update') {
            reject_removed_student_components($_POST);
            $id = (int)($_POST['id'] ?? 0);
            if ($action === 'update') $returnLocation .= '?edit=' . $id;
            $koneksi->begin_transaction();
            promotion_actor_lock($koneksi);
            $oldStudent = $action === 'update' ? find_student($koneksi, $id, true) : null;
            if ($action === 'update' && !$oldStudent) throw new RuntimeException('Data siswa tidak ditemukan.');
            if ($oldStudent) lb_scope_locked_student($koneksi, $oldStudent['NO_INDUK'], (int)$oldStudent['unit_id']);
            [$noInduk, $name, $class, $classId] = validate_student_identity($koneksi, $_POST, $oldStudent);
            $currentPlacement = $oldStudent ? student_latest_placement($koneksi, $oldStudent['NO_INDUK'], true) : null;
            if ($oldStudent && (!is_string($_POST['student_version'] ?? null)
                || !hash_equals(student_edit_version($koneksi,$oldStudent,$currentPlacement), $_POST['student_version']))) {
                throw new StudentStaleEditException('Data siswa sudah berubah. Formulir telah dimuat ulang dengan data terbaru. Periksa kembali sebelum menyimpan.');
            }
            if ($oldStudent && $noInduk !== (string)$oldStudent['NO_INDUK']) {
                throw new RuntimeException('Nomor induk tidak dapat diubah setelah siswa dibuat karena menjadi penghubung riwayat dan tagihan.');
            }

            $stmtDuplicate = $koneksi->prepare('SELECT id FROM siswa WHERE NO_INDUK = ? AND id <> ? LIMIT 1');
            $stmtDuplicate->bind_param('si', $noInduk, $id);
            $stmtDuplicate->execute();
            $duplicate = $stmtDuplicate->get_result()->fetch_assoc();
            $stmtDuplicate->close();
            if ($duplicate) throw new RuntimeException('Nomor induk sudah digunakan siswa lain.');

            $targetClass=class_find($koneksi,$classId,false,true);
            $targetKind=class_kind($targetClass);
            [$entryLevel]=unit_level_bounds();
            $identityOnly=$oldStudent&&student_has_graduated($koneksi,$oldStudent);
            $restoringArchive = $oldStudent && ($_POST['pulihkan_siswa'] ?? '') === '1';
            if ($restoringArchive) {
                $returnLocation .= '&pulihkan=1';
                if ($identityOnly || (int)$oldStudent['is_active'] === 1 || $oldStudent['KELAS'] === 'OUT') {
                    throw new RuntimeException('Siswa ini tidak dapat dipulihkan melalui arsip manual.');
                }
                if (!$targetClass['is_active'] || $targetKind === 'out'
                    || (ctype_digit((string)$oldStudent['KELAS']) && (int)$oldStudent['KELAS'] > 0 && $targetKind !== 'reguler')) {
                    throw new RuntimeException('Pilih kelas/rombel aktif yang sesuai untuk memulihkan siswa.');
                }
            }
            if($identityOnly&&(int)$oldStudent['master_kelas_id']!==$classId)throw new RuntimeException('Kelas lulusan dipertahankan. Edit identitas tidak dapat mengubah kelulusan.');
            $returningInNewYear = $restoringArchive && $targetKind === 'reguler'
                && (!$currentPlacement || $currentPlacement['label'] < du_current_academic_year());
            $currentYear = du_current_academic_year();
            $existingPsbPlan = $oldStudent && ($targetKind==='psb'||in_array((string)$oldStudent['KELAS'],['0','PSB'],true))
                ? pspp_find($koneksi,$id) : null;
            $sourceClass = $oldStudent && $oldStudent['KELAS']==='CUSTOM' && !$currentPlacement
                ? class_find($koneksi, (int)$oldStudent['master_kelas_id'], false, true) : null;
            $incomingTransfer = !$currentPlacement && (class_is_transfer_intake($targetClass)
                || ($targetKind==='reguler' && $sourceClass && class_is_transfer_intake($sourceClass)));
            $psbYear = $existingPsbPlan['label'] ?? du_next_year();
            $placingPsb = $targetKind==='reguler' && !$currentPlacement && $oldStudent
                && in_array((string)$oldStudent['KELAS'],['0','PSB'],true);
            if ($placingPsb && $existingPsbPlan && $existingPsbPlan['label'] !== $currentYear) {
                throw new DomainException('Penempatan PSB dapat disimpan saat TA '.$existingPsbPlan['label'].' berjalan.');
            }
            $intakeYear = $targetKind==='psb' ? $psbYear : ($placingPsb ? ($existingPsbPlan['label'] ?? $currentYear)
                : ($currentPlacement['label'] ?? $currentYear));
            $intake = $oldStudent ? intake_billing_setting($koneksi,$id,$intakeYear,true) : null;
            $intakeKind = $incomingTransfer ? 'transfer' : ($targetKind==='psb'||$placingPsb ? 'psb' : ($intake['admission_kind']??null));
            $classPromotion = student_is_active_regular($oldStudent) && $targetKind==='reguler' && (int)$oldStudent['KELAS']!==(int)$class;
            $intakeApplies = $intakeKind && !$classPromotion && ($targetKind==='psb'||$targetKind==='reguler'||$incomingTransfer)
                && (!$restoringArchive || !$returningInNewYear);
            $defaultKomiteStart = $returningInNewYear ? date('m') : ($intake['start_month']
                ?? ($intakeApplies ? intake_billing_psb_start($koneksi,$existingPsbPlan) : null)
                ?? $currentPlacement['komite_mulai_bulan'] ?? '07');
            $komiteStartMonth = (string)($_POST['komite_mulai_bulan'] ?? $defaultKomiteStart);
            if ($classPromotion && $intake && $komiteStartMonth===$intake['start_month']) $komiteStartMonth='07';
            if (!in_array($komiteStartMonth,['01','02','03','04','05','06','07','08','09','10','11','12'],true)) {
                throw new RuntimeException('Pilih bulan mulai tagihan SPP dan Komite yang valid.');
            }
            $nisDiknas = trim((string)($_POST['no_induk_diknas'] ?? $oldStudent['NO_induk_diknas'] ?? ''));
            if ($nisDiknas !== '' && !preg_match('/^[0-9]{10}$/', $nisDiknas)) {
                throw new RuntimeException('No. Induk Diknas harus tepat 10 digit jika diisi.');
            }
            if ($nisDiknas !== '') {
                $stmtDiknas = $koneksi->prepare('SELECT id FROM siswa WHERE NO_induk_diknas = ? AND id <> ? LIMIT 1');
                $stmtDiknas->bind_param('si', $nisDiknas, $id);
                $stmtDiknas->execute();
                $duplicateDiknas = $stmtDiknas->get_result()->fetch_assoc();
                $stmtDiknas->close();
                if ($duplicateDiknas) throw new RuntimeException('No. Induk Diknas sudah digunakan siswa lain.');
            }
            if($identityOnly){
                $before=student_snapshot($oldStudent);
                $stmt=$koneksi->prepare("UPDATE siswa SET NAMA=?,NO_induk_diknas=NULLIF(?, '') WHERE id=? AND unit_id=?");
                $stmt->bind_param('ssii',$name,$nisDiknas,$id,$oldStudent['unit_id']);$stmt->execute();$stmt->close();
                $after=student_snapshot(find_student($koneksi,$id));
                if(student_snapshots_differ($before,$after))write_student_audit($koneksi,$id,$noInduk,'update',$before,$after);
                $koneksi->commit();$_SESSION['flash']=['type'=>'success','msg'=>'Identitas lulusan berhasil disimpan.'];student_redirect('daftar.php?status=archived');
            }
            $effectiveStudent=$oldStudent?lb_psb_effective($koneksi,$oldStudent):[];
            $feeInputs = [
                'PSB' => ['psb', 'Uang PSB'],
                'potongan_psb_nominal' => ['potongan_psb_nominal', 'Potongan PSB'],
                'POMG' => ['pomg', 'Komite'],
                'DAFTAR_ULANG' => ['daftar_ulang', 'Daftar Ulang'],
                'potong_du' => ['potong_du', 'Potongan Daftar Ulang'],
            ];
            $values = ['potongan_spp_nominal' => (float)($effectiveStudent['potongan_spp_nominal'] ?? 0)];
            $submittedFees = [];
            foreach ($feeInputs as $column => [$field, $label]) {
                $submittedFees[$column] = student_optional_nominal($_POST[$field] ?? null, $label);
                $values[$column] = (float)($submittedFees[$column] ?? $effectiveStudent[$column] ?? 0);
            }

            $isPsb = $targetKind === 'psb';
            $admissionEligible = $isPsb || ($targetKind === 'reguler' && (int)$class === $entryLevel && $intakeKind !== 'transfer');
            $admissionPlan = $admissionEligible && $oldStudent ? pspp_find($koneksi, $id, true) : null;
            $submittedSpp = $admissionEligible ? student_optional_nominal($_POST['spp_masuk'] ?? null, 'SPP') : null;
            $submittedKomite = $submittedFees['POMG'];
            $admissionUpdateSpp = $submittedSpp !== null && (!$admissionPlan || $submittedSpp !== $admissionPlan['spp_rate']);
            $komiteChanged = $submittedKomite !== null && (!$oldStudent || $submittedKomite !== $oldStudent['POMG']);
            $admissionUpdateKomite = $komiteChanged && ($admissionPlan || $admissionUpdateSpp);
            $admissionRequested = $admissionUpdateSpp || $admissionUpdateKomite;
            if ($admissionRequested) {
                $admissionSpp = $submittedSpp ?? $admissionPlan['spp_rate'] ?? $oldStudent['SPP_PERBULAN'] ?? '0.00';
                $admissionKomite = $submittedKomite ?? $admissionPlan['komite_rate'] ?? $oldStudent['POMG'] ?? '0.00';
                $yearField = !$isPsb && isset($_POST['spp_masuk_entry_year']) ? 'spp_masuk_entry_year' : 'spp_masuk_year';
                $admissionYear = (string)($_POST[$yearField] ?? '');
                $requiredYear = $admissionPlan['label'] ?? ($isPsb ? du_next_year()
                    : ($returningInNewYear ? du_current_academic_year() : ($currentPlacement['label'] ?? du_current_academic_year())));
                if ($admissionYear !== $requiredYear) throw new StudentStaleEditException('Tahun ajaran formulir sudah berubah. Periksa data terbaru sebelum menyimpan.');
                if (!hash_equals(pspp_version($koneksi, $admissionPlan), (string)($_POST['spp_masuk_version'] ?? ''))) {
                    throw new StudentStaleEditException('Tarif atau pembayaran sudah berubah. Periksa data terbaru sebelum menyimpan.');
                }
            }

            if ($intakeApplies && $intakeKind==='transfer') {
                $values['DAFTAR_ULANG'] = (float)($effectiveStudent['DAFTAR_ULANG']??0);
                $values['potong_du'] = (float)($effectiveStudent['potong_du']??0);
            }
            if ($values['potong_du'] > $values['DAFTAR_ULANG']) {
                throw new RuntimeException('Potongan daftar ulang tidak boleh melebihi tagihan daftar ulang.');
            }
            $values['tot_du'] = max(0, $values['DAFTAR_ULANG'] - $values['potong_du']);

            if($values['potongan_psb_nominal']>$values['PSB'])throw new RuntimeException('Potongan PSB tidak boleh melebihi Uang PSB.');
            $asalPsb = $class==='0'?1:(int)($oldStudent['asal_psb']??0);
            if ($oldStudent) {
                $oneTimePaid = one_time_fee_status($koneksi, (string)$oldStudent['NO_INDUK'], 0, true);
                if ($values['PSB']-$values['potongan_psb_nominal'] + 0.001 < $oneTimePaid['psb']['paid']) {
                    throw new RuntimeException('Uang PSB tidak boleh lebih kecil dari yang sudah dibayar.');
                }
            }

            $movingToPsb = $isPsb && student_is_active_regular($oldStudent);
            $cancelledDuYear = null;
            if ($movingToPsb) {
                if (($_POST['confirm_psb_du'] ?? '') !== '1') {
                    throw new RuntimeException('Konfirmasi pemindahan ke PSB sebelum menyimpan perubahan.');
                }
                $cancelledDuYear = du_cancel_current_bill_for_psb($koneksi, (int)$oldStudent['unit_id'], $noInduk);
            }
            if (!$restoringArchive) student_prepare_class_transition($koneksi,$oldStudent,$targetClass,$komiteStartMonth);
            student_restore_regular_membership($koneksi,$oldStudent,$targetClass);
            $effectiveYear = $oldStudent && !$returningInNewYear
                ? spp_student_effective_year($koneksi, (string)$oldStudent['NO_INDUK'])
                : du_current_academic_year();
            if ($returningInNewYear) class_ensure_academic_year($koneksi, $effectiveYear);
            $effectiveSpp = spp_current_effective_rate($koneksi, $class, $values['potongan_spp_nominal'], $effectiveYear, $oldStudent ? (string)$oldStudent['NO_INDUK'] : null);
            $hasMasterSppRate = $effectiveSpp['year'] !== 'Belum disiapkan';
            if ((!$oldStudent || abs($values['potongan_spp_nominal']-(float)$oldStudent['potongan_spp_nominal'])>.001) && $values['potongan_spp_nominal'] > ($hasMasterSppRate ? (float)$effectiveSpp['base'] : 0) + .001) throw new RuntimeException('Potongan SPP tidak boleh melebihi tarif dasar; siapkan master terlebih dahulu.');
            $spp = $isPsb ? (float)($oldStudent['SPP_PERBULAN'] ?? 0) : 0.0;
            if ($targetKind === 'reguler') {
                $spp = $hasMasterSppRate ? (float)$effectiveSpp['net'] : (float)($oldStudent['SPP_PERBULAN'] ?? 0);
                if ($admissionUpdateSpp) $spp = (float)$admissionSpp;
            }
            $sppDiscountAmount = $values['potongan_spp_nominal'];
            $psb = $values['PSB'];
            $psbDiscountAmount = $values['potongan_psb_nominal'];
            $pomg = $values['POMG'];
            $daftarUlang = $values['DAFTAR_ULANG'];
            $totDu = $values['tot_du'];
            $potongDu = $values['potong_du'];
            $active = $targetKind==='out'?0:((string)($oldStudent['KELAS']??'')==='OUT'?1:(int)($oldStudent['is_active']??1));

            if ($action === 'tambah') {
                $stmt = $koneksi->prepare("
                    INSERT INTO siswa (
                      NO_INDUK, NAMA, KELAS, SPP_PERBULAN, potongan_spp_nominal, PSB, asal_psb,
                      POMG, DAFTAR_ULANG, NO_induk_diknas,
                      tot_du, potong_du, is_active, potongan_psb_nominal, master_kelas_id
                    ) VALUES (
                      ?, ?, ?, ?, ?, ?, ?, ?, ?,
                      NULLIF(?, ''), ?, ?, ?, ?, ?
                    )
                ");
                $stmt->bind_param(
                    'sssdddiddsddidi',
                    $noInduk, $name, $class, $spp, $sppDiscountAmount, $psb, $asalPsb, $pomg,
                    $daftarUlang, $nisDiknas, $totDu, $potongDu, $active, $psbDiscountAmount, $classId
                );
                $stmt->execute();
                $id = $koneksi->insert_id;
                $stmt->close();
                lb_scope_locked_student($koneksi, $noInduk, unit_active_id());
                if ($intakeApplies) intake_billing_save($koneksi,$id,$noInduk,$intakeYear,$intakeKind,$classId,$komiteStartMonth);
                $tariffSync = null;
                $outResult = sout_transition($koneksi,$id,$oldStudent,$targetKind,(int)$_SESSION['admin_id']);
                $active=$outResult['is_active'];
                if ($targetKind === 'reguler') {
                    class_ensure_academic_year($koneksi, $effectiveYear);
                }
                $placementId = class_sync_student_current_year($koneksi, $noInduk, $classId, $spp, $pomg, $active===1, $tariffSync, $komiteStartMonth);
                if ($admissionRequested) pspp_save($koneksi, $id, $admissionSpp, $admissionKomite, $admissionYear);
                if ($placementId) du_create_bill_for_placement($koneksi, $placementId);
                $stateStmt=$koneksi->prepare('UPDATE siswa SET is_active=?,asal_psb=? WHERE id=?');$stateStmt->bind_param('iii',$active,$asalPsb,$id);$stateStmt->execute();$stateStmt->close();
                $after = find_student($koneksi, $id);
                $afterAudit = student_snapshot($after);
                $afterAudit['_tariff_sync'] = $tariffSync;
                write_student_audit($koneksi, $id, $noInduk, 'tambah', null, $afterAudit);
                $successMessage = "Siswa $name berhasil ditambahkan.";
            } else {
                $before = student_snapshot($oldStudent);
                // Existing published admission plans supply their original month without a backfill.
                $intakeStartChanged = false;
                if ($intakeApplies && ($intake || !intake_billing_published($koneksi,$noInduk,$intakeYear)
                    || $komiteStartMonth !== $defaultKomiteStart)) {
                    $originId = ($targetKind==='psb'||class_is_transfer_intake($targetClass))
                        ? $classId : (int)($oldStudent['master_kelas_id']??$classId);
                    $intakeStartChanged = intake_billing_save($koneksi,$id,$noInduk,$intakeYear,$intakeKind,
                        (int)($intake['source_class_id']??$originId),$komiteStartMonth);
                }
                $stmt = $koneksi->prepare("
                    UPDATE siswa SET
                      NO_INDUK=?, NAMA=?, KELAS=?, SPP_PERBULAN=?, potongan_spp_nominal=?, PSB=?, potongan_psb_nominal=?,
                      POMG=?, DAFTAR_ULANG=?,
                      NO_induk_diknas=NULLIF(?, ''),
                      tot_du=?, potong_du=?, master_kelas_id=?, is_active=IF(?, 1, is_active) WHERE id=?
                ");
                $activate = (int)$restoringArchive;
                $stmt->bind_param(
                    'sssddddddsddiii',
                    $noInduk, $name, $class, $spp, $sppDiscountAmount, $psb,$psbDiscountAmount, $pomg,
                    $daftarUlang, $nisDiknas, $totDu, $potongDu, $classId, $activate, $id
                );
                $stmt->execute();
                $stmt->close();
                $tariffSync = null;
                $outResult = sout_transition($koneksi,$id,$oldStudent,$targetKind,(int)$_SESSION['admin_id']);
                $active=$outResult['is_active'];
                $placementId = class_sync_student_current_year($koneksi, $noInduk, $classId, $spp, $pomg, $active === 1, $tariffSync, $komiteStartMonth, $restoringArchive);
                if ($admissionRequested) {
                    $admissionCurrent = pspp_find($koneksi, $id, true);
                    pspp_save($koneksi, $id, $admissionSpp, $admissionKomite, $admissionYear, pspp_version($koneksi, $admissionCurrent),
                        !$admissionCurrent || $admissionUpdateSpp, !$admissionCurrent || $admissionUpdateKomite);
                }
                $sppDiscountSync = $active === 1 && $placementId
                    ? spp_sync_student_discount($koneksi, $noInduk, $sppDiscountAmount, $placementId)
                    : ['updated' => 0, 'locked' => 0];
                $startChanged = $intakeStartChanged || ($tariffSync['komite_start_changed'] ?? false);
                if (abs((float)$oldStudent['DAFTAR_ULANG'] - $daftarUlang) > .001
                    || abs((float)$oldStudent['potong_du'] - $potongDu) > .001
                    || abs((float)$oldStudent['tot_du'] - $totDu) > .001) {
                    $duYear = du_current_academic_year();
                    if (lb_student($koneksi, $noInduk)) {
                        lb_mark_du_individual($koneksi, $noInduk, $duYear);
                    } elseif ($placementId && ($tariffSync['tahun_ajaran'] ?? null) === $duYear
                        && ($duYearId = class_current_academic_year_id($koneksi))) {
                        du_write_audit($koneksi, $duYearId, null, 'tetapkan_du_siswa',
                            ['nominal_awal'=>(float)$oldStudent['DAFTAR_ULANG'], 'potongan'=>(float)$oldStudent['potong_du']],
                            ['no_induk'=>$noInduk, 'nominal_awal'=>$daftarUlang, 'potongan'=>$potongDu]);
                    }
                }
                $duBillBefore = du_find_bill($koneksi, $noInduk, (int)date('n'), (int)date('Y'), true);
                $duBillId = $placementId ? du_create_bill_for_placement($koneksi, $placementId, false, allowMissingTariff: $restoringArchive) : null;
                $duSync = $placementId?du_reconcile_current_student_override($koneksi, $noInduk):['status'=>'unchanged','tahun_ajaran'=>du_current_academic_year()];
                if (!$duBillBefore && $duBillId) $duSync['status'] = 'synced';
                $stateStmt=$koneksi->prepare('UPDATE siswa SET is_active=?,asal_psb=? WHERE id=?');$stateStmt->bind_param('iii',$active,$asalPsb,$id);$stateStmt->execute();$stateStmt->close();
                $billingStudent=lb_student($koneksi,$noInduk);if($billingStudent)lb_refresh_manifests($koneksi,lb_sync_owners($koneksi,[(int)$billingStudent['id']]));
                $after = find_student($koneksi, $id);
                $afterSnapshot = student_snapshot($after);
                $requestedComponents = student_tariff_component_changes($before, $afterSnapshot);
                $syncedComponents = $tariffSync['synced'] ?? [];
                $lockedComponents = $tariffSync['locked'] ?? [];
                if ($duSync['status'] === 'synced') $syncedComponents[] = 'daftar_ulang';
                if ($duSync['status'] === 'locked') $lockedComponents[] = 'daftar_ulang';
                $syncedComponents = array_values(array_unique($syncedComponents));
                $lockedComponents = array_values(array_unique($lockedComponents));
                $updatedComponents = array_values(array_intersect($syncedComponents, $requestedComponents));
                $repairedComponents = array_values(array_diff($syncedComponents, $requestedComponents));
                $lockedRequested = array_values(array_intersect($lockedComponents, $requestedComponents));
                $masterChanged = student_snapshots_differ($before, $afterSnapshot);
                $hasEffectiveChange = $masterChanged || count($syncedComponents) > 0 || $startChanged || $admissionRequested;

                if (!$hasEffectiveChange) {
                    $koneksi->commit();
                    $noChangeMessage = 'Tidak ada perubahan yang disimpan.';
                    if ($lockedComponents) {
                        $noChangeMessage .= ' ' . student_tariff_labels($lockedComponents) . ' tahun ' . ($tariffSync['tahun_ajaran'] ?? $duSync['tahun_ajaran']) . ' tetap terkunci karena sudah memiliki pembayaran.';
                    }
                    $_SESSION['flash'] = ['type' => 'warning', 'msg' => $noChangeMessage];
                    student_redirect('daftar.php');
                }

                $syncAudit = [
                    'tahun_ajaran' => $tariffSync['tahun_ajaran'] ?? $duSync['tahun_ajaran'],
                    'diperbarui' => $updatedComponents,
                    'diperbaiki_otomatis' => $repairedComponents,
                    'terkunci' => $lockedComponents,
                    'kelas_dipertahankan' => (bool)($tariffSync['kelas_dipertahankan'] ?? false),
                ];
                $afterAudit = $afterSnapshot;
                $afterAudit['_tariff_sync'] = $syncAudit;
                $afterAudit['_spp_discount_sync'] = $sppDiscountSync;
                $auditAction = $restoringArchive ? 'pulihkan' : ($masterChanged ? 'update' : 'rekonsiliasi_tarif');
                write_student_audit($koneksi, $id, $noInduk, $auditAction, $before, $afterAudit);

                $messageParts = [];
                if ($restoringArchive) $messageParts[] = "Siswa $name berhasil dipulihkan.";
                elseif ($movingToPsb) $messageParts[] = "Siswa $name berhasil dipindahkan ke PSB.";
                elseif ($masterChanged) $messageParts[] = "Data siswa $name berhasil diperbarui.";
                if ($cancelledDuYear !== null) $messageParts[] = "Tagihan Daftar Ulang TA $cancelledDuYear dibatalkan.";
                if ($admissionRequested) $messageParts[] = 'Tarif masuk berhasil disimpan.';
                if (!empty($startChanged)) $messageParts[] = 'Bulan mulai tagihan SPP dan Komite diperbarui.';
                if ($updatedComponents) {
                    $messageParts[] = count($updatedComponents) . ' komponen tagihan tahun ' . $syncAudit['tahun_ajaran'] . ' ikut diperbarui.';
                }
                if ($repairedComponents) {
                    $messageParts[] = 'Ketidaksinkronan ' . student_tariff_labels($repairedComponents) . ' diperbaiki otomatis.';
                }
                if ($lockedRequested) {
                    $messageParts[] = student_tariff_labels($lockedRequested) . ' tahun ' . $syncAudit['tahun_ajaran'] . ' tetap karena sudah memiliki pembayaran; tarif baru berlaku untuk penerbitan tahun berikutnya.';
                }
                $lockedExisting = array_values(array_diff($lockedComponents, $lockedRequested));
                if ($lockedExisting) {
                    $messageParts[] = 'Snapshot yang tetap terkunci: ' . student_tariff_labels($lockedExisting) . '.';
                }
                $classChanged = (int)($before['master_kelas_id'] ?? 0) !== (int)($afterSnapshot['master_kelas_id'] ?? 0);
                if ($classChanged && $syncAudit['kelas_dipertahankan']) {
                    $messageParts[] = 'Kelas penempatan tahun berjalan dipertahankan untuk menjaga histori transaksi.';
                }
                $successMessage = implode(' ', $messageParts);
                $successType = ($lockedComponents || ($classChanged && $syncAudit['kelas_dipertahankan'])) ? 'warning' : 'success';
            }
            $koneksi->commit();
            $_SESSION['flash'] = ['type' => $successType ?? 'success', 'msg' => $successMessage];
            student_redirect('daftar.php');
        }

        if ($action === 'toggle_status') {
            $id = (int)($_POST['id'] ?? 0);
            $targetStatus = (string)($_POST['target_active'] ?? '');
            if (!in_array($targetStatus, ['0', '1'], true)) {
                throw new RuntimeException('Status tujuan siswa tidak valid. Muat ulang halaman.');
            }
            $koneksi->begin_transaction();
            promotion_actor_lock($koneksi);
            $student = find_student($koneksi, $id, true);
            if($student && $student['KELAS']==='OUT' && $targetStatus==='1')throw new RuntimeException('Pilih rombel tujuan melalui Edit untuk memulihkan siswa Out.');
            if (!$student) throw new RuntimeException('Data siswa tidak ditemukan.');
            lb_scope_locked_student($koneksi, $student['NO_INDUK'], (int)$student['unit_id']);
            if (student_has_graduated($koneksi, $student)) {
                throw new RuntimeException('Status lulusan tidak dapat diubah melalui arsip manual.');
            }
            $newStatus = (int)$targetStatus;
            if ((int)$student['is_active'] === $newStatus) {
                $koneksi->commit();
                $_SESSION['flash'] = ['type' => 'warning', 'msg' => 'Status siswa sudah sesuai. Tidak ada perubahan.'];
                student_redirect('daftar.php');
            }
            if ($newStatus === 1) {
                $restoreClass = class_find($koneksi, (int)$student['master_kelas_id'], true, true);
                $placement = student_latest_placement($koneksi, $student['NO_INDUK'], true);
                if (!$restoreClass || (class_kind($restoreClass) === 'reguler'
                    && (!$placement || $placement['label'] < du_current_academic_year()))) {
                    $returnLocation = 'daftar.php?edit=' . $id . '&pulihkan=1';
                    throw new RuntimeException('Pilih rombel aktif dan periksa penempatan, lalu klik Simpan & Pulihkan.');
                }
                if (!empty(sout_student($koneksi, $student['NO_INDUK'])['is_out'])) {
                    throw new RuntimeException('Pilih rombel tujuan melalui Edit untuk memulihkan siswa Out.');
                }
            }
            $before = student_snapshot($student);
            $stmt = $koneksi->prepare('UPDATE siswa SET is_active = ? WHERE id = ?');
            $stmt->bind_param('ii', $newStatus, $id);
            $stmt->execute();
            $stmt->close();
            if (!empty($student['master_kelas_id'])) {
                class_sync_student_current_year(
                    $koneksi,
                    (string)$student['NO_INDUK'],
                    (int)$student['master_kelas_id'],
                    (float)$student['SPP_PERBULAN'],
                    (float)$student['POMG'],
                    $newStatus === 1
                );
            }
            $after = find_student($koneksi, $id);
            $auditAction = $newStatus ? 'pulihkan' : 'arsipkan';
            write_student_audit($koneksi, $id, $student['NO_INDUK'], $auditAction, $before, student_snapshot($after));
            $koneksi->commit();
            $_SESSION['flash'] = ['type' => 'success', 'msg' => $newStatus ? 'Siswa berhasil dipulihkan.' : 'Siswa berhasil diarsipkan.'];
            student_redirect('daftar.php');
        }
    } catch (Throwable $error) {
        try { $koneksi->rollback(); } catch (Throwable $ignored) {}
        $keepInput = $action === 'tambah' || ($action === 'update' && !($error instanceof StudentStaleEditException));
        fail_student($error->getMessage(), $keepInput ? $_POST : [], $returnLocation, $error instanceof StudentNominalException);
    }
}

$resetForm = ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['reset_form'] ?? '') === '1');
$editId = $resetForm ? 0 : (int)($_GET['edit'] ?? 0);
$editStudent = $editId > 0 ? find_student($koneksi, $editId) : null;
if ($editId > 0 && !$editStudent) {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Data siswa tidak ditemukan.'];
    student_redirect('daftar.php');
}
if ($editStudent && !empty($editStudent['legacy_pending'])) { header('Location: aktivasi_legacy.php?id='.(int)$editStudent['id']); exit; }
if ($editStudent && $_SERVER['REQUEST_METHOD'] === 'GET') lb_scope_student_read($koneksi, $editStudent['NO_INDUK']);
$editPlacement = $editStudent ? student_latest_placement($koneksi, $editStudent['NO_INDUK']) : null;
$editVersion = $editStudent ? student_edit_version($koneksi,$editStudent,$editPlacement) : '';
$formAdmission = $editStudent ? pspp_find($koneksi, (int)$editStudent['id']) : null;
$admissionVersion = pspp_version($koneksi, $formAdmission);
if ($editStudent && $oldInput && (($oldInput['student_version'] ?? '') !== $editVersion
    || ($oldInput['spp_masuk_version'] ?? '') !== $admissionVersion)) {
    $oldInput = [];
    $flash = ['type' => 'warning', 'msg' => 'Data siswa sudah berubah. Periksa kembali isian terbaru sebelum menyimpan.'];
}
$editGraduate = $editStudent && student_has_graduated($koneksi, $editStudent);
$canMoveToPsb = !$editGraduate && student_is_active_regular($editStudent);
$canRestoreFromEdit = $editStudent && !$editGraduate && !(int)$editStudent['is_active'] && $editStudent['KELAS'] !== 'OUT';
$restoreForm = $canRestoreFromEdit && ($_GET['pulihkan'] ?? '') === '1';
$restoreInNewYear = $canRestoreFromEdit && (!$editPlacement || $editPlacement['label'] < du_current_academic_year());

$query = trim((string)($_GET['q'] ?? ''));
require_once '../includes/student_filters.php';
[$filterClass,$filterStatus,$classOptions,$studentFilterSql]=student_list_filters($koneksi,$_GET);
if($editStudent&&!$restoreForm&&!empty($editStudent['master_kelas_id'])){$currentClass=class_find($koneksi,(int)$editStudent['master_kelas_id']);if($currentClass&&!(int)$currentClass['is_active'])$classOptions[]=$currentClass;}

$filterClassOptions=student_filter_class_choices($koneksi);
filter_output_start();
$allowedPageSizes = [10, 25, 50];
$perPage = page_size_param('per_page', $allowedPageSizes, 10);
$page = page_int_param('page');

$studentReadSource=mh_students_source($koneksi);
$listWhereSql = "
    FROM $studentReadSource s
    WHERE (? = '' OR s.NO_INDUK LIKE CONCAT('%', ?, '%') OR s.NAMA LIKE CONCAT('%', ?, '%') OR s.NO_induk_diknas LIKE CONCAT('%', ?, '%'))
      AND (? = 0 OR s.master_kelas_id = ?)
      AND (? = 'all' OR CASE ? WHEN 'legacy' THEN s.legacy_pending=1 WHEN 'archived' THEN s.legacy_pending=0 AND s.is_active=0 ELSE s.legacy_pending=0 AND s.is_active=1 END) $studentFilterSql
";
$listTypes = 'ssssiiss';
$listParams = [$query, $query, $query, $query, $filterClass, $filterClass, $filterStatus, $filterStatus];

$stmtCount = $koneksi->prepare("SELECT COUNT(*) AS total " . $listWhereSql);
$stmtCount->bind_param($listTypes, ...$listParams);
$stmtCount->execute();
$totalStudents = (int)($stmtCount->get_result()->fetch_assoc()['total'] ?? 0);
$stmtCount->close();

$totalPages = total_pages($totalStudents, $perPage);
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmtList = $koneksi->prepare("
    SELECT s.*, mk.jenis AS rombel_jenis, mk.nama_custom AS rombel_nama, mk.tingkat AS master_tingkat, mk.kode_rombel, mk.is_placeholder,
      COALESCE(admission.spp_rate, s.SPP_PERBULAN) AS display_spp_rate
    FROM $studentReadSource s
    LEFT JOIN master_kelas mk ON mk.id = s.master_kelas_id
    LEFT JOIN psb_spp_plans admission ON s.KELAS IN ('0', 'PSB') AND admission.unit_id=s.unit_id AND admission.student_id=s.id
    WHERE (? = '' OR s.NO_INDUK LIKE CONCAT('%', ?, '%') OR s.NAMA LIKE CONCAT('%', ?, '%') OR s.NO_induk_diknas LIKE CONCAT('%', ?, '%'))
      AND (? = 0 OR s.master_kelas_id = ?)
      AND (? = 'all' OR CASE ? WHEN 'legacy' THEN s.legacy_pending=1 WHEN 'archived' THEN s.legacy_pending=0 AND s.is_active=0 ELSE s.legacy_pending=0 AND s.is_active=1 END) $studentFilterSql
    ORDER BY s.is_active DESC,
      CASE WHEN s.KELAS REGEXP '^([1-9]|1[0-2])$' THEN 0 ELSE 1 END,
      CAST(s.KELAS AS UNSIGNED), s.KELAS, s.NAMA ASC
    LIMIT ? OFFSET ?
");
$pageTypes = $listTypes . 'ii';
$pageParams = array_merge($listParams, [$perPage, $offset]);
$stmtList->bind_param($pageTypes, ...$pageParams);
$stmtList->execute();
$studentRows = $stmtList->get_result()->fetch_all(MYSQLI_ASSOC);
$historyCounts=mh_student_counts_many($koneksi,$studentRows);
foreach($studentRows as &$historyStudent){$counts=$historyCounts[(int)$historyStudent['id']]??['total'=>0,'payments'=>0];$historyStudent['history_count']=$counts['total'];$historyStudent['jml_bayar']=$counts['payments'];}unset($historyStudent);
$stmtList->close();
$classHistories = [];
$alumniRecords=student_alumni_records($koneksi,$studentRows);
$graduationYears = [];
if ($studentRows) {
    $historyStudentIds = array_values(array_map(fn($row) => (string)$row['NO_INDUK'], $studentRows));
    $placeholders = implode(',', array_fill(0, count($historyStudentIds), '?'));
    $stmtHistory = $koneksi->prepare("SELECT sta.unit_id,sta.no_induk,ta.label AS tahun_ajaran,
            sta.kelas,sta.kelas_rombel_snapshot,sta.status
        FROM siswa_tahun_ajaran sta
        JOIN tahun_ajaran ta ON ta.id=sta.tahun_ajaran_id
        WHERE sta.no_induk IN ($placeholders) AND CAST(sta.kelas AS UNSIGNED) " . unit_level_between_sql() . "
        ORDER BY ta.label DESC,sta.id DESC");
    $historyTypes = str_repeat('s', count($historyStudentIds));
    $stmtHistory->bind_param($historyTypes, ...$historyStudentIds);
    $stmtHistory->execute();
    foreach ($stmtHistory->get_result()->fetch_all(MYSQLI_ASSOC) as $history) {
        $nis = unit_student_key($history);
        $classHistories[$nis][] = $history;
        if ($history['status'] === 'lulus' && !isset($graduationYears[$nis])) {
            $graduationYears[$nis] = (string)$history['tahun_ajaran'];
        }
    }
    $stmtHistory->close();
}
$studentPaginationQuery = filter_query(pagination_query(['per_page' => $perPage]));

if ($resetForm) {
    $oldInput = array_fill_keys(['no_induk', 'nama', 'no_induk_diknas', 'master_kelas_id', 'psb', 'spp_masuk', 'pomg', 'daftar_ulang', 'potongan_spp_nominal', 'potong_du'], '');
}
$resetQuery = $_GET;
unset($resetQuery['edit'], $resetQuery['pulihkan'], $resetQuery['reset_form']);
$resetQuery['reset_form'] = '1';
$resetFormUrl = 'daftar.php?' . http_build_query($resetQuery);
$formStudent = $editStudent ? lb_psb_effective($koneksi,$editStudent) : [];
[$admissionFirstLevel]=unit_level_bounds();
$admissionFormYear=$formAdmission['label']??du_next_year();
if($editGraduate)$classOptions=array_values(array_filter($classOptions,static fn($c)=>(int)$c['id']===(int)$editStudent['master_kelas_id']));
$editStudentYear = $restoreInNewYear ? du_current_academic_year() : ($editPlacement['label'] ?? du_current_academic_year());
$editIntakeYear = in_array((string)($editStudent['KELAS'] ?? ''),['0','PSB'],true) ? $admissionFormYear : $editStudentYear;
$editIntake = $editStudent ? intake_billing_setting($koneksi,(int)$editStudent['id'],$editIntakeYear) : null;
$editTransferClass = $editStudent && $editStudent['KELAS']==='CUSTOM' && !$editPlacement
    ? class_find($koneksi,(int)$editStudent['master_kelas_id']) : null;
$editTransferIntake = ($editIntake['admission_kind'] ?? null)==='transfer'
    || ($editTransferClass && class_is_transfer_intake($editTransferClass));
$komiteStartMonth = $restoreInNewYear ? date('m') : ($editIntake['start_month']
    ?? $editPlacement['komite_mulai_bulan'] ?? intake_billing_psb_start($koneksi,$formAdmission) ?? '07');
$komiteStartMonth=(string)($oldInput['komite_mulai_bulan']??$komiteStartMonth);
$canPublishIntake = $editIntake && student_is_active_regular($editStudent) && !$editGraduate
    && ($editPlacement['status']??null)==='aktif' && $editStudentYear===du_current_academic_year() && !unit_all_readonly();
$fieldMap = [
    'no_induk' => 'NO_INDUK', 'nama' => 'NAMA', 'kelas' => 'KELAS',
    'master_kelas_id' => 'master_kelas_id',
    'no_induk_diknas' => 'NO_induk_diknas', 'spp_perbulan' => 'SPP_PERBULAN',
    'potongan_spp_nominal' => 'potongan_spp_nominal', 'potongan_psb_nominal'=>'potongan_psb_nominal',
    'psb' => 'PSB', 'pomg' => 'POMG',
    'daftar_ulang' => 'DAFTAR_ULANG',
    'potong_du' => 'potong_du'
];
function form_student_value(string $key, array $oldInput, array $student, array $fieldMap, $default = '') {
    if (array_key_exists($key, $oldInput)) return $oldInput[$key];
    $column = $fieldMap[$key] ?? $key;
    return $student[$column] ?? $default;
}
function rupiah_value($value): string {
    if ($value === '') return '';
    if(is_string($value)){try{$value=sct_amount($value);}catch(DomainException $e){return htmlspecialchars($value,ENT_QUOTES,'UTF-8');}}
    $amount=(float)$value;return number_format($amount,$amount===floor($amount)?0:2,',','.');
}
$previewLevel = (string)($formStudent['KELAS'] ?? '');
$previewDiscount = (float)form_student_value('potongan_spp_nominal', $oldInput, $formStudent, $fieldMap, 0);
$sppRatePreview = spp_current_effective_rate($koneksi, $previewLevel, $previewDiscount, $editStudentYear, $editStudent ? (string)$editStudent['NO_INDUK'] : null);
$sppRatesByGrade = spp_student_form_grade_rates($koneksi, $editStudentYear, $sppRatePreview);
if(in_array($previewLevel,['CUSTOM','OUT'],true))$sppRatePreview=['base'=>0,'net'=>0,'year'=>'Nonakademik'];
if ($formAdmission && in_array($previewLevel, ['0', 'PSB', (string)$admissionFirstLevel], true)) {
    $displayRate = (float)pspp_display_rate($koneksi, $formAdmission);
    $sppRatePreview = ['base' => $displayRate, 'net' => $displayRate, 'year' => $formAdmission['label']];
}
?>
<!DOCTYPE html>
<html lang="id" class="student-data-page" data-palette="<?= unit_palette_for_view(isset($reportUnitId) ? (int)$reportUnitId : null) ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Data Siswa | SistemSPP</title>
  <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=2" />
  <link rel="stylesheet" href="../assets/css/style.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" />
  <link rel="stylesheet" href="../assets/css/date_controls.css?v=unitpalette4&amp;mtime=<?= filemtime(__DIR__ . '/../assets/css/date_controls.css') ?>" />
  <link rel="stylesheet" href="../assets/css/master_workspace.css?v=<?= filemtime(__DIR__ . '/../assets/css/master_workspace.css') ?>" />
  <link rel="stylesheet" href="../assets/css/workspace_readability.css?v=<?= filemtime(__DIR__ . '/../assets/css/workspace_readability.css') ?>" />
  <script>(function(){var t=localStorage.getItem('spp_theme')||'light';document.documentElement.setAttribute('data-theme',t);})();</script>
<link rel="stylesheet" href="../assets/css/rombel_payment_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/rombel_payment_refinement.css') ?>">
<link rel="stylesheet" href="../assets/css/history_rombel_refinement.css?v=<?= filemtime(__DIR__.'/../assets/css/history_rombel_refinement.css') ?>">
</head>
<body data-readable-workspace="students">
  <div class="bg-orbs"><div class="orb orb-1"></div><div class="orb orb-2"></div><div class="orb orb-3"></div></div>
  <div class="layout">
    <?php include '../includes/sidebar.php'; ?>
    <main class="main-content student-workspace">
      <div class="topbar">
        <button class="sidebar-toggle" onclick="toggleSidebar()" id="btn-sidebar-toggle">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div class="topbar-title"><h2>Data Siswa</h2><span class="breadcrumb">SistemSPP / Data Siswa</span></div>
        <div class="clock-badge" id="liveClock">--:--:--</div>
      </div>

      <?php if ($flash): ?>
      <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" id="flash-msg"<?= !empty($flash['inline']) ? ' data-operation-result-skip role="alert"' : '' ?>><?= htmlspecialchars($flash['msg']) ?></div>
      <?php endif; ?>

      <?php
      $statusChoices = $GLOBALS['spp_filter_choices']['status']['values'] ?? ['active'];
      $statusNames = ['active'=>'Aktif', 'archived'=>'Arsip/Lulus', 'legacy'=>'Legacy'];
      $statusCaption = filter_is_all($statusChoices) ? 'Semua status' : (count($statusChoices) > 1 ? 'Beberapa status' : ($statusNames[$statusChoices[0]] ?? 'Tidak tercatat'));
      ?>
      <section class="main-card master-modern-shell student-workspace-shell">
        <div class="student-hero">
          <div class="student-hero-copy"><span class="breadcrumb">SistemSPP <span aria-hidden="true">&rsaquo;</span> Data Siswa</span><h1>Data Siswa</h1><p>Kelola identitas siswa, rombel, tarif aktif, dan status siswa.</p></div>
          <div class="student-hero-stats">
            <div class="student-stat"><div><span>Hasil Filter</span><strong><?= number_format($totalStudents) ?></strong></div></div>
            <div class="student-stat"><div><span>Per Halaman</span><strong><?= number_format($perPage) ?></strong></div></div>
            <div class="student-stat"><div><span>Tarif Efektif</span><strong id="student-hero-effective">Rp <?= rupiah_value($sppRatePreview['net']) ?></strong></div></div>
            <div class="student-stat"><div><span>Status Siswa</span><strong><?= htmlspecialchars($statusCaption,ENT_QUOTES,'UTF-8') ?></strong></div></div>
          </div>
        </div>
      </section>

      <div class="main-card master-modern-card master-modern-form student-form-shell">
        <div class="student-form-heading">
          <h2 id="student-form-title"><?= $editStudent ? 'Edit Siswa' : 'Tambah Siswa Baru' ?></h2>
          <?php if ($editStudent): ?><span data-student-edit-only class="master-status <?= $editStudent['is_active'] ? 'is-active' : 'is-inactive' ?>"><?= $editStudent['is_active'] ? 'Aktif' : 'Diarsipkan' ?></span><?php endif; ?>
        </div>
        <form method="POST" action="daftar.php" id="form-master-siswa" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_student']) ?>" />
          <input type="hidden" name="aksi" value="<?= $editStudent ? 'update' : 'tambah' ?>" />
          <input type="hidden" name="id" value="<?= (int)($editStudent['id'] ?? 0) ?>" />
          <?php if ($editStudent): ?><input type="hidden" name="student_version" value="<?= htmlspecialchars($editVersion, ENT_QUOTES, 'UTF-8') ?>" /><?php endif; ?>
          <input type="hidden" name="spp_masuk_year" value="<?= htmlspecialchars($admissionFormYear) ?>" />
          <input type="hidden" name="spp_masuk_entry_year" value="<?= htmlspecialchars($formAdmission['label'] ?? $editStudentYear) ?>" />
          <input type="hidden" name="spp_masuk_version" value="<?= htmlspecialchars($admissionVersion, ENT_QUOTES, 'UTF-8') ?>" />
          <fieldset class="student-form-fieldset" <?= unit_all_readonly()?'disabled':'' ?>><div class="student-workspace-grid">
            <section class="student-panel student-panel-identity">
<div class="student-panel-heading"><div><h3>Identitas Siswa</h3></div></div><div class="fields-grid">            <div class="field-row">
              <label class="field-label" for="nis-baru">No. Induk <span class="required-mark" aria-hidden="true">*</span></label>
              <input class="field-input" type="text" inputmode="numeric" maxlength="10" id="nis-baru" name="no_induk" required
                value="<?= htmlspecialchars((string)($editStudent['NO_INDUK'] ?? form_student_value('no_induk', $oldInput, $formStudent, $fieldMap))) ?>" <?= $editStudent ? 'readonly aria-readonly="true"' : '' ?> />
              <?php if ($editStudent): ?><small data-student-edit-only class="payment-auto-note">Nomor induk menjadi penghubung riwayat dan tagihan siswa.</small><?php endif; ?>
            </div>
            <div class="field-row">
              <label class="field-label" for="nama-baru">Nama Lengkap <span class="required-mark" aria-hidden="true">*</span></label>
              <input class="field-input" type="text" maxlength="100" id="nama-baru" name="nama" required
                value="<?= htmlspecialchars((string)form_student_value('nama', $oldInput, $formStudent, $fieldMap)) ?>" />
            </div>
              <div class="field-row">
                <label class="field-label" for="nis-diknas">No. Induk Diknas (opsional)</label>
                <input class="field-input" type="text" inputmode="numeric" maxlength="10" id="nis-diknas" name="no_induk_diknas" placeholder="Boleh dikosongkan"
                  value="<?= htmlspecialchars((string)form_student_value('no_induk_diknas', $oldInput, $formStudent, $fieldMap)) ?>" />
              </div>
            <div class="field-row">
              <label class="field-label" for="kelas-baru">Kelas/Rombel <span class="required-mark" aria-hidden="true">*</span></label>
              <?php
                $selectedClassId = (int)form_student_value('master_kelas_id', $oldInput, $formStudent, $fieldMap, 0)
                    ?: student_default_psb_class($koneksi, $editStudent);
                $selectedClassLabel = '';
                foreach ($classOptions as $classOption) {
                    if ($selectedClassId === (int)$classOption['id']) {
                        $selectedClassLabel = (string)$classOption['label'];
                        break;
                    }
                }
                if ($restoreForm && $selectedClassLabel === '') $selectedClassId = 0;
              ?>
              <input type="hidden" id="kelas-baru" name="master_kelas_id" value="<?= $selectedClassId > 0 ? $selectedClassId : '' ?>" />
              <noscript><style>.student-workspace .class-picker{display:none}</style><select class="field-input field-select" name="master_kelas_id" aria-label="Kelas/Rombel" required><option value="">-- Pilih Kelas/Rombel --</option><?php foreach($classOptions as $classOption): ?><option value="<?= (int)$classOption['id'] ?>" <?= $selectedClassId===(int)$classOption['id']?'selected':'' ?>><?= htmlspecialchars($classOption['label'],ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?></select></noscript>
              <div class="class-picker" data-class-picker>
                <button class="field-input class-picker-button" type="button" data-class-picker-button aria-haspopup="listbox" aria-expanded="false">
                  <span data-class-picker-label><?= htmlspecialchars($selectedClassLabel !== '' ? $selectedClassLabel : '-- Pilih Kelas/Rombel --') ?></span>
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
                </button>
                <div class="class-picker-panel" data-class-picker-panel hidden role="listbox">
                  <?php foreach ($classOptions as $classOption): ?>
                  <button type="button" class="class-picker-option <?= $selectedClassId === (int)$classOption['id'] ? 'is-selected' : '' ?>"
                    data-class-picker-option data-class-kind="<?= htmlspecialchars(class_kind($classOption)) ?>" data-entry-level="<?= (int)$classOption['tingkat'] ?>"
                    data-spp-base="<?= htmlspecialchars((string)($sppRatesByGrade[(int)$classOption['tingkat']]['base'] ?? 0)) ?>"
                    data-spp-year="<?= htmlspecialchars((string)($sppRatesByGrade[(int)$classOption['tingkat']]['year'] ?? 'Belum disiapkan')) ?>"
                    data-value="<?= (int)$classOption['id'] ?>"
                    data-label="<?= htmlspecialchars($classOption['label'], ENT_QUOTES, 'UTF-8') ?>"
                    role="option"
                    aria-selected="<?= $selectedClassId === (int)$classOption['id'] ? 'true' : 'false' ?>">
                    <?= htmlspecialchars($classOption['label']) ?><small><?= class_kind($classOption)==='reguler'?'Kelas reguler':(class_kind($classOption)==='custom'?(class_is_transfer_intake($classOption)?'Kelas Pindahan':'Nonakademik / Tabungan'):(class_kind($classOption)==='alumni'?'Alumni':(class_kind($classOption)==='out'?'Keluar / Nonaktif':'Pendaftaran'))) ?></small>
                  </button>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php if ($canMoveToPsb): ?>
                <input type="hidden" id="student-confirm-psb-du" name="confirm_psb_du" value="1" disabled />
                <noscript><label><input type="checkbox" name="confirm_psb_du" value="1" /> Jika saya memindahkan siswa ke PSB, tagihan Daftar Ulang TA <?= htmlspecialchars(du_current_academic_year()) ?> yang belum dibayar akan dibatalkan.</label></noscript>
              <?php endif; ?>
              <small class="payment-auto-note">Kelola pilihan melalui menu Master Kelas.</small>
            </div>
</div>
            </section>
            <section class="student-panel student-panel-start">
<div class="student-panel-heading"><div><h3>Penagihan Awal</h3></div></div><div class="student-start-content">            <div class="field-row">
              <label class="field-label" for="student-komite-start">Mulai Tagihan SPP dan Komite <span class="required-mark" aria-hidden="true">*</span></label>
              <select class="field-input field-select" id="student-komite-start" name="komite_mulai_bulan" required>
                <option value="" disabled <?= $komiteStartMonth === '' ? 'selected' : '' ?>>Pilih bulan mulai tagihan</option>
                <?php foreach (spp_academic_periods(du_current_academic_year()) as $period): ?>
                <option value="<?= htmlspecialchars($period['bulan']) ?>" <?= $komiteStartMonth===$period['bulan']?'selected':'' ?>><?= htmlspecialchars(spp_month_label($period['bulan'])) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
</div>
            </section>
            <section class="student-panel student-panel-rate">
<div class="student-panel-heading"><div><h3>Tarif Siswa</h3></div></div>            <div class="spp-student-rate-summary">
              <div><span>Tarif dasar SPP</span><strong id="student-spp-base" data-base="<?= htmlspecialchars((string)$sppRatePreview['base']) ?>">Rp <?= rupiah_value($sppRatePreview['base']) ?></strong><small>Tarif dasar dikelola melalui Master Penerbitan SPP.</small></div>
              <div><span>Tarif efektif</span><strong id="student-spp-effective">Rp <?= rupiah_value($sppRatePreview['net']) ?></strong><small>Tarif bulanan setelah potongan historis.</small></div>
              <div><span>Potongan SPP historis</span><strong id="student-spp-historical-discount">Rp <?= number_format((float)($formStudent['potongan_spp_nominal']??0),0,',','.') ?></strong><small>Potongan lama tetap dipertahankan.</small></div>
              <div><span>Tahun / Status Tarif</span><strong id="student-spp-year"><?= htmlspecialchars((string)$sppRatePreview['year']) ?></strong><small id="student-rate-status"><?= in_array($previewLevel,['CUSTOM','OUT'],true)?'Tidak diterbitkan tagihan sekolah otomatis.':'Tarif mengikuti tingkat dan tahun penempatan.' ?></small></div>
            </div>

            </section>
            <section class="student-panel student-panel-fees">
<div class="student-panel-heading"><div><h3>Komponen Biaya</h3></div></div>            <div class="fields-grid student-money-grid">
              <div class="field-row" id="student-spp-masuk-row">
                <label class="field-label" for="student-spp_masuk">SPP</label>
                <input class="field-input rupiah-input student-fee-input" type="text" inputmode="decimal" id="student-spp_masuk" name="spp_masuk" value="<?= htmlspecialchars($oldInput['spp_masuk']??($formAdmission?rupiah_value($formAdmission['spp_rate']):''),ENT_QUOTES,'UTF-8') ?>" <?= $editGraduate?'readonly':'' ?> />
              </div>
              <?php
              $feeFields = [
                'psb' => 'Uang PSB', 'pomg' => 'Uang Komite / Bulan',
                'daftar_ulang' => 'Uang Daftar Ulang'
              ];
              foreach ($feeFields as $key => $label):
              ?>
              <div class="field-row">
                <label class="field-label" for="student-<?= $key ?>"><?= $label ?><?php if($key==='pomg'): ?> <span id="student-komite-year" hidden><?= htmlspecialchars($admissionFormYear) ?></span><?php endif; ?></label>
                <input class="field-input rupiah-input student-fee-input" type="text" inputmode="decimal" id="student-<?= $key ?>" name="<?= $key ?>" <?= $editGraduate?'readonly':'' ?>
                  value="<?= rupiah_value(form_student_value($key, $oldInput, $formStudent, $fieldMap, $key==='pomg'?'':0)) ?>" />
              </div>
              <?php endforeach; ?>
            </div>
            </section>
            <section class="student-panel student-panel-discounts">
<div class="student-panel-heading"><div><h3>Potongan</h3></div></div>            <div class="fields-grid student-money-grid">
              <div class="field-row">
                <label class="field-label" for="student-potongan-psb">Potongan PSB (Rp)</label>
                <input class="field-input rupiah-input" type="text" inputmode="decimal" id="student-potongan-psb" name="potongan_psb_nominal" <?= $editGraduate?'readonly':'' ?>
                  value="<?= $resetForm ? '' : rupiah_value(form_student_value('potongan_psb_nominal', $oldInput, $formStudent, $fieldMap, 0)) ?>" />
              </div>
              <div class="field-row"><label class="field-label" for="student-total-psb">Total PSB Setelah Potongan</label><input class="field-input student-derived" type="text" id="student-total-psb" readonly value="0"></div>
              <div class="field-row">
                <label class="field-label" for="student-potong-du">Potongan Daftar Ulang</label>
                <input class="field-input rupiah-input derived-source" type="text" inputmode="decimal" id="student-potong-du" name="potong_du" <?= $editGraduate?'readonly':'' ?>
                  value="<?= rupiah_value(form_student_value('potong_du', $oldInput, $formStudent, $fieldMap, 0)) ?>" />
              </div>
              <div class="field-row">
                <label class="field-label" for="student-total-du">Total Daftar Ulang Setelah Potongan</label>
                <input class="field-input student-derived" type="text" id="student-total-du" readonly value="<?= $resetForm ? '' : rupiah_value($editStudent['tot_du'] ?? 0) ?>" />
              </div>
            </div>
            </section>

          </div>
          <div class="student-form-footer">
            <div class="student-reset-group">
              <?php if ($editStudent): ?><a href="daftar.php" data-student-edit-only class="btn btn-ghost">Batal</a><?php endif; ?>
              <a href="<?= htmlspecialchars($resetFormUrl, ENT_QUOTES, 'UTF-8') ?>" id="student-reset-form" class="btn btn-ghost"><?= master_workspace_icon('reset') ?>Reset Formulir</a>
              <span id="student-reset-status" role="status" aria-live="polite"><?= $resetForm ? 'Formulir dikosongkan. Data siswa yang tersimpan tidak berubah.' : '' ?></span>
            </div>
            <div>
              <button type="submit" id="student-submit-form" class="btn <?= $restoreForm ? 'btn-ghost' : 'btn-primary' ?>"><?= master_workspace_icon($editStudent ? 'save' : 'plus') ?><span><?= $editStudent ? 'Simpan Perubahan' : 'Tambah Siswa' ?></span></button>
              <?php if ($canPublishIntake): ?><button type="submit" form="student-intake-publish" data-student-edit-only class="btn btn-ghost">Terbitkan SPP</button><?php endif; ?>
              <?php if ($canRestoreFromEdit): ?><button type="submit" class="btn <?= $restoreForm ? 'btn-primary' : 'btn-ghost' ?>" name="pulihkan_siswa" value="1" data-student-edit-only>Simpan &amp; Pulihkan</button><?php endif; ?>
            </div>
          </div></fieldset>
        </form>
        <?php if ($canPublishIntake): ?>
          <form method="post" id="student-intake-publish" action="daftar.php"
            data-dialog-title="Terbitkan SPP dan Komite?" data-dialog-action="Terbitkan SPP"
            data-dialog-confirm="<?= htmlspecialchars('Tagihan TA '.$editStudentYear.' akan diterbitkan mulai '.spp_month_label($editIntake['start_month']).'.',ENT_QUOTES,'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_student']) ?>" />
            <input type="hidden" name="_operational_unit" value="<?= unit_active_id() ?>" />
            <input type="hidden" name="aksi" value="terbitkan_spp_masuk" />
            <input type="hidden" name="id" value="<?= (int)$editStudent['id'] ?>" />
            <input type="hidden" name="student_version" value="<?= htmlspecialchars($editVersion,ENT_QUOTES,'UTF-8') ?>" />
          </form>
        <?php endif; ?>
      </div>


      <div class="main-card master-modern-card master-modern-list" style="margin-top:0">
        <div class="card-title-row"><div class="card-title">Daftar Siswa (<?= number_format($totalStudents) ?>)</div></div>
        <form method="GET" action="daftar.php" class="filter-bar student-filter-bar">
          <div class="search-box">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input type="search" name="q" value="<?= htmlspecialchars($query) ?>" placeholder="Cari nama, NIS, atau NIS Diknas..." />
          </div>
          <select class="field-input field-select filter-sel" name="kelas" data-filter-multiple aria-label="Kelas/Rombel">
            <option value="">Semua Kelas</option>
            <?php foreach ($filterClassOptions as $classOption): ?><option value="<?= (int)$classOption['id'] ?>" <?= $filterClass === (int)$classOption['id'] ? 'selected' : '' ?>><?= htmlspecialchars($classOption['label']) ?></option><?php endforeach; ?>
          </select>
          <select class="field-input field-select filter-sel" name="status" data-filter-multiple aria-label="Status">
            <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Aktif</option>
            <option value="archived" <?= $filterStatus === 'archived' ? 'selected' : '' ?>>Diarsipkan</option>
            <option value="legacy" <?= $filterStatus === 'legacy' ? 'selected' : '' ?>>Legacy</option><option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>Semua Status</option>
          </select>
          <select class="field-input field-select filter-sel" name="per_page" aria-label="Jumlah siswa per halaman">
            <?php foreach ($allowedPageSizes as $pageSize): ?>
            <option value="<?= $pageSize ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= $pageSize ?> / halaman</option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-primary" type="submit">Filter</button>
          <a class="btn btn-ghost" target="_blank" rel="noopener" href="export_excel.php?<?= htmlspecialchars(filter_build_query($_GET), ENT_QUOTES, 'UTF-8') ?>">Export Excel</a>
        </form>
        <div class="table-container">
          <table class="payment-table responsive-table">
            <thead><tr><th>No</th><th>No. Induk</th><th>Nama Siswa</th><th>Kelas</th><th>SPP/Bulan</th><th>Status</th><th class="student-history-col">Riwayat Transaksi</th><th>Aksi</th></tr></thead>
            <tbody>
              <?php if (!$studentRows): ?>
              <tr><td colspan="8"><div class="empty-state"><p>Data siswa tidak ditemukan</p></div></td></tr>
              <?php else: foreach ($studentRows as $index => $student):
                $editUrl = !empty($student['legacy_pending']) ? 'aktivasi_legacy.php?id='.(int)$student['id'] : 'daftar.php?edit=' . (int)$student['id'];
                $historyRows = $classHistories[unit_student_key($student)] ?? [];
                $graduateYear = $graduationYears[unit_student_key($student)] ?? '';
                $alumniRecord=$alumniRecords[unit_student_key($student)]??null;
                $isGraduate = $graduateYear !== ''||$alumniRecord!==null;
                if($alumniRecord)array_unshift($historyRows,['tahun_ajaran'=>$alumniRecord['source_year'],'kelas_rombel_snapshot'=>$alumniRecord['label'],'kelas'=>'0','status'=>'alumni']);
                $historyId = 'class-history-' . (int)$student['id'];
              ?>
              <tr class="clickable-payment-row" data-student-id="<?= (int)$student['id'] ?>" data-unit-id="<?= (int)$student['unit_id'] ?>" data-edit-url="<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>" tabindex="0" role="link" aria-label="Edit siswa <?= htmlspecialchars($student['NAMA'], ENT_QUOTES, 'UTF-8') ?>">
                <td data-label="No"><?= $offset + $index + 1 ?></td>
                <td data-label="No. Induk"><span class="badge-nis"><?= htmlspecialchars($student['NO_INDUK']) ?></span><?php if (!empty($student['NO_induk_diknas'])): ?><small class="du-history-nis">Diknas <?= htmlspecialchars($student['NO_induk_diknas']) ?></small><?php endif; ?></td>
                <td data-label="Nama Siswa"><?= unit_record_badge($student) ?><?= htmlspecialchars($student['NAMA']) ?></td>
                <td data-label="Kelas" class="student-class-col"><div class="student-class-cell"><span class="kelas-badge"><?= $isGraduate ? htmlspecialchars($alumniRecord['label']??'LULUS') : htmlspecialchars(class_label([
                  'tingkat' => $student['master_tingkat'] ?: $student['KELAS'], 'KELAS'=>$student['KELAS'], 'jenis'=>$student['rombel_jenis']??null, 'nama_custom'=>$student['rombel_nama']??null,
                  'kode_rombel' => $student['kode_rombel'] ?? 'BELUM',
                  'is_placeholder' => $student['is_placeholder'] ?? 1,
                ])) ?></span><?php if($historyRows): ?><button type="button" class="student-class-history-toggle" aria-expanded="false" aria-controls="<?= $historyId ?>" aria-label="Buka Riwayat Kelas <?= htmlspecialchars($student['NAMA'], ENT_QUOTES, 'UTF-8') ?>" data-student-name="<?= htmlspecialchars($student['NAMA'], ENT_QUOTES, 'UTF-8') ?>"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg><span>Riwayat</span><svg class="student-class-history-chevron" aria-hidden="true" focusable="false" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="m4 6 4 4 4-4"/></svg></button><?php endif; ?></div></td>
                <td data-label="SPP/Bulan" class="nominal">Rp <?= rupiah_value((float)$student['display_spp_rate']) ?></td>
                <td data-label="Status"><span class="master-status <?= $student['is_active'] ? 'is-active' : 'is-inactive' ?>"><?= !empty($student['legacy_pending']) ? 'Legacy — belum aktif' : ($isGraduate ? ($graduateYear!==''?'Lulus · TA '.htmlspecialchars($graduateYear):'Alumni '.(int)$alumniRecord['year']) : ($student['KELAS']==='OUT'?'Out':($student['is_active'] ? 'Aktif' : 'Diarsipkan'))) ?></span></td>
                <td data-label="Riwayat Transaksi" class="student-history-col"><div class="student-finance-history"><span class="student-finance-total"><?= (int)$student['history_count'] ?> catatan</span><div class="student-finance-actions"><a class="student-finance-link" href="../pembayaran/lihat.php?student_id=<?= (int)$student['id'] ?>&amp;all_periods=1&amp;back_context=<?= mh_return_create('siswa/daftar.php',$_GET,(int)$student['unit_id'],'student',(int)$student['id']) ?>" aria-label="Riwayat pembayaran <?= htmlspecialchars($student['NAMA'],ENT_QUOTES,'UTF-8') ?>"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 3h9l3 3v15H6zM9 10h6M9 14h6"/></svg><span>Pembayaran</span><strong><?= (int)$student['jml_bayar'] ?></strong></a><a class="student-finance-link" href="../tabungan/riwayat.php?student_id=<?= (int)$student['id'] ?>&amp;all_periods=1&amp;back_context=<?= mh_return_create('siswa/daftar.php',$_GET,(int)$student['unit_id'],'student',(int)$student['id']) ?>" aria-label="Riwayat tabungan <?= htmlspecialchars($student['NAMA'],ENT_QUOTES,'UTF-8') ?>"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 6h18v14H3zM3 10h18M15 14h3M5 3h13"/></svg><span>Tabungan</span><strong><?= max(0,(int)$student['history_count']-(int)$student['jml_bayar']) ?></strong></a></div></div></td>
                <td data-label="Aksi" class="aksi-col">
                  <a class="btn-tbl btn-tbl-edit" href="<?= htmlspecialchars($editUrl) ?>"><?= !empty($student['legacy_pending']) ? 'Aktifkan & Tempatkan' : 'Edit' ?></a>
                  <?php if(!$isGraduate && empty($student['legacy_pending'])): ?><form method="POST" action="daftar.php" style="display:inline" data-dialog-confirm="<?= $student['is_active'] ? 'Arsipkan' : 'Pulihkan' ?> siswa <?= htmlspecialchars($student['NAMA'], ENT_QUOTES, 'UTF-8') ?>?"<?= $student['is_active'] ? ' data-dialog-tone="danger"' : '' ?>>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_student']) ?>" />
                    <input type="hidden" name="aksi" value="toggle_status" /><input type="hidden" name="id" value="<?= (int)$student['id'] ?>" /><input type="hidden" name="target_active" value="<?= $student['is_active'] ? '0' : '1' ?>" />
                    <button type="submit" class="btn-tbl btn-tbl-toggle"><?= $student['is_active'] ? 'Arsipkan' : 'Pulihkan' ?></button>
                  </form><?php endif; ?>
                </td>
              </tr>
              <?php if($historyRows): ?>
              <tr class="student-class-history-row" id="<?= $historyId ?>" hidden>
                <td colspan="8">
                  <section class="student-class-history-panel" aria-label="Riwayat kelas <?= unit_record_badge($student) ?><?= htmlspecialchars($student['NAMA']) ?>">
                    <header class="student-class-history-head">
                      <div class="student-class-history-head-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg></div>
                      <div class="student-class-history-copy"><h4>Riwayat Kelas</h4><p><?= unit_record_badge($student) ?><?= htmlspecialchars($student['NAMA']) ?> · terbaru ke terlama</p></div>
                      <span class="student-class-history-count"><?= count($historyRows) ?> catatan</span>
                    </header>
                    <ol class="student-class-timeline">
                    <?php $currentShown=false; foreach($historyRows as $history):
                      if($history['status']==='alumni') { $historyStatus='Alumni'; $historyTone='graduate'; }
                      elseif($history['status']==='lulus') { $historyStatus='Lulus'; $historyTone='graduate'; }
                      elseif($history['status']==='dibatalkan') { $historyStatus='Dibatalkan'; $historyTone='past'; }
                      elseif(!$currentShown && $history['status']!=='pindah' && (int)$student['is_active']===1) { $historyStatus='Saat Ini'; $historyTone='current'; $currentShown=true; }
                      else { $historyStatus='Pindah'; $historyTone='past'; }
                    ?>
                    <li class="student-class-timeline-item is-<?= $historyTone ?>">
                      <span class="student-class-timeline-dot" aria-hidden="true"></span>
                      <article><span class="student-class-year"><?= $history['tahun_ajaran']?'TA '.htmlspecialchars($history['tahun_ajaran']):'Tahun lulus '.(int)($alumniRecord['year']??0) ?></span><strong><?= htmlspecialchars($history['kelas_rombel_snapshot'] ?: ('Kelas '.$history['kelas'])) ?></strong><em><?= $historyStatus ?></em></article>
                    </li>
                    <?php endforeach; ?>
                    </ol>
                  </section>
                </td>
              </tr>
              <?php endif; ?>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
        <?php render_pagination('daftar.php', $studentPaginationQuery, $page, $totalPages, $totalStudents, $perPage, 'siswa'); ?>
      </div>
    </main>
  </div>
  <script src="../assets/js/date_format.js?v=<?= filemtime(__DIR__ . '/../assets/js/date_format.js') ?>"></script>
  <?php if($editGraduate): ?><script>document.addEventListener('DOMContentLoaded',()=>{const form=document.getElementById('nama-baru').form;form.querySelectorAll('input[name],select[name],textarea[name]').forEach(control=>{if(!['no_induk','nama','no_induk_diknas','master_kelas_id','id','aksi','csrf_token','student_version','_operational_unit'].includes(control.name))control.disabled=true;});});</script><?php endif; ?>
<script src="../assets/js/app.js?v=<?= filemtime(__DIR__ . '/../assets/js/app.js') ?>"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function () {
      const moneyInputs = Array.from(document.querySelectorAll('.rupiah-input'));
      const currency = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 });
      const format = value => currency.format(value);
      const parseAmount = value => {
        let normalized = value.trim();
        if (/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(normalized)) {
          normalized = normalized.replace(/\./g, '').replace(',', '.');
        } else if (!/^[0-9]+\.[0-9]{1,2}$/.test(normalized)) {
          return null;
        }
        return Number(normalized) <= 9999999999999.99 ? Number(normalized) : null;
      };
      const number = id => parseAmount(document.getElementById(id)?.value ?? '') ?? 0;
      const updateDerived = () => {
        const effective=document.getElementById('student-spp-effective');
        if (!admissionInput.disabled && !admissionRow.hidden) {
          const rateBase = document.getElementById('student-spp-base');
          const enteredRate = parseAmount(admissionInput.value);
          const rateChanged = enteredRate !== null && enteredRate !== admissionConfig.rate;
          rateBase.textContent = 'Rp ' + format(rateChanged ? enteredRate : Number(rateBase.dataset.base));
          effective.textContent = rateChanged ? rateBase.textContent : previewEffective;
          document.getElementById('student-spp-year').textContent = document.getElementById('student-komite-year').textContent;
        }
        document.getElementById('student-total-psb').value=format(Math.max(0,number('student-psb')-number('student-potongan-psb')));
        const heroEffective = document.getElementById('student-hero-effective');
        if (heroEffective && effective) heroEffective.textContent = effective.textContent;
        const hasDuValue = document.getElementById('student-daftar_ulang').value !== '' || document.getElementById('student-potong-du').value !== '';
        document.getElementById('student-total-du').value = hasDuValue ? format(Math.max(0, number('student-daftar_ulang') - number('student-potong-du'))) : '';
      };
      const classPicker = document.querySelector('[data-class-picker]');
      const classInput = document.getElementById('kelas-baru');
      const classButton = classPicker?.querySelector('[data-class-picker-button]');
      const classPanel = classPicker?.querySelector('[data-class-picker-panel]');
      const classLabel = classPicker?.querySelector('[data-class-picker-label]');
      const admissionInput=document.getElementById('student-spp_masuk');
      const admissionRow=document.getElementById('student-spp-masuk-row');
      let previewEffective = document.getElementById('student-spp-effective').textContent;
      const admissionConfig=<?= json_encode(['first'=>$admissionFirstLevel,'next'=>du_next_year(),'current'=>du_current_academic_year(),'saved'=>$formAdmission['label']??null,'rate'=>isset($formAdmission['spp_rate'])?(float)$formAdmission['spp_rate']:null,'version'=>$admissionVersion,'editYear'=>$editStudentYear],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS) ?>;
      const updateAdmission=()=>{
        const form=document.getElementById('form-master-siswa');
        const option=[...classPicker.querySelectorAll('[data-class-picker-option]')].find(o=>o.dataset.value===classInput.value);
        const isPsb = option?.dataset.classKind === 'psb';
        const existingTransfer = form.elements.aksi.value === 'update' && <?= $editTransferIntake ? 'true' : 'false' ?>;
        const eligible = isPsb || (!existingTransfer && option?.dataset.classKind === 'reguler' && Number(option.dataset.entryLevel) === admissionConfig.first);
        admissionRow.hidden = !eligible;
        admissionInput.disabled = !eligible || <?= $editGraduate ? 'true' : 'false' ?>;
        const editing=form.elements.aksi.value==='update';
        const savedYear = editing ? admissionConfig.saved : null;
        const psbYear = savedYear || admissionConfig.next;
        const entryYear = savedYear || (editing ? admissionConfig.editYear : admissionConfig.current);
        form.elements.spp_masuk_year.value = psbYear;
        form.elements.spp_masuk_entry_year.value = entryYear;
        form.elements.spp_masuk_version.value=editing?admissionConfig.version:'';
        const komiteYear = document.getElementById('student-komite-year');
        komiteYear.hidden = !eligible;
        komiteYear.textContent = isPsb ? psbYear : entryYear;
      };
      classPanel?.addEventListener('keydown',event=>{
        const options=[...classPanel.querySelectorAll('[data-class-picker-option]')].filter(o=>!o.hidden);
        if(event.key==='Escape'){classPanel.hidden=true;classButton.setAttribute('aria-expanded','false');classButton.focus();}
        if(event.key==='ArrowDown'||event.key==='ArrowUp'){event.preventDefault();const i=options.indexOf(document.activeElement),step=event.key==='ArrowDown'?1:-1;options[(i+step+options.length)%options.length]?.focus();}
      });
      const closeClassPicker = () => {
        if (!classPicker || !classPanel || !classButton) return;
        classPicker.classList.remove('is-open');
        classPanel.hidden = true;
        classButton.setAttribute('aria-expanded', 'false');
      };
      classButton?.addEventListener('click', function () {
        const open = !classPicker.classList.contains('is-open');
        classPicker.classList.toggle('is-open', open);
        classPanel.hidden = !open;
        classButton.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      classPicker?.querySelectorAll('[data-class-picker-option]').forEach(option => {
        option.addEventListener('click', function () {
          classInput.value = this.dataset.value || '';
          updateAdmission();
          const rateBase=document.getElementById('student-spp-base');
          rateBase.dataset.base=this.dataset.sppBase||'0';rateBase.textContent='Rp '+format(Number(rateBase.dataset.base));
          previewEffective = rateBase.textContent;
          document.getElementById('student-spp-effective').textContent = previewEffective;
          document.getElementById('student-spp-year').textContent=['custom','out','alumni'].includes(this.dataset.classKind)?'Nonakademik':(this.dataset.sppYear||'Belum disiapkan');
          document.getElementById('student-rate-status').textContent=['custom','out','alumni'].includes(this.dataset.classKind)?'Tidak diterbitkan tagihan sekolah otomatis.':'Tarif mengikuti tingkat dan tahun penempatan.';
          updateDerived();
          classLabel.textContent = this.dataset.label || '-- Pilih Kelas/Rombel --';
          classPanel.querySelectorAll('[data-class-picker-option]').forEach(item => {
            const selected = item === this;
            item.classList.toggle('is-selected', selected);
            item.setAttribute('aria-selected', selected ? 'true' : 'false');
          });
          closeClassPicker();
        });
      });
      document.addEventListener('click', function (event) {
        if (classPicker && !(window.sppFloatingPanels?.contains(classPicker,event.target) ?? classPicker.contains(event.target))) closeClassPicker();
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeClassPicker();
      });
      document.getElementById('student-reset-form').addEventListener('click', function (event) {
        if (<?= unit_all_readonly()||$editGraduate ? 'true' : 'false' ?>) return;
        // Keep the CSRF token; reset only the unsaved form and its presentation.
        event.preventDefault();
        const form = document.getElementById('form-master-siswa');
        form.querySelectorAll('input[type="text"]').forEach(input => { input.value = ''; });
        form.elements.aksi.value = 'tambah';
        form.elements.id.value = '0';
        const nis = document.getElementById('nis-baru');
        nis.readOnly = false;
        nis.removeAttribute('aria-readonly');
        classInput.value = '';
        updateAdmission();
        classLabel.textContent = '-- Pilih Kelas/Rombel --';
        classPicker.classList.remove('has-error');
        classPanel.querySelectorAll('[data-class-picker-option]').forEach(option => {
          option.classList.remove('is-selected');
          option.setAttribute('aria-selected', 'false');
        });
        closeClassPicker();
        document.getElementById('student-komite-start').value = '07';
        const base = document.getElementById('student-spp-base');
        base.dataset.base = '0';
        base.textContent = 'Rp 0';
        previewEffective = base.textContent;
        document.getElementById('student-spp-effective').textContent = previewEffective;
        document.getElementById('student-spp-year').textContent = 'Belum disiapkan';
        document.getElementById('student-form-title').textContent = 'Tambah Siswa Baru';
        document.querySelectorAll('[data-student-edit-only]').forEach(element => { element.hidden = true; });
        const submitButton = document.getElementById('student-submit-form');
        submitButton.classList.replace('btn-ghost', 'btn-primary');
        submitButton.innerHTML = <?= json_encode(master_workspace_icon('plus') . '<span>Tambah Siswa</span>') ?>;
        form.querySelectorAll('.has-error, .is-invalid').forEach(element => element.classList.remove('has-error', 'is-invalid'));
        updateDerived();
        window.syncSppDropdowns?.();
        history.replaceState(null, '', this.href);
        document.getElementById('student-reset-status').textContent = 'Formulir dikosongkan. Data siswa yang tersimpan tidak berubah.';
        nis.focus();
      });
      moneyInputs.forEach(input => {
        input.addEventListener('input', updateDerived);
        input.addEventListener('blur', () => {
          const amount = parseAmount(input.value);
          if (amount !== null) input.value = format(amount);
        });
      });
      const psbConfirmation = document.getElementById('student-confirm-psb-du');
      let confirmingPsb = false;
      document.getElementById('form-master-siswa').addEventListener('submit', async function (event) {
        if (!classInput.value) {
          event.preventDefault();
          classButton?.focus();
          classPicker?.classList.add('has-error');
          return;
        }
        classPicker?.classList.remove('has-error');
        if (!psbConfirmation?.disabled || this.elements.aksi.value !== 'update') return;
        const selected = classPanel.querySelector('[data-class-picker-option].is-selected');
        if (selected?.dataset.classKind !== 'psb') return;

        event.preventDefault();
        if (confirmingPsb) return;
        confirmingPsb = true;
        const message = `Tagihan Daftar Ulang TA ${admissionConfig.current} yang belum dibayar akan dibatalkan saat siswa dipindahkan ke PSB.`;
        try {
          const accepted = window.workflowConfirm && window.HTMLDialogElement?.prototype.showModal
            ? await window.workflowConfirm({ title: 'Pindahkan siswa ke PSB?', message, action: 'Pindahkan ke PSB' }, event.submitter)
            : window.confirm(message);
          if (accepted) {
            psbConfirmation.disabled = false;
            this.requestSubmit(event.submitter || undefined);
          }
        } finally {
          psbConfirmation.disabled = true;
          confirmingPsb = false;
        }
      });
      updateAdmission();
      updateDerived();
      if (!document.querySelector('#flash-msg[data-operation-result-skip]')) autoHideFlash();
    });
  </script>
</body>
</html>
