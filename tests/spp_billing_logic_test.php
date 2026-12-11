<?php
require_once __DIR__.'/../includes/spp_billing.php';
require_once __DIR__.'/../includes/spp_publish_request.php';
function spp_logic_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$net=spp_net_tariff(250000,31250);
spp_logic_assert($net['discount']===31250.0&&$net['net']===218750.0,'Potongan nominal SPP salah.');
spp_logic_assert(abs((float)spp_net_tariff(250000,250000)['net'])<.001,'Potongan nominal penuh tidak menghasilkan Rp0.');
$periods=spp_academic_periods('2026/2027');
spp_logic_assert(count($periods)===12,'Periode SPP bukan 12 bulan.');
spp_logic_assert($periods[0]['bulan']==='07'&&$periods[0]['tahun']==='2026','Periode awal bukan Juli tahun pertama.');
spp_logic_assert($periods[11]['bulan']==='06'&&$periods[11]['tahun']==='2027','Periode akhir bukan Juni tahun kedua.');
$compact = array_map(static fn(int $i): array => [str_pad((string)$i, 6, '0', STR_PAD_LEFT), $i === 1200 ? '10' : null], range(1, 1200));
$result = spp_publish_selection(['spp_selection'=>json_encode($compact, JSON_THROW_ON_ERROR)]);
spp_logic_assert(count($result['students']) === 1200 && $result['students'][0] === '000001', 'Penerbitan massal harus menjaga seluruh pilihan dan nol di depan NIS.');
spp_logic_assert($result['starts'] === ['001200'=>'10'], 'Bulan mulai hanya berasal dari siswa yang dipilih.');
$result = spp_publish_selection(['selected_students'=>['001200'], 'start_month'=>['001200'=>'10','001201'=>'11']]);
spp_logic_assert($result['starts'] === ['001200'=>'10'], 'Formulir biasa harus mengabaikan bulan siswa yang tidak dipilih.');
$invalidSelections = [
    ['spp_selection_mode'=>'legacy','selected_students'=>['001200']],
    ['spp_selection'=>'[]'],
    ['spp_selection'=>'{"0":{"nis":"001200","month":"10"}}'],
    ['spp_selection'=>'[["001200","13"]]'],
];
foreach ($invalidSelections as $selection) {
    try {
        spp_publish_selection($selection);
    } catch (DomainException $e) {
        continue;
    }
    throw new RuntimeException('Formulir kosong, terpotong atau tidak valid diterima.');
}
echo "OK: rumus tarif, urutan Juli-Juni dan pilihan penerbitan tervalidasi.\n";
