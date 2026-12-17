<?php
require_once __DIR__.'/schema_catalog.php';
require_once __DIR__.'/student_out_schema.php';

function payment_recipient_schema_ready(mysqli $db): bool {
    static $ready = [];
    $key = spl_object_id($db).':'.$db->thread_id;
    if (!isset($ready[$key])) {
        $ready[$key] = (int)$db->query("SELECT
            (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME IN ('bayar','tagihan_biaya_lain') AND COLUMN_NAME='legacy_owner_id') = 2
            AND (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
                AND TRIGGER_NAME IN ('payment_recipient_bayar_i','payment_recipient_bayar_u',
                    'payment_recipient_tagihan_biaya_lain_i','payment_recipient_tagihan_biaya_lain_u',
                    'payment_recipient_fee_i','payment_recipient_fee_u')) = 6")->fetch_row()[0] === 1;
    }
    return $ready[$key];
}

function payment_recipient_schema_apply(mysqli $db): int {
    if (PHP_SAPI !== 'cli') throw new LogicException('Gunakan installer skema CLI.');
    $catalog = schema_catalog($db);
    $changed = 0;
    foreach (['bayar'=>'NO_INDUK', 'tagihan_biaya_lain'=>'no_induk'] as $table=>$nis) {
        $physical = $table.'_data';
        if (!isset($catalog['columns'][$physical]['legacy_owner_id'])) {
            $nullable = '';
            if ($table === 'tagihan_biaya_lain') {
                $column = $catalog['columns'][$physical][$nis];
                $nullable = "MODIFY `$nis` {$column['COLUMN_TYPE']} CHARACTER SET {$column['CHARACTER_SET_NAME']} COLLATE {$column['COLLATION_NAME']} NULL, ";
            }
            $db->query("ALTER TABLE $physical {$nullable}ADD legacy_owner_id BIGINT NULL,
                ADD CONSTRAINT fk_{$table}_legacy_owner FOREIGN KEY(unit_id,legacy_owner_id) REFERENCES legacy_op_owners_data(unit_id,id)");
            ++$changed;
        }
        if (!isset($catalog['columns'][$table]['legacy_owner_id'])) {
            $db->query("CREATE OR REPLACE VIEW $table AS SELECT * FROM $physical
                WHERE current_unit_id()=0 OR unit_id=current_unit_id() WITH CASCADED CHECK OPTION");
            ++$changed;
        }
        foreach (['i'=>'INSERT','u'=>'UPDATE'] as $suffix=>$event) {
            $trigger = 'payment_recipient_'.$table.'_'.$suffix;
            if (isset($catalog['triggers'][$trigger])) continue;
            $immutable = $event === 'UPDATE'
                ? "IF NOT (OLD.legacy_owner_id <=> NEW.legacy_owner_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Pemilik pembayaran tidak dapat diganti'; END IF;" : '';
            $components = $table === 'bayar'
                ? 'OR COALESCE(NEW.U_PSB,0)<>0 OR COALESCE(NEW.U_SPP,0)<>0 OR COALESCE(NEW.U_KOMITE,0)<>0 OR COALESCE(NEW.potong_spp,0)<>0'
                : "OR NEW.origin<>'purchase'";
            $db->query("CREATE TRIGGER $trigger BEFORE $event ON $physical FOR EACH ROW BEGIN
                $immutable
                IF NEW.legacy_owner_id IS NOT NULL AND (NEW.`$nis` IS NOT NULL $components OR NOT EXISTS (
                    SELECT 1 FROM legacy_op_owners_data o JOIN legacy_full_batches_data b
                    ON b.id=o.batch_id AND b.unit_id=o.unit_id AND b.state='completed'
                    WHERE o.unit_id=NEW.unit_id AND o.id=NEW.legacy_owner_id AND o.student_id IS NULL
                )) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Identitas atau komponen pembayaran rekening tidak sesuai'; END IF;
            END");
            ++$changed;
        }
    }
    foreach (['i'=>'INSERT','u'=>'UPDATE'] as $suffix=>$event) {
        $trigger = 'payment_recipient_fee_'.$suffix;
        if (isset($catalog['triggers'][$trigger])) continue;
        $db->query("CREATE TRIGGER $trigger BEFORE $event ON bayar_biaya_lain_data FOR EACH ROW BEGIN
            IF EXISTS (SELECT 1 FROM bayar_data p LEFT JOIN tagihan_biaya_lain_data b
                ON b.id=NEW.tagihan_biaya_lain_id AND b.unit_id=p.unit_id
                WHERE p.id=NEW.bayar_id AND p.unit_id=NEW.unit_id
                AND NOT (p.legacy_owner_id <=> b.legacy_owner_id))
            THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Pemilik tagihan Biaya Lain tidak sesuai'; END IF;
        END");
        ++$changed;
    }
    foreach (sout_school_payment_tables() as $table) {
        foreach (['i','u','d'] as $operation) {
            if (isset($catalog['triggers']["out_cash_{$table}_$operation"])) ++$changed;
        }
    }
    sout_school_payment_triggers($db);
    return $changed;
}
