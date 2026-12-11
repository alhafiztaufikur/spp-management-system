/* View controls only. Existing form names and publishing checks stay authoritative. */
document.addEventListener('DOMContentLoaded', function () {
  const tabs = [...document.querySelectorAll('.spp-workspace-tabs [data-spp-tab]')];
  const panels = [...document.querySelectorAll('[data-spp-panel]')];
  const panelNames = new Set(panels.map(panel => panel.dataset.sppPanel));
  if(location.hash==='#spp-year-panel')history.replaceState(null,'','#spp-students-panel');
  function activate(name, focus) {
    if (!panelNames.has(name)) name = 'students';
    tabs.forEach(tab => { const active = tab.dataset.sppTab === name; tab.classList.toggle('is-active', active); tab.setAttribute('aria-selected', String(active)); tab.tabIndex = active ? 0 : -1; });
    panels.forEach(panel => { panel.hidden = panel.dataset.sppPanel !== name; });
    if (focus) tabs.find(tab => tab.dataset.sppTab === name)?.focus();
  }
  document.querySelector('.spp-workspace-tabs')?.setAttribute('role', 'tablist');
  tabs.forEach(tab => { tab.id = 'spp-tab-' + tab.dataset.sppTab; tab.setAttribute('role', 'tab'); tab.setAttribute('aria-controls', tab.hash.slice(1)); });
  panels.forEach(panel => { panel.setAttribute('role', 'tabpanel'); panel.setAttribute('aria-labelledby', 'spp-tab-' + panel.dataset.sppPanel); });
  document.querySelectorAll('[data-spp-tab]').forEach(tab => tab.addEventListener('click', event => {
    event.preventDefault(); activate(tab.dataset.sppTab, false);
    history.replaceState(null, '', tab.hash);
  }));
  tabs.forEach((tab, index) => tab.addEventListener('keydown', event => {
    let target;
    if (event.key === 'ArrowRight') target = (index + 1) % tabs.length;
    if (event.key === 'ArrowLeft') target = (index + tabs.length - 1) % tabs.length;
    if (event.key === 'Home') target = 0;
    if (event.key === 'End') target = tabs.length - 1;
    if (target === undefined) return;
    event.preventDefault(); activate(tabs[target].dataset.sppTab, true); history.replaceState(null, '', tabs[target].hash);
  }));
  const fromHash = panels.find(panel => '#' + panel.id === location.hash);
  activate(fromHash?.dataset.sppPanel || 'students', false);
  window.addEventListener('hashchange', () => {
    const target = panels.find(panel => '#' + panel.id === location.hash);
    activate(target?.dataset.sppPanel || 'students', false);
  });
  document.querySelectorAll('#spp-rate-form .rupiah-input').forEach(input => input.addEventListener('input', () => {
    const [whole, fraction] = input.value.replace(/[^\d,]/g, '').split(',');
    if (!whole && fraction === undefined) return;
    const integer = (whole || '0').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const next = integer + (fraction === undefined ? '' : ',' + fraction.slice(0, 2));
    if (input.value !== next) input.value = next;
  }));
  const form = document.getElementById('spp-publish-form');
  const rows = [...form.querySelectorAll('.spp-publish-row')].map(row => ({
    row, checkbox: row.querySelector('[name="selected_students[]"]'), month: row.querySelector('select[name^="start_month["]'),
  }));
  const search = document.getElementById('spp-student-search');
  const filter = document.getElementById('spp-rombel-filter');
  const count = document.getElementById('spp-selected-count');
  const submit = document.getElementById('spp-submit-button');
  form.addEventListener('formdata', ({formData}) => {
    const selected = rows.filter(({checkbox}) => checkbox.checked && !checkbox.disabled);
    formData.delete('selected_students[]');
    rows.forEach(({month}) => { if (month) formData.delete(month.name); });
    formData.set('spp_selection', JSON.stringify(selected.map(({checkbox,month}) => [checkbox.value, month?.value ?? null])));
  });
  function filterRows() {
    let visible = 0;
    const term = search.value.trim().toLocaleLowerCase('id-ID');
    const rombels = new Set(window.sppSelectedValues(filter));
    rows.forEach(({row}) => {
      const show = (!term || row.dataset.search.includes(term)) && rombels.has(row.dataset.rombel);
      if (row.hidden === show) row.hidden = !show;
      if (show) visible++;
    });
    document.getElementById('spp-visible-count').textContent = visible + ' siswa ditampilkan';
    document.getElementById('spp-search-empty').hidden = visible > 0 || rows.length === 0;
  }
  function refreshSelection() {
    let selected = 0;
    rows.forEach(({row,checkbox}) => {
      const checked = checkbox.checked && !checkbox.disabled;
      row.classList.toggle('is-selected', checked);
      if (checked) selected++;
    });
    count.textContent = selected + ' siswa dipilih';
    document.getElementById('spp-submit-summary').textContent = selected ? selected + ' siswa siap diterbitkan' : 'Belum ada siswa dipilih';
    if (submit) submit.disabled = !selected || form.dataset.sppSubmitting === '1';
  }
  search.addEventListener('input', filterRows);
  filter.addEventListener('change', filterRows);
  form.addEventListener('change', event => {
    if (event.target.name === 'selected_students[]') refreshSelection();
  });
  document.getElementById('spp-select-visible').addEventListener('click', () => {
    rows.forEach(({row,checkbox}) => { if (!row.hidden && !checkbox.disabled) checkbox.checked = true; });
    refreshSelection();
  });
  document.getElementById('spp-clear-selection').addEventListener('click', () => {
    rows.forEach(({checkbox}) => { checkbox.checked = false; });
    refreshSelection();
  });
  filterRows();
  refreshSelection();
  autoHideFlash();
});
