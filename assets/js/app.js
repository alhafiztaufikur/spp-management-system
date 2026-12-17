// ============================================
// SistemSPP - app.js
// Also available to inline list filters before the deferred dropdown renderer runs.
window.sppSelectedValues = window.sppSelectedValues || (select => !select ? [] :
  Array.from(select.selectedOptions).some(o => o.value === '*') ?
    Array.from(select.options).filter(o => o.value !== '*' && !o.disabled && !(o.parentElement.tagName === 'OPTGROUP' && o.parentElement.disabled)).map(o => o.value) :
    Array.from(select.selectedOptions).map(o => o.value));
function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}
// ============================================

/* ── Theme Init (run ASAP to avoid flash) ─── */
(function () {
  const saved = localStorage.getItem('spp_theme');
  const theme = (saved === 'dark' || saved === 'light') ? saved : 'light';
  if (saved !== theme) {
    localStorage.setItem('spp_theme', theme);
  }
  document.documentElement.setAttribute('data-theme', theme);
})();

/* ── Theme Toggle ────────────────────────── */
function toggleTheme() {
  const html    = document.documentElement;
  const current = html.getAttribute('data-theme') || 'light';
  const next    = current === 'dark' ? 'light' : 'dark';

  html.setAttribute('data-theme', next);
  localStorage.setItem('spp_theme', next);
  updateThemeUI(next);
}

function updateThemeUI(theme) {
  const isDark = (theme !== 'light');

  // Sidebar toggle button label
  const lblEl  = document.getElementById('theme-label');
  const iconEl = document.getElementById('theme-icon');
  if (lblEl)  lblEl.textContent  = isDark ? 'Mode Gelap'  : 'Mode Terang';
  if (iconEl) iconEl.textContent = isDark ? '🌙'           : '☀️';

  // Login page floating button
  const loginBtn   = document.getElementById('login-theme-btn');
  const loginLabel = document.getElementById('login-theme-label');
  const loginIcon  = document.getElementById('login-theme-icon');
  if (loginBtn)   loginBtn.setAttribute('title', isDark ? 'Aktifkan Mode Terang' : 'Aktifkan Mode Gelap');
  if (loginLabel) loginLabel.textContent = isDark ? 'Mode Terang' : 'Mode Gelap';
  if (loginIcon)  loginIcon.textContent  = isDark ? '☀️' : '🌙';
}

// Apply UI labels once DOM is ready
document.addEventListener('DOMContentLoaded', function () {
  const saved = localStorage.getItem('spp_theme');
  const theme = (saved === 'dark' || saved === 'light') ? saved : 'light';
  updateThemeUI(theme);
});

document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.clickable-payment-row[data-edit-url]').forEach(row => {
    const openEdit = () => {
      const url = row.dataset.editUrl;
      if (url) window.location.href = url;
    };

    row.addEventListener('click', function (event) {
      if (event.target.closest('a, button, input, select, textarea, form')) return;
      openEdit();
    });

    row.addEventListener('keydown', function (event) {
      if (!['Enter', ' '].includes(event.key)) return;
      if (event.target.closest('a, button, input, select, textarea, form')) return;
      event.preventDefault();
      openEdit();
    });
  });

  const classHistoryToggles = document.querySelectorAll('.student-class-history-toggle[aria-controls]');
  if (!classHistoryToggles.length) return;

  const classHistoryMobile = window.matchMedia('(max-width: 900px)');
  let openHistory = null;
  let historyObserver;
  const syncClassHistoryHeight = () => {
    if (!openHistory || !classHistoryMobile.matches) return;
    const { detail, panel } = openHistory;
    const height = Math.ceil(panel.getBoundingClientRect().height) + 'px';
    if (detail.style.height !== height) detail.style.height = height;
  };
  const observeOpenHistory = () => {
    historyObserver?.disconnect();
    if (!openHistory) return;
    if (!classHistoryMobile.matches) {
      openHistory.detail.style.removeProperty('height');
      return;
    }
    syncClassHistoryHeight();
    if ('ResizeObserver' in window) {
      historyObserver ??= new ResizeObserver(syncClassHistoryHeight);
      historyObserver.observe(openHistory.panel);
    }
  };
  const setHistoryExpanded = (button, expanded) => {
    button.setAttribute('aria-expanded', String(expanded));
    button.setAttribute('aria-label', (expanded ? 'Tutup' : 'Buka') + ' Riwayat Kelas ' + (button.dataset.studentName || 'siswa'));
  };

  classHistoryToggles.forEach(button => {
    const detail = document.getElementById(button.getAttribute('aria-controls'));
    const panel = detail?.querySelector('.student-class-history-panel');
    if (!panel) return;
    button.addEventListener('click', event => {
      event.stopPropagation();
      const opening = detail.hidden;
      if (openHistory) {
        openHistory.detail.hidden = true;
        openHistory.detail.style.removeProperty('height');
        setHistoryExpanded(openHistory.button, false);
      }
      openHistory = opening ? { button, detail, panel } : null;
      if (openHistory) {
        detail.hidden = false;
        setHistoryExpanded(button, true);
      }
      observeOpenHistory();
    });
  });
  classHistoryMobile.addEventListener('change', observeOpenHistory);
  if (!('ResizeObserver' in window)) window.addEventListener('resize', syncClassHistoryHeight);
});

/* ── Live Clock ──────────────────────────── */
function updateClock() {
  const el = document.getElementById('liveClock');
  if (!el) return;
  const now = new Date();
  el.textContent = now.toLocaleTimeString('en-GB', { timeZone:'Asia/Jakarta',hourCycle:'h23',hour:'2-digit', minute:'2-digit', second:'2-digit' }) + ' WIB';
}
setInterval(updateClock, 1000);
updateClock();

/* ── Sidebar Toggle ──────────────────────── */
function toggleSidebar() {
  const sb = document.getElementById('sidebar');
  const mc = document.querySelector('.main-content');
  if (!sb) return;
  if (window.innerWidth <= 768) {
    sb.classList.toggle('open');
  } else {
    sb.classList.toggle('collapsed');
    mc && mc.classList.toggle('expanded');
  }
}

/* ── Toggle Password Visibility ───────────── */
function togglePw() {
  const pw = document.getElementById('password');
  if (!pw) return;
  pw.type = pw.type === 'password' ? 'text' : 'password';
}

/* ── Tab Switching ───────────────────────── */
function switchTab(name) {
  document.querySelectorAll('.tab').forEach(t => {
    t.classList.remove('active');
    t.setAttribute('aria-selected', 'false');
  });
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));

  const tabEl = document.getElementById('tab-' + name);
  const panelEl = document.getElementById('panel-' + name);
  if (tabEl)   { tabEl.classList.add('active'); tabEl.setAttribute('aria-selected', 'true'); }
  if (panelEl) panelEl.classList.add('active');

  if (name === 'lihat') renderLihatTable();
}

/* ── Pilih Siswa (auto-fill NIS & Kelas) ─── */
function pilihSiswa(sel) {
  const opt = sel.options[sel.selectedIndex];
  const nisEl   = document.getElementById('disp-nis');
  const kelasEl = document.getElementById('disp-kelas');
  if (nisEl)   nisEl.value   = opt.dataset.nis   || '';
  if (kelasEl) kelasEl.value = opt.dataset.kelas  || '';
}

/* ── Pilih Siswa Datalist (Search & Auto-fill) ── */
let currentPaymentStudentOption = null;
let paymentObligationsPrompt = null;
const paymentStudentSearchIndexes = new WeakMap();

function paymentStudentSearchIndex(list) {
  let index = paymentStudentSearchIndexes.get(list);
  if (index) return index;
  const fields = ['nis', 'value', 'diknas', 'accountCode', 'nama'];
  const exact = fields.map(() => new Map());
  const entries = Array.from(list.options, option => {
    fields.forEach((field, i) => {
      const value = field === 'value' ? option.value : option.dataset[field];
      if (value) exact[i].set(value, exact[i].has(value) ? null : option);
    });
    return {option, text: studentSearchText(option)};
  });
  index = {exact, entries};
  paymentStudentSearchIndexes.set(list, index);
  return index;
}

function paymentStudentOption(input, explicitOption = null) {
  const list = document.getElementById('siswa-list');
  if (explicitOption && list?.contains(explicitOption)) return explicitOption;
  const value = input.value.trim();
  if (!list || !value) return null;
  if (input.dataset.paymentStudentSearch === '1') {
    for (const field of paymentStudentSearchIndex(list).exact) {
      if (field.has(value)) return field.get(value);
    }
    return null;
  }
  const options = Array.from(list.options);
  for (const key of ['nis','value','nama']) {
    const matches = options.filter(opt => (key === 'value' ? opt.value : opt.dataset[key]) === value);
    if (matches.length) return matches.length === 1 ? matches[0] : null;
  }
  return null;
}

function pilihSiswaDatalist(input, explicitOption = null) {
  const nisField = document.getElementById('disp-nis');
  if (!nisField || !document.getElementById('siswa-list')) return;
  const opt = paymentStudentOption(input, explicitOption);
  const form = input.closest('form');
  const previousNis = nisField.value;
  const owner = document.getElementById('payment-legacy-owner');
  const previousOwner = Number(owner?.value || 0);
  const ownerId = Number(opt?.dataset.ownerId || 0);
  if (owner) {
    owner.value = String(ownerId);
    nisField.hidden = ownerId > 0;
    const code = document.getElementById('payment-account-code');
    code.hidden = !ownerId;
    code.value = opt?.dataset.accountCode || '';
    const label = document.getElementById('payment-identity-label');
    label.htmlFor = ownerId ? code.id : nisField.id;
    label.textContent = ownerId ? 'Kode rekening' : 'No. Induk';
    form.querySelectorAll('[data-student-payment-only]').forEach(element => { element.hidden = ownerId > 0; });
    const history = document.getElementById('btn-lihat');
    if (history) history.href = ownerId ? 'lihat.php?all_periods=1&owner_id='+ownerId : 'lihat.php';
  }

  if (!opt) {
    if (!previousNis && !previousOwner) return;
    if (window.sppPublishedBilling) clearPaymentAmountsOnContextChange(true);
    nisField.value = '';
    currentPaymentStudentOption = null;
    form?.dispatchEvent(new Event('payment:student-changed'));
    document.getElementById('disp-nama').value = '';
    document.getElementById('disp-kelas').value = '';
    clearPaymentDetails();
    refreshPaymentHistory('');
    closeSppWarning();
    resetSppStatusState();
    return;
  }

  const nis = opt.dataset.nis || '';
  const changedStudent = previousNis !== nis || previousOwner !== ownerId;
  if (input.dataset.paymentStudentSearch === '1' && !ownerId && !changedStudent && currentPaymentStudentOption === opt) {
    const context = currentSppStatusContext();
    if (context && sppStatusState.contextKey === context.key &&
        (sppStatusState.pending || sppStatusState.payload?.ok)) return;
  }
  if (changedStudent) {
    refreshPaymentHistory('');
    delete opt.dataset.paymentDetailsReady;
    if (window.sppPublishedBilling) clearPaymentAmountsOnContextChange(true);
    closeSppWarning();
  }
  nisField.value = nis;
  currentPaymentStudentOption = opt;
  document.getElementById('disp-nama').value = opt.dataset.nama || '';
  document.getElementById('disp-kelas').value = opt.dataset.kelas || '';
  if (ownerId) {
    const mode = document.getElementById('payment-period-mode');
    if (mode && mode.value !== 'monthly') {
      mode.value = 'monthly';
      mode.dispatchEvent(new Event('change',{bubbles:true}));
    }
    clearPaymentDetails();
    resetSppStatusState();
    form?.dispatchEvent(new Event('payment:student-changed'));
    refreshBiayaLainBillsFromServer('');
    return;
  }
  const newSelection = sppStatusUiReady && !window.sppEditPaymentId && changedStudent;
  if (newSelection && document.body.classList.contains('payment-input-controls') && currentSppStatusContext()) {
    paymentObligationsPrompt = { student: opt, dismissed: false };
    showSppWarning({code:'obligations_loading',severity:'info',title:'Ringkasan Kewajiban Siswa',
      message:'Memeriksa sisa kewajiban siswa…',action_label:'Tutup'},input,true);
  }
  if (sppStatusTimer) window.clearTimeout(sppStatusTimer);
  sppStatusTimer = null;
  const statusRequest = requestSppStatus({
    interactive: newSelection && form?.elements.payment_plan?.value !== 'range',
    summary: changedStudent,
    showSummary: newSelection,
    sourceElement: input
  });
  form?.dispatchEvent(new Event('payment:student-changed'));
  applyDefaultDaftarUlangClass(opt);
  if (opt.dataset.paymentDetailsLazy !== '1') refreshBiayaLainBillsFromServer(nis);
  applyStudentPaymentDetails(opt);
  statusRequest.then(() => {
    if (selectedStudentOption() === opt) refreshPaymentHistory(nis);
  });
}

let paymentHistoryController=null,paymentHistoryGeneration=0,paymentHistoryStudent='';
document.addEventListener('change',event=>{if(event.target.id==='payment-history-scope')refreshPaymentHistory(document.getElementById('disp-nis')?.value||'');});
async function refreshPaymentHistory(noInduk) {
  const body=document.getElementById('payment-history-body'),period=document.getElementById('payment-history-period');
  const url=window.sppPaymentHistoryUrl||'';if(!body||!url)return;
  const generation=++paymentHistoryGeneration;paymentHistoryController?.abort();
  paymentHistoryController=null;
  const current=()=>generation===paymentHistoryGeneration&&(document.getElementById('disp-nis')?.value||'')===noInduk;
  const state=(code,message,retry=false)=>{
    window.studentPaymentHistory?.setState(code);body.dataset.historyState=code;body.replaceChildren();
    const tr=document.createElement('tr'),td=document.createElement('td'),text=document.createElement('span');
    td.colSpan=7;text.textContent=message;td.append(text);tr.append(td);body.append(tr);
    if(retry){const button=document.createElement('button');button.type='button';button.className='btn btn-ghost btn-sm';button.style.marginLeft='12px';button.textContent='Coba Lagi';button.dataset.historyRetry='1';button.addEventListener('click',()=>{if(current())refreshPaymentHistory(noInduk);});td.append(button);}
  };
  if(!noInduk){paymentHistoryStudent='';window.studentPaymentHistory?.reset();state('unselected','Belum ada siswa dipilih.');body.removeAttribute('aria-busy');if(period)period.textContent='Pilih siswa untuk melihat transaksi.';return;}
  state('loading','Memuat riwayat transaksi...');body.setAttribute('aria-busy','true');
  if(period)period.textContent='Memeriksa riwayat siswa terpilih.';
  const controller=new AbortController();paymentHistoryController=controller;
  const picker=document.getElementById('payment-history-scope');
  if(paymentHistoryStudent!==noInduk){if(picker)picker.value='active';window.studentPaymentHistory?.reset();}
  paymentHistoryStudent=noInduk;
  const params=new URLSearchParams({no_induk:noInduk,scope:picker?.value||'active'});
  if(Number.isInteger(window.sppPaymentHistoryUnit))params.set('unit_id',String(window.sppPaymentHistoryUnit));
  const studentId=selectedStudentOption()?.dataset.studentId;if(studentId)params.set('student_id',studentId);
  try {
    const response=await fetch(url+'?'+params,{signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
    if(!current())return;
    const expired=response.status===401||(response.redirected&&/\/login\.php(?:$|[?#])/.test(response.url));
    if(expired){state('session_expired','Sesi habis. Silakan masuk kembali.');return;}
    if(response.status===403){state('access_denied','Akun Anda tidak dapat membuka riwayat pada formulir pembayaran.');return;}
    let payload;
    try{payload=await response.json();}catch{if(current())state('invalid_response','Respons riwayat tidak dapat dibaca. Silakan coba lagi.',true);return;}
    if(!current())return;
    if(!payload||typeof payload!=='object'||Array.isArray(payload)){state('invalid_response','Respons riwayat tidak dapat dibaca. Silakan coba lagi.',true);return;}
    if(!response.ok||payload.ok!==true){
      const code=payload.code;
      const messages={unit_changed:'Unit formulir sudah berubah. Muat ulang Input Pembayaran sebelum memilih siswa.',student_scope_mismatch:'Siswa tidak tersedia atau identitasnya tidak sesuai unit. Pilih ulang siswa.',invalid_request:'Parameter siswa tidak valid. Pilih ulang siswa.'};
      if(messages[code])state(code,messages[code]);
      else if(code==='session_expired')state(code,'Sesi habis. Silakan masuk kembali.');
      else state('history_unavailable','Riwayat pembayaran belum dapat dimuat. Silakan coba lagi.',true);
      return;
    }
    if(!Array.isArray(payload.rows)){state('invalid_response','Respons riwayat tidak dapat dibaca. Silakan coba lagi.',true);return;}
    if(picker&&Array.isArray(payload.scopes)){picker.replaceChildren(...payload.scopes.map(item=>{const option=document.createElement('option');option.value=item.value;option.textContent=item.label;return option;}));picker.value=payload.scope||'active';if((payload.legacy_count||0)>0&&payload.scope==='active')picker.title=payload.legacy_count+' transaksi Legacy tersedia pada Semua Tahun / Riwayat Lama';}
    if(period)period.textContent=payload.period||'';
    if(!payload.rows.length){state('empty',(payload.legacy_count||0)>0?'Ada '+payload.legacy_count+' transaksi Legacy. Pilih Semua Tahun atau Riwayat Lama untuk melihatnya.':'Belum ada transaksi pembayaran untuk siswa ini.');window.studentPaymentHistory?.setRows(payload);return;}
    body.dataset.historyState='ready';
    window.studentPaymentHistory?.setRows(payload);
  }catch(error){if(current()&&error.name!=='AbortError')state('network_error','Koneksi terputus saat memuat riwayat. Silakan coba lagi.',true);}
  finally{if(current()){body.removeAttribute('aria-busy');if(body.dataset.historyState!=='ready'&&body.dataset.historyState!=='empty'&&period)period.textContent='Riwayat siswa terpilih';}}
}

document.addEventListener('DOMContentLoaded', function () {
  const noInduk = document.getElementById('disp-nis')?.value || '';
  if (noInduk) refreshPaymentHistory(noInduk);
});

function studentSearchText(opt) {
  return [
    opt.value || '',
    opt.dataset.nis || '',
    opt.dataset.diknas || '',
    opt.dataset.nama || '',
    opt.dataset.kelas || ''
  ].join(' ').toLowerCase();
}

function studentSearchOptionLabel(opt) {
  const nis = opt.dataset.nis || '';
  const nama = opt.dataset.nama || opt.textContent.trim() || opt.value || '';
  return nama || opt.value || nis;
}

function studentSearchClassFilter(input) {
  const selector = input?.dataset.studentClassFilter || '';
  if (!selector) return { value: '', label: '', type: 'all' };
  const select = document.querySelector(selector) || document.querySelector(selector.replace(/name="([^"\]]+)"/g, 'name="$1[]"'));
  if (!select) return { value: '', label: '', type: 'all' };
  const value = String(select.value || '');
  const selected = select.options?.[select.selectedIndex];
  let type = 'rombel';
  let id = value;
  let level = '';
  if (!value || value === '0' || value === '*') {
    type = 'all';
    id = '';
  } else if (value.startsWith('tingkat:')) {
    type = 'tingkat';
    level = value.slice(8);
    id = level;
  } else if (value.startsWith('rombel:')) {
    id = value.slice(7);
  }
  return {
    value: type === 'all' ? '' : id,
    type,
    level,
    label: selected ? selected.textContent.trim() : ''
  };
}

function studentSearchOptionsForClass(input, options) {
  const selector = input?.dataset.studentClassFilter || '';
  const control = selector && (document.querySelector(selector) || document.querySelector(selector.replace(/name="([^"\]]+)"/g, 'name="$1[]"')));
  if (control?.multiple) {
    const values = window.sppSelectedValues(control);
    return options.filter(opt => values.some(value => {
      if (value.startsWith('tingkat:')) return String(opt.dataset.tingkat || String(opt.dataset.kelas || '').match(/(?:1[0-2]|[1-9])/)?.[0] || '') === value.slice(8);
      if (value.startsWith('rombel:')) return String(opt.dataset.kelasId || '') === value.slice(7);
      return String(opt.dataset.kelasId || '') === value || String(opt.dataset.kelas || '') === value;
    }));
  }
  const filter = studentSearchClassFilter(input);
  if (!filter.value) return options;
  if (filter.type === 'tingkat') {
    return options.filter(opt => {
      const level = String(opt.dataset.tingkat || '').match(/^(?:1[0-2]|[1-9])$/)?.[0]
        || String(opt.dataset.kelas || '').match(/(?:1[0-2]|[1-9])/)?.[0]
        || '';
      return level === filter.level;
    });
  }
  return options.filter(opt => String(opt.dataset.kelasId || '') === filter.value);
}

function selectStudentSearchOption(input, opt) {
  input.value = opt.value || studentSearchOptionLabel(opt);
  input.dataset.studentSelected = '1';
  input.dataset.studentSuppressPanel = '1';
  try {
    const callbackName = input.dataset.studentSelectCallback || '';
    if (callbackName && typeof window[callbackName] === 'function') {
      window[callbackName](input, opt);
    } else if (typeof window.pilihSiswaDatalist === 'function') {
      window.pilihSiswaDatalist(input, opt);
    }
  } finally {
    closeStudentSearchPanel(input);
  }
}

function closeStudentSearchPanel(input) {
  const box = input?.closest('.student-combobox');
  const panel = input?._studentSearchPanel || box?.querySelector('.student-search-panel');
  if (!panel) return;
  panel.hidden = true;
  window.sppFloatingPanels?.hide(panel);
  panel.innerHTML = '';
  input.setAttribute('aria-expanded', 'false');
}

function fitStudentSearchPanel(input) {
  const box = input.closest('.student-combobox');
  const panel = input?._studentSearchPanel || box?.querySelector('.student-search-panel');
  if (!panel || panel.hidden) return;
  if (window.sppFloatingPanels) {
    window.sppFloatingPanels.show(panel, input, {maxHeight:320,onClose:()=>closeStudentSearchPanel(input)});
    return;
  }
  const rect = box.getBoundingClientRect();
  const viewport = window.visualViewport;
  const bottom = viewport ? viewport.offsetTop + viewport.height : window.innerHeight;
  const top = viewport ? viewport.offsetTop : 0;
  const below = bottom - rect.bottom - 16;
  const above = rect.top - top - 16;
  const upward = below < 160 && above > below;
  panel.style.top = upward ? 'auto' : 'calc(100% + 8px)';
  panel.style.bottom = upward ? 'calc(100% + 8px)' : 'auto';
  panel.style.maxHeight = Math.max(70, Math.min(320, upward ? above : below)) + 'px';
}

function renderStudentSearchPanel(input, forceAll) {
  const listId = input.dataset.studentList || input.getAttribute('list') || 'siswa-list';
  const list = document.getElementById(listId);
  const box = input.closest('.student-combobox');
  const panel = input?._studentSearchPanel || box?.querySelector('.student-search-panel');
  if (!list || !box || !panel) return;
  if (input.dataset.studentSuppressPanel === '1') return;

  const query = input.value.trim().toLowerCase();
  const remote = input.hasAttribute('data-student-remote');
  if (remote && (query.length < 2 && input.dataset.paymentClassSelected !== '1' || input.dataset.studentResults !== query)) {
    closeStudentSearchPanel(input);
    return;
  }
  const showAll = !remote && (!!forceAll || !query || input.dataset.studentSelected === '1');
  const usePaymentIndex = !remote && input.dataset.paymentStudentSearch === '1' && !showAll;
  const allOptions = usePaymentIndex ? [] : Array.from(list.options);
  const scopedOptions = remote || usePaymentIndex ? allOptions : studentSearchOptionsForClass(input, allOptions);

  let matches;
  if (usePaymentIndex) {
    matches = [];
    for (const {option, text} of paymentStudentSearchIndex(list).entries) {
      if (text.includes(query)) matches.push(option);
      if (matches.length === 8) break;
    }
  } else {
    matches = (remote || showAll ? scopedOptions
      : scopedOptions.filter(opt => studentSearchText(opt).includes(query))
    ).slice(0, remote ? 20 : showAll ? 12 : 8);
  }

  input.setAttribute('aria-expanded', 'true');
  panel.hidden = false;
  panel.innerHTML = '';

  if (matches.length === 0) {
    const empty = document.createElement('div');
    empty.className = 'student-search-empty';
    empty.textContent = input.dataset.paymentRecipientUrl ? 'Tidak ada penerima yang cocok' : query ? 'Siswa tidak ditemukan' : 'Belum ada data siswa aktif';
    panel.appendChild(empty);
    fitStudentSearchPanel(input);
    return;
  }

  if (showAll) {
    const classFilter = studentSearchClassFilter(input);
    const hint = document.createElement('div');
    hint.className = 'student-search-hint';
    if (classFilter.value) {
      hint.textContent = scopedOptions.length > matches.length
        ? 'Menampilkan ' + matches.length + ' siswa pertama dari ' + classFilter.label + '. Ketik nama atau NIS untuk mencari lebih spesifik.'
        : 'Menampilkan siswa dari ' + classFilter.label + '.';
    } else {
      hint.textContent = allOptions.length > matches.length
        ? 'Menampilkan ' + matches.length + ' siswa pertama. Ketik nama atau NIS untuk mencari lebih spesifik.'
        : 'Pilih siswa dari daftar.';
    }
    panel.appendChild(hint);
  }

  matches.forEach((opt, index) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'student-search-option';
    button.dataset.index = String(index);
    const main = document.createElement('span');
    main.className = 'student-search-main';
    const name = document.createElement('strong');
    name.textContent = opt.dataset.nama || opt.textContent.trim() || opt.value || '-';
    const nis = document.createElement('small');
    nis.textContent = opt.dataset.accountCode ? 'Rekening ' + opt.dataset.accountCode
      : 'NIS ' + (opt.dataset.nis || '-') + (opt.dataset.diknas ? ' · NIS Diknas ' + opt.dataset.diknas : '');
    const classBadge = document.createElement('span');
    classBadge.className = 'student-search-class';
    const classText = opt.dataset.kelas || '-';
    classBadge.textContent = /^kelas\s/i.test(classText) ? classText : 'Kelas ' + classText;
    main.appendChild(name);
    main.appendChild(nis);
    button.appendChild(main);
    button.appendChild(classBadge);
    button.addEventListener('click', () => selectStudentSearchOption(input,opt));
    button.addEventListener('mousedown', function (event) {
      event.preventDefault();
      selectStudentSearchOption(input, opt);
    });
    panel.appendChild(button);
  });
  fitStudentSearchPanel(input);
}

function initStudentSearchCombobox() {
  const inputs = Array.from(document.querySelectorAll('input[data-student-search], #siswa-search'));
  inputs.forEach(initStudentSearchInput);
}

function initStudentSearchInput(input) {
  const listId = input.dataset.studentList || input.getAttribute('list') || 'siswa-list';
  const list = document.getElementById(listId);
  if (!input || !list || input.dataset.studentComboboxReady === '1') return;

  const box = input.closest('.search-box');
  if (!box) return;

  input.dataset.studentComboboxReady = '1';
  input.dataset.studentList = list.id;
  input.removeAttribute('list');
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'false');

  box.classList.add('student-combobox');
  const panel = document.createElement('div');
  panel.className = 'student-search-panel';
  input._studentSearchPanel = panel;
  panel.hidden = true;
  box.appendChild(panel);
  if (input.dataset.studentFitViewport === '1') {
    window.addEventListener('resize', () => fitStudentSearchPanel(input));
    window.addEventListener('scroll', event => {
      if (event.target instanceof Node && panel.contains(event.target)) return;
      fitStudentSearchPanel(input);
    }, true);
    window.visualViewport?.addEventListener('resize', () => fitStudentSearchPanel(input));
  }

  input.addEventListener('input', function () {
    delete input.dataset.studentSelected;
    delete input.dataset.studentSuppressPanel;
    syncStudentSearchQueryTarget(input, input.value);
    renderStudentSearchPanel(input);
  });
  input.addEventListener('focus', function () {
    renderStudentSearchPanel(input, input.value.trim() === '');
  });
  input.addEventListener('click', function () {
    delete input.dataset.studentSuppressPanel;
    renderStudentSearchPanel(input, true);
  });
  const classFilterSelector = input.dataset.studentClassFilter || '';
  const classFilter = classFilterSelector ? (document.querySelector(classFilterSelector) || document.querySelector(classFilterSelector.replace(/name="([^"\]]+)"/g, 'name="$1[]"'))) : null;
  if (classFilter) {
    classFilter.addEventListener('change', function () {
      const current = input.value.trim();
      const options = Array.from(list.options);
      const selected = options.find(opt => current === opt.value || current === studentSearchOptionLabel(opt));
      const selectedStillValid = !selected || studentSearchOptionsForClass(input, [selected]).length > 0;
      if (!selectedStillValid) {
        input.value = '';
        delete input.dataset.studentSelected;
        delete input.dataset.studentSuppressPanel;
        syncStudentSearchQueryTarget(input, '');
      }
      if (document.activeElement === input) {
        delete input.dataset.studentSuppressPanel;
        renderStudentSearchPanel(input, true);
      }
    });
  }
  input.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      closeStudentSearchPanel(input);
      return;
    }
    if (event.key !== 'Enter') return;
    const choices=panel.querySelectorAll('.student-search-option');
    if(choices.length>1){event.preventDefault();return;}
    const first = choices[0];
    if (!first || panel.hidden) return;
    event.preventDefault();
    first.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
  });
  document.addEventListener('mousedown', function (event) {
    if (!(window.sppFloatingPanels?.contains(box,event.target) ?? box.contains(event.target))) closeStudentSearchPanel(input);
  });
}

function syncStudentSearchQueryTarget(input, value) {
  const targetId = input.dataset.studentQueryTarget || '';
  if (!targetId) return;
  const target = document.getElementById(targetId);
  if (!target) return;
  const listId = input.dataset.studentList || input.getAttribute('list') || '';
  const list = listId ? document.getElementById(listId) : null;
  const typed = value || '';
  const exactMatches = list ? Array.from(list.options).filter(opt => typed === opt.value || typed === studentSearchOptionLabel(opt)) : [];
  const exact=exactMatches.length===1?exactMatches[0]:null;
  input.closest('form')?.querySelectorAll('[data-student-identity]').forEach(field=>field.value='');
  target.value = exact
    ? (exact.dataset.nis || exact.dataset.diknas || typed)
    : (input.dataset.studentQueryExact === '1' ? '' : typed);
}

function selectReportStudentSearchOption(input, opt) {
  input.value = studentSearchOptionLabel(opt);
  syncStudentSearchQueryTarget(input, opt.dataset.nis || opt.dataset.diknas || input.value);
  const form=input.closest('form');if(!form)return;
  for(const [name,value] of [['student_id',opt.dataset.studentId||''],['student_unit',opt.dataset.unitId||'']]){
    let field=form.querySelector('[name="'+name+'"]');if(!field){field=document.createElement('input');field.type='hidden';field.name=name;field.dataset.studentIdentity='1';form.append(field);}field.value=value;
  }
}

function applyDefaultDaftarUlangClass(opt) {
  const hidden = document.getElementById('tagihan-daftar-ulang-id');
  const editingLinkedId = parseInt(window.sppEditingDuBillId || 0, 10) || 0;
  if (hidden && editingLinkedId && daftarUlangRecords(opt).some(bill => parseInt(bill.id, 10) === editingLinkedId)) {
    hidden.value = String(editingLinkedId);
    window.sppEditingDuBillId = 0;
  } else if (hidden) {
    hidden.value = '';
  }
  ensureDefaultDaftarUlangSelection(opt);
}

function selectedPaymentPeriod() {
  const bulan = document.getElementById('bulan-bayar')?.value || '';
  const tahun = document.getElementById('tahun-bayar')?.value || '';
  return bulan && tahun ? bulan + '-' + tahun : '';
}

function paymentMonthLabelByCode(month) {
  const labels = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
  const index = parseInt(month, 10) - 1;
  return labels[index] || '';
}

function paymentPeriodDisplayLabel(period) {
  if (!period || !period.includes('-')) return '';
  const [month, year] = period.split('-');
  const monthLabel = paymentMonthLabelByCode(month);
  return monthLabel && year ? monthLabel + ' ' + year : period;
}

function priorSppPeriodsInAcademicYear() {
  const month = parseInt(document.getElementById('bulan-bayar')?.value || '0', 10);
  const year = parseInt(document.getElementById('tahun-bayar')?.value || '0', 10);
  if (!month || !year) return [];

  const periods = [];
  if (month >= 7) {
    for (let m = 7; m < month; m++) {
      periods.push(String(m).padStart(2, '0') + '-' + year);
    }
    return periods;
  }

  for (let m = 7; m <= 12; m++) {
    periods.push(String(m).padStart(2, '0') + '-' + (year - 1));
  }
  for (let m = 1; m < month; m++) {
    periods.push(String(m).padStart(2, '0') + '-' + year);
  }
  return periods;
}

function followingSppPeriodsInAcademicYear() {
  const month = parseInt(document.getElementById('bulan-bayar')?.value || '0', 10);
  const year = parseInt(document.getElementById('tahun-bayar')?.value || '0', 10);
  if (!month || !year) return [];

  const periods = [];
  if (month >= 7) {
    for (let m = month + 1; m <= 12; m++) {
      periods.push(String(m).padStart(2, '0') + '-' + year);
    }
    for (let m = 1; m <= 6; m++) {
      periods.push(String(m).padStart(2, '0') + '-' + (year + 1));
    }
    return periods;
  }

  for (let m = month + 1; m <= 6; m++) {
    periods.push(String(m).padStart(2, '0') + '-' + year);
  }
  return periods;
}

function activeSppPlacementPeriods(opt) {
  if (!opt) return [];
  let placements = [];
  try {
    placements = JSON.parse(opt.dataset.sppPlacements || '[]');
  } catch (_) {
    placements = [];
  }

  const periods = [];
  placements.forEach(placement => {
    const match = String(placement?.tahun_ajaran || '').match(/^(\d{4})\/(\d{4})$/);
    if (!match || Number(match[2]) !== Number(match[1]) + 1) return;
    const startYear = Number(match[1]);
    const tariff = parseNumber(placement?.tarif || 0);
    [[startYear, 7, 12], [startYear + 1, 1, 6]].forEach(([year, firstMonth, lastMonth]) => {
      for (let month = firstMonth; month <= lastMonth; month++) {
        const code = String(month).padStart(2, '0');
        periods.push({
          period: code + '-' + year,
          year,
          month,
          tariff,
          order: (year * 12) + month,
          label: paymentMonthLabelByCode(code) + ' ' + year
        });
      }
    });
  });

  return periods.sort((left, right) => left.order - right.order);
}

function selectedSppTariff(opt) {
  const selected = selectedPaymentPeriod();
  const record = activeSppPlacementPeriods(opt).find(period => period.period === selected);
  return record ? record.tariff : datasetNumber(opt, 'total', 'spp');
}

function firstUnpaidPriorSppPeriod(opt, monthlyBill) {
  if (!opt || monthlyBill <= 0) return null;
  let periods = {};
  try {
    periods = JSON.parse(opt.dataset.paidSppPeriods || '{}');
  } catch (_) {
    periods = {};
  }

  const selectedOrder = (() => {
    const [month, year] = selectedPaymentPeriod().split('-').map(Number);
    return month && year ? (year * 12) + month : 0;
  })();
  for (const period of activeSppPlacementPeriods(opt)) {
    if (period.order >= selectedOrder || period.tariff <= 0.001) continue;
    const paid = parseNumber(periods[period.period] || 0);
    if (paid + 0.001 < period.tariff) {
      return {
        period: period.period,
        paid,
        remaining: Math.max(0, period.tariff - paid),
        label: period.label
      };
    }
  }
  return null;
}

function firstPaidFollowingSppPeriod(opt) {
  if (!opt) return null;
  let periods = {};
  try {
    periods = JSON.parse(opt.dataset.paidSppPeriods || '{}');
  } catch (_) {
    periods = {};
  }

  const [month, year] = selectedPaymentPeriod().split('-').map(Number);
  const selectedOrder = month && year ? (year * 12) + month : 0;
  for (const period of activeSppPlacementPeriods(opt)) {
    if (period.order <= selectedOrder) continue;
    const paid = parseNumber(periods[period.period] || 0);
    if (paid > 0.001) {
      return { period: period.period, paid, label: period.label };
    }
  }
  return null;
}

function isAnnualPaymentPlan() {
  return document.getElementById('payment-plan')?.value === 'annual';
}

function annualPaidForYear(opt, key) {
  if (!opt) return 0;
  const year = document.getElementById('tahun-bayar')?.value || '';
  try {
    const datasetKey = key === 'komite' ? 'paidKomitePeriods' : 'paidSppPeriods';
    const periods = JSON.parse(opt.dataset[datasetKey] || '{}');
    return Object.entries(periods).reduce((sum, [period, amount]) => {
      return period.endsWith('-' + year) ? sum + parseNumber(amount) : sum;
    }, 0);
  } catch (_) {
    return 0;
  }
}

function annualSppConflictLabels(opt) {
  if (!opt) return [];
  const year = document.getElementById('tahun-bayar')?.value || '';
  const monthNames = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
  try {
    const periods = JSON.parse(opt.dataset.paidSppPeriods || '{}');
    return Object.entries(periods)
      .filter(([period, amount]) => period.endsWith('-' + year) && parseNumber(amount) > 0)
      .map(([period]) => monthNames[Math.max(0, parseInt(period.slice(0, 2), 10) - 1)] + ' ' + year);
  } catch (_) {
    return [];
  }
}

function academicYearFromPaymentPeriod() {
  const month = parseNumber(document.getElementById('bulan-bayar')?.value || 0);
  const year = parseNumber(document.getElementById('tahun-bayar')?.value || 0);
  if (!month || !year) return '';
  const start = month >= 7 ? year : year - 1;
  return start + '/' + (start + 1);
}

function academicYearPeriodKeys() {
  const academicYear = academicYearFromPaymentPeriod();
  const [startYear, endYear] = academicYear.split('/').map(Number);
  if (!startYear || !endYear) return [];
  const periods = [];
  for (let month = 7; month <= 12; month++) {
    periods.push(String(month).padStart(2, '0') + '-' + startYear);
  }
  for (let month = 1; month <= 6; month++) {
    periods.push(String(month).padStart(2, '0') + '-' + endYear);
  }
  return periods;
}

function paidForAcademicYear(opt, key) {
  if (!opt) return 0;
  try {
    const periods = JSON.parse(opt.dataset.paidSppPeriods || '{}');
    return academicYearPeriodKeys().reduce((sum, period) => sum + parseNumber(periods[period] || 0), 0);
  } catch (_) {
    return 0;
  }
}

function selectedAnnualFeeRecord(opt, key) {
  if (!opt) return null;
  const year = academicYearFromPaymentPeriod();
  if (!year) return null;
  try {
    const fees = JSON.parse(opt.dataset.annualFees || '{}');
    return fees?.[key]?.[year] || null;
  } catch (_) {
    return null;
  }
}

function hasAnnualFeeDataset(opt) {
  return !!opt?.dataset?.annualFees && opt.dataset.annualFees !== '{}';
}

function totalAnnualFeeForContext(opt, key) {
  const record = selectedAnnualFeeRecord(opt, key);
  return record ? parseNumber(record.total || 0) : datasetNumber(opt, 'total', key);
}

function paidAnnualFeeForContext(opt, key) {
  const record = selectedAnnualFeeRecord(opt, key);
  if (!record && hasAnnualFeeDataset(opt)) return 0;
  return record ? parseNumber(record.paid || 0) : datasetNumber(opt, 'paid', key);
}

function selectedPaymentMonthLabel() {
  const select = document.getElementById('bulan-bayar');
  const option = select?.options[select.selectedIndex];
  if (option?.dataset.label) return option.dataset.label;
  const month = parseNumber(select?.value || 0);
  return paymentMonthLabelByCode(month);
}

function refreshSppPeriodLabel() {
  const label = document.getElementById('spp-component-label');
  if (!label) return;
  const name=document.body.classList.contains('payment-content-plain')?'Uang SPP':'🎓 Uang SPP';
  if (window.sppPublishedBilling) { label.textContent = name; return; }
  const monthLabel = selectedPaymentMonthLabel();
  label.textContent = name + (monthLabel ? ' (' + monthLabel + ')' : '');
}

function setDaftarUlangContext(kelas, tahunAjaran) {
  const kelasInput = document.getElementById('kelas-du') || document.querySelector('[name="kelas_du"]');
  const tahunInput = document.getElementById('tahun-ajaran-du') || document.querySelector('[name="tahun_ajaran_du"]');
  if (kelasInput) kelasInput.value = kelas || '';
  if (tahunInput) tahunInput.value = tahunAjaran || '';
}

function syncDaftarUlangContextFromCurrentState() {
  const opt = selectedStudentOption();
  ensureDefaultDaftarUlangSelection(opt);
  const bill = selectedDaftarUlangBill(opt);
  setDaftarUlangContext(bill?.kelas || '', bill?.tahun_ajaran || '');
  return opt;
}

function datasetNumber(opt, prefix, key) {
  if (!opt) return 0;
  const name = prefix + key.charAt(0).toUpperCase() + key.slice(1);
  return parseNumber(opt.dataset[name] || 0);
}

function selectedStudentOption() {
  const input = document.getElementById('siswa-search');
  const list = document.getElementById('siswa-list');
  const nis = document.getElementById('disp-nis')?.value || '';
  const owner = Number(document.getElementById('payment-legacy-owner')?.value || 0);
  if (owner && Number(currentPaymentStudentOption?.dataset.ownerId) === owner) return currentPaymentStudentOption;
  if (!list || !nis) return null;
  if (currentPaymentStudentOption?.dataset.nis === nis && list.contains(currentPaymentStudentOption)) {
    return currentPaymentStudentOption;
  }
  const options=Array.from(list.options);
  return options.find(opt=>opt.dataset.nis===nis) || (input && options.find(opt=>opt.value===input.value)) || null;
}

function paidForPeriod(opt, key) {
  if (!opt) return 0;
  if (key === 'spp' && isAnnualPaymentPlan()) return annualPaidForYear(opt, key);
  try {
    const periods = JSON.parse(opt.dataset.paidSppPeriods || '{}');
    return parseNumber(periods[selectedPaymentPeriod()] || 0);
  } catch (_) {
    return 0;
  }
}

function daftarUlangRecords(opt) {
  if (!opt) return [];
  try {
    const raw = JSON.parse(opt.dataset.duBills || '[]');
    if (Array.isArray(raw)) return raw;
    return Object.entries(raw).map(([year, record]) => ({ tahun_ajaran: year, ...record }));
  } catch (_) {
    return [];
  }
}

function publishedSppData(opt = selectedStudentOption()) {
  if (!window.sppPublishedBilling || !opt) return null;
  try {
    const parsed = JSON.parse(opt.dataset.sppBilling || '{"tagihan":[]}');
    return { tagihan: Array.isArray(parsed.tagihan) ? parsed.tagihan : [] };
  } catch (_) {
    return { tagihan: [] };
  }
}

function refreshPublishedKomiteUi(opt = selectedStudentOption()) {
  const live=sppStatusState.contextKey === currentSppStatusContext()?.key ? sppStatusState.payload?.komite : null;
  let record = live?.exists ? live : null;
  if (!live) {
    try { record = JSON.parse(opt?.dataset.komiteBilling || '{}')[selectedPaymentPeriod()] || null; } catch (_) { /* empty */ }
  }
  setPaymentComponent('komite', parseNumber(record?.total || 0), parseNumber(record?.paid || 0));
  const context = document.getElementById('komite-context-label');
  if (context) context.textContent = record ? 'Komite ' + paymentPeriodDisplayLabel(selectedPaymentPeriod()) : 'Belum ada tagihan bulan ini.';
}

function refreshPublishedSppUi(opt = selectedStudentOption()) {
  if (!window.sppPublishedBilling) return false;
  const contextKey = currentSppStatusContext()?.key || '';
  const live = contextKey && sppStatusState.contextKey === contextKey ? sppStatusState.payload?.selected : null;
  const bill = live ? null : publishedSppData(opt)?.tagihan.find(item => item.bulan + '-' + item.tahun === selectedPaymentPeriod());
  setPaymentComponent('spp', parseNumber(live?.tariff ?? bill?.total ?? 0), parseNumber(live?.paid ?? bill?.paid ?? 0));
  refreshPublishedKomiteUi(opt);
  const context = document.getElementById('spp-context-label');
  if (context) context.textContent = bill || Number(live?.tariff) > 0 ? 'SPP ' + paymentPeriodDisplayLabel(selectedPaymentPeriod()) : 'Tidak ada tagihan SPP terbuka bulan ini.';
  return true;
}

function selectedDaftarUlangKey() {
  return document.getElementById('tagihan-daftar-ulang-id')?.value || '';
}

function selectedDaftarUlangRecord(opt) {
  const selectedId = parseInt(selectedDaftarUlangKey(), 10) || 0;
  return daftarUlangRecords(opt).find(record => parseInt(record.id, 10) === selectedId) || null;
}

function ensureDefaultDaftarUlangSelection(opt) {
  const hidden = document.getElementById('tagihan-daftar-ulang-id');
  if (!hidden || !opt) return null;
  const records = daftarUlangRecords(opt);
  let selected = records.find(record => String(record.id) === hidden.value);
  if (!selected) {
    selected = records.find(record => record.is_current && record.status === 'open' && parseNumber(record.sisa) > .001)
      || records.filter(record => record.is_arrear && record.status === 'open' && parseNumber(record.sisa) > .001)
        .sort((a, b) => String(a.tahun_ajaran).localeCompare(String(b.tahun_ajaran)))[0]
      || records.find(record => record.is_current)
      || null;
    hidden.value = selected ? String(selected.id) : '';
  }
  return selected;
}

function selectedDaftarUlangBill(opt) {
  const bill = selectedDaftarUlangRecord(opt);
  return bill && bill.status === 'open' ? bill : null;
}

function totalDaftarUlangForContext(opt) {
  return parseNumber(selectedDaftarUlangBill(opt)?.total || 0);
}

function refreshDaftarUlangSelector(opt) {
  const trigger = document.getElementById('du-selector-trigger');
  const menu = document.getElementById('du-selector-menu');
  const warningIcon = document.getElementById('du-arrear-warning');
  if (!trigger || !menu) return;

  const records = daftarUlangRecords(opt);
  const arrears = records.filter(record => record.is_arrear && parseNumber(record.sisa) > .001);
  menu.hidden = true;
  trigger.setAttribute('aria-expanded', 'false');
  if (warningIcon) {
    const message = arrears.length + ' tahun ajaran masih memiliki tunggakan Daftar Ulang';
    warningIcon.hidden = arrears.length === 0;
    warningIcon.textContent = arrears.length ? (document.body.classList.contains('payment-content-plain')?'Tunggakan DU':'!') : '';
    warningIcon.setAttribute('aria-label', arrears.length ? message : '');
    warningIcon.title = arrears.length ? message : '';
  }

  menu.replaceChildren();
  const menuHeader = document.createElement('div');
  menuHeader.className = 'du-selector-menu-header';
  const menuHeading = document.createElement('strong');
  menuHeading.textContent = 'Pilih tagihan Daftar Ulang';
  const menuHint = document.createElement('span');
  menuHint.textContent = arrears.length ? arrears.length + ' tunggakan perlu diselesaikan' : 'Tidak ada tunggakan';
  menuHeader.append(menuHeading, menuHint);
  menu.appendChild(menuHeader);

  if (records.length === 0) {
    const empty = document.createElement('div');
    empty.className = 'du-selector-empty';
    empty.textContent = opt?.dataset.duCoveredPsb === '1' ? 'DU tahun pertama tercakup PSB.' : (opt ? 'Belum ada tagihan Daftar Ulang yang dapat dipilih.' : 'Pilih siswa untuk melihat tagihan.');
    menu.appendChild(empty);
  }

  records.forEach(record => {
    const option = document.createElement('button');
    option.type = 'button';
    option.className = 'du-selector-option';
    option.setAttribute('role', 'option');
    option.setAttribute('aria-selected', String(String(record.id) === selectedDaftarUlangKey()));
    option.dataset.billId = String(record.id);

    const heading = document.createElement('span');
    heading.className = 'du-option-heading';
    const titleWrap = document.createElement('span');
    titleWrap.className = 'du-option-title';
    const title = document.createElement('strong');
    title.textContent = 'TA ' + record.tahun_ajaran;
    const className = document.createElement('span');
    className.textContent = 'Kelas ' + record.kelas;
    titleWrap.append(title, className);
    const badge = document.createElement('span');
    badge.className = 'du-option-badge ' + (record.is_current ? 'is-current' : (record.is_future ? 'is-future' : 'is-arrear'));
    badge.textContent = record.is_current ? 'Tahun Berjalan' : (record.is_future ? 'Tagihan Mendatang' : 'Tunggakan');
    heading.append(titleWrap, badge);

    const values = document.createElement('span');
    values.className = 'du-option-values';
    [
      ['Tagihan', record.total],
      ['Terbayar', record.terbayar ?? record.paid ?? 0],
      ['Sisa', record.sisa ?? 0]
    ].forEach(([label, value]) => {
      const stat = document.createElement('span');
      const statLabel = document.createElement('small');
      const statValue = document.createElement('strong');
      statLabel.textContent = label;
      statValue.textContent = 'Rp ' + formatRupiah(value);
      stat.append(statLabel, statValue);
      values.appendChild(stat);
    });
    const selectedMark = document.createElement('span');
    selectedMark.className = 'du-option-selected-mark';
    selectedMark.setAttribute('aria-hidden', 'true');
    selectedMark.textContent = '✓';
    option.append(heading, values, selectedMark);
    option.addEventListener('click', () => {
      const hidden = document.getElementById('tagihan-daftar-ulang-id');
      if (hidden) hidden.value = String(record.id);
      const input = document.getElementById('du-input');
      if (input) input.value = paymentEntryAmount(input, '0');
      menu.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
      setDaftarUlangContext(record.kelas, record.tahun_ajaran);
      applyStudentPaymentDetails(opt);
      trigger.focus({preventScroll:true});
    });
    menu.appendChild(option);
  });

  if (trigger.dataset.bound !== '1') {
    trigger.dataset.bound = '1';
    trigger.addEventListener('click', () => {
      const opening = menu.hidden;
      menu.hidden = !opening;
      trigger.setAttribute('aria-expanded', String(opening));
      if (opening) menu.querySelector('[aria-selected="true"]')?.focus({preventScroll:true});
    });
    trigger.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        menu.querySelector('[aria-selected="true"], .du-selector-option')?.focus({preventScroll:true});
      }
    });
    document.addEventListener('click', event => {
      if (!(window.sppFloatingPanels?.contains(trigger.closest('.du-bill-selector'),event.target) ?? event.target.closest('.du-bill-selector'))) {
        menu.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
      }
    });
    menu.addEventListener('keydown', event => {
      const options = Array.from(menu.querySelectorAll('.du-selector-option'));
      const index = options.indexOf(document.activeElement);
      if (event.key === 'Escape') {
        menu.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        trigger.focus({preventScroll:true});
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        options[(index + step + options.length) % options.length]?.focus({preventScroll:true});
      }
    });
  }
}

function refreshDaftarUlangMasterWarning(opt) {
  const warning = document.getElementById('du-master-warning');
  const input = document.getElementById('du-input');
  if (!warning && !input) return;

  ensureDefaultDaftarUlangSelection(opt);
  const bill = selectedDaftarUlangBill(opt);
  const periodKey = bill?.tahun_ajaran || '';
  const total = parseNumber(bill?.total || 0);
  const paid = parseNumber(bill?.terbayar ?? bill?.paid ?? 0);
  const remaining = parseNumber(bill?.sisa ?? Math.max(0, total - paid));
  const isSettled = !!bill && remaining <= 0.001;
  const isCoveredPsb = opt?.dataset.duCoveredPsb === '1' && !bill;
  const hasFuture = daftarUlangRecords(opt).some(record => record.is_future);
  const isUnavailable = !!opt && !bill && !isCoveredPsb && !hasFuture;
  const expectedTotal = document.getElementById('du-expected-total');
  const expectedPaid = document.getElementById('du-expected-paid');
  if (expectedTotal) expectedTotal.value = bill ? String(total) : '';
  if (expectedPaid) expectedPaid.value = bill ? String(paid) : '';
  const contextLabel = document.getElementById('du-context-label');
  if (contextLabel) {
    let status = 'Belum Bayar';
    if (isSettled) status = total <= .001 ? 'Tidak perlu dibayar' : 'Lunas';
    else if (paid > 0) status = 'Cicilan';
    if (!opt || !periodKey) {
      contextLabel.textContent = isCoveredPsb ? 'DU tahun pertama tercakup PSB. Cicilan mengikuti kewajiban PSB.' : (hasFuture ? 'Pilih Tagihan Mendatang pada daftar tahun DU untuk membayar lebih awal.' : (opt ? 'Belum ada tagihan Daftar Ulang yang dapat dipilih.' : 'Pilih siswa untuk melihat tagihan.'));
    } else if (bill) {
      contextLabel.textContent = (bill.is_future ? 'Tagihan Mendatang / ' : '') + 'TA ' + periodKey + ' · Kelas ' + bill.kelas + ' · ' + status;
      if (remaining > .001) {
        const separator = document.createElement('span');
        separator.className = 'du-context-separator';
        separator.textContent = ' · ';
        const balance = document.createElement('span');
        balance.className = 'du-context-balance';
        balance.textContent = 'Sisa Rp ' + formatRupiah(remaining);
        contextLabel.append(separator, balance);
      }
    }
  }

  if (input) {
    const locked = !bill || total <= 0 || isSettled;
    const lockedMessage = isCoveredPsb ? 'DU tahun pertama tercakup PSB.' : isSettled
      ? 'Tagihan Daftar Ulang sudah lunas.'
      : 'Tidak ada tagihan Daftar Ulang yang dapat dibayar.';
    setPaymentInputAvailability(input, locked, lockedMessage, true);
  }

  if (!warning) return;
  if (!isUnavailable) {
    warning.hidden = true;
    warning.textContent = '';
  } else {
    warning.hidden = false;
    warning.textContent = 'Tagihan Daftar Ulang belum diterbitkan atau tidak memiliki sisa.';
  }
  refreshDaftarUlangSelector(opt);
}

function paidDaftarUlangForContext(opt) {
  const bill = selectedDaftarUlangBill(opt);
  return parseNumber(bill?.terbayar ?? bill?.paid ?? 0);
}

function applyGraduatePaymentLock(opt) {
  const graduate = opt?.dataset.isGraduate === '1';
  ['psb', 'spp', 'komite', 'potongan-spp'].forEach(key => {
    const input = document.getElementById(key === 'potongan-spp' ? key : key + '-input');
    if (!input) return;
    const psbHasBalance = opt?.dataset.psbKnown === '1'
      && datasetNumber(opt, 'total', 'psb') > datasetNumber(opt, 'paid', 'psb');
    const lock = graduate && (key === 'potongan-spp'
      || (key === 'psb' ? !psbHasBalance : !window.sppPublishedBilling));
    if (lock) {
      input.value = paymentEntryAmount(input, '0');
      input.readOnly = true;
      input.classList.add('tbl-readonly');
      input.dataset.graduateLocked = '1';
    } else if (input.dataset.graduateLocked === '1') {
      input.readOnly = false;
      input.classList.remove('tbl-readonly');
      delete input.dataset.graduateLocked;
      input.removeAttribute('aria-readonly');
    }
  });
}

function selectedBiayaLainSummary() {
  const selected = new Set();
  let total = 0;
  let paid = 0;
  document.querySelectorAll('.biaya-lain-select').forEach(select => {
    const option = select.options[select.selectedIndex];
    const billId = option?.value || '';
    if (!billId || billId.startsWith('master:') || selected.has(billId)) return;
    selected.add(billId);
    total += parseNumber(option.dataset.nominal || 0);
    paid += paidBiayaLainForSelectedStudent(billId);
  });
  return { total, paid };
}

function refreshAcademicYearSummary() {
  const totalLabel = document.getElementById('academic-total-label');
  const totalValue = document.getElementById('academic-total-value');
  const paidValue = document.getElementById('academic-paid-value');
  const remainingValue = document.getElementById('academic-remaining-value');
  if (!totalLabel || !totalValue || !paidValue || !remainingValue) return;

  const academicYear = academicYearFromPaymentPeriod();
  totalLabel.textContent = 'Total Tagihan TA ' + (academicYear || '-');
  const opt = selectedStudentOption();
  if (!opt) {
    totalValue.textContent = 'Rp 0';
    paidValue.textContent = 'Rp 0';
    remainingValue.textContent = 'Rp 0';
    return;
  }

  const annualKeys = window.sppPublishedBilling ? [] : ['komite'];
  let total = annualKeys.reduce((sum, key) => sum + totalAnnualFeeForContext(opt, key), 0);
  let paid = annualKeys.reduce((sum, key) => sum + paidAnnualFeeForContext(opt, key), 0);
  if (window.sppPublishedBilling) {
    try {
      Object.values(JSON.parse(opt.dataset.komiteBilling || '{}')).forEach(bill => { total += parseNumber(bill.total); paid += parseNumber(bill.paid); });
    } catch (_) { /* no bills */ }
  }
  ['psb'].forEach(key => {
    total += datasetNumber(opt, 'total', key);
    paid += datasetNumber(opt, 'paid', key);
  });

  if (window.sppPublishedBilling) {
    const sppData=publishedSppData(opt);total+=(sppData?.tagihan||[]).reduce((sum,bill)=>sum+parseNumber(bill.total||0),0);paid+=(sppData?.tagihan||[]).reduce((sum,bill)=>sum+parseNumber(bill.paid||0),0);
  } else {
    total += datasetNumber(opt, 'total', 'spp') * 12;
    paid += paidForAcademicYear(opt, 'spp');
  }

  const daftarUlang = selectedDaftarUlangBill(opt);
  total += parseNumber(daftarUlang?.total || 0);
  paid += parseNumber(daftarUlang?.paid || 0);

  const biayaLain = selectedBiayaLainSummary();
  total += biayaLain.total;
  paid += biayaLain.paid;

  totalValue.textContent = 'Rp ' + formatRupiah(total);
  paidValue.textContent = 'Rp ' + formatRupiah(paid);
  remainingValue.textContent = 'Rp ' + formatRupiah(Math.max(0, total - paid));
}

function setPaymentComponent(key, total, paid) {
  const totalEl = document.getElementById(key + '-total');
  const paidEl = document.getElementById(key + '-bayar');
  if (totalEl) totalEl.value = formatRupiahString(total || 0);
  if (paidEl) paidEl.value = formatRupiahString(paid || 0);
  hitungSisa(key);
}

function applyStudentPaymentDetails(opt) {
  if (!opt) return;
  queueMicrotask(() => { if(opt.dataset.psbKnown==='0'){for(const key of ['total','bayar','sisa']){const el=document.getElementById('psb-'+key);if(el)el.value='Belum dapat ditentukan';}const input=document.getElementById('psb-input');if(input){input.value = paymentEntryAmount(input, '0');input.readOnly=true;input.setAttribute('aria-readonly','true');}const label=document.getElementById('psb-context-label');if(label)label.textContent='Dasar PSB sumber belum lengkap.';} });
  ensureDefaultDaftarUlangSelection(opt);
  ['psb','spp','komite','du'].forEach(key => {
    if (window.sppPublishedBilling && (key === 'spp' || key === 'komite')) return;
    const total = key === 'du'
      ? totalDaftarUlangForContext(opt)
      : (key === 'spp'
          ? selectedSppTariff(opt) * (isAnnualPaymentPlan() ? 12 : 1)
          : (key === 'komite' ? totalAnnualFeeForContext(opt, key) : datasetNumber(opt, 'total', key)));
    const paid = key === 'du'
      ? paidDaftarUlangForContext(opt)
      : (key === 'spp'
          ? paidForPeriod(opt, key)
          : (key === 'komite' ? paidAnnualFeeForContext(opt, key) : datasetNumber(opt, 'paid', key)));
    setPaymentComponent(key, total, paid);
  });
  refreshPublishedSppUi(opt);
  refreshAnnualPaymentState(opt);
  refreshDaftarUlangMasterWarning(opt);
  applyGraduatePaymentLock(opt);
  refreshBiayaLainOptions();
  document.querySelectorAll('.biaya-lain-row').forEach(row => refreshBiayaLainRow(row, true));
  updateTotal();
}

function clearPaymentDetails() {
  const duBillId = document.getElementById('tagihan-daftar-ulang-id');
  if (duBillId) duBillId.value = '';
  ['psb','spp','komite','du'].forEach(key => {
    ['total','bayar','sisa'].forEach(part => {
      const el = document.getElementById(key + '-' + part);
      if (el) el.value = '0';
    });
  });
  refreshDaftarUlangMasterWarning(null);
  refreshPublishedSppUi(null);
  applyGraduatePaymentLock(null);
  refreshAnnualPaymentState(null);
  refreshBiayaLainOptions();
  document.querySelectorAll('.biaya-lain-row').forEach(row => refreshBiayaLainRow(row, true));
  updateTotal();
}

const paymentComponentLabels = {
  psb: 'Uang PSB',
  spp: 'Uang SPP',
  komite: 'Uang Komite',
  du: 'Uang Daftar Ulang'
};

function paymentEntryAmount(input, value) {
  const zero = /^(?:0+|0{1,3}(?:\.000)+)(?:,0{1,2})?$|^0+\.0{1,2}$/;
  return input?.hasAttribute('data-payment-entry-amount') && zero.test(String(value).trim()) ? '' : value;
}

function setPaymentInputAvailability(input, locked, message = '', clearWhenLocked = false) {
  if (!input) return;
  input.readOnly = locked;
  input.setAttribute('aria-readonly', locked ? 'true' : 'false');
  input.classList.toggle('tbl-readonly', locked);
  if (locked) {
    if (clearWhenLocked) input.value = paymentEntryAmount(input, '0');
    input.title = message;
    input.setCustomValidity('');
  } else {
    input.removeAttribute('title');
    input.setCustomValidity('');
  }
}

function refreshOptionalOneTimeFeeAvailability() {
  const hasStudent = !!document.getElementById('disp-nis')?.value;
  ['psb', 'komite'].forEach(key => {
    const total = parseNumber(document.getElementById(key + '-total')?.value || 0);
    const paid = parseNumber(document.getElementById(key + '-bayar')?.value || 0);
    const inputEl = document.getElementById(key + '-input');
    const contextEl = document.getElementById(key + '-context-label');
    if (!inputEl) return;

    const labels = {
      psb: 'Uang PSB',
      komite: 'Uang Komite'
    };
    let message = '';
    if (!hasStudent) message = 'Pilih siswa terlebih dahulu';
    else if (total <= 0) message = key === 'komite'
      ? 'Belum ada tagihan Komite pada periode ini'
      : labels[key] + ' belum diatur di Data Siswa';
    else if (paid + 0.001 >= total) message = labels[key] + ' sudah lunas';

    const locked = message !== '';
    setPaymentInputAvailability(inputEl, locked, message, true);
    if (contextEl) {
      contextEl.textContent = locked ? message : (key === 'komite' ? 'Komite bulan ini wajib lunas penuh.' : 'Tagihan satu kali, dapat dicicil');
    }
    hitungSisa(key);
  });
}

let sppStatusUiReady = false;
let sppStatusTimer = null;
let sppStatusRequestId = 0;
let sppStatusAbortController = null;
let sppStatusInFlight = null;
let sppWarningRestoreFocus = null;
let sppWarningPrimaryAction = null;
let sppWarningSecondaryAction = null;
const sppStatusState = {
  contextKey: '',
  pending: false,
  payload: null,
  lastShownKey: ''
};

function currentSppStatusContext() {
  const noInduk = document.getElementById('disp-nis')?.value.trim() || '';
  let bulan = document.getElementById('bulan-bayar')?.value || '';
  let tahun = document.getElementById('tahun-bayar')?.value.trim() || '';
  if (document.getElementById('payment-period-mode')?.value === 'range' && !/^\d{4}-\d{2}$/.test(tahun + '-' + bulan)) {
    [tahun = '', bulan = ''] = (document.getElementById('tgl-bayar')?.value || '').split('-');
  }
  if (!noInduk || !/^\d{2}$/.test(bulan) || !/^\d{4}$/.test(tahun)) return null;
  const editId = parseInt(window.sppEditPaymentId || 0, 10) || 0;
  return {
    noInduk,
    bulan,
    tahun,
    editId,
    key: [window.sppPaymentHistoryUnit,selectedStudentOption()?.dataset.studentId,noInduk,bulan,tahun,editId].join('|')
  };
}

function resetSppStatusState() {
  if (sppStatusTimer) window.clearTimeout(sppStatusTimer);
  sppStatusTimer = null;
  if (sppStatusAbortController) sppStatusAbortController.abort();
  sppStatusAbortController = null;
  sppStatusInFlight = null;
  sppStatusRequestId += 1;
  sppStatusState.contextKey = '';
  sppStatusState.pending = false;
  sppStatusState.payload = null;
  sppStatusState.lastShownKey = '';
}

function unavailableSppStatus() {
  return {
    ok: false,
    status: 'status_unavailable',
    code: 'status_unavailable',
    lock_spp: true,
    title: 'Status belum tersedia',
    message: 'Status SPP belum dapat diperiksa. Coba lagi.',
    amount_label: ''
  };
}

function closeSppWarning() {
  const overlay = document.getElementById('spp-warning-overlay');
  if (!overlay) return;
  if (overlay.classList.contains('show') && overlay.dataset.statusCode === 'obligations_loading'
    && paymentObligationsPrompt) paymentObligationsPrompt.dismissed = true;
  overlay.classList.remove('show');
  overlay.setAttribute('aria-hidden', 'true');
  document.body.classList.remove('spp-warning-open');
  if (overlay.classList.contains('payment-notice')) {
    document.querySelector('.payment-input-controls > .layout')?.removeAttribute('inert');
  }
  const focusTarget = sppWarningRestoreFocus;
  sppWarningRestoreFocus = null;
  sppWarningPrimaryAction = null;
  sppWarningSecondaryAction = null;
  if (focusTarget && typeof focusTarget.focus === 'function') focusTarget.focus();
}

function clearPaymentAmountsOnContextChange(studentChanged = false) {
  for (const id of ['spp-input','komite-input',...(studentChanged ? ['psb-input','du-input'] : [])]) {
    const input=document.getElementById(id);
    if (input) { input.value = paymentEntryAmount(input, '0'); input.setCustomValidity(''); }
  }
  if (studentChanged) {
    for (const row of document.querySelectorAll('#biaya-lain-list .biaya-lain-row')) {
      const select=row.querySelector('.biaya-lain-select'); if (select) select.value='';
      const amount=row.querySelector('.biaya-lain-nominal'); if (amount) amount.value = paymentEntryAmount(amount, '0');
    }
  }
  updateTotal();
}

function validatePaymentMethod(form) {
  const method = form.elements.sistem_pembayaran;
  if (method?.value) return true;
  showSppWarning({
    code: 'method_missing',
    severity: 'warning',
    title: 'Pilih metode pembayaran',
    message: 'Pilih Tunai, VA, atau QRIS sebelum menyimpan pembayaran.',
    action_label: 'Pilih Metode',
    target: method?.id
  }, method, true, () => {
    const trigger = method?.closest('.spp-select')?.querySelector('.spp-select-trigger');
    const control = trigger || method;
    control?.scrollIntoView({block:'center',behavior:'instant'});
    control?.focus({preventScroll:true});
    trigger?.click();
  });
  return false;
}

function showSppWarning(status, sourceElement = null, force = false, onPrimary = null) {
  const overlay = document.getElementById('spp-warning-overlay');
  const title = document.getElementById('spp-warning-title');
  const message = document.getElementById('spp-warning-message');
  const amount = document.getElementById('spp-warning-amount');
  const secondary = document.getElementById('spp-warning-secondary');
  const close = document.getElementById('spp-warning-close');
  if (!overlay || !title || !message || !amount || !secondary || !close || !status) return;

  const context = currentSppStatusContext();
  const warningKey = (context?.key || 'flash') + '|' + (status.code || 'blocked');
  if (!force && sppStatusState.lastShownKey === warningKey) return;
  sppStatusState.lastShownKey = warningKey;
  sppWarningRestoreFocus = status.target === 'biaya-lain-list'
    ? document.querySelector('.biaya-lain-row.row-overpaid .biaya-lain-nominal, .biaya-lain-nominal')
    : document.getElementById(status.target || '') || sourceElement || document.activeElement;

  title.textContent = status.title || 'SPP belum bisa dibayar';
  message.textContent = status.message || 'Pembayaran SPP belum dapat diproses.';
  amount.textContent = status.amount_label || '';
  amount.hidden = !status.amount_label;
  if (Array.isArray(status.obligations)) {
    amount.hidden=false;amount.replaceChildren();amount.classList.add('obligation-summary');
    amount.tabIndex = 0;
    const groups={};
    status.obligations.forEach(row=>{const kind=row.kind||'other';(groups[kind]??=[]).push(row);});
    const labels={psb:'Pendaftaran',du:'Daftar Ulang',other:'Biaya Lain',komite:'Tunggakan Komite',spp:'Tunggakan SPP'};
    Object.entries(groups).forEach(([kind,rows])=>{
      const section=document.createElement('section'),heading=document.createElement('h4');heading.textContent=labels[kind]||'Kewajiban';section.append(heading);
      rows.forEach(row=>{const line=document.createElement('div'),name=document.createElement('span'),value=document.createElement('strong');name.textContent=row.label;value.textContent='Rp '+Number(row.remaining).toLocaleString('id-ID');line.className='obligation-line';line.append(name,value);section.append(line);});amount.append(section);
    });
    const total=document.createElement('div');total.className='obligation-line obligation-total';
    const label=document.createElement('span'),value=document.createElement('strong');label.textContent='Total Kewajiban';value.textContent='Rp '+status.obligations.reduce((sum,row)=>sum+Number(row.remaining),0).toLocaleString('id-ID');total.append(label,value);amount.append(total);
  } else {
    amount.classList.remove('obligation-summary');
    amount.removeAttribute('tabindex');
  }
  const code = status.code || 'blocked';
  const severity = status.severity || (['not_published','already_paid','not_payable'].includes(code) ? 'info' : 'error');
  overlay.dataset.severity = severity;
  overlay.setAttribute('role', severity === 'error' ? 'alertdialog' : 'dialog');
  secondary.hidden = true;
  secondary.textContent = 'Kembali';
  close.textContent = status.action_label || 'Mengerti';
  sppWarningPrimaryAction = onPrimary;
  sppWarningSecondaryAction = null;
  if ((code === 'prior_unpaid'||code==='obligations_summary') && status.blocking_period) {
    close.textContent = 'Pilih ' + status.blocking_period.label;
    secondary.hidden = false;
    sppWarningPrimaryAction = () => {
      const month = document.getElementById('bulan-bayar');
      const year = document.getElementById('tahun-bayar');
      if (month && year) {
        month.value = status.blocking_period.bulan;
        year.value = status.blocking_period.tahun;
        month.dispatchEvent(new Event('change', { bubbles: true }));
      }
    };
  } else if (code === 'komite_required') {
    close.textContent = 'Isi Komite'; secondary.hidden = false;
    sppWarningPrimaryAction = () => {
      const input = document.getElementById('komite-input');
      const due = Math.max(0, parseNumber(document.getElementById('komite-total')?.value || 0) - parseNumber(document.getElementById('komite-bayar')?.value || 0));
      if (input && !input.readOnly && due > .001) { input.value = formatRupiahString(due); input.dispatchEvent(new Event('input', { bubbles: true })); input.focus(); }
    };
  } else if (code === 'spp_required') {
    close.textContent = 'Isi SPP'; secondary.hidden = false;
    sppWarningPrimaryAction = () => {
      const input = document.getElementById('spp-input');
      const live = sppStatusState.payload;
      if (!input || live?.status !== 'payable' || input.readOnly) return;
      const due = parseNumber(live.selected?.remaining || 0);
      input.value = formatRupiahString(due);
      input.dispatchEvent(new Event('input', { bubbles: true })); input.focus();
    };
  } else if (code === 'status_unavailable' || code === 'billing_changed') {
    close.textContent = code === 'status_unavailable' ? 'Coba Lagi' : 'Perbarui tagihan';
    const retryTarget = sppWarningRestoreFocus;
    sppWarningPrimaryAction = onPrimary || (code === 'billing_changed'
      ? () => { try { sessionStorage.setItem('paymentDraftReload',JSON.stringify(capturePaymentDraftInBrowser())); } catch (_) { /* storage unavailable */ } window.location.reload(); }
      : () => requestSppStatus({ interactive: false, force: true, sourceElement: retryTarget }));
  } else if (['not_published','already_paid','not_payable','covered_psb','waived','cancelled'].includes(code)) {
    close.textContent = 'Pilih bulan lain';
    sppWarningPrimaryAction = () => document.getElementById('bulan-bayar')?.focus();
  } else if (code === 'du_reselect') {
    close.textContent = 'Pilih tagihan';
    sppWarningPrimaryAction = () => { const trigger=document.getElementById('du-selector-trigger'); trigger?.focus(); trigger?.click(); };
  } else if (['amount_mismatch','komite_amount','over_limit'].includes(code)) {
    close.textContent = 'Perbaiki nominal';

  } else if (code === 'method_missing' || code === 'master_spp_confirmation') {
    secondary.hidden = false;
    secondary.textContent = 'Kembali';
  } else if (code === 'future_period') {
    secondary.hidden = false;
    sppWarningSecondaryAction = () => document.getElementById(status.target || 'bulan-bayar')?.focus();
  }
  overlay.dataset.statusCode = status.code || 'blocked';
  const paymentNotice = ['obligations_loading','obligations_summary','method_missing'].includes(code);
  overlay.classList.toggle('payment-notice', paymentNotice);
  document.querySelector('.payment-input-controls > .layout')?.toggleAttribute('inert', paymentNotice);
  overlay.classList.add('show');
  overlay.setAttribute('aria-hidden', 'false');
  document.body.classList.add('spp-warning-open');
  if (document.body.classList.contains('payment-input-controls')) {
    close.focus({preventScroll:true});
  } else {
    window.setTimeout(() => close.focus(), 0);
  }
}

function sppEditDependencyBlocks(dependency, proposedAmount = null) {
  if (!dependency?.original) return false;
  const context = currentSppStatusContext();
  if (!context) return false;
  const original = dependency.original;
  const contextMoved = context.noInduk !== String(original.no_induk || '')
    || context.bulan !== String(original.bulan || '')
    || context.tahun !== String(original.tahun || '');
  if (contextMoved) return true;
  if (proposedAmount === null) return false;
  return proposedAmount + 0.001 < parseNumber(original.tariff || 0);
}

function applySppStatusPayload(payload) {
  const opt=selectedStudentOption();
  if(opt&&payload.payment_details){
    Object.entries(payload.payment_details).forEach(([key,value])=>{opt.dataset[key]=value!==null&&typeof value==='object'?JSON.stringify(value):String(value??'');});
    opt.dataset.otherFeeChoicesLoaded='1';
    opt.dataset.paymentDetailsReady='1';
    applyStudentPaymentDetails(opt);
    restorePaymentDraftOtherFees();
  }

  const selected = payload?.selected;
  if (selected && Number.isFinite(Number(selected.tariff)) && Number.isFinite(Number(selected.paid))) {
    setPaymentComponent('spp', Number(selected.tariff), Number(selected.paid));
  }
  updateTotal();
  refreshSppInstallmentAvailability();
  const label=document.getElementById('spp-context-label');if(label&&payload.message)label.textContent=payload.message;
}

function showPaymentObligations(payload,source) {
  const data=payload?.obligations;
  const overlay = document.getElementById('spp-warning-overlay');
  if (!data?.rows?.length) {
    if (overlay?.dataset.statusCode === 'obligations_loading' && overlay.classList.contains('show')) closeSppWarning();
    return;
  }
  if (overlay?.classList.contains('show') && ['future_period','method_missing'].includes(overlay.dataset.statusCode)) return;
  const range = document.getElementById('payment-period-mode')?.value === 'range';
  if (paymentObligationsPrompt?.student === selectedStudentOption() && paymentObligationsPrompt.dismissed) return;
  showSppWarning({code:'obligations_summary',severity:'warning',title:'Ringkasan Kewajiban Siswa',
    message:range && data.oldest_period ? 'Pilih Bulan Akhir untuk melunasi SPP dan Komite dalam rentang tagihan.'
      : 'Periksa sisa kewajiban siswa sebelum menyimpan pembayaran.',
    obligations:data.rows,blocking_period:range ? null : data.oldest_period},source,true);
}
async function requestSppStatus(options = {}) {
  const context = currentSppStatusContext();
  const interactive = options.interactive === true;
  const showSummary = options.showSummary === true || (interactive && options.summary === true);
  const force = options.force === true;
  const sourceElement = options.sourceElement || document.activeElement;
  const urlValue = window.sppPaymentStatusUrl || '';
  const studentOption = selectedStudentOption();
  const details = studentOption?.dataset.paymentDetailsLazy === '1' && studentOption.dataset.paymentDetailsReady !== '1';
  const summary = options.summary === true || details;
  if (!context || !urlValue) {
    resetSppStatusState();
    refreshSppInstallmentAvailability();
    return null;
  }
  if(!force&&sppStatusState.pending&&sppStatusState.contextKey===context.key&&sppStatusInFlight
    && (!details || sppStatusState.requestDetails) && (!summary || sppStatusState.requestSummary)){
    const payload=await sppStatusInFlight;
    if(showSummary&&currentSppStatusContext()?.key===context.key)showPaymentObligations(payload,sourceElement);
    return payload;
  }

  if (!force && sppStatusState.contextKey === context.key && sppStatusState.payload?.ok && !sppStatusState.pending
    && (!details || sppStatusState.payload.payment_details) && (!summary || sppStatusState.payload.obligations)) {
    const cached = sppStatusState.payload;
    if (interactive && sppEditDependencyBlocks(cached.edit_dependency)) {
      showSppWarning(cached.edit_dependency, sourceElement);
    } else if (interactive && ['prior_unpaid','arrears'].includes(cached.status)) {
      showSppWarning(cached, sourceElement);
    }
    if(showSummary)showPaymentObligations(cached,sourceElement);
    return cached;
  }

  if (sppStatusAbortController) sppStatusAbortController.abort();
  sppStatusAbortController = new AbortController();
  const requestId = ++sppStatusRequestId;
  if (sppStatusState.contextKey !== context.key) sppStatusState.lastShownKey = '';
  sppStatusState.contextKey = context.key;
  sppStatusState.pending = true;
  sppStatusState.requestDetails = details;
  sppStatusState.requestSummary = summary;
  sppStatusState.payload = null;
  refreshSppInstallmentAvailability();

  let finishRequest;
  const pending=new Promise(resolve=>{finishRequest=resolve;});
  sppStatusInFlight=pending;
  let completedPayload=null;
  try {
    const url = new URL(urlValue, window.location.href);
    url.searchParams.set('no_induk', context.noInduk);
    if(Number.isInteger(window.sppPaymentHistoryUnit))url.searchParams.set('unit_id',String(window.sppPaymentHistoryUnit));
    if(studentOption?.dataset.studentId)url.searchParams.set('student_id',studentOption.dataset.studentId);
    if(details)url.searchParams.set('details','1');
    if(!summary)url.searchParams.set('summary','0');
    url.searchParams.set('bulan', context.bulan);
    url.searchParams.set('tahun', context.tahun);
    if (context.editId > 0) url.searchParams.set('edit_id', String(context.editId));
    const response = await fetch(url.toString(), {
      headers: { 'Accept': 'application/json' },
      cache: 'no-store',
      signal: sppStatusAbortController.signal
    });
    const payload = await response.json().catch(() => null);
    if (requestId !== sppStatusRequestId || currentSppStatusContext()?.key!==context.key) return null;
    if (!response.ok || !payload?.ok) throw new Error(payload?.message || 'Status SPP belum dapat diperiksa.');

    sppStatusState.pending = false;
    sppStatusState.payload = payload;
    completedPayload=payload;
    const admissionPeriod=payload.payment_details?.admissionPlan?.oldest_period;
    if(admissionPeriod&&!window.sppEditPaymentId&&!window.paymentDraft&&!window.sppRestoringDraft&&!window.sppManualPeriod&&selectedStudentOption()?.dataset.admissionDefaultApplied!=='1'){
      selectedStudentOption().dataset.admissionDefaultApplied='1';
      const month=document.getElementById('bulan-bayar'),year=document.getElementById('tahun-bayar');
      if(month&&year&&(month.value!==admissionPeriod.bulan||year.value!==admissionPeriod.tahun)){
        month.value=admissionPeriod.bulan;year.value=admissionPeriod.tahun;
        applySppStatusPayload(payload);refreshSelectedStudentPaymentDetails();window.syncSppDropdowns?.();
        const refresh = requestSppStatus({force:true,interactive:false});
        if (showSummary) showPaymentObligations(payload,sourceElement);
        return refresh;
      }
    }
    applySppStatusPayload(payload);
    const showPeriodWarning = interactive && document.getElementById('payment-period-mode')?.value !== 'range';
    if (showPeriodWarning && sppEditDependencyBlocks(payload.edit_dependency)) {
      showSppWarning(payload.edit_dependency, sourceElement, force);
    } else if (showPeriodWarning && ['prior_unpaid','arrears'].includes(payload.status)) {
      showSppWarning(payload, sourceElement, force);
    }
    if(showSummary)showPaymentObligations(payload,sourceElement);
    return payload;
  } catch (error) {
    if (error?.name === 'AbortError' || requestId !== sppStatusRequestId || currentSppStatusContext()?.key!==context.key) return null;
    const payload = unavailableSppStatus();
    sppStatusState.pending = false;
    sppStatusState.payload = payload;
    refreshSppInstallmentAvailability();
    if (showSummary && !(paymentObligationsPrompt?.student === studentOption && paymentObligationsPrompt.dismissed)) {
      showSppWarning(payload, sourceElement, force,
        () => requestSppStatus({summary:true,showSummary:true,force:true,sourceElement}));
    } else if (interactive && !showSummary) {
      showSppWarning(payload, sourceElement, force);
    }
    return payload;
  } finally {
    finishRequest(completedPayload);
    if(sppStatusInFlight===pending)sppStatusInFlight=null;
  }
}

function scheduleSppStatusCheck(interactive = true, sourceElement = null, summary = false) {
  if (sppStatusTimer) window.clearTimeout(sppStatusTimer);
  const context = currentSppStatusContext();
  if (!context) {
    resetSppStatusState();
    refreshSppInstallmentAvailability();
    return;
  }
  sppStatusTimer = window.setTimeout(() => {
    sppStatusTimer = null;
    requestSppStatus({ interactive, sourceElement, summary });
  }, 220);
}

function refreshSppInstallmentAvailability() {
  const input = document.getElementById('spp-input');
  if (!input) return;
  if (window.sppPublishedBilling) {
    const opt = selectedStudentOption();
    const context = currentSppStatusContext();
    const live = context && sppStatusState.contextKey === context.key ? sppStatusState.payload : null;
    const blocked = !opt || (sppStatusState.pending || !live || live.lock_spp);
    setPaymentInputAvailability(input, blocked, live?.message || (opt ? 'Memeriksa tagihan SPP…' : 'Pilih siswa terlebih dahulu'));
    if (live && ['not_published', 'not_payable', 'already_paid'].includes(live.status)) input.value = paymentEntryAmount(input, '0');
    else if (live?.lock_spp && !window.sppEditPaymentId) input.value = paymentEntryAmount(input, '0');
    const due = parseNumber(live?.selected?.remaining || 0);
    const amount = parseNumber(input.value || 0);
    const mismatch = !blocked && amount > .001 && Math.abs(amount - due) > .001;
    input.setCustomValidity(mismatch ? 'SPP bulan ini harus lunas tepat Rp ' + formatRupiah(due) + '.' : '');
    input.classList.toggle('is-input-overlimit', mismatch);
    if (mismatch) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
    input.closest('tr')?.classList.toggle('row-input-overlimit', mismatch);
    refreshPublishedSppUi(opt);
    return;
  }
  const opt = selectedStudentOption();
  const total = parseNumber(document.getElementById('spp-total')?.value || 0);
  const paid = parseNumber(document.getElementById('spp-bayar')?.value || 0);
  const remaining = Math.max(0, total - paid);
  const context = document.getElementById('spp-context-label');
  const monthLabel = selectedPaymentMonthLabel();
  const year = document.getElementById('tahun-bayar')?.value || '';

  const contextKey = currentSppStatusContext()?.key || '';
  const hasLiveContext = contextKey && sppStatusState.contextKey === contextKey;
  const liveStatus = hasLiveContext ? sppStatusState.payload : null;
  let lockedMessage = '';
  let locked = false;

  if (hasLiveContext && sppStatusState.pending) {
    locked = true;
    lockedMessage = 'Memeriksa status SPP…';
  } else if (liveStatus) {
    locked = liveStatus.lock_spp === true;
    lockedMessage = locked ? (liveStatus.message || 'Pembayaran SPP belum dapat diproses.') : '';
    if (lockedMessage && liveStatus.amount_label) lockedMessage += ' ' + liveStatus.amount_label + '.';
  } else if (!opt) {
    locked = true;
    lockedMessage = 'Pilih siswa terlebih dahulu';
  } else if (!contextKey) {
    locked = true;
    lockedMessage = 'Lengkapi bulan dan tahun pembayaran';
  } else if (total <= 0) {
    locked = true;
    lockedMessage = 'Tarif SPP belum diatur';
  } else if (remaining <= 0.001) {
    locked = true;
    lockedMessage = 'Lunas untuk ' + monthLabel + ' ' + year;
  } else {
    const unpaidPrior = firstUnpaidPriorSppPeriod(opt, total);
    if (unpaidPrior) {
      locked = true;
      lockedMessage = 'SPP ' + monthLabel + ' ' + year + ' belum bisa dibayar karena ' + unpaidPrior.label + ' belum lunas';
      if (unpaidPrior.remaining > 0) lockedMessage += ' (sisa Rp ' + formatRupiah(unpaidPrior.remaining) + ')';
    }
  }

  const inputValue = parseNumber(input.value || 0);
  setPaymentInputAvailability(input, locked, lockedMessage);
  if (locked) {
    if (liveStatus?.lock_spp && !window.sppEditPaymentId) input.value = paymentEntryAmount(input, '0');
  } else {
    if (inputValue > 0.001 && Math.abs(inputValue - total) > 0.001) {
      input.setCustomValidity('SPP ' + monthLabel + ' ' + year + ' wajib dibayar penuh sebesar Rp ' + formatRupiah(total) + '.');
    } else {
      input.setCustomValidity('');
    }
  }

  if (context) {
    if (lockedMessage) context.textContent = lockedMessage;
    else context.textContent = 'SPP ' + monthLabel + ' ' + year + ' wajib dibayar penuh Rp ' + formatRupiah(total);
  }
  hitungSisa('spp');
}

function refreshOverpaidWarnings() {
  const alertEl = document.getElementById('payment-overpaid-alert');
  const overpaid = [];

  Object.keys(paymentComponentLabels).forEach(key => {
    const totalEl = document.getElementById(key + '-total');
    const paidEl = document.getElementById(key + '-bayar');
    const inputEl = document.getElementById(key + '-input');
    const row = totalEl?.closest('tr');
    if (!totalEl || !paidEl || !inputEl) return;
    if (row?.matches('[data-payment-period-monthly-row][hidden]')) return;

    const total = parseNumber(totalEl.value || 0);
    const paid = parseNumber(paidEl.value || 0);
    const isOverpaid = total > 0 && paid > total;

    row?.classList.toggle('row-overpaid', isOverpaid);
    if (isOverpaid) {
      inputEl.value = paymentEntryAmount(inputEl, '0');
      inputEl.disabled = true;
      inputEl.title = 'Input dikunci karena pembayaran sebelumnya sudah melebihi total tagihan.';
      overpaid.push(paymentComponentLabels[key] + ' (total Rp ' + formatRupiah(total) + ', sudah terbayar Rp ' + formatRupiah(paid) + ')');
    } else {
      inputEl.disabled = false;
      if (!inputEl.readOnly) inputEl.removeAttribute('title');
    }
  });

  if (!alertEl) return overpaid;
  if (overpaid.length === 0) {
    alertEl.hidden = true;
    alertEl.textContent = '';
    return overpaid;
  }

  alertEl.hidden = false;
  alertEl.textContent = 'Perhatian: ada pembayaran yang sudah melebihi total tagihan, yaitu ' + overpaid.join('; ') + '. Sisa pembayaran dianggap Rp 0 dan input komponen tersebut dikunci. Silakan cek ulang data pembayaran sebelumnya.';
  return overpaid;
}

function refreshPaymentInputOverlimitWarnings() {
  const alertEl = document.getElementById('payment-input-overlimit-alert');
  const warnings = [];

  Object.keys(paymentComponentLabels).forEach(key => {
    if (window.sppPublishedBilling && key === 'spp') return;
    const totalEl = document.getElementById(key + '-total');
    const paidEl = document.getElementById(key + '-bayar');
    const inputEl = document.getElementById(key + '-input');
    const row = inputEl?.closest('tr');
    if (!totalEl || !paidEl || !inputEl) return;

    if (inputEl.disabled) {
      row?.classList.remove('row-input-overlimit');
      inputEl.classList.remove('is-input-overlimit');
      inputEl.setCustomValidity('');
      inputEl.removeAttribute('aria-invalid');
      return;
    }

    const total = parseNumber(totalEl.value || 0);
    const paid = parseNumber(paidEl.value || 0);
    const input = parseNumber(inputEl.value || 0);
    const remainingBeforeInput = Math.max(0, total - paid);
    const isTooMuch = input > remainingBeforeInput + 0.001;
    const isInvalidFullSpp = key === 'spp' && input > 0.001 && Math.abs(input - total) > 0.001;

    row?.classList.toggle('row-input-overlimit', isTooMuch || isInvalidFullSpp);
    inputEl.classList.toggle('is-input-overlimit', isTooMuch || isInvalidFullSpp);

    if (isTooMuch || isInvalidFullSpp) {
      const message = isInvalidFullSpp
        ? 'Uang SPP wajib dibayar penuh sebesar Rp ' + formatRupiah(total) + '.'
        : paymentComponentLabels[key] + ' melebihi sisa tagihan. Sisa Rp ' + formatRupiah(remainingBeforeInput) + ', input Rp ' + formatRupiah(input) + '.';
      inputEl.setCustomValidity(message);
      inputEl.setAttribute('aria-invalid', 'true');
      inputEl.removeAttribute('title');
      warnings.push(message);
    } else {
      inputEl.setCustomValidity('');
      inputEl.removeAttribute('aria-invalid');
      if (!inputEl.readOnly) inputEl.removeAttribute('title');
    }
  });

  if (!alertEl) return warnings;
  if (warnings.length === 0) {
    alertEl.hidden = true;
    alertEl.textContent = '';
    return warnings;
  }

  alertEl.hidden = false;
  alertEl.textContent = 'Perhatian: input pembayaran melebihi sisa tagihan. ' + warnings.join(' ');
  return warnings;
}

function clearOverpaidUiState() {
  ['payment-overpaid-alert', 'payment-input-overlimit-alert', 'biaya-lain-overpaid-alert'].forEach(id => {
    const alertEl = document.getElementById(id);
    if (!alertEl) return;
    alertEl.hidden = true;
    alertEl.textContent = '';
  });

  document.querySelectorAll('.row-overpaid').forEach(row => row.classList.remove('row-overpaid'));
  document.querySelectorAll('.row-input-overlimit').forEach(row => row.classList.remove('row-input-overlimit'));
  Object.keys(paymentComponentLabels).forEach(key => {
    const inputEl = document.getElementById(key + '-input');
    if (!inputEl) return;
    inputEl.disabled = false;
    inputEl.removeAttribute('title');
    inputEl.setCustomValidity('');
    inputEl.classList.remove('is-input-overlimit');
  });
  document.querySelectorAll('.biaya-lain-nominal').forEach(input => {
    input.removeAttribute('title');
    input.setCustomValidity('');
  });
}

function refreshSelectedStudentPaymentDetails() {
  const opt = syncDaftarUlangContextFromCurrentState();
  if (opt) applyStudentPaymentDetails(opt);
  else {
    refreshAnnualPaymentState(null);
    refreshSppPeriodLabel();
    refreshAcademicYearSummary();
  }
}

// Helper to parse formatted rupiah string back to raw number
function parseNumber(val) {
  if (typeof val === 'number') return val;
  if (!val) return 0;
  const raw=val.toString();
  const clean=raw.includes(',')?raw.replace(/\./g,'').replace(',','.'):(/^[0-9]+\.[0-9]{1,2}$/.test(raw)?raw:raw.replace(/\./g,''));
  return parseFloat(clean) || 0;
}

// Helper to format number to rupiah string with dots
function formatRupiahString(val) {
  if (val === null || val === undefined || val === '') return '0';
  return parseNumber(val).toLocaleString('id-ID',{maximumFractionDigits:2});
}

function formatNumericInput(input) {
  let cursorPosition = input.selectionStart;
  const originalLength = input.value.length;
  const digits = input.value.replace(/[^0-9,]/g,'');
  if (!digits && input.hasAttribute?.('data-payment-entry-amount')) {
    input.value = '';
    return;
  }
  const parts=digits.split(',');
  input.value=Number(parts[0]||0).toLocaleString('id-ID')+(parts.length>1?','+parts.slice(1).join('').slice(0,2):'');

  const newLength = input.value.length;
  cursorPosition = cursorPosition + (newLength - originalLength);
  if (input.setSelectionRange) {
    input.setSelectionRange(cursorPosition, cursorPosition);
  }
}

const manualFeeTypingPattern = /^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{0,2})?$/;

function formatManualFeeInput(input, editing = false) {
  const raw = input.value.trim();
  const indonesian = manualFeeTypingPattern.test(raw);
  const editable = /^[0-9.]+(?:,[0-9]{0,2})?$/;
  if (!indonesian && !(editing ? editable.test(raw) : /^[0-9]+\.[0-9]{1,2}$/.test(raw))) return;
  const asDecimal = !editing && !indonesian;
  const significant = (text) => text.replace(/[.\s]/g, '');
  const [whole, fraction] = (asDecimal ? raw.replace('.', ',') : significant(raw)).split(',');
  if (!whole) return;
  const formatted = whole.replace(/\B(?=(?:[0-9]{3})+(?![0-9]))/g, '.') + (fraction === undefined ? '' : ',' + fraction);
  if (formatted === input.value) return;
  const before = input.value.slice(0, input.selectionStart ?? input.value.length);
  const digitsBefore = significant(asDecimal ? before.replace('.', ',') : before).length;
  input.value = formatted;
  let cursor = 0;
  for (let remaining = digitsBefore; remaining > 0 && cursor < formatted.length; cursor++) {
    if (formatted[cursor] !== '.') remaining--;
  }
  input.setSelectionRange(cursor, cursor);
}

function bindNumericInput(input) {
  if (!input || input.dataset.numericBound === '1') return;
  input.dataset.numericBound = '1';
  if (input.value && input.value !== '0') {
    if (input.closest('.is-manual-fee')) formatManualFeeInput(input);
    else input.value = formatRupiahString(input.value);
  }
  if (input.hasAttribute('data-payment-entry-amount')) input.addEventListener('blur', () => {
    const amount = paymentEntryAmount(input, input.value);
    if (amount === input.value) return;
    input.value = amount;
    updateTotal();
  });
  let editingManual = false;
  input.addEventListener('beforeinput', event => {
    editingManual = input.closest('.is-manual-fee') && manualFeeTypingPattern.test(input.value)
      && (event.inputType.startsWith('delete') || (event.inputType === 'insertText' && /^[0-9,]$/.test(event.data || '')));
  });
  input.addEventListener('input', function () {
    if (this.closest('.is-manual-fee')) formatManualFeeInput(this, editingManual);
    else formatNumericInput(this);
    editingManual = false;

    if (this.id.endsWith('-total') || this.id.endsWith('-bayar') || this.id.endsWith('-input')) {
      const key = this.id.split('-')[0];
      hitungSisa(key);
    }
    if (this.classList.contains('biaya-lain-nominal')) {
      refreshBiayaLainRow(this.closest('.biaya-lain-row'), true);
    }
    updateTotal();
  });
}

function initPromotionBatchSelector() {
  const context=document.getElementById('promotion-context-form');
  if(context&&!context.dataset.ready){
    context.dataset.ready='1';
    const year=document.getElementById('promotion-source-year'),level=document.getElementById('promotion-source-level');
    const mode=document.getElementById('promotion-mode');
    const batch = document.querySelector('#promotion-batch-form, #psb-placement-form');
    const applied=[year.value,level.value,mode?.value].join('|');
    const changed=()=>{
      const isPsb = level.value === 'psb';
      year.disabled = isPsb;
      year.required = !year.disabled;
      const match=/^(\d{4})\/(\d{4})$/.exec(year.selectedOptions[0]?.textContent.trim()||'');
      const graduation=mode?.value!=='custom'&&Number(level.value)===Number(context.dataset.lastLevel);
      document.getElementById('promotion-target-label').textContent=isPsb?'Kelas Tujuan':(graduation?'Tahun Kelulusan':'Tahun Ajaran Tujuan');
      document.getElementById('promotion-target-year').textContent=isPsb?'Kelas '+context.dataset.firstLevel:(match?(graduation?match[0]:(Number(match[1])+1)+'/'+(Number(match[2])+1)):'Pilih tahun asal');
      document.getElementById('promotion-target-note').textContent = isPsb
        ? 'Penempatan awal TA ' + context.dataset.psbYear + '.'
        : (graduation ? 'Kelulusan tercatat pada tahun asal.' : 'Satu tahun setelah tahun asal.');
      const pending=[year.value,level.value,mode?.value].join('|')!==applied;
      document.getElementById('promotion-context-pending')?.toggleAttribute('hidden',!pending);
      const panel=document.querySelector('.class-participants-panel');if(panel)panel.dataset.contextPending=pending?'1':'0';
      if(batch)batch.inert=pending;
      batch?.querySelectorAll('button[type="submit"]').forEach(button=>{if(pending){if(!('contextDisabled' in button.dataset))button.dataset.contextDisabled=button.disabled?'1':'0';button.disabled=true;}else if('contextDisabled' in button.dataset){button.disabled=button.dataset.contextDisabled==='1';delete button.dataset.contextDisabled;}});
    };
    year.addEventListener('change',changed);level.addEventListener('change',changed);mode?.addEventListener('change',changed);
    batch?.addEventListener('submit',event=>{if([year.value,level.value,mode?.value].join('|')!==applied){event.preventDefault();event.stopImmediatePropagation();document.getElementById('promotion-context-pending')?.focus();}},true);
  }
  const form = document.getElementById('promotion-batch-form');
  if (!form || form.dataset.promotionReady === '1') return;

  const search = document.getElementById('promotion-batch-search');
  const sourceFilter = document.getElementById('promotion-source-filter');
  const rows = Array.from(form.querySelectorAll('[data-promotion-student]'));
  const emptyState = document.getElementById('promotion-empty-filter');
  const visibleCount = document.getElementById('promotion-visible-count');
  const selectedCount = document.getElementById('promotion-selected-count');
  const submitSummary = document.getElementById('promotion-submit-summary');
  const submitButton = document.getElementById('promotion-submit-button');
  const selectVisible = document.getElementById('promotion-select-visible');
  const selectAll = document.getElementById('promotion-select-all');
  const clearSelection = document.getElementById('promotion-clear-selection');
  const actionLabel = form.dataset.promotionAction || 'Proses';
  form.dataset.promotionReady = '1';

  const normalize = value => (value || '').toLocaleLowerCase('id-ID').trim();
  const searchText = rows.map(row => normalize(row.dataset.search));
  const checkboxFor = row => row.querySelector('input[type="checkbox"][name="selected_students[]"]');
  const selectedRows = () => rows.filter(row => checkboxFor(row)?.checked);

  const updateSelection = () => {
    const selected = selectedRows();
    rows.forEach(row => {
      const isSelected = !!checkboxFor(row)?.checked;
      const target = row.querySelector('select[name^="target_master_kelas_id"]');
      row.classList.toggle('is-selected', isSelected);
      if (target && target.disabled === isSelected) {
        target.disabled = !isSelected;
        if (isSelected && target.hasAttribute('data-defer-dropdown')) window.enhanceSppDropdown?.(target);
      }
    });
    if (selectedCount) selectedCount.textContent = selected.length + ' siswa dipilih';
    if (submitSummary) {
      submitSummary.textContent = selected.length > 0
        ? selected.length + ' siswa siap diproses'
        : 'Belum ada siswa dipilih';
    }
    if (submitButton) {
      submitButton.disabled = selected.length === 0;
      submitButton.textContent = actionLabel + ' ' + selected.length + ' Siswa';
    }
  };

  const filterRows = () => {
    const query = normalize(search?.value);
    const querySubmit=document.getElementById('promotion-search-submit');if(querySubmit)querySubmit.value=search?.value||'';
    const source = sourceFilter?.value || '';
    const sources = sourceFilter?.multiple ? new Set(window.sppSelectedValues(sourceFilter)) : null;
    const sourceSubmit=document.getElementById('promotion-source-rombel-submit');if(sourceSubmit)sourceSubmit.value=source;
    let shown = 0;
    rows.forEach((row, index) => {
      const matchesSearch = !query || searchText[index].includes(query);
      const matchesSource = sources ? sources.has(row.dataset.sourceRombel) : (!source || row.dataset.sourceRombel === source);
      const visible = matchesSearch && matchesSource;
      row.hidden = !visible;
      if (visible) shown++;
    });
    if (visibleCount) visibleCount.textContent = shown + ' siswa ditampilkan';
    if (emptyState) emptyState.hidden = shown !== 0;
  };

  search?.addEventListener('input', filterRows);
  sourceFilter?.addEventListener('change', filterRows);
  rows.forEach(row => checkboxFor(row)?.addEventListener('change', updateSelection));
  selectVisible?.addEventListener('click', function () {
    rows.filter(row => !row.hidden).forEach(row => {
      const checkbox = checkboxFor(row);
      if (checkbox) checkbox.checked = true;
    });
    updateSelection();
  });
  selectAll?.addEventListener('click', function () {
    rows.forEach(row => {
      const checkbox = checkboxFor(row);
      if (checkbox) checkbox.checked = true;
    });
    updateSelection();
  });
  clearSelection?.addEventListener('click', function () {
    rows.forEach(row => {
      const checkbox = checkboxFor(row);
      if (checkbox) checkbox.checked = false;
    });
    updateSelection();
  });

  form.addEventListener('submit', async function (event) {
    event.preventDefault();const selected=selectedRows();
    if(!selected.length||form.dataset.submitting==='1')return;
    const missing=selected.filter(row=>{const target=row.querySelector('select[name^="target_master_kelas_id"]');return target&&!target.value;});
    if(missing.length){missing[0].querySelector('select').focus();return;}
    form.dataset.submitting='1';
    const alumni='Alumni'+form.dataset.sourceYear.split('/')[1],graduating=form.dataset.graduation==='1';
    const details=selected.map(row=>row.querySelector('.promotion-student-identity strong').textContent+' · '+(row.querySelector('.kelas-badge')?.textContent||'')+' → '+(row.querySelector('select')?.selectedOptions[0]?.textContent||alumni));
    const accepted=await window.workflowConfirm({title:graduating?'Konfirmasi Kelulusan':'Konfirmasi Kenaikan Kelas',message:graduating?'TA '+form.dataset.sourceYear+' → '+alumni+'. Siswa menjadi nonaktif; seluruh riwayat kelas dan pembayaran tetap tersimpan.':'TA '+form.dataset.sourceYear+' → '+form.dataset.targetYear+'. Riwayat pembayaran lama tetap tersimpan; histori Input Pembayaran mengikuti penempatan baru.',rows:details,action:'Proses '+selected.length+' Siswa',appearance:'operation'},event.submitter);
    if(!accepted){delete form.dataset.submitting;return;}
    if(submitButton)submitButton.disabled=true;HTMLFormElement.prototype.submit.call(form);
  });

  filterRows();
  updateSelection();
}

// Auto-fill on page load (edit page) & bind number formatting
document.addEventListener('DOMContentLoaded', function () {
  initStudentSearchCombobox();
  initPromotionBatchSelector();

  const sel = document.getElementById('siswa-select');
  if (sel && sel.value) pilihSiswa(sel);
  const siswaSearch = document.getElementById('siswa-search');
  const editStudent = window.sppEditOriginal && selectedStudentOption();
  if (editStudent) {
    pilihSiswaDatalist(document.getElementById('disp-nis'), editStudent);
  } else if (siswaSearch && siswaSearch.value.trim() !== '') {
    pilihSiswaDatalist(siswaSearch);
  }
  if (document.getElementById('du-selector-trigger') && !document.getElementById('disp-nis')?.value) {
    refreshDaftarUlangSelector(null);
  }

  // Set today's date if empty
  const tgl = document.getElementById('tgl-bayar');
  if (tgl && !tgl.value) {
    tgl.value = new Date(Date.now() + 7 * 60 * 60 * 1000).toISOString().split('T')[0];
  }

  document.querySelectorAll('#bulan-bayar, #tahun-bayar').forEach(el => {
    const handlePeriodChange = event => {
      if(sppStatusUiReady&&!window.sppRestoringDraft)window.sppManualPeriod=true;
      if (window.sppPublishedBilling) clearPaymentAmountsOnContextChange(false);
      refreshSelectedStudentPaymentDetails();
      scheduleSppStatusCheck(sppStatusUiReady, el);
    };
    el.addEventListener('change', handlePeriodChange);
    if (el.id === 'tahun-bayar') {
      el.addEventListener('input', handlePeriodChange);
    }
  });

  document.querySelectorAll('.payment-year-picker').forEach(picker => {
    const input = picker.querySelector('.payment-year-select');
    const yearPanel = picker.querySelector('.payment-year-options');
    const options = Array.from(picker.querySelectorAll('.payment-year-option'));
    if (!input || !options.length) return;

    const syncActiveYear = () => {
      let activeOption = null;
      options.forEach(option => {
        const isActive = option.dataset.year === input.value.trim();
        option.classList.toggle('is-active', isActive);
        if (isActive) activeOption = option;
      });
      return activeOption;
    };
    const openPicker = () => {
      const activeOption = syncActiveYear();
      picker.classList.add('is-open');
      requestAnimationFrame(() => {
        if (!yearPanel?.dataset.sppLegacyReady) (activeOption || options[0]).scrollIntoView({ block: 'nearest' });
      });
    };
    const closePicker = () => picker.classList.remove('is-open');

    input.addEventListener('focus', openPicker);
    input.addEventListener('click', openPicker);
    input.addEventListener('input', () => {
      input.value = input.value.replace(/\D/g, '').slice(0, 4);
      syncActiveYear();
    });
    input.addEventListener('keydown', event => {
      if (event.key === 'Escape') closePicker();
    });
    options.forEach(option => {
      option.addEventListener('click', () => {
        input.value = option.dataset.year || option.textContent.trim();
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        closePicker();
        input.focus({preventScroll:true});
      });
    });
    document.addEventListener('click', event => {
      if (!(window.sppFloatingPanels?.contains(picker,event.target) ?? picker.contains(event.target))) closePicker();
    });
    syncActiveYear();
  });

  const paymentPlan = document.getElementById('payment-plan');
  if (paymentPlan) {
    paymentPlan.addEventListener('change', refreshSelectedStudentPaymentDetails);
    refreshAnnualPaymentState(selectedStudentOption());
  }
  const paymentDate = document.getElementById('tgl-bayar');
  if (paymentDate) {
    paymentDate.addEventListener('change', function () {
      refreshSelectedStudentPaymentDetails();
      scheduleSppStatusCheck(sppStatusUiReady, this);
    });
  }

  // Format all numeric fields dynamically
  const numericInputs = document.querySelectorAll(
    '.tbl-input, #potongan-spp, #kewajiban-spp, .biaya-lain-nominal'
  );
  
  numericInputs.forEach(input => {
    bindNumericInput(input);
  });

  const sppInput = document.getElementById('spp-input');
  if (sppInput) {
    sppInput.addEventListener('focus', function () {
      if (!window.sppPublishedBilling) return;
      const status=sppStatusState.payload;
      if (status && status.status !== 'payable') showSppWarning(status,this);
    });
    sppInput.addEventListener('blur', function (event) {
      if (window.sppPublishedBilling) {
        const amount = parseNumber(this.value || 0);
        if (amount <= .001) return;
        const status=sppStatusState.payload;
        const due=parseNumber(status?.selected?.remaining || 0);
        if (status?.status === 'payable' && Math.abs(amount-due)>.001) showSppWarning({code:'amount_mismatch',title:'Nominal SPP belum sesuai',message:'SPP '+status.selected.label+' harus lunas Rp '+formatRupiah(due)+'.',amount_label:'Sisa Rp '+formatRupiah(due)},this,true);
        return;
      }
      if (this.readOnly) return;
      const amount = parseNumber(this.value || 0);
      if (amount <= 0.001) return;
      const tariff = parseNumber(document.getElementById('spp-total')?.value || 0);
      if (tariff > 0.001 && Math.abs(amount - tariff) > 0.001) {
        const context = currentSppStatusContext();
        showSppWarning({
          code: 'amount_mismatch',
          title: 'Nominal SPP belum sesuai',
          message: 'SPP ' + (context ? paymentPeriodDisplayLabel(context.bulan + '-' + context.tahun) : '') + ' harus dibayar penuh Rp ' + formatRupiah(tariff) + '.',
          amount_label: 'Tagihan Rp ' + formatRupiah(tariff)
        }, this, true);
        return;
      }
      const dependency = sppStatusState.payload?.edit_dependency;
      if (sppEditDependencyBlocks(dependency, amount)) showSppWarning(dependency, this, true);
    });
  }

  const warningClose = document.getElementById('spp-warning-close');
  const warningSecondary = document.getElementById('spp-warning-secondary');
  warningClose?.addEventListener('click', function () {
    const action = sppWarningPrimaryAction;
    closeSppWarning();
    if (action) action();
  });
  warningSecondary?.addEventListener('click', function () {
    const action = sppWarningSecondaryAction;
    closeSppWarning();
    if (action) action();
  });
  document.addEventListener('keydown', function (event) {
    const overlay = document.getElementById('spp-warning-overlay');
    if (!overlay?.classList.contains('show')) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeSppWarning();
      return;
    }
    if (event.key === 'Tab') {
      const actions = Array.from(overlay.querySelectorAll('button:not([hidden]):not([disabled]), .obligation-summary[tabindex="0"]'));
      if (!actions.length) return;
      const first = actions[0];
      const last = actions[actions.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });

  // Clean all formatted numeric inputs right before form submission so the backend gets raw numbers
  const form = document.getElementById('form-bayar');
  if (form) {
    // Validasi native berjalan sebelum event submit dan menutup kesempatan modal tampil.
    // Hanya form input dengan handler ini yang memakai modal; edit tetap memakai validasi semula.
    if (window.sppPublishedBilling && !window.sppEditPaymentId) form.noValidate = true;
    const normalizePaymentInputs = () => {
      document.querySelectorAll('.tbl-input, #potongan-spp, #kewajiban-spp, .biaya-lain-nominal').forEach(input => {
        if (!input.closest('.is-manual-fee')) input.value = input.value.replace(/\./g, '');
      });
    };
    let checkingPublishedSubmit = false;
    form.addEventListener('submit', async function (event) {
      if (window.sppPublishedBilling && !window.sppEditPaymentId) {
        event.preventDefault();
        if (checkingPublishedSubmit || form.dataset.sppSubmitting === '1') return;
        const submitNow = () => {
          if (form.dataset.sppSubmitting === '1') return;
          form.dataset.sppSubmitting = '1';
          const button = document.getElementById('btn-input');
          if (button) button.disabled = true;
          normalizePaymentInputs();
          form.submit();
        };
        const studentInput = document.getElementById('disp-nis');
        const monthInput = document.getElementById('bulan-bayar');
        const yearInput = document.getElementById('tahun-bayar');
        const dateInput = document.getElementById('tgl-bayar');
        if (!studentInput?.value && !Number(form.elements.legacy_owner_id?.value)) { showSppWarning({code:'student_missing',title:'Pilih penerima pembayaran',message:'Pilih siswa atau pemilik rekening dari hasil pencarian.',target:'siswa-search'},studentInput,true);return; }
        if (!validatePaymentMethod(form)) return;
        if (!monthInput?.value || !/^\d{4}$/.test(yearInput?.value || '')) { showSppWarning({code:'period_missing',title:'Periksa bulan tagihan',message:'Pilih bulan dan isi tahun tagihan dengan empat angka sebelum menyimpan.',target:'tahun-bayar'},yearInput,true);return; }
        if (!dateInput?.value) { showSppWarning({code:'date_missing',title:'Tanggal bayar belum ada',message:'Pilih tanggal pembayaran sebelum menyimpan.',target:'tgl-bayar'},dateInput,true);return; }
        const amount=parseNumber(document.getElementById('spp-input')?.value || 0);
        const komiteAmount=parseNumber(document.getElementById('komite-input')?.value || 0);
        const total=parseNumber(document.getElementById('hidden-total')?.value || 0);
        if (total <= .001) { showSppWarning({code:'empty_payment',title:'Belum ada pembayaran',message:'Isi setidaknya satu nominal pembayaran sebelum menyimpan.',target:'spp-input'},document.getElementById('spp-input'),true);return; }
        const invalidInput = Array.from(form.querySelectorAll('.tbl-pay, .biaya-lain-nominal, .biaya-lain-select')).find(input => input.validationMessage && !input.readOnly && !input.disabled);
        if (invalidInput?.classList.contains('biaya-lain-select')) {
          showSppWarning({code:'other_fee_invalid',title:'Pilih tagihan lain',message:invalidInput.validationMessage},invalidInput.closest('.ll-field')?.querySelector('.other-fee-trigger') || invalidInput,true);return;
        }
        if (invalidInput && invalidInput.id !== 'spp-input' && invalidInput.id !== 'komite-input') {
          const key=invalidInput.id?.replace('-input','') || '';
          const row=invalidInput.closest('.biaya-lain-row');
          const totalDue=row ? parseNumber(row.querySelector('.biaya-lain-total')?.value || 0) : parseNumber(document.getElementById(key+'-total')?.value || 0);
          const paid=row ? parseNumber(row.querySelector('.biaya-lain-paid')?.value || 0) : parseNumber(document.getElementById(key+'-bayar')?.value || 0);
          const remaining=Math.max(0,totalDue-paid);
          const label=row ? (row.querySelector('.biaya-lain-select')?.selectedOptions?.[0]?.textContent?.trim() || 'Biaya Lain') : (paymentComponentLabels[key] || 'tagihan');
          const message='Sisa '+label+' Rp '+formatRupiah(remaining)+', tetapi yang diisi Rp '+formatRupiah(parseNumber(invalidInput.value || 0))+'. Kurangi nominalnya sebelum menyimpan.';
          showSppWarning({code:'over_limit',title:'Melebihi sisa tagihan',message,target:invalidInput.id},invalidInput,true);return;
        }
        let status = null;
        if (amount > .001 || komiteAmount > .001) {
          const context = currentSppStatusContext();
          if (context && sppStatusState.contextKey === context.key) {
            if (sppStatusState.pending && sppStatusInFlight) {
              checkingPublishedSubmit = true;
              try {
                await sppStatusInFlight;
              } finally {
                checkingPublishedSubmit = false;
              }
              if (currentSppStatusContext()?.key !== context.key) return;
            }
            if (sppStatusState.contextKey === context.key) status = sppStatusState.payload;
          }
          if (!status?.ok) {
            showSppWarning(unavailableSppStatus(), document.getElementById('spp-input'), true);
            return;
          }
        }
        const komiteDue = Math.max(0, (status?.komite?.total || 0) - (status?.komite?.paid || 0));
        if (amount > .001) {
          if (status.status !== 'payable') { showSppWarning(status,document.getElementById('spp-input'),true);return; }
          if (status.komite && !status.komite.exists) { showSppWarning({code:'billing_changed',title:'Tagihan berubah',message:'Tagihan Komite bulan ini belum tersedia. Perbarui tagihan sebelum menyimpan.',target:'komite-input'},document.getElementById('komite-input'),true);return; }
          const due=parseNumber(status.selected?.remaining || 0);
          if (Math.abs(amount-due)>.001) { showSppWarning({code:'amount_mismatch',title:'Nominal belum sesuai',message:'SPP '+status.selected.label+' harus lunas Rp '+formatRupiah(due)+'. Periksa angka yang diisi.',amount_label:'Sisa SPP Rp '+formatRupiah(due),target:'spp-input'},document.getElementById('spp-input'),true);return; }
          if (komiteDue > .001 && Math.abs(komiteAmount-komiteDue)>.001) { showSppWarning({code:'komite_required',title:'Komite belum dibayar',message:'SPP '+status.selected.label+' harus dibayar bersama Komite bulan yang sama. Sisa Komite Rp '+formatRupiah(komiteDue)+'.',amount_label:'Sisa Komite Rp '+formatRupiah(komiteDue),target:'komite-input'},document.getElementById('komite-input'),true);return; }
        }
        if (komiteAmount > .001 && Math.abs(komiteAmount-komiteDue)>.001) { showSppWarning({code:'komite_amount',title:'Nominal belum sesuai',message:'Komite '+paymentPeriodDisplayLabel(selectedPaymentPeriod())+' harus lunas Rp '+formatRupiah(komiteDue)+'. Periksa angka yang diisi.',target:'komite-input'},document.getElementById('komite-input'),true);return; }
        if (komiteAmount > .001 && (amount <= .001)) {
          const sppDue=parseNumber(status.selected?.remaining || 0);
          if (status.status === 'prior_unpaid') { showSppWarning(status,document.getElementById('spp-input'),true);return; }
          if (status.status === 'payable' && sppDue > .001) {
            showSppWarning({code:'spp_required',title:'SPP belum dibayar',message:'Komite '+paymentPeriodDisplayLabel(selectedPaymentPeriod())+' harus dibayar bersama SPP bulan yang sama. Sisa SPP Rp '+formatRupiah(sppDue)+'.',amount_label:'Sisa SPP Rp '+formatRupiah(sppDue),target:'spp-input'},document.getElementById('spp-input'),true);return;
          }
          if (!['already_paid','not_published','not_payable'].includes(status.status)) { showSppWarning(status,document.getElementById('spp-input'),true);return; }
        }
        const periodYear=parseInt(document.getElementById('tahun-bayar')?.value || 0,10);
        const periodMonth=parseInt(document.getElementById('bulan-bayar')?.value || 0,10);
        const paidDate=document.getElementById('tgl-bayar')?.value || '';
        const paidYear=parseInt(paidDate.slice(0,4),10);
        const paidMonth=parseInt(paidDate.slice(5,7),10);
        if ((amount > .001 || komiteAmount > .001) && periodYear*12+periodMonth > paidYear*12+paidMonth) {
          showSppWarning({code:'future_period',severity:'warning',title:'Periksa bulan tagihan',message:'Tagihan '+paymentPeriodDisplayLabel(selectedPaymentPeriod())+' belum tiba. Pastikan ini memang pembayaran lebih awal.',action_label:'Tetap Simpan',target:'bulan-bayar'},document.getElementById('bulan-bayar'),true,submitNow);return;
        }
        submitNow();
        return;
      }
      if (form.dataset.sppSubmitting === '1') {
        normalizePaymentInputs();
        return;
      }

      const amount = parseNumber(document.getElementById('spp-input')?.value || 0);
      const editOriginal = window.sppEditOriginal || null;
      const context = currentSppStatusContext();
      const originalChanged = !!editOriginal && !!context && (
        context.noInduk !== String(editOriginal.no_induk || '')
        || context.bulan !== String(editOriginal.bulan || '')
        || context.tahun !== String(editOriginal.tahun || '')
        || Math.abs(amount - parseNumber(editOriginal.amount || 0)) > 0.001
      );
      const needsFinalSppCheck = amount > 0.001 || originalChanged;
      if (!needsFinalSppCheck) {
        normalizePaymentInputs();
        return;
      }

      event.preventDefault();
      const status = await requestSppStatus({ interactive: false, force: true, sourceElement: document.getElementById('spp-input') });
      if (!status || status.code === 'status_unavailable') {
        showSppWarning(status || unavailableSppStatus(), document.getElementById('spp-input'), true);
        return;
      }
      if (amount > 0.001 && status.status !== 'payable') {
        showSppWarning(status, document.getElementById('spp-input'), true);
        return;
      }

      const tariff = parseNumber(status.selected?.tariff || document.getElementById('spp-total')?.value || 0);
      if (amount > 0.001 && Math.abs(amount - tariff) > 0.001) {
        showSppWarning({
          code: 'amount_mismatch',
          title: 'Nominal SPP belum sesuai',
          message: 'SPP ' + (status.selected?.label || '') + ' harus dibayar penuh Rp ' + formatRupiah(tariff) + '.',
          amount_label: 'Tagihan Rp ' + formatRupiah(tariff)
        }, document.getElementById('spp-input'), true);
        return;
      }

      if (sppEditDependencyBlocks(status.edit_dependency, amount)) {
        showSppWarning(status.edit_dependency, document.getElementById('spp-input'), true);
        return;
      }

      form.dataset.sppSubmitting = '1';
      normalizePaymentInputs();
      form.submit();
    });
    form.addEventListener('reset', function () {
      window.setTimeout(resetForm, 0);
    });
  }

  updateTotal();
  autoHideFlash();
  sppStatusUiReady = true;
  Promise.resolve(restorePaymentDraft()).catch(() => { /* pesan dari server tetap ditampilkan */ }).then(() => {
    if (window.sppFlashWarning) showSppWarning(window.sppFlashWarning, document.getElementById('spp-input'), true);
  });
});

async function restorePaymentDraft() {
  if (window.sppInputPaymentSaved) {
    try {
      const saved = JSON.parse(sessionStorage.getItem('paymentDraftReload') || 'null');
      if (saved?.source_path === window.location.pathname && Number(saved.edit_id || 0) === 0) {
        sessionStorage.removeItem('paymentDraftReload');
      }
    } catch (_) { /* A successful input must not restore a stale draft. */ }
    return;
  }
  let draft=window.paymentDraft;
  try {
    const reloaded=sessionStorage.getItem('paymentDraftReload');
    if (reloaded) {
      sessionStorage.removeItem('paymentDraftReload');
      const saved=JSON.parse(reloaded);
      if (saved?.source_path === window.location.pathname
        && Number(saved?.edit_id) === Number(window.sppEditPaymentId || 0)) draft=saved;
    }
  } catch (_) { /* storage unavailable */ }
  if (!draft || !document.getElementById('form-bayar')) return;
  window.sppRestoringDraft=true;
  const setValue = (id, value) => { const input=document.getElementById(id); if (input && value !== undefined) input.value=paymentEntryAmount(input,String(value)); };
  const mode = document.getElementById('payment-period-mode');
  if (mode && ['monthly','range'].includes(draft.payment_plan)) {
    mode.value = draft.payment_plan;
    mode.dataset.choice = draft.period_choice || '';
  }
  setValue('tgl-bayar', draft.tanggal_bayar);
  if (draft.tanggal_bayar !== undefined) document.getElementById('tgl-bayar')?.dispatchEvent(new Event('change', {bubbles:true}));
  setValue('bulan-bayar', draft.bulan_bayar);
  setValue('tahun-bayar', draft.tahun_bayar);
  setValue('sistem-pembayaran', draft.sistem_pembayaran);
  setValue('catatan', draft.catatan);
  const editStudent = window.sppEditOriginal && selectedStudentOption();
  const opt=editStudent || Array.from(document.getElementById('siswa-list')?.options || []).find(option =>
    Number(draft.legacy_owner_id) ? option.dataset.ownerId === String(draft.legacy_owner_id) : option.dataset.nis === draft.no_induk);
  if (opt) {
    if (!editStudent) {
      setValue('siswa-search', opt.value);
      pilihSiswaDatalist(document.getElementById('siswa-search'), opt);
    }
    // Lazy options must arrive before restoring the selected bill and draft amounts.
    await requestSppStatus({interactive:false});
  }
  if (draft.tagihan_daftar_ulang_id) {
    setValue('tagihan-daftar-ulang-id', draft.tagihan_daftar_ulang_id);
    if (opt) applyStudentPaymentDetails(opt);
  }
  for (const [key,id] of Object.entries({uang_psb:'psb-input',uang_komite:'komite-input',uang_du:'du-input'})) {
    if (draft[key] !== undefined && !document.getElementById(id)?.readOnly) setValue(id,formatRupiahString(parseNumber(draft[key])));
  }
  if (draft.uang_spp !== undefined && !document.getElementById('spp-input')?.readOnly) setValue('spp-input',formatRupiahString(parseNumber(draft.uang_spp)));
  window.paymentDraftOtherFees = draft;
  restorePaymentDraftOtherFees();
  updateTotal();
  window.sppRestoringDraft=false;
}

function capturePaymentDraftInBrowser() {
  const value=id => document.getElementById(id)?.value || '';
  const draft={source_path:window.location.pathname,edit_id:Number(window.sppEditPaymentId || 0),
    no_induk:value('disp-nis'),tanggal_bayar:value('tgl-bayar'),bulan_bayar:value('bulan-bayar'),tahun_bayar:value('tahun-bayar'),
    sistem_pembayaran:value('sistem-pembayaran'),payment_plan:value('payment-period-mode'),period_choice:value('payment-period-choice'),
    tagihan_daftar_ulang_id:value('tagihan-daftar-ulang-id'),catatan:value('catatan')};
  for (const [key,id] of Object.entries({uang_psb:'psb-input',uang_spp:'spp-input',uang_komite:'komite-input',uang_du:'du-input'})) draft[key]=value(id);
  const rows=Array.from(document.querySelectorAll('#biaya-lain-list .biaya-lain-row'));
  draft.biaya_lain_tagihan_id=rows.map(row => row.querySelector('.biaya-lain-select')?.value || '');
  draft.biaya_lain_nominal=rows.map(row => row.querySelector('.biaya-lain-nominal')?.value ?? '');
  return draft;
}

function restorePaymentDraftOtherFees() {
  const draft=window.paymentDraftOtherFees;
  if (!draft || !Array.isArray(draft.biaya_lain_tagihan_id)) return;
  const ids=draft.biaya_lain_tagihan_id;
  const list=document.getElementById('biaya-lain-list');
  if (!list) return;
  const template = document.getElementById('biaya-lain-row-template');
  const missingRows = ids.length - list.querySelectorAll('.biaya-lain-row').length;
  if (missingRows > 0 && template) {
    const added = document.createDocumentFragment();
    for (let index = 0; index < missingRows; index++) {
      const content = template.content.cloneNode(true);
      bindNumericInput(content.querySelector('.biaya-lain-nominal'));
      added.appendChild(content);
    }
    list.appendChild(added);
    renumberBiayaLainRows();
    refreshBiayaLainOptions();
  }
  const rows=Array.from(list.querySelectorAll('.biaya-lain-row'));
  let allAvailable=true;
  ids.forEach((id,index) => {
    const row=rows[index], select=row?.querySelector('.biaya-lain-select');
    if (!select) return;
    if (id && !Array.from(select.options).some(option => option.value === String(id))) { allAvailable=false; return; }
    select.value=String(id || '');
    refreshBiayaLainRow(row,true);
    const amount=row.querySelector('.biaya-lain-nominal');
    if (amount) {
      const value = draft.biaya_lain_nominal?.[index] ?? '';
      const display = row.classList.contains('is-manual-fee') ? String(value) : formatRupiahString(parseNumber(value));
      amount.value = paymentEntryAmount(amount, display);
      if (row.classList.contains('is-manual-fee')) formatManualFeeInput(amount);
    }
    refreshBiayaLainRow(row,true);
  });
  refreshBiayaLainAvailability();
  updateTotal();
  if (allAvailable) window.paymentDraftOtherFees=null;
}

function renumberBiayaLainRows() {
  document.querySelectorAll('#biaya-lain-list .biaya-lain-row').forEach((row, index) => {
    const number = row.querySelector('.ll-num');
    if (number) number.textContent = index + 1;
  });
}

function biayaLainBillsForSelectedStudent() {
  const opt = selectedStudentOption();
  if (!opt) return [];
  try {
    const bills = JSON.parse(opt.dataset.biayaLainBills || '[]');
    const choices=opt.dataset.otherFeeChoicesLoaded==='1'?(Array.isArray(bills)?bills:[]):[...(window.sppOtherFeeMasters||[]),...(Array.isArray(bills)?bills:[])];
    const visible = new Map();
    for (const choice of choices) {
      if (choice.historical) continue;
      const key = String(choice.id);
      if (!visible.has(key)) visible.set(key, choice);
    }
    return [...visible.values()];
  } catch (_) {
    return [];
  }
}

function paidBiayaLainForSelectedStudent(billId) {
  if (!billId) return 0;
  const bill = biayaLainBillsForSelectedStudent().find(item => String(item.id) === String(billId));
  if (bill) return parseNumber(bill.paid || bill.terbayar || 0);
  const selected = Array.from(document.querySelectorAll('.biaya-lain-select option'))
    .find(option => option.value === String(billId));
  return parseNumber(selected?.dataset.paid || 0);
}

function otherFeeOptionPrefix(option) {
  if (!option.value.startsWith('master:')) return 'Tagihan: ';
  return option.dataset.feeMode === 'input_manual' ? 'Input Manual: ' : 'Berulang: ';
}

function manualOtherFeeAmountValid(value) {
  const amount = value.trim();
  const validFormat = /^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(amount)
    || /^[0-9]+\.[0-9]{1,2}$/.test(amount);
  const parsed = parseNumber(amount);
  return validFormat && parsed > 0 && parsed <= 9999999999999.99;
}

const manualOtherFeeAmountError = 'Isi nominal Input Manual lebih dari Rp 0 dengan maksimal dua desimal.';

function refreshBiayaLainOptions(selects = document.querySelectorAll('.biaya-lain-select')) {
  const bills = biayaLainBillsForSelectedStudent();
  const byId = new Map(bills.map(bill => [String(bill.id), bill]));
  const removed = [];
  selects.forEach(select => {
    const current = select.value;
    const currentOption = select.options[select.selectedIndex];
    const legacyPlaceholder = Array.from(select.options).find(option => option.dataset.legacy === '1');
    const catalogChoice = byId.get(current);
    const historicalChoice = current && select.closest('.biaya-lain-row')?.dataset.originalChoice === current;
    const legacy = historicalChoice && (current.startsWith('master:') || !catalogChoice)
      ? {
          id: current,
          master_id: currentOption?.dataset.masterId || (current.startsWith('master:')?current.slice(7):''),
          nama: currentOption?.dataset.baseLabel || currentOption?.textContent || 'Biaya Lain (histori)',
          nominal: catalogChoice?.jenis_pembayaran===currentOption?.dataset.feeMode
            ? (catalogChoice?.nominal ?? currentOption?.dataset.nominal ?? 0) : (currentOption?.dataset.nominal ?? 0),
          jenis_pembayaran: currentOption?.dataset.feeMode || catalogChoice?.jenis_pembayaran,
          paid: currentOption?.dataset.paid || 0
        }
      : null;
    const available = legacy ? [...bills.filter(bill=>String(bill.id)!==String(current)), legacy] : bills;
    select.innerHTML = '';
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = legacyPlaceholder?.textContent || (selectedStudentOption()
      ? (bills.length ? 'Pilih Biaya / Tagihan Lama' : 'Belum ada biaya aktif atau tagihan lama')
      : 'Pilih siswa dulu');
    if (legacyPlaceholder) {
      placeholder.dataset.legacy = '1';
      placeholder.dataset.nominal = legacyPlaceholder.dataset.nominal || '0';
    }
    select.appendChild(placeholder);
    const optionalGroup=document.createElement('optgroup');optionalGroup.label='Biaya Berulang';
    const manualGroup=document.createElement('optgroup');manualGroup.label='Input Manual';
    const billGroup=document.createElement('optgroup');billGroup.label='Tagihan Tidak Berulang / Tagihan Lama';
    available.forEach(bill => {
      const option = document.createElement('option');
      option.value = String(bill.id);
      option.dataset.masterId = String(bill.master_id || bill.master_biaya_lain_id || '');
      option.dataset.nominal = String(bill.nominal || bill.nominal_tagihan || 0);
      option.dataset.paid = String(bill.paid || bill.terbayar || 0);
      option.dataset.baseLabel = String(bill.nama || bill.nama_snapshot || 'Biaya Lain');
      if (option.value.startsWith('master:')) option.dataset.feeMode = bill.jenis_pembayaran || 'berulang';
      option.textContent = otherFeeOptionPrefix(option) + option.dataset.baseLabel;
      const group = option.dataset.feeMode === 'input_manual' ? manualGroup : (option.dataset.feeMode ? optionalGroup : billGroup);
      group.appendChild(option);
    });
    [optionalGroup,manualGroup,billGroup].forEach(group=>{if (group.children.length) select.appendChild(group);});
    if (current && Array.from(select.options).some(option => option.value === current)) select.value = current;
    else if (current) {
      removed.push(currentOption?.dataset.baseLabel || 'Biaya Lain');
      const amount=select.closest('.biaya-lain-row')?.querySelector('.biaya-lain-nominal');
      if(amount)amount.value = paymentEntryAmount(amount, '0');
    }
  });
  refreshBiayaLainAvailability();
  if (removed.length) {
    const warning = document.getElementById('biaya-lain-availability-alert');
    if (warning) {
      warning.hidden = false;
      warning.dataset.reason = 'unavailable';
      warning.textContent = [...new Set(removed)].join(', ') + ' sudah tidak tersedia. Periksa kembali pilihan Biaya Lain.';
    }
  }
}

let biayaLainBillsRequestId = 0;
function refreshBiayaLainBillsFromServer(noInduk) {
  const url = window.sppOtherFeeBillsUrl || '';
  const selected = selectedStudentOption();
  const owner = Number(selected?.dataset.ownerId || 0);
  if (!url || (!noInduk && !owner)) return;
  const requestId = ++biayaLainBillsRequestId;
  const params = new URLSearchParams({no_induk:noInduk,unit_id:String(window.sppPaymentHistoryUnit),student_id:selectedStudentOption()?.dataset.studentId||'0'});
  if (Number(window.sppEditPaymentId) > 0) params.set('edit_id', String(window.sppEditPaymentId));
  if (owner) params.set('owner_id',String(owner));
  fetch(url + '?' + params, {
    headers: { 'Accept': 'application/json' },
    cache: 'no-store'
  })
    .then(response => response.json())
    .then(payload => {
      if (requestId !== biayaLainBillsRequestId) return;
      if (!payload.ok) throw new Error(payload.message || 'Gagal memuat tagihan biaya lain.');
      const opt = selectedStudentOption();
      if (!opt || opt !== selected || String(opt.dataset.nis || '') !== String(noInduk)) return;
      const alertEl = document.getElementById('biaya-lain-availability-alert');
      if (alertEl?.dataset.reason === 'refresh') alertEl.hidden = true;
      if (sppStatusState.payload?.obligations) delete sppStatusState.payload.obligations;
      opt.dataset.biayaLainBills = JSON.stringify(Array.isArray(payload.rows) ? payload.rows : []);
      opt.dataset.otherFeeChoicesLoaded='1';
      refreshBiayaLainOptions();
      document.querySelectorAll('.biaya-lain-row').forEach(row => refreshBiayaLainRow(row, true));
      applyGraduatePaymentLock(opt);
      restorePaymentDraftOtherFees();
      updateTotal();
    })
    .catch(error => {
      if (requestId !== biayaLainBillsRequestId) return;
      const alertEl = document.getElementById('biaya-lain-availability-alert');
      if (alertEl) {
        alertEl.hidden = false;
        alertEl.dataset.reason = 'refresh';
        alertEl.textContent = error.message || 'Gagal memuat tagihan biaya lain terbaru.';
      }
    });
}

function refreshAnnualPaymentState(opt) {
  const plan = document.getElementById('payment-plan');
  const month = document.getElementById('bulan-bayar');
  const label = document.getElementById('payment-period-label');
  const hint = document.getElementById('annual-payment-hint');
  const submitLabel = document.getElementById('payment-submit-label');
  const sppInput = document.getElementById('spp-input');
  const annual = isAnnualPaymentPlan();
  document.getElementById('form-bayar')?.classList.toggle('is-annual-payment', annual);
  if (month) month.setAttribute('aria-hidden', annual ? 'true' : 'false');
  if (label) label.textContent = annual ? 'Tahun Pembayaran (Januari–Desember)' : 'Pembayaran Bulan';
  if (hint) hint.hidden = !annual;
  if (submitLabel) submitLabel.textContent = annual ? 'Simpan & Buat 12 Struk' : 'Simpan';
  if (!sppInput) return;

  const conflicts = annual ? annualSppConflictLabels(opt) : [];
  if (annual && conflicts.length > 0) {
    const message = 'Pembayaran tahunan tidak dapat dibuat karena SPP ' + conflicts.join(', ') + ' sudah dibayar.';
    sppInput.value = paymentEntryAmount(sppInput, '0');
    sppInput.readOnly = true;
    if (plan) {
      plan.setCustomValidity(message);
      plan.title = message;
    }
    if (hint) {
      hint.textContent = message;
      hint.classList.add('is-error');
    }
  } else {
    sppInput.readOnly = annual;
    if (plan) {
      plan.setCustomValidity('');
      plan.removeAttribute('title');
    }
    if (hint) {
      hint.textContent = 'SPP Januari–Desember dibagi otomatis menjadi 12 transaksi dan 12 halaman struk.';
      hint.classList.remove('is-error');
    }
    if (annual && opt) sppInput.value = formatRupiahString(datasetNumber(opt, 'total', 'spp') * 12);
  }
}

function refreshBiayaLainAvailability() {
  const selects = [...document.querySelectorAll('#biaya-lain-list .biaya-lain-select')];
  const addButton = document.getElementById('btn-add-biaya-lain');
  const key = option => option?.value ? (option.dataset.masterId ? 'master:' + option.dataset.masterId : option.value) : '';
  const counts = new Map();
  for (const select of selects) {
    const selected = key(select.selectedOptions[0]);
    if (selected) counts.set(selected, (counts.get(selected) ?? 0) + 1);
  }
  const isPaid = option => option?.value && !option.value.startsWith('master:')
    && parseNumber(option.dataset.paid || 0) >= parseNumber(option.dataset.nominal || 0) - 0.001;
  selects.forEach(select => {
    const selectedId = select.value;
    const selectedOption = select.selectedOptions[0];
    const selectedKey = key(selectedOption);

    Array.from(select.options).forEach(option => {
      if (!option.value) return;
      const baseLabel = option.dataset.baseLabel || option.textContent.replace(/\s+\((Lunas|Sudah dipilih)\)$/u, '');
      option.dataset.baseLabel = baseLabel;
      const fullyPaid = isPaid(option);
      const optionKey = key(option);
      const usedByOtherRow = (counts.get(optionKey) ?? 0) > Number(optionKey === selectedKey);
      option.disabled = option.value !== selectedId && (fullyPaid || usedByOtherRow);
      const label = otherFeeOptionPrefix(option) + baseLabel + (fullyPaid ? ' (Lunas)' : (usedByOtherRow ? ' (Sudah dipilih)' : ''));
      if (option.textContent !== label) option.textContent = label;
    });

    let message = '';
    if (isPaid(selectedOption)) {
      message = (selectedOption?.dataset.baseLabel || 'Biaya ini') + ' sudah lunas dan tidak dapat ditambahkan lagi.';
    } else if ((counts.get(selectedKey) ?? 0) > 1) {
      message = (selectedOption?.dataset.baseLabel || 'Biaya ini') + ' hanya boleh dipilih satu kali dalam satu transaksi.';
    }
    select.setCustomValidity(message);
    if (message) select.setAttribute('aria-invalid', 'true');
    else select.removeAttribute('aria-invalid');
    select.removeAttribute('title');
    select.closest('.biaya-lain-row')?.classList.toggle('row-unavailable', !!message);
  });

  window.syncOtherFeePickers?.();
  if (!addButton) return;
  const hasAvailableMaster = selects[0] && Array.from(selects[0].options)
    .some(option => option.value && !isPaid(option) && !counts.has(key(option)));
  addButton.disabled = !hasAvailableMaster;
  addButton.title = hasAvailableMaster ? '' : 'Semua biaya tersedia sudah lunas atau sudah dipilih.';
}

function refreshBiayaLainRow(row, preserveInput) {
  const select = row?.querySelector('.biaya-lain-select');
  const totalEl = row?.querySelector('.biaya-lain-total');
  const paidEl = row?.querySelector('.biaya-lain-paid');
  const sisaEl = row?.querySelector('.biaya-lain-sisa');
  const nominal = row?.querySelector('.biaya-lain-nominal');
  if (!select || !nominal) return;

  const option = select.options[select.selectedIndex];
  const billId = option?.value || '';
  const optional = billId.startsWith('master:');
  const mode = optional ? (option.dataset.feeMode || 'berulang') : '';
  const manual = mode === 'input_manual';
  row.classList.toggle('is-optional-fee',optional);
  row.classList.toggle('is-manual-fee',manual);
  totalEl?.closest('label')?.classList.add('ll-field-reference');
  nominal.closest('label')?.classList.add('ll-field-amount');
  const nominalLabel=nominal.closest('label')?.querySelector('.ll-field-label');if(nominalLabel)nominalLabel.textContent=optional?'Nominal Dibayar':'Bayar';
  [paidEl,sisaEl].forEach(el=>{if(el?.closest('label'))el.closest('label').hidden=optional;});
  if(totalEl?.closest('label'))totalEl.closest('label').hidden=manual;
  nominal.setAttribute('aria-label',optional?'Nominal Dibayar':'Input bayar biaya lain');
  nominal.inputMode = 'decimal';
  nominal.required = manual;
  const totalLabel=totalEl?.closest('label')?.querySelector('.ll-field-label');if(totalLabel)totalLabel.textContent=optional?'Tarif Referensi':'Total Tagihan';
  let modeField = row.querySelector('[data-other-fee-mode]');
  if (optional && !modeField) {
    modeField = document.createElement('input');
    modeField.type = 'hidden';
    modeField.dataset.otherFeeMode = '1';
    row.append(modeField);
  }
  if (modeField) {
    if (optional) {
      modeField.name = '_other_fee_modes[' + billId + ']';
      modeField.value = mode;
    }
    modeField.disabled = !optional;
  }
  if (manual) {
    if (!preserveInput) nominal.value = '';
    const quote = row.querySelector('[data-recurring-quote]');
    if (quote) { quote.disabled = true; delete quote.dataset.choice; }
    const invalid = nominal.value.trim() !== '' && !manualOtherFeeAmountValid(nominal.value);
    nominal.setCustomValidity(invalid ? manualOtherFeeAmountError : '');
    nominal.toggleAttribute('aria-invalid', invalid);
    row.classList.remove('row-overpaid');
    return;
  }
  if(optional){
    const tariff=Number(option.dataset.nominal||0);
    if(totalEl)totalEl.value=formatRupiahString(tariff);
    if(!preserveInput)nominal.value=paymentEntryAmount(nominal,formatRupiahString(tariff));
    let quote=row.querySelector('[data-recurring-quote]');
    if(!quote){quote=document.createElement('input');quote.type='hidden';quote.dataset.recurringQuote='1';row.append(quote);}
    if(quote.dataset.choice!==billId){quote.dataset.choice=billId;quote.value=String(tariff);}
    quote.name='_other_fee_tariffs['+billId+']';quote.disabled=false;
    const unchanged=row.dataset.originalChoice===billId&&Math.abs(parseNumber(nominal.value)-Number(row.dataset.originalAmount))<.001;
    const mismatch=!unchanged&&Math.abs(parseNumber(nominal.value)-tariff)>.001;
    nominal.setCustomValidity('');nominal.toggleAttribute('aria-invalid',mismatch);row.classList.toggle('row-overpaid',mismatch);return;
  }
  const quote=row.querySelector('[data-recurring-quote]');if(quote)quote.disabled=true;
  const masterTotal = parseNumber(option?.dataset.nominal || 0);
  const alreadyPaid = billId ? paidBiayaLainForSelectedStudent(billId) : 0;
  const remainingBeforeInput = Math.max(0, masterTotal - alreadyPaid);
  const currentInput = parseNumber(nominal.value || 0);

  if (!billId) {
    const legacy = option?.dataset.legacy === '1';
    if (totalEl) totalEl.value = legacy ? formatRupiahString(masterTotal) : '0';
    if (paidEl) paidEl.value = '0';
    if (sisaEl) sisaEl.value = legacy ? formatRupiahString(Math.max(0, masterTotal - currentInput)) : '0';
    if (!preserveInput) nominal.value = paymentEntryAmount(nominal, '0');
    nominal.setCustomValidity('');
    nominal.removeAttribute('aria-invalid');
    nominal.removeAttribute('title');
    row?.classList.remove('row-overpaid');
    return;
  }

  if (totalEl) totalEl.value = formatRupiahString(masterTotal);
  if (paidEl) paidEl.value = formatRupiahString(alreadyPaid);
  if (!preserveInput) {
    nominal.value = paymentEntryAmount(nominal, '0');
  }

  const inputValue = parseNumber(nominal.value || 0);
  const isTooMuch = inputValue > remainingBeforeInput + 0.001;
  if (sisaEl) sisaEl.value = formatRupiahString(Math.max(0, remainingBeforeInput - inputValue));
  row?.classList.toggle('row-overpaid', isTooMuch);

  if (isTooMuch) {
    const message = 'Input bayar biaya lain melebihi sisa. Sisa hanya Rp ' + formatRupiah(remainingBeforeInput) + '.';
    nominal.setCustomValidity(message);
    nominal.setAttribute('aria-invalid', 'true');
    nominal.removeAttribute('title');
  } else {
    nominal.setCustomValidity('');
    nominal.removeAttribute('aria-invalid');
    nominal.removeAttribute('title');
  }
}

function refreshBiayaLainWarnings() {
  const alertEl = document.getElementById('biaya-lain-overpaid-alert');
  const warnings = [];

  document.querySelectorAll('.biaya-lain-row').forEach(row => {
    const select = row.querySelector('.biaya-lain-select');
    const input = row.querySelector('.biaya-lain-nominal');
    const total = parseNumber(row.querySelector('.biaya-lain-total')?.value || 0);
    const paid = parseNumber(row.querySelector('.biaya-lain-paid')?.value || 0);
    const inputValue = parseNumber(input?.value || 0);
    const remaining = Math.max(0, total - paid);
    if (select?.validationMessage) {
      warnings.push(select.validationMessage);
      return;
    }
    const isTooMuch = select?.value && !select.value.startsWith('master:') && inputValue > remaining + 0.001;
    if (!isTooMuch) return;

    const selectedText = select.options[select.selectedIndex]?.textContent?.trim() || 'Biaya lain';
    warnings.push(selectedText + ' melebihi sisa. Sisa Rp ' + formatRupiah(remaining) + ', input Rp ' + formatRupiah(inputValue) + '.');
  });

  if (!alertEl) return warnings;
  if (warnings.length === 0) {
    alertEl.hidden = true;
    alertEl.textContent = '';
    return warnings;
  }

  alertEl.hidden = false;
  alertEl.textContent = 'Perhatian: pembayaran biaya lain melebihi sisa tagihan. ' + warnings.join(' ');
  return warnings;
}

function setBiayaLainNominal(row, preserveLegacy) {
  const nominal = row?.querySelector('.biaya-lain-nominal');
  if (!nominal) return;
  if (!preserveLegacy) {
    nominal.value = paymentEntryAmount(nominal, '0');
  }
  refreshBiayaLainRow(row, preserveLegacy);
  updateTotal();
}

function addBiayaLainRow() {
  const list = document.getElementById('biaya-lain-list');
  const template = document.getElementById('biaya-lain-row-template');
  if (!list || !template) return;
  list.appendChild(template.content.cloneNode(true));
  const row = list.lastElementChild;
  bindNumericInput(row?.querySelector('.biaya-lain-nominal'));
  refreshBiayaLainOptions(row.querySelectorAll('.biaya-lain-select'));
  refreshBiayaLainRow(row, false);
  renumberBiayaLainRows();
  updateTotal();
}

document.addEventListener('DOMContentLoaded', function () {
  const list = document.getElementById('biaya-lain-list');
  const addButton = document.getElementById('btn-add-biaya-lain');
  if (!list || !addButton) return;

  list.closest('form')?.addEventListener('formdata', event => {
    const fields = ['biaya_lain_detail_id','biaya_lain_tagihan_id','biaya_lain_nominal','biaya_lain_keterangan'];
    const rows = Array.from(list.querySelectorAll('.biaya-lain-row'), row => fields.map((name, index) =>
      row.querySelector('[name="' + name + '[]"]')?.value ?? (index === 3 ? null : '')
    ));
    for (const name of fields) event.formData.delete(name + '[]');
    event.formData.set('biaya_lain_rows', JSON.stringify(rows));
  });
  let feeRefreshTimer;
  const refreshVisibleFees = () => {
    if (document.hidden || !matchMedia('(min-width: 1024px)').matches) return;
    clearTimeout(feeRefreshTimer);
    feeRefreshTimer = setTimeout(() => {
      const student = selectedStudentOption();
      if (!document.hidden && student && (Number(student.dataset.ownerId) > 0
        || (student.dataset.nis && (student.dataset.paymentDetailsReady === '1' || Number(window.sppEditPaymentId) > 0)))) {
        refreshBiayaLainBillsFromServer(student.dataset.nis);
      }
    }, 80);
  };
  document.addEventListener('visibilitychange', refreshVisibleFees);
  window.addEventListener('focus', refreshVisibleFees);

  addButton.addEventListener('click', addBiayaLainRow);
  list.addEventListener('change', function (event) {
    if (event.target.classList.contains('biaya-lain-select')) {
      const warning = document.getElementById('biaya-lain-availability-alert');
      if (warning?.dataset.reason === 'unavailable') warning.hidden = true;
      setBiayaLainNominal(event.target.closest('.biaya-lain-row'), false);
    }
  });
  list.addEventListener('click', function (event) {
    const removeButton = event.target.closest('.btn-remove-biaya-lain');
    if (!removeButton) return;
    const row = removeButton.closest('.biaya-lain-row');
    if (list.querySelectorAll('.biaya-lain-row').length === 1) {
      row.querySelector('.biaya-lain-select').value = '';
      row.querySelector('[name="biaya_lain_detail_id[]"]').value = '';
      row.querySelector('.biaya-lain-total').value = '0';
      row.querySelector('.biaya-lain-paid').value = '0';
      row.querySelector('.biaya-lain-sisa').value = '0';
      const amount = row.querySelector('.biaya-lain-nominal');
      amount.value = paymentEntryAmount(amount, '0');
      row.querySelector('.biaya-lain-nominal').setCustomValidity('');
      row.classList.remove('row-overpaid');
      refreshBiayaLainRow(row, false);
    } else {
      row.remove();
    }
    renumberBiayaLainRows();
    refreshBiayaLainAvailability();
    updateTotal();
  });
  renumberBiayaLainRows();
  refreshBiayaLainOptions();
  document.querySelectorAll('.biaya-lain-row').forEach(row => refreshBiayaLainRow(row, true));
  refreshBiayaLainAvailability();
});

/* ── Hitung Sisa ─────────────────────────── */
function reportRangeDateLabel(value) { return value ? sppDateLabel(value) : ''; }

function reportRangeDateValue(date) {
  return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
}

function reportRangeDisplayLabel(startValue, endValue, emptyLabel) {
  const fallback = emptyLabel || 'Pilih tanggal transaksi';
  if (!startValue && !endValue) return fallback;
  if (startValue && !endValue) endValue = startValue;
  if (!startValue && endValue) startValue = endValue;

  let start = new Date(startValue + 'T00:00:00');
  let end = new Date(endValue + 'T00:00:00');
  if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) return fallback;
  if (start > end) [start, end] = [end, start];

  const startDate = reportRangeDateValue(start);
  const endDate = reportRangeDateValue(end);
  if (startDate === endDate) return reportRangeDateLabel(startDate);

  return reportRangeDateLabel(startDate) + ' - ' + reportRangeDateLabel(endDate);
}

function closeReportDateRangePicker(picker) {
  const popover = picker?._rangePanel || picker?.querySelector('.report-date-range-popover');
  const button = picker?.querySelector('.report-date-range-button');
  if (!popover || !button) return;
  popover.hidden = true;
  window.sppFloatingPanels?.hide(popover);
  picker.classList.remove('is-open');
  picker.closest('.report-filter-card')?.classList.remove('is-date-picker-open');
  button.setAttribute('aria-expanded', 'false');
}

function initReportDateRangePickers() {
  document.querySelectorAll('[data-range-picker]').forEach(picker => {
    if (picker.dataset.rangePickerReady === '1') return;
    picker.dataset.rangePickerReady = '1';

    const button = picker.querySelector('.report-date-range-button');
    const valueLabel = picker.querySelector('.report-date-range-value');
    const popover = picker.querySelector('.report-date-range-popover');
    picker._rangePanel = popover;
    const hiddenStart = picker.querySelector('input[type="hidden"][name="tanggal_awal"]');
    const hiddenEnd = picker.querySelector('input[type="hidden"][name="tanggal_akhir"]');
    const allPeriods = picker.querySelector('[data-range-all-periods]');
    const startInput = picker.querySelector('[data-range-start]');
    const endInput = picker.querySelector('[data-range-end]');
    const applyButton = picker.querySelector('[data-range-apply]');
    if (!button || !valueLabel || !popover || !hiddenStart || !hiddenEnd || !startInput || !endInput) return;

    const syncLabel = () => {
      valueLabel.textContent = allPeriods?.value === '1'
        ? picker.dataset.emptyLabel
        : reportRangeDisplayLabel(hiddenStart.value, hiddenEnd.value, picker.dataset.emptyLabel);
    };
    const syncInputsFromHidden = () => {
      startInput.value = hiddenStart.value;
      endInput.value = hiddenEnd.value || hiddenStart.value;
    };
    const applyRange = () => {
      let start = startInput.value;
      let end = endInput.value || start;
      if (!start && end) start = end;
      if (start && end && start > end) [start, end] = [end, start];
      hiddenStart.value = start;
      hiddenEnd.value = end || start;
      if (allPeriods) allPeriods.value = '0';
      syncInputsFromHidden();
      syncLabel();
      closeReportDateRangePicker(picker);
    };

    syncInputsFromHidden();
    syncLabel();

    button.addEventListener('click', function () {
      const willOpen = popover.hidden;
      document.querySelectorAll('[data-range-picker]').forEach(closeReportDateRangePicker);
      popover.hidden = !willOpen;
      picker.classList.toggle('is-open', willOpen);
      picker.closest('.report-filter-card')?.classList.toggle('is-date-picker-open', willOpen);
      button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        const minWidth = (document.body.classList.contains('report-general-page') || document.body.matches('#global-report-workspace[data-report-template="penerimaan"]')) && matchMedia('(min-width:1024px)').matches ? 460 : 320;
        window.sppFloatingPanels?.show(popover,button,{minWidth,onClose:()=>closeReportDateRangePicker(picker)});
        syncInputsFromHidden();
        setTimeout(() => {if(!popover.hidden)startInput.focus({preventScroll:true});}, 0);
      }
    });

    [startInput, endInput].forEach(input => {
      input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
          event.preventDefault();
          applyRange();
        }
      });
      input.addEventListener('change', function () {
        if (startInput.value && endInput.value && startInput.value > endInput.value) {
          valueLabel.textContent = reportRangeDisplayLabel(startInput.value, endInput.value, picker.dataset.emptyLabel);
        }
      });
    });
    applyButton?.addEventListener('click', applyRange);
  });
}

function closeReportMonthRangePicker(picker) {
  const popover = picker?._rangePanel || picker?.querySelector('.report-month-range-popover');
  const button = picker?.querySelector('.report-month-range-button');
  if (!popover || !button) return;
  popover.querySelectorAll('[data-month-range-year]').forEach(input => { input.disabled = true; });
  popover.hidden = true;
  window.sppFloatingPanels?.hide(popover);
  picker.classList.remove('is-open');
  button.setAttribute('aria-expanded', 'false');
}

function closeReportYearRangePicker(picker) {
  const popover = picker?._rangePanel || picker?.querySelector('.report-year-range-popover');
  const button = picker?.querySelector('.report-year-range-button');
  if (!popover || !button) return;
  popover.hidden = true;
  window.sppFloatingPanels?.hide(popover);
  picker.classList.remove('is-open');
  button.setAttribute('aria-expanded', 'false');
}

function closeAllReportRangePickers() {
  document.querySelectorAll('[data-range-picker]').forEach(closeReportDateRangePicker);
  document.querySelectorAll('[data-month-range-picker]').forEach(closeReportMonthRangePicker);
  document.querySelectorAll('[data-year-range-picker]').forEach(closeReportYearRangePicker);
}

function initReportMonthRangePickers() {
  document.querySelectorAll('[data-month-range-picker]').forEach(picker => {
    if (picker.dataset.monthRangePickerReady === '1') return;
    picker.dataset.monthRangePickerReady = '1';
    const button = picker.querySelector('.report-month-range-button');
    const valueLabel = picker.querySelector('.report-month-range-value');
    const popover = picker.querySelector('.report-month-range-popover');
    picker._rangePanel = popover;
    const billing = picker.dataset.monthRangePicker === 'billing';
    const startValue = picker.querySelector(billing ? '[name="periode_awal"]' : '[name="bulan_awal"]');
    const endValue = picker.querySelector(billing ? '[name="periode_akhir"]' : '[name="bulan_akhir"]');
    const startInput = picker.querySelector('[data-month-range-start]');
    const endInput = picker.querySelector('[data-month-range-end]');
    const applyButton = picker.querySelector('[data-month-range-apply]');
    if (!button || !valueLabel || !popover || !startValue || !endValue || !startInput || !endInput) return;
    const years = [...popover.querySelectorAll('[data-month-range-year]')];

    const syncLabel = () => {
      const emptyLabel = picker.dataset.emptyLabel || 'Pilih bulan tagihan';
      if (billing) {
        const range = [...new Set([startValue.value, endValue.value].filter(Boolean))].sort();
        valueLabel.textContent = range.map(period => {
          const [year, month] = period.split('-');
          return paymentMonthLabelByCode(Number(month)) + ' ' + year;
        }).join(' – ') || emptyLabel;
        return;
      }
      const start = paymentMonthLabelByCode(parseNumber(startValue.value));
      const end = paymentMonthLabelByCode(parseNumber(endValue.value));
      valueLabel.textContent = startValue.value && endValue.value ? start + ' - ' + end : emptyLabel;
    };
    const syncInputs = () => {
      if (billing) {
        [startValue, endValue].forEach((source, index) => {
          const [year, month] = source.value.split('-');
          years[index].value = year || years[index].defaultValue;
          (index === 0 ? startInput : endInput).value = month || '';
        });
        return;
      }
      startInput.value = startValue.value;
      endInput.value = endValue.value;
    };
    const commit = (start, end) => {
      startValue.value = start;
      endValue.value = end;
      syncInputs();
      syncLabel();
      closeReportMonthRangePicker(picker);
      if (billing) button.focus({preventScroll:true});
    };
    const applyRange = () => {
      if (!billing) {
        commit(startInput.value, endInput.value);
        return;
      }
      const [startYear, endYear] = years;
      if ((startInput.value && !startYear.reportValidity()) || (endInput.value && !endYear.reportValidity())) return;
      const start = startInput.value ? startYear.valueAsNumber + '-' + startInput.value : '';
      const end = endInput.value ? endYear.valueAsNumber + '-' + endInput.value : '';
      const from = start || end;
      const to = end || start;
      commit(...[from, to].sort());
    };

    syncInputs();
    syncLabel();
    if (billing) {
      const desktop = matchMedia('(min-width:1024px)');
      const fallback = picker.querySelector('.report-billing-months');
      const syncDesktop = () => {
        closeReportMonthRangePicker(picker);
        syncLabel();
        button.hidden = !desktop.matches;
        fallback.hidden = desktop.matches;
      };
      desktop.addEventListener('change', syncDesktop);
      syncDesktop();
      popover.querySelector('[data-month-range-clear]').addEventListener('click', () => commit('', ''));
    }
    button.addEventListener('click', () => {
      const willOpen = popover.hidden;
      closeAllReportRangePickers();
      popover.hidden = !willOpen;
      picker.classList.toggle('is-open', willOpen);
      button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        if (billing) {
          syncInputs();
          years.forEach(input => { input.disabled = false; });
        }
        window.sppFloatingPanels?.show(popover,button,{minWidth:300,onClose:()=>closeReportMonthRangePicker(picker)});
        setTimeout(() => {if(!popover.hidden)startInput.focus({preventScroll:true});}, 0);
      }
    });
    [startInput, endInput, ...years].forEach(input => input.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        applyRange();
      }
    }));
    applyButton?.addEventListener('click', applyRange);
  });
}

function initReportYearRangePickers() {
  document.querySelectorAll('[data-year-range-picker]').forEach(picker => {
    if (picker.dataset.yearRangePickerReady === '1') return;
    picker.dataset.yearRangePickerReady = '1';
    const button = picker.querySelector('.report-year-range-button');
    const valueLabel = picker.querySelector('.report-year-range-value');
    const popover = picker.querySelector('.report-year-range-popover');
    picker._rangePanel = popover;
    const hiddenStart = picker.querySelector('input[type="hidden"][name="tahun_awal"]');
    const hiddenEnd = picker.querySelector('input[type="hidden"][name="tahun_akhir"]');
    const startInput = picker.querySelector('[data-year-range-start]');
    const endInput = picker.querySelector('[data-year-range-end]');
    const applyButton = picker.querySelector('[data-year-range-apply]');
    if (!button || !valueLabel || !popover || !hiddenStart || !hiddenEnd || !startInput || !endInput) return;

    const syncLabel = () => {
      valueLabel.textContent = hiddenStart.value && hiddenEnd.value
        ? hiddenStart.value + ' - ' + hiddenEnd.value
        : (picker.dataset.emptyLabel || 'Pilih tahun tagihan');
    };
    const syncInputs = () => {
      startInput.value = hiddenStart.value;
      endInput.value = hiddenEnd.value;
    };
    const applyRange = () => {
      const start = parseNumber(startInput.value);
      const end = parseNumber(endInput.value);
      if (!start || !end) return;
      hiddenStart.value = String(Math.min(start, end));
      hiddenEnd.value = String(Math.max(start, end));
      syncInputs();
      syncLabel();
      closeReportYearRangePicker(picker);
    };

    syncInputs();
    syncLabel();
    button.addEventListener('click', () => {
      const willOpen = popover.hidden;
      closeAllReportRangePickers();
      popover.hidden = !willOpen;
      picker.classList.toggle('is-open', willOpen);
      button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        window.sppFloatingPanels?.show(popover,button,{minWidth:300,onClose:()=>closeReportYearRangePicker(picker)});
        setTimeout(() => {if(!popover.hidden)startInput.focus({preventScroll:true});}, 0);
      }
    });
    [startInput, endInput].forEach(input => input.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        applyRange();
      }
    }));
    applyButton?.addEventListener('click', applyRange);
  });
}

document.addEventListener('DOMContentLoaded', function () {
  initReportDateRangePickers();
  initReportMonthRangePickers();
  initReportYearRangePickers();
  document.addEventListener('mousedown', function (event) {
    document.querySelectorAll('[data-range-picker]').forEach(picker => {
      if (!(window.sppFloatingPanels?.contains(picker,event.target) ?? picker.contains(event.target))) closeReportDateRangePicker(picker);
    });
    document.querySelectorAll('[data-month-range-picker]').forEach(picker => {
      if (!(window.sppFloatingPanels?.contains(picker,event.target) ?? picker.contains(event.target))) closeReportMonthRangePicker(picker);
    });
    document.querySelectorAll('[data-year-range-picker]').forEach(picker => {
      if (!(window.sppFloatingPanels?.contains(picker,event.target) ?? picker.contains(event.target))) closeReportYearRangePicker(picker);
    });
  });
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('[data-range-picker]').forEach(closeReportDateRangePicker);
    document.querySelectorAll('[data-month-range-picker]').forEach(closeReportMonthRangePicker);
    document.querySelectorAll('[data-year-range-picker]').forEach(closeReportYearRangePicker);
  });
});

function hitungSisa(key) {
  const total  = parseNumber(document.getElementById(key + '-total')?.value  || 0);
  const bayar  = parseNumber(document.getElementById(key + '-bayar')?.value  || 0);
  const input  = parseNumber(document.getElementById(key + '-input')?.value  || 0);
  const sisaEl = document.getElementById(key + '-sisa');
  if (sisaEl) sisaEl.value = formatRupiahString(Math.max(0, total - bayar - input));
}

/* ── Update Total ────────────────────────── */
function updateTotal() {
  refreshOptionalOneTimeFeeAvailability();
  refreshOverpaidWarnings();
  refreshSppInstallmentAvailability();
  refreshPaymentInputOverlimitWarnings();
  refreshBiayaLainAvailability();
  document.querySelectorAll('.biaya-lain-row').forEach(row => refreshBiayaLainRow(row, true));
  refreshBiayaLainWarnings();
  applyGraduatePaymentLock(selectedStudentOption());
  const ids = ['psb-input','spp-input','komite-input','du-input'];
  let total = 0;
  ids.forEach(id => {
    const el = document.getElementById(id);
    if (el && !el.disabled) total += parseNumber(el.value || 0);
  });

  document.querySelectorAll('.biaya-lain-nominal').forEach(input => {
    if (input.closest('.is-manual-fee') && !manualOtherFeeAmountValid(input.value)) return;
    total += parseNumber(input.value || 0);
  });

  // Subtract potongan
  const pot = parseNumber(document.getElementById('potongan-spp')?.value || 0);
  total = Math.max(0, total - pot);

  const totalEl   = document.getElementById('totalJumlah');
  const hiddenEl  = document.getElementById('hidden-total');
  const form = hiddenEl?.form;
  const range = form?.classList.contains('is-period-payment');
  if (range) total = (Math.round(total * 100) + Number(form.dataset.paymentRangeTotal || 0)) / 100;
  if (totalEl && (form || !totalEl.closest('.is-period-payment'))) {
    totalEl.textContent = range && form.hasAttribute('data-payment-range-incomplete') ? '—' : 'Rp ' + formatRupiah(total);
  }
  if (hiddenEl) hiddenEl.value = total;
  if (range) form.dispatchEvent(new Event('payment:total-updated'));

  // Kewajiban SPP adalah sisa periode sebelum input transaksi saat ini.
  const sppTotal = parseNumber(document.getElementById('spp-total')?.value || 0);
  const sppPaid = parseNumber(document.getElementById('spp-bayar')?.value || 0);
  const kewEl    = document.getElementById('kewajiban-spp');
  if (kewEl) {
    kewEl.value = formatRupiahString(Math.max(0, sppTotal - sppPaid));
  }
  refreshSppPeriodLabel();
  refreshAcademicYearSummary();
}

/* ── Format Rupiah ───────────────────────── */
function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID').format(num);
}

/* ── Reset Form ──────────────────────────── */
function resetForm() {
  closeSppWarning();
  resetSppStatusState();
  clearOverpaidUiState();
  const totalEl = document.getElementById('totalJumlah');
  if (totalEl) totalEl.textContent = 'Rp 0';
  const hiddenEl = document.getElementById('hidden-total');
  if (hiddenEl) hiddenEl.value = 0;

  ['psb','spp','komite','du'].forEach(k => {
    ['total','bayar','sisa','input'].forEach(s => {
      const el = document.getElementById(k + '-' + s);
      if (el) el.value = paymentEntryAmount(el, '0');
    });
  });

  const list = document.getElementById('biaya-lain-list');
  const template = document.getElementById('biaya-lain-row-template');
  if (list && template) {
    list.innerHTML = '';
    list.appendChild(template.content.cloneNode(true));
    const row = list.lastElementChild;
    bindNumericInput(row?.querySelector('.biaya-lain-nominal'));
    refreshBiayaLainRow(row, false);
    renumberBiayaLainRows();
    refreshBiayaLainAvailability();
  }
  clearOverpaidUiState();
  refreshAnnualPaymentState(null);
  refreshPaymentHistory('');
  updateTotal();
}

/* ── Cari Siswa (standalone page only) ────── */
function cariSiswa() {
  const nis = document.getElementById('no-induk')?.value?.trim();
  if (!nis) return;
  // In the PHP version, search is via dropdown. This is fallback.
  window.showOperationResult?.({message:'Gunakan menu Pilih Siswa untuk memilih siswa.'});
}

/* ── Auto-hide Flash Messages ────────────── */
function autoHideFlash() {
  const flash = document.getElementById('flash-msg');
  if (flash) {
    setTimeout(() => {
      flash.style.transition = 'opacity 0.5s ease';
      flash.style.opacity = '0';
      setTimeout(() => flash.remove(), 500);
    }, 4000);
  }
}

/* ── Table Filter (client-side) ──────────── */
function filterTable() {
  const query  = (document.getElementById('search-lihat')?.value || '').toLowerCase();
  const rows   = document.querySelectorAll('#tbl-lihat tbody tr');
  rows.forEach(row => {
    const text = row.textContent.toLowerCase();
    row.style.display = text.includes(query) ? '' : 'none';
  });
}

/* ── localStorage data store (fallback tab) */
let dataStore = JSON.parse(localStorage.getItem('spp_data') || '[]');

function renderLihatTable() {
  const tbody   = document.getElementById('tbl-lihat-body');
  const emptyEl = document.getElementById('empty-lihat');
  if (!tbody) return;

  if (dataStore.length === 0) {
    tbody.innerHTML = '';
    if (emptyEl) emptyEl.style.display = 'flex';
    return;
  }
  if (emptyEl) emptyEl.style.display = 'none';

  tbody.innerHTML = dataStore.map((row, i) => `
    <tr>
      <td>${i + 1}</td>
      <td><span class="badge-nis">${row.nis || '-'}</span></td>
      <td>${row.nama || '-'}</td>
      <td>${row.kelas || '-'}</td>
      <td>${row.bulan || '-'}</td>
      <td class="nominal">Rp ${formatRupiah(row.total)}</td>
      <td>${sppDateLabel(row.tanggal,true)}</td>
      <td><span class="badge-count">✓</span></td>
    </tr>
  `).join('');
}

/* ── Standalone (non-PHP) functions ────────── */
function inputData() {
  const form = document.getElementById('form-bayar');
  if (!form) return;
  const siswa = document.getElementById('siswa-select');
  const nama  = siswa?.options[siswa?.selectedIndex]?.text || 'Siswa';
  const nis   = document.getElementById('disp-nis')?.value || '-';
  const kelas = document.getElementById('disp-kelas')?.value || '-';
  const bulan = document.getElementById('bulan-bayar')?.value || '-';
  const total = parseFloat(document.getElementById('hidden-total')?.value || 0);
  const tgl   = document.getElementById('tgl-bayar')?.value || new Date().toLocaleDateString('id-ID');

  const entry = { nama, nis, kelas, bulan, total, tanggal: tgl };
  dataStore.push(entry);
  localStorage.setItem('spp_data', JSON.stringify(dataStore));

  showToast('✓', 'Data pembayaran berhasil disimpan!', 'success');
  resetForm();
  form.reset();
  updateTotal();
}

function editData()  { showToast('✏', 'Mode edit — pilih data dari tab Lihat terlebih dahulu.', 'info'); }
function hapusData() { showModal('Konfirmasi Hapus', 'Yakin ingin menghapus data ini?'); }
async function keluarForm() {
  if (await window.workflowConfirm?.({title:'Keluar dari formulir?',action:'Keluar'})) {
    window.location.href = '../dashboard.php';
  }
}
function cetakLaporan() { window.print(); }

/* ── Toast ───────────────────────────────── */
function showToast(icon, msg, type = 'success') {
  const toast   = document.getElementById('toast');
  const iconEl  = document.getElementById('toast-icon');
  const msgEl   = document.getElementById('toast-msg');
  if (!toast) return;

  iconEl.textContent = icon;
  msgEl.textContent  = msg;
  toast.className    = 'toast toast-' + type + ' show';
  setTimeout(() => toast.classList.remove('show'), 3500);
}

/* ── Modal ───────────────────────────────── */
function showModal(title, body) {
  document.getElementById('modal-title').textContent = title;
  document.getElementById('modal-body').textContent  = body;
  document.getElementById('modal-overlay').classList.add('show');
}
function closeModal() {
  document.getElementById('modal-overlay')?.classList.remove('show');
}
function konfirmasiHapus() {
  closeModal();
  showToast('🗑', 'Data berhasil dihapus!', 'success');
}

// Close modal on overlay click
document.addEventListener('click', function (e) {
  const overlay = document.getElementById('modal-overlay');
  if (e.target === overlay) closeModal();
});

document.addEventListener('DOMContentLoaded',()=>{
  const form=document.getElementById('form-bayar');if(!form)return;
  form.addEventListener('submit',event=>{
    for(const row of form.querySelectorAll('.biaya-lain-row')){
      const select=row.querySelector('.biaya-lain-select'),input=row.querySelector('.biaya-lain-nominal');
      if(!select?.value.startsWith('master:')||!input)continue;
      const option=select.selectedOptions[0],tariff=Number(option?.dataset.nominal||0),amount=parseNumber(input.value);
      if (option?.dataset.feeMode === 'input_manual') {
        if (!manualOtherFeeAmountValid(input.value)) {
          event.preventDefault();
          event.stopImmediatePropagation();
          showSppWarning({code:'manual_fee_amount',severity:'error',title:'Periksa nominal',message:manualOtherFeeAmountError},input,true);
          return;
        }
        continue;
      }
      if(row.dataset.originalChoice===select.value&&Math.abs(amount-Number(row.dataset.originalAmount))<.001)continue;
      if(Math.abs(amount-tariff)>.001){event.preventDefault();event.stopImmediatePropagation();
        const name=option.dataset.baseLabel||option.textContent;
        showSppWarning({code:'recurring_amount',severity:'error',title:'Biaya Berulang harus lunas',message:name+' harus dibayar tepat Rp '+formatRupiah(tariff)+', tetapi diisi Rp '+formatRupiah(amount)+'. Perbaiki nominal sebelum menyimpan.'},input,true);return;
      }
    }
  },true);
});

/* Adapt dedicated list pagers without changing their URLs, handlers or mobile layout. */
(() => {
  const selectors='.sc-pagination,.workflow-pages,.legacy-directory-pagination,.legacy-ledger-pagination,nav.legacy-actions,nav.lf-section-head,.letter-pages,[data-participants-pages]';
  function enhance(){
    document.querySelectorAll(selectors).forEach(shell=>{
      if(shell.closest('.pagination-mobile'))return;
      const controls=[...shell.querySelectorAll('a,button,span')].filter(el=>!el.querySelector('a,button')&&!el.closest('.desktop-page'));
      let prev=shell.querySelector('.desktop-page.is-prev'),next=shell.querySelector('.desktop-page.is-next');
      controls.forEach(el=>{
        const label=el.textContent.trim();
        const dir=/^(Sebelumnya|\u2039|\u00ab)$/.test(label)?'prev':/^(Berikutnya|Selanjutnya|\u203a|\u00bb)$/.test(label)?'next':null;
        if(!dir)return;
        el.classList.add('desktop-page','is-'+dir);
        el.dataset.desktopLabel=label;
        const icon=document.createElementNS('http://www.w3.org/2000/svg','svg');icon.setAttribute('viewBox','0 0 24 24');icon.setAttribute('aria-hidden','true');
        const path=document.createElementNS(icon.namespaceURI,'path');path.setAttribute('d',dir==='prev'?'m14 6-6 6 6 6':'m10 6 6 6-6 6');icon.append(path);
        const text=document.createElement('span');text.textContent=dir==='prev'?'Sebelumnya':'Selanjutnya';
        el.replaceChildren(...(dir==='prev'?[icon,text]:[text,icon]));
        if(dir==='prev')prev=el;else next=el;
      });
      if(!prev&&!next){
        if(shell.matches('.sc-pagination,.workflow-pages,.legacy-directory-pagination,.legacy-ledger-pagination,.letter-pages,[data-participants-pages]'))shell.classList.add('desktop-pagination-empty');
        return;
      }
      shell.classList.remove('desktop-pagination-empty');shell.classList.add('desktop-pagination-shell');
      const parent=(prev||next).parentElement;parent.classList.add('desktop-pager','desktop-pager-adapted');
      function missing(dir){
        const el=document.createElement('span');el.className='desktop-page is-'+dir+' is-disabled desktop-only-placeholder';el.setAttribute('aria-disabled','true');
        const icon=document.createElementNS('http://www.w3.org/2000/svg','svg');icon.setAttribute('viewBox','0 0 24 24');icon.setAttribute('aria-hidden','true');const path=document.createElementNS(icon.namespaceURI,'path');path.setAttribute('d',dir==='prev'?'m14 6-6 6 6 6':'m10 6 6 6-6 6');icon.append(path);
        const label=document.createElement('span');label.textContent=dir==='prev'?'Sebelumnya':'Selanjutnya';el.append(...(dir==='prev'?[icon,label]:[label,icon]));return el;
      }
      if(!prev){prev=missing('prev');parent.prepend(prev);}if(!next){next=missing('next');parent.append(next);}
      [...parent.children].forEach(el=>{if(el!==prev&&el!==next)el.classList.add('desktop-pagination-extra');});
      [...shell.children].forEach(el=>{if(el!==parent&&!el.contains(parent)&&el!==prev&&el!==next)el.classList.add('desktop-pagination-extra');});
      const disabled=el=>el.disabled||el.getAttribute('aria-disabled')==='true'||el.classList.contains('is-disabled');
      shell.classList.toggle('desktop-pagination-empty',disabled(prev)&&disabled(next));
    });
  }
  document.addEventListener('DOMContentLoaded',()=>{
    enhance();let queued=false;
    new MutationObserver(records=>{
      if(queued||!records.some(r=>r.target.nodeType===1&&r.target.closest(selectors)))return;
      queued=true;requestAnimationFrame(()=>{queued=false;enhance();});
    }).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['disabled']});
  });
})();
