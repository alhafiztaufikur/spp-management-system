(() => {
  const detail=document.getElementById('sw-history-detail');if(!detail)return;
  const transactions=document.querySelector('.sw-transactions');
  let controller,generation=0,selected=transactions?.querySelector('.sw-transaction.is-active');
  transactions?.addEventListener('click',async event=>{
    const link=event.target.closest('.sw-transaction-select');
    if(!link)return;
    if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
    if(link.closest('.sw-transaction')===selected&&!controller)return event.preventDefault();
    event.preventDefault();const card=link.closest('.sw-transaction'),request=++generation;
    controller?.abort();controller=new AbortController();
    detail.setAttribute('aria-busy','true');
    detail.inert=true;
    try {
      const params=new URL(link.href).searchParams;params.set('jenis',card.dataset.kind);params.set('id',card.dataset.id);
      if(!params.has('view'))params.set('view','active');
      const response=await fetch('detail.php?'+params,{signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
      const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Detail tidak tersedia.');
      if(request!==generation)return;
      selected?.classList.remove('is-active');
      selected?.querySelector('.sw-transaction-select')?.removeAttribute('aria-current');
      selected=card;selected.classList.add('is-active');link.setAttribute('aria-current','true');
      detail.innerHTML=data.html;
      history.replaceState(null,'',link.href);
    }catch(error){if(request!==generation||error.name==='AbortError')return;
      selected?.classList.remove('is-active');selected?.querySelector('.sw-transaction-select')?.removeAttribute('aria-current');selected=null;
      const retry=document.createElement('a');retry.className='btn btn-ghost';retry.href=link.href;retry.textContent='Buka Detail';
      const message=document.createElement('p');message.className='sw-empty';message.append('Detail belum dapat dimuat. ',retry);detail.replaceChildren(message);
    }finally{if(request===generation){controller=null;detail.inert=false;detail.removeAttribute('aria-busy');}}
  });
  const modal=document.getElementById('sw-print-modal');if(!modal)return;
  const later=document.getElementById('sw-print-later'),now=document.getElementById('sw-print-now');const previous=document.activeElement;
  const close=()=>{modal.remove();document.body.classList.remove('sw-modal-open');(previous?.matches?.('a,button,input,select,textarea,[tabindex]')?previous:detail).focus({preventScroll:true});};
  document.body.classList.add('sw-modal-open');now.focus();later.addEventListener('click',close);now.addEventListener('click',close);
  modal.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();close();}if(e.key==='Tab'){e.preventDefault();(document.activeElement===now?later:now).focus();}});
})();
