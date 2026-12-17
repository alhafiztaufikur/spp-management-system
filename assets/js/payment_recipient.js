'use strict';

document.addEventListener('DOMContentLoaded', () => {
  const input = document.querySelector('[data-payment-recipient-url]');
  const list = document.getElementById('siswa-list');
  const classFilter = document.getElementById('payment-class-filter');
  if (!input || !list || !classFilter) return;
  let timer;
  let controller;

  function search() {
    window.clearTimeout(timer);
    controller?.abort();
    delete input.dataset.studentResults;
    const term = input.value.trim();
    const classId = classFilter.value;
    input.dataset.paymentClassSelected = classId ? '1' : '0';
    if (term.length < 2 && !classId) return;
    timer = window.setTimeout(async () => {
      const request = new AbortController();
      controller = request;
      const query = new URLSearchParams({q:term,class_id:classId,unit_id:String(window.sppPaymentHistoryUnit)});
      try {
        const response = await fetch(input.dataset.paymentRecipientUrl+'?'+query,{signal:request.signal});
        if (!response.ok) throw new Error('Pencarian belum dapat dimuat.');
        const rows = await response.json();
        if (request.signal.aborted || input.value.trim() !== term || classFilter.value !== classId) return;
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
        input.dataset.studentResults = term.toLowerCase();
        if (document.activeElement === input) renderStudentSearchPanel(input);
      } catch (error) {
        if (error.name === 'AbortError' || request.signal.aborted || document.activeElement !== input) return;
        const panel = input._studentSearchPanel;
        if (panel) {
          panel.textContent = 'Pencarian belum dapat dimuat. Coba ketik ulang.';
          panel.hidden = false;
          input.setAttribute('aria-expanded','true');
        }
      }
    },160);
  }
  input.addEventListener('input',search);
  classFilter.addEventListener('change',() => {
    input.value = '';
    input.dispatchEvent(new Event('input',{bubbles:true}));
    input.focus();
  });
  input.form?.addEventListener('reset',() => {
    window.clearTimeout(timer);
    controller?.abort();
    paymentStudentSearchIndexes.delete(list);
    list.replaceChildren();
    delete input.dataset.studentResults;
    window.setTimeout(() => {
      pilihSiswaDatalist(input);
      closeStudentSearchPanel(input);
    });
  });
});
