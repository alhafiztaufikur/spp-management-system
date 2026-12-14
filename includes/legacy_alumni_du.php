<?php

require_once __DIR__.'/legacy_du.php';
require_once __DIR__.'/legacy_billing_reconstruction.php';
require_once __DIR__.'/legacy_alumni_du_psb.php';
require_once __DIR__.'/legacy_operational.php';
require_once __DIR__.'/legacy_alumni_du_evidence.php';

function legacy_alumni_du_recap_matches_credit(array $rows, int $grade, int $credit): bool {
    return $credit > 0 && array_unique(array_column($rows,'grade')) === [(string)$grade]
        && array_unique(array_column($rows,'amount'),SORT_STRING) === [$credit];
}

function legacy_alumni_du_cohort_grade(
    int $unit, string $sourceNis, string $schoolNis, int $graduationYear, string $year,
    array $placements, array $recapGrades, array $receiptGrades, array $recapByYear = [], array $credits = []
): ?int {
    $entry = lop_entry_year($sourceNis);
    if ($entry === null || $entry !== lop_entry_year($schoolNis) || lma_year($year) === '') return null;
    $start = (int)substr($entry,0,4);
    [$first,$last] = unit_level_bounds($unit);
    $entryGrade = $last + 1 - ($graduationYear - $start);
    $grade = $entryGrade + (int)substr($year,0,4) - $start;
    if ($entryGrade < $first || $entryGrade > $last || $grade < $entryGrade || $grade > $last) return null;
    if ($receiptGrades && $receiptGrades !== [(string)$grade]) return null;
    if ((int)($placements[$year]['kelas']??0) !== $grade
        && !in_array((string)$grade,$recapGrades,true) && !$receiptGrades) return null;

    $matches = 0;
    $adjacentPaid = false;
    $conflicts = $lagged = 0;
    foreach ($placements as $label=>$placement) {
        if ($label === $year || ($placement['status']??'') === 'dibatalkan') continue;
        $other = (int)($placement['kelas']??0);
        if ($other < $first || $other > $last) continue;
        $expected = $entryGrade + (int)substr($label,0,4) - $start;
        if ($other === $expected) {
            $matches++;
            $adjacentPaid = $adjacentPaid || (abs((int)substr($label,0,4)-(int)substr($year,0,4))===1
                && legacy_alumni_du_recap_matches_credit($recapByYear[$label]??[],$expected,$credits[$label]??0));
        }
        else {
            $conflicts++;
            if ($expected > $first && $expected <= $last && $other === $expected - 1) $lagged++;
        }
    }
    if ($entryGrade !== $first) {
        $confirmedTransfer = $matches===1 && $conflicts===0 && $adjacentPaid
            && (int)($placements[$year]['kelas']??0)===$grade && in_array((string)$grade,$recapGrades,true);
        return ($matches >= 2 && $matches > $conflicts) || $confirmedTransfer ? $grade : null;
    }
    if ($matches > $conflicts) return $grade;
    if ($conflicts === 0 || $lagged !== $conflicts || (int)($placements[$entry]['kelas']??0) !== $first
        || ($placements[$entry]['status']??'') === 'dibatalkan') return null;

    foreach ($recapByYear as $label=>$rows) {
        if ($label === $year) continue;
        $expected = $first + (int)substr($label,0,4) - $start;
        $credit = $credits[$label] ?? 0;
        if ($expected > $first && $expected <= $last && legacy_alumni_du_recap_matches_credit($rows,$expected,$credit)) return $grade;
    }
    return null;
}

/** Collect evidence gaps separately so they cannot enter the list of billable positions. */
function legacy_alumni_du_plan(mysqli $db, ?array &$evidenceMissing = null): array {
    $billing = lb_cache($db, refresh: true);
    $alumni = array_column(hp_rows($db, "SELECT o.id,m.graduation_year
        FROM legacy_op_owners o JOIN siswa s ON s.id=o.student_id AND s.unit_id=o.unit_id
        LEFT JOIN master_kelas m ON m.id=s.master_kelas_id AND m.unit_id=s.unit_id
        WHERE s.is_active=0 AND s.legacy_pending=0 AND (m.legacy_kind='alumni' OR EXISTS (
            SELECT 1 FROM siswa_tahun_ajaran p WHERE p.unit_id=s.unit_id AND p.no_induk=s.NO_INDUK AND p.status='lulus'
        ))"), 'graduation_year','id');
    $owners = array_intersect_key($billing['owner_students'],$alumni);
    if (!$owners) return [];

    $recaps = $placements = $blocked = [];
    foreach (hp_rows($db, "SELECT source_id,source_nis,row_key,raw_data FROM legacy_finance_rows WHERE source_table='bayar_du'") as $row) {
        $raw = json_decode($row['raw_data'], true, 512, JSON_THROW_ON_ERROR);
        $year = lma_year((string)($raw['th_ajaran'] ?? ''));
        if ($year === '') continue;
        $recaps[$row['source_id'].'|'.lma_identity($row['source_nis'])][$year][] = ['amount'=>lb_amount($raw['jumlah'] ?? null),
            'grade'=>trim((string)($raw['kelas'] ?? '')), 'row_key'=>$row['row_key']];
    }
    foreach (hp_rows($db, 'SELECT p.*,y.label FROM siswa_tahun_ajaran p
        JOIN tahun_ajaran y ON y.id=p.tahun_ajaran_id AND y.unit_id=p.unit_id') as $row) {
        $placements[$row['no_induk']][$row['label']] = $row;
    }
    foreach (hp_rows($db, "SELECT no_induk,tahun_ajaran_snapshot AS year FROM tagihan_daftar_ulang
        UNION SELECT s.NO_INDUK,c.period FROM legacy_full_coverage c
            JOIN siswa s ON s.id=c.student_id AND s.unit_id=c.unit_id WHERE c.category='daftar_ulang'
        UNION SELECT s.NO_INDUK,o.period FROM legacy_op_obligations o
            JOIN legacy_op_owners w ON w.id=o.owner_id AND w.unit_id=o.unit_id
            JOIN siswa s ON s.id=w.student_id AND s.unit_id=w.unit_id WHERE o.category='daftar_ulang'") as $row) {
        $blocked[$row['no_induk']][$row['year']] = true;
    }
    $traces = ldu_payment_items($db, owners: array_keys($owners), includeGrade: true);
    $savedCoverage = [];
    foreach (hp_rows($db,legacy_alumni_du_psb_rows_sql()) as $row) {
        $savedCoverage[$row['owner_id']][$row['year_label']] = (int)$row['grade'];
    }
    [$first, $last] = unit_level_bounds();
    $current = du_current_academic_year();
    $plan = [];
    foreach ($owners as $owner) {
        $nis = $owner['NO_INDUK'];
        $source = (int)$owner['source_id'];
        $recapsByYear = $recaps[$source.'|'.lma_identity($owner['source_identity'])] ?? [];
        $years = array_fill_keys(array_keys($placements[$nis] ?? []), true);
        $years += $recapsByYear;
        $years += $billing['paid'][$owner['id']]['du'] ?? [];
        $monthlyEvidence = $evidenceMissing === null ? [] : legacy_alumni_du_monthly_evidence($billing['paid'][$owner['id']] ?? []);
        ksort($years);
        foreach (array_keys($years) as $year) {
            if (lma_year((string)$year) === '' || $year >= $current || isset($blocked[$nis][$year])) continue;
            $placement = $placements[$nis][$year] ?? null;
            if (($placement['status'] ?? '') === 'dibatalkan') continue;
            $recap = $recapsByYear[$year] ?? [];
            $detail = $traces[$owner['unit_id'].'|'.$owner['id'].'|'.$year] ?? [];
            $tariffs = $billing['tariffs'][$source] ?? [];
            $personal = ldu_source_proof($owner, $tariffs, $year);
            $position = ['owner'=>$owner,'year'=>$year,'placement'=>$placement,'recap'=>$recap,'detail'=>$detail];
            $amounts = array_unique(array_column($recap, 'amount'), SORT_REGULAR);
            $grades = array_unique(array_column($recap, 'grade'));
            $validReceipts = array_filter($detail,static fn($row) => !$row['cancelled']);
            $receiptGrades = array_values(array_unique(array_filter(array_column($validReceipts, 'du_grade'), 'strlen')));
            $savedGrade = $savedCoverage[$owner['id']][$year] ?? (!empty($placement['du_covered_by_psb']) ? (int)$placement['kelas'] : null);
            $coveredGrade = $savedGrade ?? legacy_alumni_du_psb_grade((int)$owner['unit_id'],$placement['kelas'] ?? null,$grades,$receiptGrades);
            if ($coveredGrade !== null) {
                $plan[] = $position + ['grade'=>$coveredGrade,'covered_psb'=>true,'coverage_saved'=>$savedGrade!==null,'reason'=>null];
                continue;
            }
            if (!$recap && !$detail && empty($personal['known'])) {
                if ($evidenceMissing !== null) {
                    $evidenceMissing[] = [
                        'unit_id'=>(int)$owner['unit_id'], 'source_id'=>$source, 'student_id'=>(int)$owner['student_id'],
                        'source_nis'=>$owner['source_identity'], 'nis'=>$nis, 'year'=>$year,
                        'placement_id'=>isset($placement['id'])?(int)$placement['id']:null,
                        'placement_grade'=>$placement['kelas']??null, 'monthly_receipts'=>$monthlyEvidence[$year]??[],
                    ];
                }
                continue;
            }

            $recapGrade = count($grades) === 1 ? reset($grades) : null;
            $grade = (int)($placement['kelas'] ?? $recapGrade ?? ($personal['grade'] ?? 0));
            $gradeBasis = $placement ? 'historical_placement' : 'legacy_du_recap';
            if ($recapGrade !== null && $receiptGrades === [$recapGrade]) {
                $grade = (int)$recapGrade;
                $gradeBasis = 'legacy_du_recap_and_receipt';
            }
            $resolvedConflict = false;
            $paid = $billing['paid'][$owner['id']]['du'][$year] ?? 0;
            if ($grade < $first || $grade > $last || du_psb_initial_grade((int)$owner['unit_id'],$grade)
                || ($grades && (count($grades) !== 1 || reset($grades) !== (string)$grade))
                || ($placement && (int)$placement['kelas']!==$grade && $gradeBasis==='legacy_du_recap_and_receipt')) {
                $receiptGrade=count($receiptGrades)===1 ? reset($receiptGrades) : '';
                $matchingRecap=array_values(array_filter($recap,static fn($row) => $row['grade']===$receiptGrade));
                if (preg_match('/^[0-9]{1,2}$/D',$receiptGrade) && (int)$receiptGrade>$first && (int)$receiptGrade<=$last
                    && legacy_alumni_du_recap_matches_credit($matchingRecap,(int)$receiptGrade,$paid)) {
                    $grade=(int)$receiptGrade;
                    $gradeBasis='legacy_du_recap_and_receipt';
                } else {
                    $grade=legacy_alumni_du_cohort_grade((int)$owner['unit_id'],(string)$owner['source_identity'],$nis,
                        (int)$alumni[$owner['id']],$year,$placements[$nis]??[],array_values($grades),$receiptGrades,
                        $recapsByYear,$billing['paid'][$owner['id']]['du']??[]);
                    $gradeBasis='nis_and_historical_placements';
                    $position['cohort_entry'] = lop_entry_year($nis);
                    $position['cohort_graduation'] = (int)$alumni[$owner['id']];
                }
                if ($grade === null) {
                    $plan[] = $position + ['reason_code'=>'historical_grade','reason'=>'Kelas historis berbeda atau tidak tercatat.'];
                    continue;
                }
                if (du_psb_initial_grade((int)$owner['unit_id'],$grade)) {
                    $plan[] = $position + ['grade'=>$grade,'covered_psb'=>true,'coverage_saved'=>false,'reason'=>null];
                    continue;
                }
                $resolvedConflict = true;
                $recap = array_values(array_filter($recap,static fn($row) => $row['grade'] === (string)$grade));
                $amounts = array_unique(array_column($recap,'amount'),SORT_STRING);
                if (!$recap && !$receiptGrades) {
                    $plan[] = $position + ['reason_code'=>'historical_grade','reason'=>'Belum ada bukti DU untuk kelas hasil pencocokan NIS.'];
                    continue;
                }
                $position['matched_recap_rows'] = array_column($recap,'row_key');
            }
            $recapAmount = $amounts ? reset($amounts) : null;
            $original = array_sum(array_column($detail, 'amount_cents'));
            $unmatchedCredits = !$detail && $resolvedConflict && array_filter($position['recap'],
                static fn($row) => ($row['amount']??0)>0 && $row['amount']!==$recapAmount);
            if ($recap && (count($amounts) !== 1 || $recapAmount === null
                || $unmatchedCredits || ($detail && $paid !== $recapAmount && $original !== $recapAmount))) {
                $plan[] = $position + ['reason_code'=>'historical_payment','reason'=>'Rekap dan rincian pembayaran DU berbeda.'];
                continue;
            }
            $opening = !$detail && $recapAmount !== null ? $recapAmount : 0;
            $rateRows = $tariffs[$year][(string)$grade] ?? [];
            $rates = array_unique(array_map(static fn($r) => lb_amount($r['Jumlah'] ?? $r['jumlah'] ?? null), $rateRows), SORT_STRING);
            $individual = !empty($personal['known']) && (int)$personal['grade'] === $grade;
            $gross = $individual ? lb_result_cents($personal['gross']) : (count($rates) === 1 ? reset($rates) : null);
            $principal = $individual ? lb_result_cents($personal['total']) : $gross;
            if (!$gross) {
                $plan[] = $position + ['reason'=>'Tarif DU historis tidak tersedia atau berbeda.'];
                continue;
            }
            if ($resolvedConflict && $principal < $paid + $opening) {
                $plan[] = $position + ['reason_code'=>'historical_payment','reason'=>'Penerimaan DU lebih besar dari tarif arsip.'];
                continue;
            }
            if ($principal <= 0 || (!$resolvedConflict && $principal <= $paid + $opening)) continue;
            $plan[] = $position + ['grade'=>$grade,'grade_basis'=>$gradeBasis,'gross'=>$gross,'principal'=>$principal,'paid'=>$paid,
                'opening'=>$opening,'tariff_rows'=>array_column($rateRows, '_source_row_key'),'reason'=>null];
        }
    }
    return $plan;
}

function legacy_alumni_du_apply(mysqli $db, int $actor): array {
    $evidenceMissing = [];
    $plan = legacy_alumni_du_plan($db, $evidenceMissing);
    $diagnostics = legacy_alumni_du_diagnostics($db, $evidenceMissing);
    $result = ['changes'=>0,'bills_created'=>0,'settled_recorded'=>0,'covered_psb'=>0,'coverage_recorded'=>0,'remaining_cents'=>0,
        'years'=>[],'exceptions'=>[],'du_evidence_missing'=>legacy_alumni_du_evidence_summary($diagnostics)];
    $batches = [];
    foreach ($plan as $row) {
        ['owner'=>$owner,'year'=>$year,'placement'=>$placement] = $row;
        $nis = $owner['NO_INDUK'];
        if (!empty($row['covered_psb'])) {
            $result['covered_psb']++;
            if (!empty($row['coverage_saved'])) continue;
            lbr_audit($db,$actor,LEGACY_ALUMNI_DU_PSB_AUDIT,(int)$owner['id'],[],[
                'year'=>$year,'grade'=>$row['grade'],'policy_version'=>DU_PSB_POLICY_VERSION,
                'placement_id'=>$placement['id']??null,'recap_row_keys'=>array_column($row['recap'],'row_key'),
                'receipt_keys'=>array_column($row['detail'],'detail_key'),
            ] + array_intersect_key($row,array_flip(['cohort_entry','cohort_graduation'])),'alumni-du-psb|'.$owner['id'].'|'.$year);
            $result['coverage_recorded']++;
            $result['changes']++;
            $batches[] = $owner['batch_id'];
            continue;
        }
        if ($row['reason'] !== null) {
            $result['exceptions'][] = ['student_id'=>$owner['student_id'],'year'=>$year,'reason'=>$row['reason'],
                'reason_code'=>$row['reason_code']??'historical_tariff'];
            continue;
        }
        $yearId = $placement['tahun_ajaran_id'] ?? hp_one($db, 'SELECT id FROM tahun_ajaran WHERE label=? FOR UPDATE', [$year])['id'] ?? null;
        if (!$yearId) {
            [$start, $end] = du_year_dates($year);
            lf_query($db, "INSERT INTO tahun_ajaran(label,tanggal_mulai,tanggal_selesai,status) VALUES(?,?,?,'draft')", [$year,$start,$end]);
            $yearId = $db->insert_id;
            $result['changes']++;
        }
        $grade = (string)$row['grade'];
        $placementId = $placement['id'] ?? null;
        if (!$placementId) {
            lf_query($db, "INSERT INTO siswa_tahun_ajaran(tahun_ajaran_id,no_induk,kelas,kelas_rombel_snapshot,status)
                VALUES(?,?,?,?,'pindah')", [$yearId,$nis,$grade,$grade]);
            $placementId = $db->insert_id;
            $result['changes']++;
        }
        $master = hp_one($db, 'SELECT id FROM Daftar_ulang WHERE tahun_ajaran_id=? AND kelas=? FOR UPDATE', [$yearId,$grade]);
        $masterId = $master['id'] ?? null;
        if (!$masterId) {
            lf_query($db, 'INSERT INTO Daftar_ulang(tahun_ajaran_id,th_ajaran,kelas,Jumlah) VALUES(?,?,?,?)',
                [$yearId,$year,$grade,lf_money($row['gross'])]);
            $masterId = $db->insert_id;
            $result['changes']++;
        }
        lf_query($db, 'INSERT INTO tagihan_daftar_ulang(tahun_ajaran_id,penempatan_id,master_daftar_ulang_id,no_induk,
            kelas_snapshot,tahun_ajaran_snapshot,nominal_awal,nominal_tagihan) VALUES(?,?,?,?,?,?,?,?)',
            [$yearId,$placementId,$masterId,$nis,$grade,$year,lf_money($row['gross']),lf_money($row['principal'])]);
        $billId = $db->insert_id;
        $remaining = $row['principal'] - $row['paid'] - $row['opening'];
        $evidence = ['rule'=>LB_RULE_VERSION,'basis'=>'alumni_historical_du','bill_id'=>$billId,'source_id'=>$owner['source_id'],
            'opening_credit_cents'=>$row['opening'],'tariff_row_keys'=>$row['tariff_rows'],
            'recap_row_keys'=>array_column($row['recap'], 'row_key'),'placement_id'=>$placementId,'grade_basis'=>$row['grade_basis']]
            + array_intersect_key($row,array_flip(['cohort_entry','cohort_graduation','matched_recap_rows']));
        lf_query($db, "INSERT INTO legacy_op_obligations(unit_id,owner_id,category,period,principal,remaining,evidence)
            VALUES(?,?,'daftar_ulang',?,?,?,?)",
            [$owner['unit_id'],$owner['id'],$year,lf_money($row['principal']),lf_money($remaining),lf_json($evidence)]);
        $obligationId = $db->insert_id;
        lbr_audit($db,$actor,'alumni_du',$obligationId,[], $evidence + [
            'year'=>$year,'grade'=>$grade,'principal_cents'=>$row['principal'],'remaining_cents'=>$remaining,
            'receipt_keys'=>array_column($row['detail'], 'detail_key'),
        ], 'alumni-du|'.$owner['id'].'|'.$year);
        $batches[] = $owner['batch_id'];
        $result['changes'] += 3;
        if ($remaining > 0) $result['bills_created']++;
        else $result['settled_recorded']++;
        $result['remaining_cents'] += $remaining;
        $result['years'][$year] = ($result['years'][$year] ?? 0) + 1;
    }
    lb_cache($db, refresh: true, invalidateOnly: true);
    lb_refresh_manifests($db, $batches);
    return $result;
}
