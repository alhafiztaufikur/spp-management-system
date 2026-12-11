(() => {
  const workspace = document.querySelector('[data-letter-workspace]');
  if (!workspace) return;
  const results = workspace.querySelector('[data-letter-results]');
  const placeholder = workspace.querySelector('[data-letter-placeholder]');
  const deferred = workspace.hasAttribute('data-letter-deferred');
  const shellStatus = placeholder.querySelector('[data-letter-status]');
  const getStatus = () => results.querySelector('[data-letter-inline-status]') || shellStatus;
  const initialMessage = getStatus().textContent;
  const loadingMessage = shellStatus.textContent;
  const desktop = window.matchMedia('(min-width: 1024px)');
  let loaded = !deferred && !results.hidden;
  let pending = false;
  let navigating = false;

  function toggleInline(waiting) {
    for (const item of results.querySelectorAll('[data-letter-data]')) item.hidden = waiting;
    for (const item of results.querySelectorAll('[data-letter-pending]')) item.hidden = !waiting;
  }

  function showLoading() {
    const status = getStatus();
    if (status !== shellStatus) {
      toggleInline(true);
    } else {
      results.hidden = true;
      results.setAttribute('aria-busy', 'true');
      placeholder.hidden = false;
    }
    status.textContent = loadingMessage;
    const skeleton = status.parentElement.querySelector('.report-skeleton');
    const retry = status.parentElement.querySelector('[data-letter-retry]');
    skeleton.hidden = false;
    retry.hidden = true;
    return {status, skeleton, retry};
  }

  function showResults() {
    results.hidden = false;
    results.removeAttribute('aria-busy');
    placeholder.hidden = true;
    toggleInline(false);
  }

  async function load() {
    if (pending) return;
    pending = true;
    const {status, skeleton, retry} = showLoading();
    try {
      const response = await fetch(location.href, {
        headers: {'X-Letter-Fragment': '1', 'X-Letter-Unit': workspace.dataset.unit},
        cache: 'no-store',
      });
      if (navigating) return;
      if (response.status === 409 || response.redirected) {
        status.textContent = 'Unit atau sesi berubah. Muat ulang halaman untuk melanjutkan.';
        retry.textContent = 'Muat Ulang';
        retry.dataset.reload = 'true';
        skeleton.hidden = true;
        retry.hidden = false;
        return;
      }
      if (!response.ok || response.headers.get('X-Letter-Fragment') !== '1') throw new Error();
      const html = await response.text();
      if (navigating) return;
      results.innerHTML = html;
      loaded = true;
      showResults();
      document.dispatchEvent(new Event('spp:letter-content'));
    } catch {
      if (navigating) return;
      results.removeAttribute('aria-busy');
      status.textContent = 'Data surat gagal dimuat.';
      skeleton.hidden = true;
      retry.hidden = false;
    } finally {
      pending = false;
      if (!retry.hidden) results.removeAttribute('aria-busy');
    }
  }

  workspace.addEventListener('click', event => {
    const retry = event.target.closest('[data-letter-retry]');
    if (!retry) return;
    if (retry.dataset.reload) location.reload();
    else load();
  });
  workspace.addEventListener('submit', event => {
    if (!event.target.matches('[data-letter-filter]') || event.defaultPrevented) return;
    if (navigating) {
      event.preventDefault();
      return;
    }
    navigating = true;
    showLoading();
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted || !navigating) return;
    navigating = false;
    if (loaded) showResults();
    else {
      getStatus().textContent = initialMessage;
      if (!desktop.matches) load();
    }
  });
  const loadOnMobile = () => {
    if (deferred && !loaded && !desktop.matches && !navigating) load();
  };
  desktop.addEventListener('change', loadOnMobile);
  if (results.hidden) load();
  else loadOnMobile();
})();
