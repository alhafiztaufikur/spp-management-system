'use strict';

document.addEventListener('DOMContentLoaded', () => {
  const input = document.querySelector('[data-payment-recipient-url]');
  const list = document.getElementById('siswa-list');
  const classFilter = document.getElementById('payment-class-filter');
  if (!input || !list || !classFilter) return;
  const desktop = window.matchMedia('(min-width: 1024px)');
  const cache = new Map();
  const unitId = String(window.sppPaymentHistoryUnit);
  let timer;
  let pending;
  let displayedKey;

  function cancelSearch() {
    window.clearTimeout(timer);
    pending?.controller.abort();
    pending = null;
  }

  function showResults(rows, term, key) {
    const changed = displayedKey !== key;
    if (changed) {
      paymentStudentSearchIndexes.delete(list);
      list.replaceChildren(...rows.map(row => {
        const option = document.createElement('option');
        const account = Number(row.owner_id) > 0;
        option.value = row.name+' · '+(account?'Rekening ':'NIS ')+row.identity;
        Object.assign(option.dataset,{
          nis:account?'':row.identity, accountCode:account?row.identity:'', ownerId:String(row.owner_id),
          studentId:String(row.id), diknas:row.diknas||'', nama:row.name, kelas:row.class_label,
          isGraduate:row.graduation_year||row.legacy_kind==='alumni'?'1':'0', graduationYear:row.graduation_year||'',
          paymentDetailsLazy:'1', totalSpp:String(row.spp), totalKomite:String(row.komite)
        });
        return option;
      }));
      displayedKey = key;
    }
    input.dataset.studentResults = term.toLowerCase();
    if (document.activeElement === input && (changed || input.getAttribute('aria-expanded') !== 'true')) {
      renderStudentSearchPanel(input);
    }
  }

  function search(delay) {
    const term = input.value.trim();
    const classId = classFilter.value;
    const key = JSON.stringify([classId, term.toLowerCase()]);
    if (pending?.key === key) return;
    cancelSearch();
    if (displayedKey !== key) delete input.dataset.studentResults;
    if (!desktop.matches && term.length < 2 && !classId) {
      delete input.dataset.studentResults;
      closeStudentSearchPanel(input);
      return;
    }
    const cached = cache.get(key);
    if (cached && cached.expires > Date.now()) {
      showResults(cached.rows, term, key);
      return;
    }
    const controller = new AbortController();
    const request = {key, controller};
    pending = request;
    timer = window.setTimeout(async () => {
      const query = new URLSearchParams({q:term,class_id:classId,unit_id:unitId});
      try {
        const response = await fetch(input.dataset.paymentRecipientUrl+'?'+query,{signal:controller.signal});
        if (!response.ok) throw new Error('Pencarian belum dapat dimuat.');
        const rows = await response.json();
        if (controller.signal.aborted || input.value.trim().toLowerCase() !== term.toLowerCase() || classFilter.value !== classId) return;
        cache.delete(key);
        if (cache.size >= 12) cache.delete(cache.keys().next().value);
        cache.set(key,{rows,expires:Date.now()+30000});
        displayedKey = undefined;
        showResults(rows, term, key);
      } catch (error) {
        if (error.name === 'AbortError' || controller.signal.aborted || document.activeElement !== input) return;
        const panel = input._studentSearchPanel;
        if (panel) {
          panel.textContent = 'Pencarian belum dapat dimuat. Coba ketik ulang.';
          panel.hidden = false;
          input.setAttribute('aria-expanded','true');
          fitStudentSearchPanel(input);
        }
      } finally {
        if (pending === request) pending = null;
      }
    },delay);
  }
  input.addEventListener('input',() => search(desktop.matches ? (input.value.trim() ? 90 : 0) : 160));
  function openDesktopResults() {
    if (desktop.matches && input.dataset.studentSelected !== '1' && !selectedStudentOption()) search(0);
  }
  input.addEventListener('focus',openDesktopResults);
  input.addEventListener('click',openDesktopResults);
  input.addEventListener('keydown',event => {
    if (event.key === 'Escape') cancelSearch();
  });
  if (desktop.matches) {
    const prefetch = () => {
      if (desktop.matches && !input.value.trim() && !classFilter.value && !pending && !cache.size) search(0);
    };
    if (window.requestIdleCallback) window.requestIdleCallback(prefetch,{timeout:500});
    else window.setTimeout(prefetch,0);
  }
  classFilter.addEventListener('change',() => {
    delete input.dataset.studentResults;
    input.value = '';
    input.dispatchEvent(new Event('input',{bubbles:true}));
    input.focus();
  });
  input.form?.addEventListener('reset',() => {
    cancelSearch();
    displayedKey = undefined;
    paymentStudentSearchIndexes.delete(list);
    list.replaceChildren();
    delete input.dataset.studentResults;
    window.setTimeout(() => {
      pilihSiswaDatalist(input);
      closeStudentSearchPanel(input);
    });
  });
});
