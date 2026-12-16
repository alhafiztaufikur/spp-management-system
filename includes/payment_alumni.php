<?php

function payment_alumni_has_balance(mysqli $db, array $numbers): array {
    $previousScope = $GLOBALS['lb_report_students'][$db->thread_id] ?? null;
    $previousCompact = $GLOBALS['lb_report_compact'][$db->thread_id] ?? null;
    $GLOBALS['lb_report_students'][$db->thread_id] = ['numbers'=>$numbers,'key'=>hash('sha256',serialize($numbers))];
    $GLOBALS['lb_report_compact'][$db->thread_id] = true;
    try {
        return payment_alumni_read_balances($db,$numbers);
    } finally {
        $GLOBALS['lb_report_students'][$db->thread_id] = $previousScope;
        $GLOBALS['lb_report_compact'][$db->thread_id] = $previousCompact;
    }
}

function payment_alumni_read_balances(mysqli $db, array $numbers): array {
    $nisSql = implode(',',array_map(static fn($nis) => "'".$db->real_escape_string($nis)."'",$numbers));
    $eligible = [];
    $monthly = [
        'spp'=>"SELECT t.no_induk,t.bulan,t.tahun,t.nominal_tagihan,
            COALESCE(SUM(CASE WHEN b.status='active' THEN a.nominal_dari_bayar ELSE 0 END),0) AS paid
            FROM tagihan_spp t LEFT JOIN spp_alokasi a ON a.tagihan_spp_id=t.id AND a.unit_id=t.unit_id
            LEFT JOIN spp_alokasi_batch b ON b.id=a.batch_id AND b.unit_id=a.unit_id",
        'komite'=>"SELECT t.no_induk,t.bulan,t.tahun,t.nominal_tagihan,COALESCE(SUM(p.nominal),0) AS paid
            FROM tagihan_komite t LEFT JOIN bayar_komite p ON p.tagihan_komite_id=t.id AND p.unit_id=t.unit_id",
    ];
    foreach ($monthly as $component=>$sql) {
        foreach (hp_rows($db,$sql." WHERE t.status='open' AND t.no_induk IN ($nisSql)
            GROUP BY t.id HAVING t.nominal_tagihan-paid>.001") as $row) {
            $nis=$row['no_induk'];
            if (isset($eligible[$nis])) continue;
            $paid=(float)$row['paid']+lb_monthly_credit($db,$nis,$component,$row['bulan'],$row['tahun']);
            if ((float)$row['nominal_tagihan']-$paid>.001) $eligible[$nis] = true;
        }
    }
    $remainingNumbers = static fn(array $eligible): array => array_values(array_filter(
        $numbers, static fn($nis) => !isset($eligible[$nis])
    ));
    foreach (du_selectable_bills_payload($db, noInduk: $remainingNumbers($eligible)) as $nis => $bills) {
        foreach ($bills as $bill) {
            if ($bill['is_future'] || $bill['sisa'] <= .001) continue;
            $eligible[$nis] = true;
            break;
        }
    }
    foreach (one_time_fee_payload_for_options($db, numbers: $remainingNumbers($eligible)) as $nis => $fees) {
        $psb = $fees['psb'];
        if ($psb['known'] && $psb['total'] - $psb['paid'] > .001) $eligible[$nis] = true;
    }
    $remaining = $remainingNumbers($eligible);
    if (!$remaining) return $eligible;
    $placeholders = implode(',', array_fill(0, count($remaining), '?'));
    $bills = hp_rows($db, "SELECT id,no_induk,nominal_tagihan FROM tagihan_biaya_lain
        WHERE status='open' AND origin<>'purchase' AND no_induk IN ($placeholders)", $remaining);
    if (!$bills) return $eligible;
    $paid = ofb_paid_totals($db, billIds: array_column($bills, 'id'));
    foreach ($bills as $bill) {
        if (ofb_cents($bill['nominal_tagihan']) > ($paid[$bill['id']] ?? 0)) $eligible[$bill['no_induk']] = true;
    }
    return $eligible;
}
