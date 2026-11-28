/* Foodly — live catalog search, filters and pagination. */
(() => {
  const params = App.params();
  const defaults = { q: '', cat: '', price: 'all', sort: 'popular', page: 1 };
  const state = { ...defaults, q: params.get('q') || '', cat: params.get('cat') || '' };
  const form = document.getElementById('filters');
  const chips = document.getElementById('chips');
  const dishes = document.getElementById('dishes');
  const count = document.getElementById('count');
  const pages = document.getElementById('menu-pages');
  let controller;
  let timer;

  function renderChips(categories) {
    chips.innerHTML = ['', ...categories].map((category) =>
      `<button type="button" class="chip${category === state.cat ? ' active' : ''}"
        data-cat="${App.esc(category)}" aria-pressed="${category === state.cat}">${App.esc(category || 'All dishes')}</button>`
    ).join('');
  }

  async function load() {
    // Отменяем старый запрос, чтобы его ответ не заменил результаты нового поиска.
    controller?.abort();
    const request = new AbortController();
    controller = request;
    dishes.setAttribute('aria-busy', 'true');
    count.textContent = 'Loading menu…';
    pages.hidden = true;
    try {
      const response = await fetch('api/catalog.php?' + new URLSearchParams(state), { signal: request.signal });
      if (!response.ok) throw new Error('Catalog request failed');
      const result = await response.json();
      if (request.signal.aborted) return;
      state.page = result.page;
      renderChips(result.categories);
      count.textContent = `${result.total} ${result.total === 1 ? 'dish' : 'dishes'} found`;
      dishes.innerHTML = result.dishes.length
        ? result.dishes.map(App.dishCard).join('')
        : '<div class="empty"><h3>Nothing found</h3><button class="btn btn-secondary" type="button" data-reset>Clear filters</button></div>';
      pages.hidden = result.pages <= 1;
      pages.querySelector('[data-page-step="-1"]').disabled = result.page === 1;
      pages.querySelector('[data-page-step="1"]').disabled = result.page === result.pages;
      pages.querySelector('span').textContent = `${result.page} / ${result.pages}`;
    } catch (error) {
      if (request.signal.aborted) return;
      count.textContent = 'Could not load the menu.';
      dishes.innerHTML = '<div class="empty"><button class="btn btn-secondary" type="button" data-retry>Try again</button></div>';
    } finally {
      if (controller === request) dishes.setAttribute('aria-busy', 'false');
    }
  }

  function refresh(delay = 0) {
    clearTimeout(timer);
    controller?.abort();
    // При вводе ждём короткую паузу. Кнопки и фильтры можно обрабатывать сразу.
    if (delay) timer = setTimeout(load, delay);
    else load();
  }

  function update(patch, delay) {
    Object.assign(state, { page: 1 }, patch);
    refresh(delay);
  }

  function reset() {
    form.reset();
    update(defaults);
  }

  form.elements.q.value = state.q;
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    update({ q: form.elements.q.value });
  });
  form.elements.q.addEventListener('input', (event) => update({ q: event.target.value }, 250));
  form.elements.price.addEventListener('change', (event) => update({ price: event.target.value }));
  form.elements.sort.addEventListener('change', (event) => update({ sort: event.target.value }));
  document.getElementById('reset').addEventListener('click', reset);
  chips.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cat]');
    if (button) update({ cat: button.dataset.cat });
  });
  dishes.addEventListener('click', (event) => {
    if (event.target.closest('[data-reset]')) reset();
    if (event.target.closest('[data-retry]')) refresh();
  });
  pages.addEventListener('click', (event) => {
    const button = event.target.closest('[data-page-step]');
    if (!button) return;
    state.page += Number(button.dataset.pageStep);
    refresh();
  });
  load();
})();
