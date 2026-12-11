/* Saved totals are server values. Input changes only mark the form as unsaved. */
document.addEventListener('DOMContentLoaded',function(){
  const yearLabel=document.querySelector('label[for="du-year-select"]');
  const yearTrigger=document.querySelector('.du-year-picker .spp-select-trigger');
  if(yearLabel&&yearTrigger){
    yearTrigger.id='du-year-trigger';
    yearLabel.htmlFor=yearTrigger.id;
  }
  const form=document.getElementById('du-rate-form');if(!form)return;
  const inputs=Array.from(form.querySelectorAll('.rupiah-input'));
  const message=form.querySelector('[data-du-unsaved]');
  function comparableAmount(value){
    value=value.trim();
    if(!/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(value))return value;
    const [whole,fraction='']=value.replace(/\./g,'').split(',');
    return whole.replace(/^0+(?=\d)/,'')+','+fraction.padEnd(2,'0');
  }
  function markUnsaved(){
    if(message)message.hidden=!inputs.some(el=>comparableAmount(el.value)!==comparableAmount(el.dataset.savedValue||''));
  }
  form.addEventListener('input',markUnsaved);
  markUnsaved();
  const submit=form.querySelector('#du-rate-submit');
  const label=form.querySelector('[data-du-submit-label]');
  if(!submit||!label)return;
  const savedLabel=label.textContent;
  const initiallyDisabled=submit.disabled;
  form.addEventListener('submit',function(event){
    if(event.defaultPrevented)return;
    if(form.getAttribute('aria-busy')==='true'){event.preventDefault();return;}
    form.setAttribute('aria-busy','true');
    submit.disabled=true;
    label.textContent='Menyimpan tarif dan melengkapi tagihan…';
  });
  window.addEventListener('pageshow',function(){
    markUnsaved();
    form.removeAttribute('aria-busy');
    submit.disabled=initiallyDisabled;
    label.textContent=savedLabel;
  });
});
