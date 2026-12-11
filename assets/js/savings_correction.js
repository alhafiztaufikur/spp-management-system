/* Delegation keeps correction controls alive when the detail panel is replaced. */
(() => {
  'use strict';
  const detail=document.getElementById('sw-history-detail');if(!detail)return;
  const money=value=>'Rp '+Number(value||0).toLocaleString('id-ID');
  const wholeAmount=/^(?:[0-9]+|[1-9][0-9]{0,2}(?:\.[0-9]{3})+)$/;
  const decimalDot=value=>/^\d+\.\d{1,2}$/.test(value);
  const rupiahFormat=value=>/^(?:[0-9]+|[1-9][0-9]{0,2}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(value)||decimalDot(value);
  const digitsOf=value=>decimalDot(value)?value:value.replace(/\./g,'').replace(',','.');
  function pendingDecimal(input){
    const value=input.value,last=value.lastIndexOf('.');
    if(!input.dataset.decimalDot||last<0||!wholeAmount.test(value.slice(0,last)))return null;
    const fraction=value.slice(last+1);
    return /^\d{0,2}$/.test(fraction)?value.slice(0,last)+','+fraction:null;
  }
  function finishDecimal(input){
    const value=pendingDecimal(input);
    delete input.dataset.decimalDot;
    if(value&&!value.endsWith(','))input.value=value;
  }
  function validateAmount(input){
    const raw=pendingDecimal(input)??input.value;
    const canonical=digitsOf(raw);
    const unchanged=Number(canonical)===Number(input.form.dataset.originalAmount);
    const valid=rupiahFormat(raw)&&canonical.split('.')[0].length<=13
      && (canonical.split('.')[0].length<=12||unchanged) && Number(canonical)>0;
    input.setCustomValidity(valid?'':'Isi nominal perubahan maksimal 12 digit dan dua desimal. Nominal asal dapat dipertahankan.');
    return valid;
  }
  detail.addEventListener('input',event=>{
    const input=event.target.closest('[data-savings-amount]');if(!input)return;
    const value=input.value,position=input.selectionStart??value.length;
    if(event.data==='.'&&value.endsWith('.')&&wholeAmount.test(value.slice(0,-1)))input.dataset.decimalDot='1';
    if(value.includes(',')||pendingDecimal(input)!==null
      ||decimalDot(value)&&(event.data===value||['insertFromPaste','insertFromDrop'].includes(event.inputType))){
      validateAmount(input);return;
    }
    delete input.dataset.decimalDot;
    const count=value.slice(0,position).replace(/\D/g,'').length;
    // Do not silently reinterpret decimal, signed, or pasted malformed amounts.
    const editingDigit=event.inputType?.startsWith('delete')||/^[0-9]$/.test(event.data||'')||!(event instanceof InputEvent);
    if(!/^(?:[0-9]+(?:\.[0-9]+)*)?$/.test(value)||value&&!editingDigit&&!rupiahFormat(value)){
      validateAmount(input);return;
    }
    const digits=value.replace(/\./g,'');
    if(digits.length>13){validateAmount(input);return;}
    const formatted=digits.replace(/\B(?=(\d{3})+(?!\d))/g,'.');
    input.value=formatted;
    let caret=0,seen=0;
    while(caret<formatted.length&&seen<count){if(/\d/.test(formatted[caret]))seen++;caret++;}
    input.setSelectionRange(caret,caret);validateAmount(input);
  });
  detail.addEventListener('paste',event=>{
    const input=event.target.closest('[data-savings-amount]');if(!input)return;
    const text=event.clipboardData?.getData('text');if(text===undefined)return;
    if(!rupiahFormat(text.trim())){
      event.preventDefault();input.setCustomValidity('Format tempelan tidak valid. Gunakan angka atau format seperti 90.000.');input.reportValidity();
    }
  });
  detail.addEventListener('focusout',event=>{
    const input=event.target.closest('[data-savings-amount]');if(!input)return;
    finishDecimal(input);validateAmount(input);
  });
  let active=null,opener=null,activityController=null,activityGeneration=0;
  const activity=document.createElement('dialog');activity.className='sw-confirm-dialog sw-activity-dialog';
  activity.setAttribute('aria-label','Riwayat Aktivitas Tabungan');
  activity.innerHTML='<header class="sw-confirm-heading"><h3>Riwayat Aktivitas</h3><button type="button" class="btn btn-ghost" data-activity-close>Tutup</button></header><div class="sw-confirm-body" data-activity-body aria-live="polite"></div>';
  document.body.append(activity);
  document.addEventListener('keydown',event=>{
    if(event.key!=='Tab')return;
    const dialog=event.target.closest('.sw-editor-dialog[open],.sw-activity-dialog[open]');if(!dialog)return;
    const buttons=[...dialog.querySelectorAll('button,input,textarea,select,a[href],[tabindex]')].filter(el=>!el.disabled&&el.tabIndex>=0&&el.getClientRects().length);
    const first=buttons[0],last=buttons[buttons.length-1];
    if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus();}
    else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus();}
  });
  const restore=()=>{if(opener?.isConnected)opener.focus({preventScroll:true});};
  window.addEventListener('pageshow',event=>{
    if(!event.persisted||active?.getAttribute('aria-busy')!=='true')return;
    active.removeAttribute('aria-busy');
    const form=active.querySelector('[data-savings-confirm]');
    if(form)delete form.dataset.savingsSending;
    active.close();
  });
  activity.addEventListener('close',()=>{activityController?.abort();activityGeneration++;restore();});
  activity.querySelector('[data-activity-close]').addEventListener('click',()=>activity.close());
  new MutationObserver(()=>{
    if(active?.open&&!active.isConnected){active.close();active=null;}
    if(activity.open&&!opener?.isConnected)activity.close();
  }).observe(detail,{childList:true,subtree:true});
  detail.addEventListener('click',async event=>{
    const open=event.target.closest('[data-savings-open]');
    if(open){
      opener=open;const dialog=detail.querySelector('[data-savings-editor="'+open.dataset.savingsOpen+'"]');if(!dialog)return;
      active=dialog;dialog.querySelector('.sw-editor-stage').hidden=false;dialog.querySelector('.sw-review-stage').hidden=true;
      dialog.onclose=restore;dialog.showModal();dialog.querySelector('input:not([type="hidden"]),textarea,button')?.focus();return;
    }
    if(event.target.closest('[data-savings-close]')){active?.close();return;}
    const button=event.target.closest('[data-savings-activity]');if(!button)return;
    opener=button;activityController?.abort();activityController=new AbortController();const generation=++activityGeneration;
    const body=activity.querySelector('[data-activity-body]');body.textContent='Memuat riwayat aktivitas...';activity.showModal();
    const params=new URLSearchParams({jenis:button.dataset.kind,id:button.dataset.id});
    try{
      const response=await fetch('aktivitas.php?'+params,{signal:activityController.signal,headers:{Accept:'application/json'},cache:'no-store'});
      const payload=await response.json();if(!response.ok||!payload.ok)throw Error('Riwayat aktivitas belum dapat dimuat. Silakan coba lagi.');
      if(generation===activityGeneration&&button.isConnected){body.innerHTML=payload.html;}
    }catch(error){if(error.name!=='AbortError'&&generation===activityGeneration)body.textContent='Riwayat aktivitas belum dapat dimuat. Tutup dialog lalu coba lagi.';}
  });
  detail.addEventListener('submit',event=>{
    const form=event.target.closest('[data-savings-confirm]');if(!form)return;
    if(form.dataset.savingsSending){event.preventDefault();return;}
    const amount=form.querySelector('[data-savings-amount]');
    if(amount)finishDecimal(amount);
    if(amount&&!validateAmount(amount)){event.preventDefault();amount.reportValidity();return;}
    if(form.dataset.savingsConfirmed==='1'){
      delete form.dataset.savingsConfirmed;form.dataset.savingsSending='1';
      const dialog=form.closest('dialog');
      dialog?.setAttribute('aria-busy','true');
      const accept=dialog?.querySelector('[data-sw-accept]');
      if(accept)accept.textContent=form.elements.action.value==='direct_hapus'?'Menghapus…':'Menyimpan…';
      dialog?.querySelectorAll('.sw-review-stage button').forEach(button=>button.disabled=true);
      return;
    }
    event.preventDefault();if(!form.reportValidity())return;
    const dialog=form.closest('dialog');if(!dialog?.open)return;
    const review=dialog.querySelector('.sw-review-stage');review.innerHTML='<header class="sw-confirm-heading"><span data-sw-icon aria-hidden="true"></span><div><small>TRANSAKSI TABUNGAN</small><h3 id="sw-confirm-title"></h3></div></header><div class="sw-confirm-body"><div class="sw-confirm-identity"><strong data-sw-student></strong><small data-sw-reference></small></div><p id="sw-confirm-copy"></p><dl class="sw-confirm-summary" data-sw-summary></dl><div class="sw-confirm-reason"><small>Alasan</small><p data-sw-reason></p></div><footer class="sw-confirm-actions"><button class="btn btn-ghost" type="button" data-sw-back>Kembali</button><button class="btn btn-ghost" type="button" data-sw-cancel>Batal</button><button class="btn btn-primary" type="button" data-sw-accept>Simpan Koreksi</button></footer></div>';
    const accept=review.querySelector('[data-sw-accept]');
    const deletion=form.elements.action.value==='direct_hapus';
    dialog.dataset.danger=String(deletion);
    review.querySelector('#sw-confirm-title').textContent=deletion?'Hapus transaksi ini?':'Simpan koreksi transaksi?';
    review.querySelector('[data-sw-student]').textContent=form.dataset.student;
    review.querySelector('[data-sw-reference]').textContent=form.dataset.reference;
    review.querySelector('#sw-confirm-copy').textContent=deletion?'Saldo diperiksa ulang sebelum transaksi dihapus. Penghapusan tercatat di riwayat aktivitas.':'Perubahan akan disimpan dan saldo diperiksa ulang. Pembuat awal dan riwayat aktivitas tetap tercatat.';
    const reason=form.elements.reason.value.trim();
    const reasonText=review.querySelector('[data-sw-reason]');
    reasonText.textContent=reason;
    reasonText.parentElement.hidden=reason==='';
    const summary=review.querySelector('[data-sw-summary]');summary.replaceChildren();
    const line=(label,before,after)=>{
      const row=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');
      dt.textContent=label;dd.textContent=after===undefined?before:before+' → '+after;row.append(dt,dd);summary.append(row);
    };
    if(deletion)line('Nominal transaksi',money(form.dataset.originalAmount));
    else{
      line('Nominal',money(form.dataset.originalAmount),money(digitsOf(amount.value)));
      let date=form.elements.tanggal.value.replace('T',' ');if(date.length===16)date+=':00';
      const dateLabel=value=>window.sppDateLabel?window.sppDateLabel(value,true):value+' WIB';
      line('Tanggal / waktu WIB',dateLabel(form.dataset.originalDate),dateLabel(date));
    }
    review.querySelector('[data-sw-icon]').innerHTML='<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8"><path d="'+(deletion?'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7':'m16 3 5 5-12 12H4v-5L16 3ZM14 5l5 5')+'"/></svg>';
    accept.className='btn '+(deletion?'btn-danger':'btn-primary');
    accept.textContent=deletion?'Hapus Transaksi':'Simpan Koreksi';

    dialog.querySelector('.sw-editor-stage').hidden=true;review.hidden=false;
    review.querySelector('[data-sw-cancel]').addEventListener('click',()=>dialog.close());
    review.querySelector('[data-sw-back]').addEventListener('click',()=>{review.hidden=true;dialog.querySelector('.sw-editor-stage').hidden=false;form.querySelector('textarea')?.focus();});
    accept.addEventListener('click',()=>{
      if(!form.isConnected||form.dataset.savingsSending)return;
      form.dataset.savingsConfirmed='1';form.requestSubmit(form.querySelector('[type="submit"]'));
    });
    review.querySelector('[data-sw-back]').focus();
  });
})();
