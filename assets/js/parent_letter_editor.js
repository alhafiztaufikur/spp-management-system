(() => {
  'use strict';

  const data = JSON.parse(document.getElementById('parent-draft-data').textContent);
  const recipients = new Map(data.recipients.map(recipient => [recipient.key, recipient]));
  const buttons = [...document.querySelectorAll('.parent-recipient')];
  const recipientButtons = new Map(buttons.map(button => [button.dataset.key,button]));
  const searchText = new Map(data.recipients.map(({key,name,unit,nis,class:classLabel}) => [key,[name,unit,nis,classLabel].join(' ').toLocaleLowerCase('id')]));
  const sections = [...document.querySelectorAll('.parent-body-section')].map(element => ({
    name: element.dataset.section,
    editor: element.querySelector('.parent-message'),
    toolbar: [...element.querySelectorAll('[data-format]')],
    counter: element.querySelector('[data-section-count]'),
    range: null,
  }));
  const status = document.getElementById('parent-save-status');
  const preview = document.getElementById('parent-preview');
  const copy = document.getElementById('parent-copy');
  const dialog = document.getElementById('parent-copy-dialog');
  const debtTable = document.querySelector('#parent-debt-table table');
  const moneyColumn = debtTable.querySelector('thead .money').cellIndex;
  const previewUrl = 'surat_orang_tua_susun.php?draft=' + encodeURIComponent(data.token) + '&preview=1';
  const body = new Map(Object.entries(data.body));
  const changes = new Map();
  const maxLength = 2000;
  const sizeError = 'Setiap bagian surat maksimal 2.000 karakter.';
  let current, timer, searchFrame, busy = false, queue = Promise.resolve();

  function clean(source) {
    const template = document.createElement('template');
    template.innerHTML = source;
    const root = template.content;
    root.querySelectorAll('script,style,iframe,object,embed,svg,math,form,input,button,textarea,select,template,head').forEach(node => node.remove());
    const tags = new Set(['P','BR','STRONG','EM','U','UL','OL','LI']);
    const aliases = {B:'strong', I:'em', DIV:'p'};
    [...root.querySelectorAll('*')].reverse().forEach(node => {
      const alias = aliases[node.tagName];
      if (alias) {
        const replacement = document.createElement(alias);
        replacement.append(...node.childNodes);
        node.replaceWith(replacement);
        node = replacement;
      }
      if (tags.has(node.tagName)) [...node.attributes].forEach(attr => node.removeAttribute(attr.name));
      else node.replaceWith(...node.childNodes);
    });
    return template.innerHTML;
  }

  function lengthOf(html) {
    const template = document.createElement('template');
    template.innerHTML = html.replace(/<br\s*\/?\s*>|<\/(?:p|li)>/gi, '$&\n');
    return Array.from(template.content.textContent.trim()).length;
  }

  function hasCustomText(key) {
    return Boolean(body.has(key) || data.legacyClosing[key]);
  }

  function sectionHtml(key, name) {
    const value = body.get(key)?.[name];
    if (value !== undefined) {
      if (typeof value !== 'string') return value.html;
      if (value === '') return '';
      const escape = document.createElement('span');
      return value.split(/\n\s*\n/u).map(paragraph => {
        escape.textContent = paragraph;
        return '<p>' + escape.innerHTML.replace(/\n/g, '<br>') + '</p>';
      }).join('');
    }
    return (name === 'closing' ? data.legacyClosing[key] || '' : '') + data.defaults[name];
  }

  function updateCounter(section) {
    const length = lengthOf(clean(section.editor.innerHTML));
    const customized = Object.hasOwn(body.get(current) || {}, section.name);
    section.editor.dataset.empty = String(length === 0);
    section.editor.setAttribute('aria-invalid', String(customized && length > maxLength));
    section.counter.textContent = length.toLocaleString('id-ID') + ' / 2.000 karakter';
  }

  function markRecipient(key) {
    const button = recipientButtons.get(key);
    button.querySelector('[data-message-status]').textContent = hasCustomText(key) ? 'Teks disesuaikan' : 'Teks bawaan';
  }

  function updateActions() {
    if (copy) copy.disabled = busy || !hasCustomText(current) || sections.some(section => section.editor.getAttribute('aria-invalid') === 'true');
  }

  function showRecipient(button) {
    const switching = current !== undefined;
    recipientButtons.get(current)?.setAttribute('aria-pressed','false');
    current = button.dataset.key;
    button.setAttribute('aria-pressed','true');
    sections.forEach(section => {
      section.editor.innerHTML = sectionHtml(current, section.name);
      section.range = null;
      section.toolbar.filter(control => control.hasAttribute('aria-pressed')).forEach(control => control.setAttribute('aria-pressed','false'));
      updateCounter(section);
    });
    if (switching) {
      const {rows, total} = recipients.get(current).debt;
      const tableRows = document.createDocumentFragment();
      rows.forEach((values, index) => {
        const row = document.createElement('tr');
        [index + 1,...values].forEach((value, column) => {
          const cell = row.insertCell();
          cell.textContent = value;
          if (column === moneyColumn) cell.className = 'money';
        });
        tableRows.append(row);
      });
      debtTable.tBodies[0].replaceChildren(tableRows);
      debtTable.querySelector('tfoot .money').textContent = total;
    }
    updateActions();
  }

  function report(error) {
    status.textContent = error.message + ' Klik Pratinjau Surat untuk mencoba kembali.';
  }

  async function request(payload) {
    const response = await fetch('surat_orang_tua_draf.php', {
      method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':data.csrf},
      body:JSON.stringify({draft:data.token,...payload}),
    });
    let result;
    try { result = await response.json(); }
    catch { throw Error('Penyimpanan draf belum tersedia.'); }
    if (!response.ok || !result.ok) throw Error(result.message || 'Draf belum tersimpan.');
    return result;
  }

  function save() {
    clearTimeout(timer);
    const work = queue.catch(() => {}).then(async () => {
      if (changes.size) {
        const patch = [...changes];
        if (patch.some(([,values]) => Object.values(values).some(value => lengthOf(value?.html || '') > maxLength))) throw Error(sizeError);
        status.textContent = 'Menyimpan draf…';
        const result = await request({action:'save_body', body:Object.fromEntries(patch)});
        for (const [key, values] of patch) {
          if (changes.get(key) === values) {
            body.set(key, {...body.get(key), ...result.body[key]});
            changes.delete(key);
          }
        }
      }
      status.textContent = changes.size ? 'Ada perubahan yang belum tersimpan.' : 'Draf tersimpan sementara.';
    });
    queue = work;
    return work;
  }

  function changed(section) {
    const html = clean(section.editor.innerHTML);
    const value = lengthOf(html) ? {format:'rich_text',html} : '';
    const previous = body.get(current)?.[section.name];
    if (value === previous || (value !== '' && value.html === previous?.html)) return;
    body.set(current, {...body.get(current), [section.name]:value});
    changes.set(current, {...changes.get(current), [section.name]:value});
    markRecipient(current);
    updateCounter(section);
    updateActions();
    status.textContent = 'Ada perubahan yang belum tersimpan.';
    clearTimeout(timer);
    timer = setTimeout(() => save().catch(report), 600);
  }

  function lock(locked) {
    busy = locked;
    sections.forEach(({editor,toolbar}) => {
      editor.contentEditable = String(!locked);
      toolbar.forEach(control => control.disabled = locked);
    });
    buttons.forEach(button => button.disabled = locked);
    preview.disabled = locked;
    updateActions();
  }

  sections.forEach(section => {
    const {editor,toolbar} = section;
    editor.addEventListener('input', () => changed(section));
    for (const type of ['paste','drop']) {
      editor.addEventListener(type, event => {
        event.preventDefault();
        document.execCommand('insertText', false, (event.clipboardData || event.dataTransfer).getData('text/plain'));
        changed(section);
      });
    }
    document.addEventListener('selectionchange', () => {
      const selection = getSelection();
      if (!selection.rangeCount || !editor.contains(selection.anchorNode) || !editor.contains(selection.focusNode)) return;
      section.range = selection.getRangeAt(0).cloneRange();
      toolbar.filter(control => control.hasAttribute('aria-pressed')).forEach(control => {
        control.setAttribute('aria-pressed', String(document.queryCommandState(control.dataset.format)));
      });
    });
    toolbar.forEach(control => {
      control.addEventListener('mousedown', event => event.preventDefault());
      control.addEventListener('click', () => {
        editor.focus();
        if (section.range && editor.contains(section.range.commonAncestorContainer)) {
          const selection = getSelection();
          selection.removeAllRanges();
          selection.addRange(section.range);
        }
        document.execCommand(control.dataset.format, false, control.dataset.value || null);
        changed(section);
      });
    });
  });

  buttons.forEach(button => button.addEventListener('click', async () => {
    if (busy || current === button.dataset.key) return;
    lock(true);
    try { await save(); showRecipient(button); }
    catch (error) { report(error); }
    finally { lock(false); }
  }));
  document.getElementById('recipient-search').addEventListener('input', event => {
    const query = event.target.value.toLocaleLowerCase('id');
    cancelAnimationFrame(searchFrame);
    searchFrame = requestAnimationFrame(() => {
      let visible = 0;
      buttons.forEach(button => {
        const matches = searchText.get(button.dataset.key).includes(query);
        if (button.hidden === matches) button.hidden = !matches;
        if (matches) visible++;
      });
      document.getElementById('parent-recipient-count').textContent = 'Menampilkan ' + visible + ' dari ' + buttons.length + ' penerima';
    });
  });
  preview.addEventListener('click', async () => {
    if (busy) return;
    lock(true);
    try { await save(); location.href = previewUrl; }
    catch (error) { report(error); lock(false); }
  });

  if (dialog && copy) {
    const targets = new Set();
    const list = document.getElementById('copy-recipient-list');
    const all = document.getElementById('copy-select-all');
    const apply = document.getElementById('copy-apply');
    const search = document.getElementById('copy-recipient-search');
    const result = document.getElementById('copy-result');
    const otherKeys = () => [...recipients.keys()].filter(key => key !== current);
    let applying = false;

    function updateTargets() {
      const count = otherKeys().length;
      all.checked = targets.size === count;
      all.indeterminate = targets.size > 0 && !all.checked;
      document.getElementById('copy-selected-count').textContent = targets.size + ' penerima dipilih';
      document.getElementById('copy-total').textContent = '(' + count + ')';
      apply.disabled = applying || targets.size === 0;
      list.querySelectorAll('input').forEach(check => check.checked = targets.has(check.value));
    }

    function closeCopy() {
      if (applying) return;
      dialog.close();
      copy.focus();
    }

    copy.addEventListener('click', () => {
      targets.clear();
      result.textContent = '';
      search.value = '';
      document.getElementById('copy-source-name').textContent = recipients.get(current).name;
      list.replaceChildren();
      otherKeys().forEach(key => {
        const recipient = recipients.get(key);
        const row = document.createElement('label');
        row.className = 'parent-copy-target';
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.value = key;
        const text = document.createElement('span');
        const name = document.createElement('strong');
        const identity = document.createElement('small');
        name.textContent = recipient.name;
        identity.textContent = [recipient.unit,recipient.nis,recipient.class,hasCustomText(key) ? 'Teks disesuaikan' : 'Teks bawaan'].join(' · ');
        text.append(name, identity);
        row.append(check, text);
        list.append(row);
        check.addEventListener('change', () => {
          if (check.checked) targets.add(key);
          else targets.delete(key);
          updateTargets();
        });
      });
      updateTargets();
      dialog.showModal();
      search.focus();
    });
    all.addEventListener('change', () => {
      targets.clear();
      if (all.checked) otherKeys().forEach(key => targets.add(key));
      updateTargets();
    });
    search.addEventListener('input', () => {
      const query = search.value.toLocaleLowerCase('id');
      list.querySelectorAll('label').forEach(row => row.hidden = !row.textContent.toLocaleLowerCase('id').includes(query));
    });
    dialog.querySelectorAll('[data-copy-close]').forEach(button => button.addEventListener('click', closeCopy));
    dialog.addEventListener('cancel', event => { event.preventDefault(); closeCopy(); });
    dialog.addEventListener('click', event => {
      if (event.target !== dialog) return;
      const rect = dialog.getBoundingClientRect();
      if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) closeCopy();
    });
    apply.addEventListener('click', async () => {
      if (busy || apply.disabled) return;
      applying = true;
      lock(true);
      updateTargets();
      dialog.querySelectorAll('input,[data-copy-close]').forEach(control => control.disabled = true);
      try {
        await save();
        await request({action:'apply_body', source_key:current, targets:[...targets]});
        location.href = previewUrl;
      } catch (error) {
        result.textContent = error.message + ' Coba Terapkan & Pratinjau kembali.';
        applying = false;
        lock(false);
        dialog.querySelectorAll('input,[data-copy-close]').forEach(control => control.disabled = false);
        updateTargets();
      }
    });
  }

  window.addEventListener('beforeunload', event => {
    if (changes.size) { event.preventDefault(); event.returnValue = ''; }
  });
  if (buttons.length) showRecipient(buttons[0]);
})();
