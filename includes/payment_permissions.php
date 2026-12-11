<?php
require_once __DIR__.'/payment_activity.php';

function payment_unit_in_scope(int $unit): bool
{
    $scope = unit_active_id();
    return $unit >= 1 && $unit <= 3 && ($scope === $unit || ($scope === 0 && operational_role()));
}

function payment_action_allowed(int $unit, int $owner): bool
{
    return payment_unit_in_scope($unit) && (operational_role() || ($owner > 0 && $owner === (int)($_SESSION['admin_id'] ?? 0)));
}

function payment_print_allowed(int $unit, int $owner = 0, bool $deleted = false): bool
{
    return !$deleted && in_array($_SESSION['admin_role'] ?? '', ['super_admin','admin','kasir','bendahara'], true)
        && payment_action_allowed($unit, $owner);
}

/** Ownership is immutable: the first creation event, never the mutable payment operator. */
function payment_capabilities(mysqli $db, array $payment, ?array $events = null, bool $deleted = false, ?array $pending = null, ?bool $isOut=null): array
{
    $id=(int)($payment['id']??0);
    $events ??= payment_activity_for_payments($db,[$id])[$id]??[];
    $creator=payment_activity_summary($events)['creator'];
    $owner=(int)($creator['actor_id']??0);
    $role=$_SESSION['admin_role']??'';
    $scope=unit_active_id(); $unit=(int)($payment['unit_id']??$scope);
    $inScope=payment_unit_in_scope($unit);
    $allowed=payment_action_allowed($unit,$owner);
    $pending ??= function_exists('transaction_authorization_schema_ready') && transaction_authorization_schema_ready($db) ? (transaction_authorization_pending_for_payments($db,[$id])[$id]??[]) : [];
    $mutable=$allowed && !$deleted && $scope!==0 && in_array($role,['super_admin','admin','kasir'],true)
        && (int)($payment['payment_link_version']??0)===1 && !$pending;
    require_once __DIR__.'/student_out.php';$out=$isOut??!empty(sout_student($db,(string)($payment['NO_INDUK']??''),false,$unit)['is_out']);if($out)$mutable=false;
    $reason='';
    if (!$allowed) $reason=$owner>0 ? 'Transaksi milik '.(($creator['actor_name']??'')?:'akun lain').'. Hanya detail dan riwayat aktivitas yang dapat dilihat.' : 'Pemilik tidak tercatat. Hanya Super Admin yang dapat melakukan tindakan.';
    elseif($deleted) $reason='Transaksi dihapus. Arsip hanya untuk dilihat.';
    elseif($scope===0) $reason='Pilih SD, SMP, atau SMA sebelum melakukan perubahan.';
    elseif($pending) $reason='Pengajuan perubahan masih menunggu keputusan Super Admin.';
    elseif((int)($payment['payment_link_version']??0)!==1) $reason='Transaksi lama memerlukan rekonsiliasi sebelum dapat diubah.';
    elseif($role==='bendahara') $reason='Bendahara dapat melihat dan mencetak, tanpa edit atau hapus.';
    if($out)$reason='Siswa OUT. Transaksi hanya dapat dilihat dan dicetak.';
    return ['owner_id'=>$owner?:null,'owner_name'=>($creator['actor_name']??'')?:'Tidak tercatat',
        'can_edit'=>$mutable,'can_delete'=>$mutable,'can_print'=>payment_print_allowed($unit,$owner,$deleted),
        'can_read_activity'=>$inScope,'locked'=>!$allowed,'reason'=>$reason];
}

function payment_assert_owner(mysqli $db, int $id, int $actorId): void
{
    if ($actorId<=0 || $actorId!==(int)($_SESSION['admin_id']??0)) throw new RuntimeException('Identitas operator tidak valid.');
    $s=$db->prepare('SELECT role,is_active,unit_id FROM admin WHERE id=?');$s->bind_param('i',$actorId);$s->execute();$actor=$s->get_result()->fetch_assoc();$s->close();
    if(!$actor || !(int)$actor['is_active'] || $actor['role']!==($_SESSION['admin_role']??'')) throw new RuntimeException('Akun operator tidak aktif atau perannya tidak sesuai.');
    if(!operational_role($actor['role']) || !in_array(unit_active_id(),[1,2,3],true)) throw new RuntimeException('Pilih satu unit operasional yang diizinkan.');
    $s=$db->prepare('SELECT id,unit_id,NO_INDUK FROM bayar WHERE id=?');$s->bind_param('i',$id);$s->execute();$row=$s->get_result()->fetch_assoc();$s->close();
    if(!$row) throw new RuntimeException('Transaksi tidak ditemukan pada unit ini.');
    require_once __DIR__.'/student_out.php';sout_assert_student($db,$row['NO_INDUK']);
    if(unit_active_id()!==0 && (int)$row['unit_id']!==unit_active_id()) throw new RuntimeException('Transaksi tidak ditemukan pada unit ini.');
    // The immutable creator stays in the journal. Admin/Kasir request a correction;
    // only the separately checked Super Admin decision can apply that request.
}

function payment_assert_edit_student(string $originalNis, mixed $submittedNis): void
{
    if (!is_string($submittedNis) || trim($submittedNis) !== $originalNis) {
        throw new DomainException('Siswa pada transaksi ini tidak dapat diubah.');
    }
}

function payment_can_print_batch(mysqli $db, string $token): bool
{
    if(!preg_match('/^[a-f0-9]{32}$/D',$token)) return false;
    $s=$db->prepare('SELECT * FROM bayar WHERE payment_batch_token=? ORDER BY payment_batch_sequence,id');$s->bind_param('s',$token);$s->execute();$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
    if(!$rows) return false;
    $groups=payment_activity_for_payments($db,array_column($rows,'id'));
    foreach($rows as $row) if(!payment_capabilities($db,$row,$groups[(int)$row['id']]??[],false,[])['can_print']) return false;
    return true;
}
