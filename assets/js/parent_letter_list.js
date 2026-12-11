function initParentLetterList() {
  const model = document.getElementById('letter-list-data');
  if (!model || model.dataset.ready) return;
  model.dataset.ready = 'true';
  const data = JSON.parse(model.textContent);
  const table = document.getElementById('letter-student-rows');
  const card = table.closest('.letter-list-card');
  const firstPage = Array.from(table.rows);
  const rowTemplate = table.querySelector('.letter-student-row')?.cloneNode(true);
  const printUrl = rowTemplate ? new URL(rowTemplate.querySelector('a').href) : null;
  const pageSize = 25;
  const pageCount = Math.max(1, Math.ceil(data.total / pageSize));
  const selected = new Set();
  const print = document.getElementById('print-selected');
  const selectionForm = document.getElementById('letter-selection');
  const all = document.getElementById('select-page');
  const info = document.getElementById('page-info');
  const prev = document.getElementById('page-prev');
  const next = document.getElementById('page-next');
  let page = 0;
  const boxes = () => [...table.querySelectorAll('.letter-select')];

  function refreshSelection() {
    const visible = boxes();
    let checked = 0;
    visible.forEach(box => {
      box.checked = selected.has(box.value);
      if (box.checked) checked++;
    });
    all.disabled = visible.length === 0;
    all.checked = checked > 0 && checked === visible.length;
    all.indeterminate = checked > 0 && !all.checked;
    print.textContent = 'Cetak Dipilih (' + selected.size + ')';
    print.disabled = selected.size === 0 || card.dataset.principalBusy === 'true';
  }

  function renderRow(student) {
    const row = rowTemplate.cloneNode(true);
    const box = row.querySelector('input');
    const badge = row.querySelector('.unit-record-pill');
    const link = row.querySelector('a');
    box.value = student.key;
    box.setAttribute('aria-label', 'Pilih ' + student.nama);
    if (badge) {
      badge.dataset.unit = student.unit;
      badge.textContent = data.unitLabels[student.unit];
    }
    row.querySelector('[data-student-name]').textContent = student.nama;
    row.querySelector('small').textContent = 'NIS ' + student.nis + (student.diknas ? ' · Diknas ' + student.diknas : '');
    row.cells[2].textContent = student.kelas;
    row.cells[3].textContent = student.tagihan + ' tagihan';
    row.cells[4].textContent = student.sisa;
    printUrl.searchParams.set('student_key', student.key);
    link.href = printUrl.href;
    link.setAttribute('aria-label', 'Cetak surat untuk ' + student.nama);
    return row;
  }

  function showPage(index) {
    if (index !== page) {
      const offset = (index - 1) * pageSize;
      const rows = index === 0 ? firstPage : data.students.slice(offset, offset + pageSize).map(renderRow);
      table.replaceChildren(...rows);
      card.dispatchEvent(new Event('spp:parent-print-links'));
    }
    page = index;
    info.textContent = data.total ? (page * pageSize + 1) + '–' + Math.min((page + 1) * pageSize, data.total) + ' dari ' + data.total + ' siswa' : '0 siswa';
    prev.disabled = page === 0;
    next.disabled = page === pageCount - 1;
    refreshSelection();
  }

  table.addEventListener('change', event => {
    const box = event.target;
    if (!box.matches('.letter-select')) return;
    if (box.checked) selected.add(box.value);
    else selected.delete(box.value);
    refreshSelection();
  });
  all.addEventListener('change', () => {
    boxes().forEach(box => all.checked ? selected.add(box.value) : selected.delete(box.value));
    refreshSelection();
  });
  prev.addEventListener('click', () => showPage(page - 1));
  next.addEventListener('click', () => showPage(page + 1));
  card.addEventListener('spp:parent-print-state', refreshSelection);
  selectionForm.addEventListener('submit', event => {
    if (print.disabled) {
      event.preventDefault();
      return;
    }
    selectionForm.elements.namedItem('students').value = JSON.stringify([...selected]);
  });
  showPage(0);
}
document.addEventListener('spp:letter-content', initParentLetterList);
initParentLetterList();
