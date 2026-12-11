<?php

function report_principal_unit_scope(mysqli $db, string $choice): int
{
    if (operational_role() && in_array($choice, ['1','2','3'], true)) {
        $unit = (int)$choice;
        unit_set_context($db, $unit);
    } else {
        $unit = unit_report_scope($db, $choice);
    }
    $GLOBALS['global_report_view_unit'] = $unit;
    return $unit;
}

function report_principal_classes(mysqli $db): array
{
    $inUse = array_fill_keys(array_column(report_scoped_query($db,
        'SELECT DISTINCT master_kelas_id FROM siswa WHERE legacy_pending=0 AND master_kelas_id IS NOT NULL'
    )->fetch_all(MYSQLI_ASSOC), 'master_kelas_id'), true);
    return array_values(array_filter(class_all($db, false), static fn($class) =>
        isset($inUse[$class['id']]) || ((int)$class['is_active'] === 1 && !class_is_alumni($class))));
}

function report_principal_filters(mysqli $db, array $query, array $classes): array
{
    $source = ['template'=>'tunggakan-siswa'] + array_intersect_key($query, ['kelas'=>true, 'siswa_status'=>true]);
    if (($query['mode'] ?? '') === 'all') unset($source['kelas']);
    return report_filters($db, $source, true, [
        'classes'=>$classes,
        'years'=>[['label'=>du_current_academic_year()]],
        'billingCategories'=>[],
    ]);
}

function report_principal_debt_students(mysqli $db, array $filters, string $today, ?callable $rosterMatch = null): array
{
    $filters['q'] = '';
    $filters['_debt_current_roster'] = true;
    $filters['_principal_letter'] = true;
    $thread = $db->thread_id;
    $priorCompact = $GLOBALS['lb_report_compact'][$thread] ?? null;
    $priorProjection = $GLOBALS['lb_read_projection'][$thread] ?? null;
    $GLOBALS['lb_report_compact'][$thread] = true;
    $GLOBALS['lb_read_projection'][$thread] = true;
    try {
        return report_student_debt_groups($db, $filters, '', [], $today, $rosterMatch);
    } finally {
        if ($priorCompact === null) unset($GLOBALS['lb_report_compact'][$thread]);
        else $GLOBALS['lb_report_compact'][$thread] = $priorCompact;
        if ($priorProjection === null) unset($GLOBALS['lb_read_projection'][$thread]);
        else $GLOBALS['lb_read_projection'][$thread] = $priorProjection;
    }
}

function report_principal_detail_key(array $row, bool $combined = false): string
{
    $classId = (int)($row['master_kelas_id'] ?? 0);
    if ($classId > 0) return 'rombel:'.$classId;
    $label = (string)($row['kelas'] ?? '');
    if ($combined && !isset($row['kelas_asli'])) $label = unit_label((int)$row['unit_id']).' · '.$label;
    return 'kelas:'.(int)($row['tingkat'] ?? 0).':'.$label;
}

function report_principal_detail(mysqli $db, array $filters, string $today, string $key): ?array
{
    if (!preg_match('/^(rombel:[1-9]\d*|kelas:\d+:[^\r\n]*)$/D', $key)) return null;
    $combined = report_query_unit_id() === 0;
    $students = report_principal_debt_students($db, $filters, $today,
        static fn(array $row) => report_principal_detail_key($row, $combined) === $key);
    if (!$students) return null;
    $row = report_principal_debt_rows($students)[0];
    if ($combined) {
        $row['kelas_asli'] = $row['kelas'];
        $row['kelas'] = unit_label((int)$row['unit_id']).' · '.$row['kelas'];
    }
    $totalStudents = null;
    $classId = (int)$row['master_kelas_id'];
    if ($classId > 0) {
        $totalStudents = (int)report_scoped_query($db, 'SELECT COUNT(*) FROM siswa s WHERE s.master_kelas_id='.$classId
            .report_student_status_where($filters))->fetch_row()[0];
    }
    return ['row'=>$row, 'students'=>$students, 'total_students'=>$totalStudents];
}

function report_principal_periods(array $student): array
{
    $periods = [];
    foreach ($student['items'] as $item) {
        $period = trim((string)($item['periode'] ?? ''));
        if ($period !== '') $periods[$period] = true;
    }
    return array_keys($periods);
}
