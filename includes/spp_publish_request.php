<?php

/** Accept a compact selection from the master and ordinary form fields from the fallback. */
function spp_publish_selection(array $post): array {
    $students = [];
    $starts = [];
    if (array_key_exists('spp_selection', $post)) {
        $raw = $post['spp_selection'];
        if (!is_string($raw) || strlen($raw) > 1000000) {
            throw new DomainException('Pilihan siswa tidak valid.');
        }
        $rows = json_decode($raw, false, 4);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 10000) {
            throw new DomainException('Pilihan siswa tidak valid.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2 || !is_string($row[0]) || trim($row[0]) === '') {
                throw new DomainException('Pilihan siswa tidak valid.');
            }
            [$nis, $month] = $row;
            $students[] = $nis;
            if ($month !== null) $starts[$nis] = $month;
        }
    } else {
        if (isset($post['spp_selection_mode']) && ($post['spp_selection_complete'] ?? '') !== '1') {
            throw new DomainException('Pilihan siswa tidak terkirim lengkap. Kurangi jumlah siswa atau aktifkan JavaScript.');
        }
        $students = $post['selected_students'] ?? [];
        $starts = $post['start_month'] ?? [];
        if (!is_array($students) || !is_array($starts) || count($students) > 10000) {
            throw new DomainException('Pilihan siswa tidak valid.');
        }
    }
    $selected = [];
    $months = [];
    foreach ($students as $input) {
        if (!is_string($input) || trim($input) === '') throw new DomainException('Pilihan siswa tidak valid.');
        $nis = trim($input);
        $selected[$nis] = $nis;
        if (!array_key_exists($input, $starts)) continue;
        $month = $starts[$input];
        if (!is_string($month) || !preg_match('/^(0[1-9]|1[0-2])$/D', $month)) {
            throw new DomainException('Bulan mulai tagihan tidak valid.');
        }
        $months[$nis] = $month;
    }
    if (!$selected) throw new DomainException('Pilih minimal satu siswa untuk penerbitan SPP.');
    return ['students'=>array_values($selected), 'starts'=>$months];
}
