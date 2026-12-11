<?php
require_once __DIR__.'/legacy_du.php';
require_once __DIR__.'/legacy_du_reconstruction.php';

function du_master_rates(mysqli $db, int $yearId): array {
    if (!$yearId) return [];
    $rates = [];
    foreach (hp_rows($db, 'SELECT id,kelas,Jumlah FROM Daftar_ulang WHERE tahun_ajaran_id=?', [$yearId]) as $row) {
        $rates[(int)$row['kelas']] = $row;
    }
    return $rates;
}

/** The same token protects rate changes and year actions across tabs. */
function du_master_version(mysqli $db, array $year, array $rates): string {
    $yearId = (int)($year['id'] ?? 0);
    $audit = $yearId ? hp_one($db, "SELECT MAX(id) AS version FROM daftar_ulang_audit_log
        WHERE tahun_ajaran_id=? AND aksi IN ('buat_tarif','ubah_tarif','tetapkan_tarif','tutup_tahun','buka_tahun')", [$yearId]) : null;
    $nominals = array_map(static fn($row) => lf_cents($row['Jumlah']), $rates);
    ksort($nominals, SORT_NUMERIC);
    return hash('sha256', lf_json([unit_active_id(), $year['label'], $year['status'], (int)($audit['version'] ?? 0), $nominals]));
}

function du_master_money(int $cents): string {
    [$whole, $fraction] = explode('.', lf_money($cents));
    return preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole).($fraction === '00' ? '' : ','.$fraction);
}

function du_master_summary(mysqli $db, int $yearId, string $label): array {
    $active = [];
    $issued = [];
    $totals = [];
    $total = 0;
    $roster = du_target_roster($db, $label);
    foreach ($roster as $student) {
        $grade = $student['grade'];
        if ($grade !== null) $active[$grade] = ($active[$grade] ?? 0) + 1;
    }
    if ($yearId) {
        foreach (hp_rows($db, "SELECT no_induk,kelas_snapshot,nominal_tagihan
            FROM tagihan_daftar_ulang WHERE tahun_ajaran_id=? AND status='open'", [$yearId]) as $bill) {
            $grade = (int)$bill['kelas_snapshot'];
            $amount = lf_cents($bill['nominal_tagihan']);
            $totals[$grade] = ($totals[$grade] ?? 0) + $amount;
            $total += $amount;
            if (($roster[$bill['no_induk']]['grade'] ?? null) === $grade) {
                $issued[$grade] = ($issued[$grade] ?? 0) + 1;
            }
        }
    }
    return ['active'=>$active, 'issued'=>$issued, 'totals'=>$totals, 'total'=>$total];
}

/** Empty is unchanged. A nonempty amount must be a positive Indonesian money value. */
function du_master_rate_cents(mixed $value,int $grade): ?int {
    if(!is_string($value)&&!is_int($value))throw new DomainException('Nominal kelas '.$grade.' tidak valid.');
    $value=trim((string)$value);if($value==='')return null;
    if(!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D',$value))throw new DomainException('Isi nominal rupiah yang valid untuk kelas '.$grade.'.');
    $cents=lf_cents(str_replace(',','.',str_replace('.','',$value)));
    if(du_psb_initial_grade(unit_active_id(),$grade)){if($cents===0)return null;throw new DomainException('DU kelas '.$grade.' tercakup PSB; tarif terpisah hanya untuk kelas lanjutan.');}
    if($cents<=0)throw new DomainException('Nominal kelas '.$grade.' harus lebih dari Rp0; kosongkan jika belum ditetapkan.');
    return $cents;
}

function du_master_sync_legacy(mysqli $db, string $label, array $pendingBatches = [], bool $reclassifiedPayments = false): void {
    if (!lop_ready($db)) return;
    // Reclassified receipts can affect multiple years. Rate and bill changes affect the selected year.
    $owners = $reclassifiedPayments
        ? array_column(lb_cache($db)['students'], 'id')
        : array_column(hp_rows($db, "SELECT DISTINCT owner_id FROM legacy_op_obligations
            WHERE category='daftar_ulang' AND period=?", [$label]), 'owner_id');
    lb_refresh_manifests($db, array_merge($pendingBatches, lb_sync_owners($db, $owners)));
}

/** Caller owns transaction: validation, rates, publication and evidence commit together. */
function du_master_save_and_complete(mysqli $db,int $yearId,string $label,mixed $amounts,int $actor): array {
    $year=lf_one($db,'SELECT * FROM tahun_ajaran WHERE id=? AND label=? FOR UPDATE',[$yearId,$label]);
    if(!$year||$year['status']==='closed')throw new DomainException('Tahun ajaran tertutup atau tidak tersedia; tarif dan tagihan tidak diubah.');
    if(!du_publishable_year($label))throw new DomainException('Penerbitan DU hanya untuk tahun berjalan dan tepat satu tahun berikutnya.');
    if($label===du_next_year()&&!du_advance_schema_ready($db))throw new DomainException('Skema DU perlu ditingkatkan sebelum penerbitan awal.');
    if(!is_array($amounts))throw new DomainException('Formulir tarif tidak valid.');
    [$first,$last]=unit_level_bounds();$validated=[];
    foreach($amounts as $grade=>$value){if(!ctype_digit((string)$grade)||(int)$grade<$first||(int)$grade>$last)throw new DomainException('Kelas tarif tidak sesuai unit aktif.');$cents=du_master_rate_cents($value,(int)$grade);if($cents!==null)$validated[(int)$grade]=$cents;}
    $savedGrades=[];$aligned=0;
    foreach($validated as $grade=>$cents){
        $master=lf_one($db,'SELECT * FROM Daftar_ulang WHERE tahun_ajaran_id=? AND kelas=? FOR UPDATE',[$yearId,(string)$grade]);
        if($master&&lf_cents($master['Jumlah'])===$cents)continue;
        $rateAligned=0;
        if(!$master){lf_query($db,'INSERT INTO Daftar_ulang(tahun_ajaran_id,th_ajaran,kelas,Jumlah) VALUES(?,?,?,?)',[$yearId,$label,(string)$grade,lf_money($cents)]);$id=(int)$db->insert_id;}
        else{$id=(int)$master['id'];$rateAligned=du_sync_open_bills_for_master_rate($db,$id,$label,(float)$master['Jumlah'],$cents/100);$aligned+=$rateAligned;lf_query($db,'UPDATE Daftar_ulang SET Jumlah=? WHERE id=?',[lf_money($cents),$id]);}
        du_write_audit($db,$yearId,$id,$master?'ubah_tarif':'buat_tarif',$master?['jumlah'=>$master['Jumlah']]:null,['kelas'=>(string)$grade,'jumlah'=>$cents/100,'basis'=>'system','policy'=>'new_bill_full_rate_unless_individual_discount_proven'],$rateAligned);
        $savedGrades[] = $grade;
    }
    if ($savedGrades) lb_mark_du_master($db, $label, $savedGrades);
    $saved = count($savedGrades);
    if($label===du_next_year()){
        $publication=du_publish_advance($db,$yearId,$label,$actor);
        $result=['rates_saved'=>$saved,'unpaid_bills_aligned'=>$aligned,'payments_reclassified'=>0]+$publication;
        if($saved||$aligned||$publication['created']||$publication['linked'])du_write_audit($db,$yearId,null,'simpan_lengkapi',null,$result,$publication['created']);
        du_master_sync_legacy($db, $label);
        return $result;
    }
    $coverage=du_psb_reconcile($db,$label,$actor);
    $pendingBatches=[];
    $tracking=ldu_reconstruct_payments($db,$actor,$pendingBatches);
    $created=du_publish_year_from_active_students($db,$yearId,$label,$pendingBatches);
    $result=['rates_saved'=>$saved,'created'=>$created,'existing'=>max(0,(int)($GLOBALS['du_publish_result']['existing']??0)-$aligned),'unknown'=>(int)($GLOBALS['du_publish_result']['unknown']??0),'unpaid_bills_aligned'=>$aligned,'payments_reclassified'=>$tracking['receipts'],'covered_psb'=>(int)($GLOBALS['du_publish_result']['covered_psb']??$coverage['covered_psb']),'conflicts'=>(int)($GLOBALS['du_publish_result']['conflicts']??$coverage['conflicts'])];
    if($saved||$created||$aligned||$coverage['changes'])du_write_audit($db,$yearId,null,'simpan_lengkapi',null,$result,$created);
    du_master_sync_legacy($db, $label, $pendingBatches, $tracking['receipts'] > 0);
    return $result;
}
