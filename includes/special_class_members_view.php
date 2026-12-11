<?php
require_once __DIR__.'/legacy_class_links.php';
require_once __DIR__.'/pagination.php';

function sc_e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Share the member list between the full page and its dialog response. */
function special_class_members_view(mysqli $db, array $class, array $context): void {
    $classId = (int)$class['id'];
    $kinds = ['custom'=>'Kegiatan / Rekening', 'alumni'=>'Alumni', 'out'=>'Siswa keluar'];
    $url = static fn(array $extra = []): string => 'master_kelas.php?'.http_build_query(array_replace($context, $extra)).'#special-classes';
    $memberUrl = static fn(int $page): string => $url(['special_members'=>$classId, 'special_member_page'=>$page]);
    $memberSql = special_class_members_sql($db, [$classId]);
    $from = ' FROM (SELECT DISTINCT unit_id,owner_type,id,name,identity,is_active,class_id,batch_id,owner_id
        FROM ('.$memberSql.') source_members) members';
    $total = (int)special_class_query($db, 'SELECT COUNT(*)'.$from)->fetch_row()[0];
    $perPage = 25;
    $pages = total_pages($total, $perPage);
    $page = max(1, min((int)($context['special_member_page'] ?? 1), $pages));
    $offset = ($page - 1) * $perPage;
    $members = special_class_query($db, 'SELECT *'.$from." ORDER BY name,id LIMIT $perPage OFFSET $offset")->fetch_all(MYSQLI_ASSOC);
    $sources = lop_ready($db)
        ? special_class_query($db, 'SELECT code FROM legacy_op_groups WHERE master_kelas_id=? ORDER BY code', [$classId])->fetch_all(MYSQLI_ASSOC)
        : [];
    ?>
    <section class="sc-member-section" id="special-class-members" aria-labelledby="sc-member-title">
      <header class="sc-member-heading">
        <div>
          <span class="sc-member-eyebrow"><?= sc_e($kinds[class_kind($class)] ?? 'Kelas khusus') ?></span>
          <h3 id="sc-member-title">Anggota <?= sc_e(class_label($class)) ?></h3>
          <p>Daftar siswa dan pemilik rekening dalam kelompok ini.</p>
        </div>
        <span class="sc-member-total"><strong><?= number_format($total, 0, ',', '.') ?></strong> anggota</span>
        <a class="sc-member-close" data-sc-members-close href="<?= sc_e($url()) ?>" aria-label="Tutup daftar anggota">&times;</a>
      </header>
      <div class="sc-member-body">
        <?php if ($sources): ?>
          <details class="sc-source"><summary>Asal kelompok Legacy</summary><p><?= sc_e(implode(', ', array_column($sources, 'code'))) ?></p></details>
        <?php endif; ?>
        <?php if (!$members): ?>
          <div class="sc-empty"><h4>Belum ada anggota</h4><p>Anggota kelas ini akan tampil di sini.</p></div>
        <?php else: ?>
          <div class="sc-table-wrap">
            <table class="sc-table sc-members-table">
              <thead><tr><th>Nama / Identitas</th><th>Jenis</th><th>Status</th><th>Tindakan</th></tr></thead>
              <tbody>
                <?php foreach ($members as $member):
                    $isStudent = $member['owner_type'] === 'student';
                    $link = $isStudent
                        ? 'siswa/daftar.php?edit='.(int)$member['id']
                        : 'legacy_accounts.php?'.http_build_query(['batch'=>$member['batch_id'], 'class_id'=>$classId, 'owner'=>$member['owner_id']] + $context);
                    $initial = mb_strtoupper(mb_substr(trim($member['name']), 0, 1, 'UTF-8'), 'UTF-8');
                ?>
                  <tr>
                    <td data-label="Nama">
                      <div class="sc-member-identity">
                        <span class="sc-member-avatar" aria-hidden="true"><?= sc_e($initial) ?></span>
                        <div><strong><?= sc_e($member['name']) ?></strong><small><?= sc_e($member['identity']) ?></small></div>
                      </div>
                    </td>
                    <td data-label="Jenis"><span class="sc-member-kind"><?= $isStudent ? 'Siswa' : 'Pemilik rekening' ?></span></td>
                    <td data-label="Status"><span class="sc-member-state <?= $member['is_active'] ? 'is-active' : 'is-archived' ?>"><?= $member['is_active'] ? 'Aktif' : 'Diarsipkan' ?></span></td>
                    <td data-label="Tindakan"><a class="btn btn-ghost" href="<?= sc_e($link) ?>"><?= $isStudent ? 'Lihat Profil' : 'Lihat Rekening' ?> <span aria-hidden="true">&nearr;</span></a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
      <footer class="sc-member-footer">
        <?= pagination_controls($page, $pages, $memberUrl, 'Halaman anggota', ['data-sc-members'=>'']) ?>
        <nav class="pagination-mobile sc-pagination" aria-label="Halaman anggota">
          <span>Menampilkan <?= $total ? $offset + 1 : 0 ?>&ndash;<?= min($total, $page * $perPage) ?> dari <?= number_format($total, 0, ',', '.') ?> anggota &middot; Halaman <?= $page ?> dari <?= $pages ?></span>
          <div class="sc-actions">
            <?php foreach ([-1=>'Sebelumnya', 1=>'Berikutnya'] as $delta=>$label):
                $next = $page + $delta;
                if ($next < 1 || $next > $pages) continue;
            ?>
              <a class="btn btn-ghost" data-sc-members href="<?= sc_e($memberUrl($next)) ?>"><?= $label ?></a>
            <?php endforeach; ?>
          </div>
        </nav>
        <a class="btn btn-ghost" data-sc-members-close href="<?= sc_e($url()) ?>">Tutup Daftar Anggota</a>
      </footer>
    </section>
    <?php
}
