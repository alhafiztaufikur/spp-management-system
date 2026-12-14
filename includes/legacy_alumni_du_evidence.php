<?php

/** Paid monthly obligations can support a school period, independently of DU. */
function legacy_alumni_du_monthly_evidence(array $paid): array {
    $years = [];
    foreach (['spp', 'komite'] as $component) {
        foreach ($paid[$component] ?? [] as $month => $amount) {
            $year = lb_period_year_for_import($month);
            if ($amount > 0 && $year !== '') $years[$year][$component][] = $month;
        }
    }
    return $years;
}

function legacy_alumni_du_evidence_basis(array $gap): string {
    if ($gap['placement_id'] !== null) return 'historical_placement';
    if ($gap['monthly_receipts']) return 'monthly_receipts';
    if (isset($gap['activity'])) return 'activity_receipts';
    return 'generic_receipt_year';
}

/** The aggregate contains no identities, receipt keys, or potentially collectible balances. */
function legacy_alumni_du_evidence_summary(array $gaps): array {
    $byYear = $byBasis = $basisByYear = $activityStatus = [];
    $activityRows = $referenceDuplicates = $referenceOnly = 0;
    foreach ($gaps as $gap) {
        $year = $gap['year'];
        $basis = $gap['basis'];
        $byYear[$year] = ($byYear[$year] ?? 0) + 1;
        $byBasis[$basis] = ($byBasis[$basis] ?? 0) + 1;
        $basisByYear[$year][$basis] = ($basisByYear[$year][$basis] ?? 0) + 1;
        if (!isset($gap['activity'])) continue;
        $activity = $gap['activity'];
        $status = $activity['status'];
        $activityStatus[$status] = ($activityStatus[$status] ?? 0) + 1;
        $activityRows += count($activity['main_receipts']);
        $referenceDuplicates += count($activity['duplicate_references']);
        $referenceOnly += count($activity['unmatched_references']);
    }
    ksort($byYear);
    ksort($byBasis);
    ksort($basisByYear);
    foreach ($basisByYear as &$basisCounts) ksort($basisCounts);
    unset($basisCounts);
    ksort($activityStatus);
    return [
        'count'=>count($gaps), 'by_year'=>(object)$byYear,
        'by_basis'=>(object)$byBasis, 'basis_by_year'=>(object)$basisByYear,
        'activity'=>[
            'positions'=>array_sum($activityStatus), 'main_receipt_rows'=>$activityRows,
            'duplicate_reference_rows'=>$referenceDuplicates, 'unmatched_reference_rows'=>$referenceOnly,
            'by_status'=>(object)$activityStatus,
        ],
    ];
}

/** Compare reference copies against the main receipt without counting them as cash. */
function legacy_alumni_du_classify_activity(array $main, array $references, array $recaps, array $rates, string $year, ?string $placementGrade): array {
    $gradeSet = array_unique(array_column($main, 'grade'));
    $grade = count($gradeSet) === 1 ? reset($gradeSet) : '';
    $total = array_sum(array_column($main, 'amount_cents'));
    $tariffRows = $rates[$grade] ?? [];
    $prices = array_unique(array_column($tariffRows, 'amount_cents'));
    $tariff = count($prices) === 1 && reset($prices) > 0 ? reset($prices) : null;
    $fingerprints = array_column($main, 'row_key', 'fingerprint');
    $duplicates = $unmatched = [];
    foreach ($references as $receipt) {
        if (isset($fingerprints[$receipt['fingerprint']])) {
            $duplicates[] = $receipt + ['main_row_key'=>$fingerprints[$receipt['fingerprint']]];
        } else {
            $unmatched[] = $receipt;
        }
    }
    $matchingRecaps = array_values(array_filter($recaps,
        static fn($r) => lma_year($r['year']) !== '' && $r['year'] !== $year
            && $r['grade'] === $grade && $r['amount_cents'] === $total));
    $matchingYears = array_unique(array_column($matchingRecaps, 'year'));
    $conflictingRecaps = array_values(array_filter($recaps, static fn($r) => $r['grade'] === $grade
        && in_array($r['year'], $matchingYears, true) && $r['amount_cents'] !== $total));
    $status = 'unresolved';
    if (!$main) {
        $status = 'reference_only';
    } elseif (count($fingerprints) !== count($main)) {
        $status = 'duplicate_main_review';
    } elseif ($tariff !== null && $total < $tariff) {
        $status = 'below_tariff';
    } elseif ($tariff !== null && $total === $tariff && count($matchingYears) === 1) {
        $status = match (true) {
            (bool)$conflictingRecaps => 'recap_amount_conflict',
            (bool)$unmatched => 'reference_receipt_review',
            $placementGrade === null => 'placement_grade_unconfirmed',
            (int)$placementGrade !== (int)$grade => 'placement_grade_conflict',
            default => 'possible_settled_year_conflict',
        };
    }
    return [
        'status'=>$status, 'receipt_grade'=>$grade ?: null, 'activity_cents'=>$total,
        'tariff_cents'=>$tariff, 'tariff_row_keys'=>array_column($tariffRows, 'row_key'),
        'main_receipts'=>$main, 'duplicate_references'=>$duplicates, 'unmatched_references'=>$unmatched,
        'matching_recaps'=>$matchingRecaps, 'conflicting_recaps'=>$conflictingRecaps,
    ];
}

/** Record where a candidate recap appears, keeping selected keys distinct from context. */
function legacy_alumni_du_recap_references(mysqli $db, int $unit, array $wanted): array {
    if (!$wanted) return [];
    $queries = [
        'obligation'=>"SELECT id, period, evidence AS data FROM legacy_op_obligations_data WHERE unit_id=? AND category='daftar_ulang'",
        'audit'=>"SELECT id, NULL AS period, after_data AS data FROM legacy_op_audit_data WHERE unit_id=? AND entity_type IN ('alumni_du','alumni_du_psb','du_trace')",
    ];
    $result = [];
    foreach ($queries as $origin => $sql) {
        foreach (hp_rows($db, $sql, [$unit]) as $row) {
            $data = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
            $selected = array_fill_keys($data['matched_recap_rows'] ?? [], true);
            if (is_string($data['source_row_key'] ?? null)) $selected[$data['source_row_key']] = true;
            $context = array_fill_keys($data['recap_row_keys'] ?? [], true);
            foreach (array_intersect_key($selected + $context, $wanted) as $rowKey => $unused) {
                $result[$rowKey][] = [
                    'origin'=>$origin, 'id'=>(int)$row['id'], 'year'=>$row['period'] ?? $data['year'] ?? null,
                    'role'=>isset($selected[$rowKey]) ? 'selected' : 'context',
                    'opening_credit_cents'=>(int)($data['opening_credit_cents'] ?? 0),
                ];
            }
        }
    }
    return $result;
}

/** Find the existing operational component for each archived activity row. */
function legacy_alumni_du_receipt_references(mysqli $db, int $unit, array $wanted): array {
    $result = [];
    foreach (array_chunk($wanted, 200, true) as $keys) {
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $sql = "SELECT p.id, p.row_key, p.cancelled, p.source_period, p.items, b.source_id
            FROM legacy_op_payments_data p
            JOIN legacy_full_batches_data b ON b.id=p.batch_id AND b.unit_id=p.unit_id
            WHERE p.unit_id=? AND b.state='completed' AND p.row_key IN ($marks)";
        foreach (hp_rows($db, $sql, [$unit,...array_keys($keys)]) as $row) {
            if ((int)$row['source_id'] !== $keys[$row['row_key']]) continue;
            foreach (json_decode($row['items'], true, 512, JSON_THROW_ON_ERROR) as $item) {
                if (strtoupper((string)($item['column'] ?? $item['source_column'] ?? '')) !== 'U_KEGIATAN') continue;
                $category = $item['category'] ?? '';
                $result[$row['row_key']][] = [
                    'payment_id'=>(int)$row['id'], 'category'=>$category, 'cancelled'=>(bool)$row['cancelled'],
                    'amount_cents'=>lb_amount($item['amount'] ?? null),
                    'du_year'=>$category === 'daftar_ulang' ? lb_payment_year(lma_item_period($item, $row['source_period'])) : null,
                ];
            }
        }
    }
    return $result;
}

function legacy_alumni_du_attach_references(array $activity, array $recapUsage, array $receiptUsage): array {
    foreach ($activity['matching_recaps'] as &$recap) {
        $recap['references'] = $recapUsage[$recap['row_key']] ?? [];
        foreach ($recap['references'] as $use) {
            if ($use['role'] === 'selected' || $use['opening_credit_cents'] > 0) $activity['status'] = 'prior_credit_review';
        }
    }
    unset($recap);
    foreach ($activity['main_receipts'] as &$receipt) {
        $receipt['references'] = $receiptUsage[$receipt['row_key']] ?? [];
        if (!$receipt['references'] && $activity['status'] === 'possible_settled_year_conflict') $activity['status'] = 'unposted_receipt_review';
        foreach ($receipt['references'] as $use) {
            if ($use['category'] === 'daftar_ulang' || $use['cancelled'] || $use['amount_cents'] !== $receipt['amount_cents']) {
                $activity['status'] = 'prior_receipt_review';
            }
        }
    }
    unset($receipt);
    return $activity;
}

function legacy_alumni_du_diagnostics(mysqli $db, array $gaps): array {
    $scopes = [];
    foreach ($gaps as $i => $gap) {
        $scopes[$gap['unit_id']][$gap['source_id']][lma_identity($gap['source_nis'])][$gap['year']] = $i;
    }
    foreach ($scopes as $unit => $sources) {
        $wanted = $receiptKeys = [];
        foreach ($sources as $source => $owners) {
            $main = $references = $recaps = $rates = [];
            $sql = "SELECT source_table, source_nis, row_key, raw_data FROM legacy_finance_rows_data
                WHERE unit_id=? AND source_id=? AND (source_table LIKE 'bayar%' OR source_table IN ('Daftar_ulang','du'))
                ORDER BY id";
            foreach (lf_stream_rows($db, $sql, [$unit,$source]) as $row) {
                $table = $row['source_table'];
                $isTariff = in_array($table, ['Daftar_ulang','du'], true);
                $nis = lma_identity($row['source_nis']);
                if (!$isTariff && !isset($owners[$nis])) continue;
                $raw = json_decode($row['raw_data'], true, 512, JSON_THROW_ON_ERROR);
                $year = lma_year((string)($raw['th_ajaran'] ?? ''));
                if ($year === '') continue;
                $grade = trim((string)($raw[$isTariff || $table === 'bayar_du' ? 'kelas' : 'kelas_du'] ?? ''));
                if ($isTariff) {
                    $rates[$year][$grade][] = ['row_key'=>$row['row_key'], 'amount_cents'=>lb_amount($raw['Jumlah'] ?? $raw['jumlah'] ?? null)];
                    continue;
                }
                if ($table === 'bayar_du') {
                    $amount = lb_amount($raw['jumlah'] ?? null);
                    if ($amount > 0) $recaps[$nis][] = ['year'=>$year, 'grade'=>$grade, 'row_key'=>$row['row_key'], 'amount_cents'=>$amount];
                    continue;
                }
                $index = $owners[$nis][$year] ?? null;
                $amount = lb_amount($raw['U_KEGIATAN'] ?? null);
                if ($index === null || $amount <= 0 || $grade === '' || $grade === '0') continue;
                $receipt = [
                    'row_key'=>$row['row_key'], 'table'=>$table, 'grade'=>$grade, 'amount_cents'=>$amount,
                    'cash_date'=>$raw['TGL_BYR'] ?? null, 'fingerprint'=>lma_receipt_key($raw, 0),
                ];
                if ($table === 'bayar') $main[$index][] = $receipt;
                else $references[$index][] = $receipt;
            }
            foreach ($main + $references as $index => $unused) {
                $gap = $gaps[$index];
                $activity = legacy_alumni_du_classify_activity($main[$index] ?? [], $references[$index] ?? [],
                    $recaps[lma_identity($gap['source_nis'])] ?? [], $rates[$gap['year']] ?? [], $gap['year'], $gap['placement_grade']);
                foreach ($activity['matching_recaps'] as $recap) $wanted[$recap['row_key']][] = $index;
                foreach ($activity['main_receipts'] as $receipt) $receiptKeys[$receipt['row_key']] = (int)$source;
                $gaps[$index]['activity'] = $activity;
            }
        }
        $usage = legacy_alumni_du_recap_references($db, (int)$unit, $wanted);
        $receiptUsage = legacy_alumni_du_receipt_references($db, (int)$unit, $receiptKeys);
        foreach ($sources as $owners) foreach ($owners as $years) foreach ($years as $index) {
            if (!isset($gaps[$index]['activity'])) continue;
            $gaps[$index]['activity'] = legacy_alumni_du_attach_references($gaps[$index]['activity'], $usage, $receiptUsage);
            foreach ($gaps[$index]['activity']['matching_recaps'] as &$recap) {
                $recap['candidate_positions'] = count($wanted[$recap['row_key']]);
                if ($recap['candidate_positions'] > 1 && $gaps[$index]['activity']['status'] === 'possible_settled_year_conflict') {
                    $gaps[$index]['activity']['status'] = 'shared_recap_review';
                }
            }
            unset($recap);
        }
    }
    foreach ($gaps as &$gap) $gap['basis'] = legacy_alumni_du_evidence_basis($gap);
    unset($gap);
    return $gaps;
}

/** Resolve a new private output file without allowing web paths or Windows path aliases. */
function legacy_alumni_du_private_output(string $path, ?string $summaryPath): string {
    require_once __DIR__.'/database_backup.php';
    $path = str_replace('\\', '/', $path);
    $name = basename($path);
    if (!preg_match('/^[a-z0-9][a-z0-9_.-]*\.json$/Di', $name)
        || preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])\./i', $name)) {
        throw new InvalidArgumentException('Gunakan nama berkas JSON privat yang valid.');
    }
    $parent = db_backup_private_path(dirname($path));
    $file = $parent.'/'.$name;
    $summaryPath = $summaryPath === null ? null : str_replace('\\', '/', $summaryPath);
    $summaryDir = $summaryPath === null ? false : realpath(dirname($summaryPath));
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $webroot = $documentRoot === '' ? false : realpath($documentRoot);
    $summaryName = $summaryDir === false ? '' : rtrim(explode(':', basename($summaryPath), 2)[0], ' .');
    $normalParent = db_backup_normal_path($parent);
    if ($normalParent === 'c:/laragon/www'
        || ($webroot !== false && str_starts_with($normalParent.'/', db_backup_normal_path($webroot).'/'))
        || file_exists($file) || is_link($file)
        || ($summaryDir !== false && db_backup_normal_path($summaryDir.'/'.$summaryName) === db_backup_normal_path($file))) {
        throw new RuntimeException('Bukti memerlukan berkas baru di direktori privat yang berbeda dari ringkasan.');
    }
    return $file;
}
