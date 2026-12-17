<?php
require_once __DIR__.'/payment_permissions.php';
require_once __DIR__.'/legacy_full_read.php';
require_once __DIR__.'/payment_return.php';
require_once __DIR__.'/authorization_presentation.php';
require_once __DIR__.'/payment_period.php';

const PAYMENT_HISTORY_PAGE_SIZES = [10, 25, 50];
const PAYMENT_HISTORY_DEFAULT_PAGE_SIZE = 25;

function payment_history_dates(array $input): array
{
    $read = static function (string $key) use ($input): ?DateTimeImmutable {
        $value = $input[$key] ?? '';
        if ($value === '') return null;
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)
            || !($date = spp_date_value($value)) || $value < '1000-01-01' || $value >= '9999-12-31') {
            throw new InvalidArgumentException('Tanggal riwayat tidak valid.');
        }
        return $date;
    };
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    $single = $read('tanggal');
    $start = $read('tanggal_awal') ?? $single ?? $today->modify('first day of this month');
    $end = $read('tanggal_akhir') ?? $single ?? $today;
    if ($start > $end) [$start, $end] = [$end, $start];
    return [$start->format('Y-m-d'), $end->format('Y-m-d'), $end->modify('+1 day')->format('Y-m-d 00:00:00')];
}

function payment_history_money($value): string { return 'Rp '.number_format((float)$value,abs((float)$value-round((float)$value))>.00001?2:0,',','.'); }
function payment_history_class($raw): string { $raw=trim((string)$raw);$year=function_exists('lop_alumni_year')?lop_alumni_year($raw):null;return $year?'Alumni'.$year:($raw?:'Tidak tercatat'); }
function payment_history_period(array $p): string
{
    if (!empty($p['payment_period_label'])) return $p['payment_period_label'];
    if((int)($p['id']??0)<0)return trim((string)($p['source_period']??$p['BULAN']??''))?:'Tidak tercatat';
    $months=['Januari'=>'01','Februari'=>'02','Maret'=>'03','April'=>'04','Mei'=>'05','Juni'=>'06','Juli'=>'07','Agustus'=>'08','September'=>'09','Oktober'=>'10','November'=>'11','Desember'=>'12'];
    $raw=(string)($p['BULAN']??'');
    return ($months[$raw]??str_pad($raw,2,'0',STR_PAD_LEFT)).' '.($p['TAHUN']??'Tidak tercatat');
}
function payment_history_numeric_period(string $period): string
{
    $period = trim($period);
    $months = [];
    foreach (preg_split('~\s*[–—]\s*|\s+-\s+~u',$period,2) ?: [$period] as $part) {
        $month = lb_payment_month($part);
        if ($month === '') return $period;
        $months[] = payment_period_numeric_label($month);
    }
    return implode(' – ',$months);
}
function payment_history_period_html(array $payment): string
{
    $period=trim(payment_history_period($payment));
    $label=authorization_escape($period);
    $numeric=payment_history_numeric_period($period);
    if($numeric===$period)return $label;
    return '<span class="ph-period-default">'.$label.'</span><span class="ph-period-numeric">'.authorization_escape($numeric).'</span>';
}
function payment_history_model(mysqli $db,int $id,bool $deleted): array
{
    if($id<-1000000000){require_once __DIR__.'/legacy_transactions.php';return lt_model($db,-$id-1000000000,$deleted);}
    if($id<0&&!$deleted){
        $model=lful_history_model($db,-$id);$record=$model['legacy'];
        // The shared slip renderer consumes this read-only adapter for both formats.
        $payment=$record+['TGL_BYR'=>$record['payment_datetime'],'total_jumlah'=>$record['total'],'kelas_transaksi'=>$record['class_snapshot'],'KELAS'=>$record['class_snapshot'],'BULAN'=>'','TAHUN'=>''];$payment['id']=$id;
        return $model+['payment'=>$payment,'components'=>array_map(fn($item)=>[lcs_component_view($item)['display_label'],$item['amount']],$record['items']),'capabilities'=>['can_edit'=>false,'can_delete'=>false,'can_print'=>true]];
    }
    if($id<=0) throw new OutOfBoundsException('Transaksi tidak ditemukan pada unit ini.');
    $details=[];
    if($deleted) {
        $s=$db->prepare("SELECT * FROM pembayaran_aktivitas WHERE payment_id=? AND action='deleted' ORDER BY occurred_at DESC,id DESC LIMIT 1");
        $s->bind_param('i',$id);$s->execute();$event=$s->get_result()->fetch_assoc();$s->close();
        $snap=$event?json_decode($event['before_snapshot'],true):null;$p=$snap['payment']??null;
        if(!$p) throw new OutOfBoundsException('Arsip tidak ditemukan pada unit ini.');
        $p['id']=$id;$p['unit_id']=(int)$event['unit_id'];$p['_deleted_event']=$event;$details=$snap['details']??[];
    } else {
        require_once __DIR__.'/payment_recipient.php';
        [$ownerJoin,,$ownerName,$ownerCode] = payment_recipient_join($db,'b');
        $s=$db->prepare("SELECT b.*,COALESCE(s.NAMA,$ownerName) NAMA,s.NO_induk_diknas,$ownerCode owner_code,
            COALESCE(NULLIF(b.kelas_rombel_snapshot,''),NULLIF(b.KELAS,''),s.KELAS) kelas_transaksi
            FROM bayar b LEFT JOIN siswa s ON s.NO_INDUK=b.NO_INDUK AND s.unit_id=b.unit_id $ownerJoin WHERE b.id=?");
        $s->bind_param('i',$id);$s->execute();$p=$s->get_result()->fetch_assoc();$s->close();
        if(!$p) throw new OutOfBoundsException('Transaksi tidak ditemukan pada unit ini.');
        foreach(['bayar_du','bayar_biaya_lain'] as $table) {
            $s=$db->prepare('SELECT * FROM '.$table.' WHERE bayar_id=? ORDER BY id');$s->bind_param('i',$id);$s->execute();$details[$table]=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
        }
        if ($range = payment_period_meta($db,$id)) {
            $p['payment_period_label'] = payment_period_range_label($range);
            $details['payment_period'] = ['range'=>$range,'rows'=>payment_period_receipt_rows($db,$id)];
        }
    }
    $p['kelas_transaksi']=$p['kelas_transaksi']??(($p['kelas_rombel_snapshot']??'')?:($p['KELAS']??'Tidak tercatat'));
    if (!empty($p['legacy_owner_id'])) $p['NO_INDUK'] = $p['owner_code'];
    $events=authorization_history_events($db,$id);
    $caps=payment_capabilities($db,$p,$events,$deleted);
    $du=array_sum(array_column($details['bayar_du']??[],'jumlah'));
    $components=[['Uang PSB',(float)($p['U_PSB']??0)],['SPP',(float)($p['U_SPP']??0)],['Komite',(float)($p['U_KOMITE']??0)]];
    foreach($details['bayar_du']??[] as $d) $components[]=['Daftar Ulang'.(!empty($d['th_ajaran'])?' · '.$d['th_ajaran'].' / Kelas '.($d['kelas']??''):''),(float)$d['jumlah']];
    foreach($details['bayar_biaya_lain']??[] as $d) $components[]=[($d['nama_biaya_snapshot']??'')?:'Biaya Lain',(float)($d['nominal_snapshot']??$d['jumlah']??0)];
    if(empty($details['bayar_biaya_lain']) && (float)($p['U_LAIN']??0)-$du>0) $components[]=['Daftar Ulang / Biaya Lain (rincian tidak tercatat)',(float)$p['U_LAIN']-$du];
    if((float)($p['potong_spp']??0)!==0) $components[]=['Potongan SPP',-(float)$p['potong_spp']];
    $request = null;
    if (transaction_authorization_schema_ready($db)) {
        $s=$db->prepare("SELECT id,status,requested_by,request_reason AS reason,decision_note FROM transaksi_otorisasi WHERE bayar_id=? OR (bayar_id IS NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(before_snapshot,'$.payment.id')) AS UNSIGNED)=?) ORDER BY id DESC LIMIT 1");
        $s->bind_param('ii',$id,$id);$s->execute();$request=$s->get_result()->fetch_assoc() ?: null;$s->close();
    }
    return ['payment'=>$p,'deleted'=>$deleted,'events'=>$events,'summary'=>payment_activity_summary($events),'capabilities'=>$caps,'request'=>$request,
        'components'=>$components,'period_rows'=>$details['payment_period']['rows']??[],
        'batch_print'=>$caps['can_print']&&(int)($p['payment_batch_count']??1)===12&&payment_can_print_batch($db,(string)($p['payment_batch_token']??''))];
}
function payment_history_actor(?array $event): void
{
    echo '<strong>'.authorization_escape(($event['actor_name']??'')?:'Tidak tercatat').'</strong><small>'.authorization_escape(authorization_role_label($event['actor_role']??'')).'</small>';
}
function payment_history_render(array $model, ?array $query=null): void
{
    if(isset($model['legacy'])){lful_history_render($model);return;}
    $p=$model['payment'];$caps=$model['capabilities'];$deleted=$model['deleted'];$summary=$model['summary'];$id=(int)$p['id'];
    $account = !empty($p['legacy_owner_id']) || (!empty($model['legacy_record']) && empty($p['student_id']));
    $token=$query!==null && !$deleted && ($caps['can_edit']||$caps['can_delete'])?payment_return_create($id,(int)$p['unit_id'],$query,'lihat.php'):'';
    ?>
    <div class="ph-student"><span class="ph-student-icon"><?= authorization_icon('student') ?></span><div><h3><?= authorization_escape($p['NAMA']??'Tidak tercatat') ?></h3><small><?= $account?'Kode rekening':'NIS' ?>: <?= authorization_escape($p['NO_INDUK']?:'Tidak tercatat') ?></small><?php if(!$account): ?><small>NIS Diknas: <?= authorization_escape(($p['NO_induk_diknas']??'')?:'Tidak tercatat') ?></small><?php endif; ?><?php if(unit_all_readonly()): ?><small>Unit <?= authorization_escape(unit_label((int)$p['unit_id'])) ?></small><?php endif; ?></div><div class="ph-student-period"><span class="kelas-badge">Kelas <?= authorization_escape(payment_history_class($p['kelas_transaksi'])) ?></span><small><?= authorization_icon('calendar') ?> <?= payment_history_period_html($p) ?></small></div></div>
    <section class="ph-payment-box"><h4><?= authorization_icon('chart') ?> Detail Pembayaran <span class="ph-status <?= $deleted?'is-deleted':'' ?>"><?= $deleted?'Dihapus':'Aktif' ?></span></h4><div class="ph-payment-overview"><div><small>Total Bayar</small><strong class="ph-total"><?= payment_history_money($p['total_jumlah']) ?></strong></div><div><small>Metode: <?= authorization_escape(($p['sistem_pembayaran']??'')?:'Tidak tercatat') ?></small><small>Tanggal bayar: <?= authorization_escape(payment_time_label($p)) ?></small></div></div><dl class="ph-components"><?php foreach($model['components'] as [$label,$amount]): if(abs($amount)<.001)continue; ?><div><dt><?= authorization_escape($label) ?></dt><dd><?= payment_history_money($amount) ?></dd></div><?php endforeach; ?></dl><?php if(!empty($p['KETERANGAN'])): ?><p class="ph-note"><?= nl2br(authorization_escape($p['KETERANGAN'])) ?></p><?php endif; ?></section>
    <div class="ph-info-grid"><section><h4><?= authorization_icon('user') ?> Operator</h4><small>Dibuat oleh</small><?php payment_history_actor($summary['creator']); ?><small class="ph-info-label">Aktivitas terakhir</small><?php payment_history_actor($summary['last']); ?><small><?= authorization_escape(payment_activity_labels()[$summary['last']['action']??'']??'Tidak tercatat') ?></small><small><?= !empty($summary['last']['occurred_at'])?authorization_escape(spp_date_label($summary['last']['occurred_at'],true,$summary['last']['time_precision']??null)):'Tidak tercatat' ?></small></section><section><h4><?= authorization_icon('history') ?> Informasi Sistem</h4><small>ID Transaksi</small><strong><?= $id<0?'TRX-L-'.(int)$p['unit_id'].'-'.(-$id-1000000000):'TRX-'.str_pad((string)$id,6,'0',STR_PAD_LEFT) ?></strong><?php if($id<0): ?><small>Legacy · <?= authorization_escape($p['source_table']) ?></small><?php endif; ?><small class="ph-info-label">Dibuat pada</small><span><?= authorization_escape(!empty($p['created_at'])?spp_date_label($p['created_at'],true):'Tidak tercatat') ?></span><?php if($id<0): ?><small class="ph-info-label">Diimpor ke SistemSPP</small><span><?= authorization_escape(!empty($p['imported_at'])?spp_date_label($p['imported_at'],true):'Tidak tercatat') ?></span><?php endif; ?><small class="ph-info-label">Diubah pada</small><span><?= authorization_escape(!empty($p['updated_at'])?spp_date_label($p['updated_at'],true):'Tidak tercatat') ?></span><?php if($deleted): ?><small class="ph-info-label">Dihapus oleh</small><?php payment_history_actor($p['_deleted_event']); ?><small><?= authorization_escape(spp_date_label($p['_deleted_event']['occurred_at'],true)) ?></small><?php endif; ?></section></div>
    <?php if($caps['reason']): ?><p class="ph-lock-note" <?= $caps['locked']?'data-payment-locked':'' ?>><?= authorization_icon($caps['locked']?'lock':'alert') ?> <?= authorization_escape($caps['reason']) ?></p><?php endif; ?>
    <?php if (!empty($model['period_rows'])): ?>
      <section class="ph-payment-box ph-monthly-allocation"><h4 id="payment-monthly-allocation-title">Alokasi per Bulan</h4>
        <div class="ph-allocation-scroll" role="region" aria-labelledby="payment-monthly-allocation-title" tabindex="0">
        <table class="payment-table"><thead><tr><th scope="col">Bulan Tagihan</th><th scope="col">SPP</th><th scope="col">Komite</th><th scope="col">Dibayar</th></tr></thead><tbody>
        <?php foreach ($model['period_rows'] as $line): ?>
          <tr><th scope="row"><?= authorization_escape($line['label']) ?></th>
            <td><?= payment_history_money($line['spp']/100) ?></td><td><?= payment_history_money($line['komite']/100) ?></td>
            <td><?= payment_history_money(($line['spp']+$line['komite'])/100) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
      </section>
    <?php endif; ?>
    <?php if (!empty($model['request'])): $request=$model['request']; ?>
    <section class="ph-request-status" aria-label="Pengajuan koreksi">
      <h4>Pengajuan #<?= (int)$request['id'] ?> · <?= authorization_escape(['pending'=>'Menunggu Super Admin','approved'=>'Disetujui','rejected'=>'Ditolak','cancelled'=>'Dibatalkan','failed'=>'Gagal'][$request['status']] ?? $request['status']) ?></h4>
      <p><?= nl2br(authorization_escape($request['reason'])) ?></p>
      <?php if ($request['decision_note']): ?><p><strong>Catatan keputusan:</strong> <?= nl2br(authorization_escape($request['decision_note'])) ?></p><?php endif; ?>
      <?php if (empty($model['readonly']) && !$deleted && !unit_all_readonly() && $request['status']==='pending' && (int)$request['requested_by']===(int)($_SESSION['admin_id']??0)): ?>
      <form method="post" action="proses.php">
        <input type="hidden" name="_operational_unit" value="<?= unit_active_id() ?>">
        <input type="hidden" name="csrf_token" value="<?= authorization_escape($_SESSION['csrf_payment']??'') ?>">
        <input type="hidden" name="aksi" value="batal_pengajuan">
        <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="return_context" value="<?= authorization_escape(payment_return_create($id,(int)$p['unit_id'],$query??[],'lihat.php')) ?>">
        <button type="submit" class="btn btn-ghost btn-sm">Batalkan Pengajuan Saya</button>
      </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <div class="ph-detail-actions">
    <?php if($caps['can_edit']): ?><a class="btn-tbl btn-tbl-edit" href="<?= authorization_escape(payment_return_edit_url($token,$id)) ?>"><?= authorization_icon('edit') ?> <?= transaction_authorization_requires_request()?'Ajukan Edit':'Edit' ?></a><?php endif; ?>
    <?php if($caps['can_delete']&&$id<0): ?><a class="btn-tbl btn-tbl-del" href="<?= authorization_escape(payment_return_edit_url($token,$id).'&cancel=1') ?>"><?= transaction_authorization_requires_request()?'Ajukan Hapus':'Hapus' ?></a><?php endif; ?>
    <?php if($caps['can_delete']&&$id>0): ?><button type="button" class="btn-tbl btn-tbl-del open-payment-delete-request" data-id="<?= $id ?>" data-context="<?= authorization_escape($token) ?>" data-student="<?= authorization_escape($p['NAMA']??$p['NO_INDUK']) ?>"><?= authorization_icon('delete') ?> <?= transaction_authorization_requires_request()?'Ajukan Hapus':'Hapus' ?></button><?php endif; ?>
    <?php if($caps['can_print']): ?><a class="btn-tbl btn-tbl-print history-receipt-button" data-print-payment href="../laporan/cetak_struk.php?id=<?= $id ?><?= isset($query['fee_master_id'])?'&amp;fee_master_id='.(int)$query['fee_master_id']:'' ?>" target="_blank" rel="noopener"><?= authorization_icon('print') ?> Cetak Bukti Transaksi</a><?php endif; ?>
    <?php if($model['batch_print']): ?><a class="btn-tbl btn-tbl-print" href="../laporan/cetak_struk_tahunan.php?batch=<?= authorization_escape($p['payment_batch_token']) ?>" target="_blank" rel="noopener">12 Struk</a><?php endif; ?>
    <noscript><a class="btn-tbl" href="aktivitas.php?<?= authorization_escape(http_build_query(['format'=>'html','id'=>$id,'unit_id'=>$p['unit_id'],'return_context'=>$token])) ?>">Riwayat Aktivitas</a></noscript>
    <?php if(empty($model['readonly'])): ?><button type="button" class="btn-tbl open-payment-activity" data-id="<?= $id ?>" data-unit="<?= (int)$p['unit_id'] ?>"><?= authorization_icon('history') ?> Riwayat Aktivitas</button><?php endif; ?></div>
    <?php
}
