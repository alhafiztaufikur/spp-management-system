(() => {
  'use strict';
  const form=document.querySelector('[data-savings-entry]');
  const dialog=document.getElementById('savings-entry-dialog');
  const amount=form?.elements.nominal;
  const balanceBox=form?.closest('.sw-entry-panel')?.querySelector('.sw-balance-box');
  const amountHelp=document.getElementById('savings-entry-amount-help');
  if(!dialog)return;
  const withdrawal=form?.dataset.kind==='keluar';
  const date=form?.elements.tanggal;
  const limitNotice=balanceBox?.querySelector('[data-withdrawal-limit]');
  let currentQuote=null, activeQuote=null, checkingSubmit=false, resumeSubmit=false;
  let source=amount;
  const group=digits=>digits.replace(/\B(?=(\d{3})+(?!\d))/g,'.');
  const grouped=/^[1-9][0-9]{0,2}(?:\.[0-9]{3})+(?:,[0-9]{1,2})?$/;
  const plain=/^[0-9]+(?:[.,][0-9]{1,2})?$/;
  const validRaw=raw=>grouped.test(raw)||plain.test(raw);
  function formatted(raw){
    const parts=String(raw).split(',');
    const integer=parts[0].replace(/\./g,'').replace(/^0+(?=\d)/,'');
    return group(integer)+(parts.length>1?','+parts[1]:'');
  }
  const normalize=raw=>formatted(/^\d+\.\d{1,2}$/.test(raw)?raw.replace('.',','):raw);
  function cents(raw){
    if(!validRaw(raw))return null;
    const value=normalize(raw).replace(/\./g,'');
    const [whole,fraction='']=value.split(',');
    return BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'));
  }
  const money=raw=>'Rp '+normalize(raw).replace(/,00$/,'');
  const balanceCents=()=>cents(form.dataset.balance);
  const availableCents=()=>currentQuote?.day===date?.value ? cents(currentQuote.limit) : balanceCents();
  function paintNotice(){
    if(!limitNotice)return;
    const available=availableCents();
    const limited=currentQuote?.day===date.value&&available!==null&&available!==balanceCents();
    const message=limited?'Maksimum pada tanggal penarikan '+money(currentQuote.limit):'';
    if(limitNotice.textContent!==message)limitNotice.textContent=message;
    limitNotice.hidden=!limited;
  }
  function paintBalance(){
    if(!amount)return;
    let typed=amount.value;
    if(amount.dataset.pendingDot&&!typed.includes(',')){
      const last=typed.lastIndexOf('.'),fraction=typed.slice(last+1);
      if(last>=0&&fraction.length<=2)typed=typed.slice(0,last).replace(/\./g,'')+(fraction?','+fraction:'');
    }
    const value=cents(typed);
    const balance=availableCents();
    const exceeds=withdrawal&&value!==null&&balance!==null&&value>balance;
    const malformed=typed!==''&&value===null&&!amount.dataset.pendingDot&&!/^\d[\d.]*,$/.test(typed);
    amount.classList.toggle('savings-invalid',exceeds||malformed);
    balanceBox?.classList.toggle('is-overdrawn',exceeds);
    if(amountHelp){
      amountHelp.classList.toggle('is-error',exceeds||malformed);
      const message=exceeds?'Nominal penarikan melebihi saldo tersedia.':malformed?'Periksa format nominal. Contoh 100.000,25.':'Contoh: 100.000';
      if(amountHelp.textContent!==message)amountHelp.textContent=message;
    }
    amount.setAttribute('aria-invalid',String(exceeds||malformed));
  }
  function finishTypedAmount(){
    if(!amount?.dataset.pendingDot)return;
    delete amount.dataset.pendingDot;
    if(!/^[\d.]+$/.test(amount.value))return;
    const last=amount.value.lastIndexOf('.'),fraction=amount.value.slice(last+1);
    if(last>=0&&fraction.length<=2)amount.value=formatted(amount.value.slice(0,last).replace(/\./g,'')+(fraction?','+fraction:''));
  }
  function warn(title,message,withAmounts=false){
    document.getElementById('savings-entry-dialog-title').textContent=title;
    document.getElementById('savings-entry-dialog-message').textContent=message;
    document.getElementById('savings-entry-dialog-summary').hidden=!withAmounts;
    if(withAmounts){
      const available=currentQuote?.day===date?.value?currentQuote.limit:form.dataset.balance;
      document.getElementById('savings-entry-dialog-balance').textContent=money(available);
      document.getElementById('savings-entry-dialog-amount').textContent='Rp '+amount.value;
    }
    if(!dialog.open)dialog.showModal();
    document.getElementById('savings-entry-dialog-close').focus();
  }
  document.getElementById('savings-entry-dialog-close').addEventListener('click',()=>dialog.close());
  dialog.addEventListener('close',()=>source?.focus());
  function refreshBalance(force=false){
    const day=withdrawal?date.value:'';
    if(withdrawal&&!day){
      activeQuote?.controller.abort();
      return Promise.resolve(null);
    }
    if(!force&&activeQuote?.day===day)return activeQuote.promise;
    activeQuote?.controller.abort();
    const controller=new AbortController();
    const query=new URLSearchParams({unit_id:form.elements._operational_unit.value});
    for(const key of ['student_id','owner_id'])if(form.elements[key]?.value)query.set(key,form.elements[key].value);
    if(day){
      query.set('tanggal',day);
      if(form.elements.owner_id)query.set('request_time',form.elements.request_time.value);
    }
    const request={day,controller};
    activeQuote=request;
    request.promise=(async()=>{
      try{
        const response=await fetch('get_saldo.php?'+query,{cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}});
        if(!response.ok)return null;
        const data=await response.json();
        if(activeQuote!==request||controller.signal.aborted||day&&day!==date.value)return null;
        const exact=typeof data.balance_exact==='string'?data.balance_exact:'';
        const total=cents(exact);
        if(total===null)return null;
        form.dataset.balance=exact;
        const display=balanceBox?.querySelector('strong');
        if(display)display.textContent=money(exact);
        if(day)currentQuote=typeof data.withdrawal_limit==='string'&&cents(data.withdrawal_limit)!==null
          ? {day,limit:data.withdrawal_limit}:null;
        paintNotice();paintBalance();
        return day?currentQuote:null;
      }catch(_){return null;}
      finally{if(activeQuote===request)activeQuote=null;}
    })();
    return request.promise;
  }
  if(amount){
    amountHelp?.setAttribute('aria-live','polite');
    amount.value=amount.value.trim();
    if(validRaw(amount.value))amount.value=normalize(amount.value);
    amount.addEventListener('input',event=>{
      const trimmed=amount.value.trim();if(trimmed!==amount.value)amount.value=trimmed;
      if(event.inputType==='insertText'&&event.data==='.'&&!amount.dataset.pendingDot&&amount.value.endsWith('.')){
        const integer=amount.value.slice(0,-1);
        if(/^\d+$/.test(integer)||grouped.test(integer)&&!integer.includes(',')){
          amount.dataset.pendingDot='1';
          return;
        }
      }
      if(amount.dataset.pendingDot){
        const last=amount.value.lastIndexOf('.'),fraction=amount.value.slice(last+1);
        const integer=amount.value.slice(0,last);
        if((/^\d+$/.test(integer)||grouped.test(integer)&&!integer.includes(','))&&/^\d{0,2}$/.test(fraction))return;
        delete amount.dataset.pendingDot;
        if(!validRaw(amount.value))return;
      }
      const editingDigit=event.inputType?.startsWith('delete')||event.inputType==='insertText'&&/^\d$/.test(event.data||'');
      if(!validRaw(amount.value)&&!(editingDigit&&/^\d+(?:\.\d+)*(?:,\d{0,2})?$/.test(amount.value)))return;
      const pos=amount.selectionStart??amount.value.length;
      const tail=amount.value.length-pos;
      amount.value=editingDigit ? formatted(amount.value) : normalize(amount.value);
      const next=Math.max(0,amount.value.length-tail);amount.setSelectionRange(next,next);
    });
    amount.addEventListener('paste',event=>{
      delete amount.dataset.pendingDot;
      const text=event.clipboardData?.getData('text')?.trim();
      if(!text)return;
      event.preventDefault();
      amount.setRangeText(text,amount.selectionStart,amount.selectionEnd,'end');
      amount.dispatchEvent(new Event('input',{bubbles:true}));
    });
    amount.addEventListener('blur',finishTypedAmount);
    // Run after the formatter so grouped amounts and decimal fractions compare exactly.
    amount.addEventListener('input',paintBalance);
    amount.addEventListener('blur',paintBalance);
    amount.addEventListener('paste',()=>queueMicrotask(paintBalance));
    paintBalance();
    form.addEventListener('submit',async event=>{
      if(resumeSubmit)return;
      if(checkingSubmit){event.preventDefault();event.stopImmediatePropagation();return;}
      if(form.dataset.saving)return;
      finishTypedAmount();
      const value=cents(amount.value);
      if(value===null||value<=0n||value>999999999999999n){
        event.preventDefault();event.stopImmediatePropagation();amount.setAttribute('aria-invalid','true');source=amount;
        warn('Periksa nominal','Isi nominal positif dengan maksimal dua desimal.');
        return;
      }
      const balance=availableCents();
      if(!withdrawal||balance===null||value<=balance)return;
      // A stale figure must not block a withdrawal after a deposit in another tab.
      event.preventDefault();event.stopImmediatePropagation();
      const submitter=event.submitter, day=date.value, entered=amount.value;
      checkingSubmit=true;
      const quote=await refreshBalance(true);
      checkingSubmit=false;
      if(day!==date.value||entered!==amount.value||!form.isConnected)return;
      if(quote&&cents(quote.limit)<value){
        source=amount;
        warn('Saldo tidak mencukupi','Nominal penarikan melebihi saldo tersedia pada tanggal yang dipilih.',true);
        return;
      }
      // The server can still validate the journal if a fresh preview is unavailable.
      resumeSubmit=true;
      try{form.requestSubmit(submitter??undefined);}finally{resumeSubmit=false;}
    },true);
    if(withdrawal){
      let quoteRequested=false;
      function startQuote(){
        if(quoteRequested)return;
        quoteRequested=true;
        refreshBalance();
      }
      date.addEventListener('focus',startQuote);
      amount.addEventListener('focus',startQuote);
      date.addEventListener('change',()=>{quoteRequested=true;paintNotice();paintBalance();refreshBalance();});
      document.addEventListener('visibilitychange',()=>{if(!document.hidden&&quoteRequested)refreshBalance();});
    }
    window.addEventListener('pageshow',event=>{
      if(event.persisted)refreshBalance();
    });
  }
  // Server results use the shared operation popup; the dialog above remains
  // responsible for pre-submit validation only.
})();
