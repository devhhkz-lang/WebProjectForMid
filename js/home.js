/* Foodly — home page */
(() => {
  const EMOJI = { Burgers: '🍔', Pizza: '🍕', Sushi: '🍣', Salads: '🥗', Desserts: '🍰', Drinks: '🥤' };
  const categories = document.getElementById('categories');
  const popular = document.getElementById('popular');

  function renderCatalog(names, dishes) {
    categories.innerHTML = names.map((name) =>
      `<a class="cat-tile" href="menu.html?cat=${encodeURIComponent(name)}"><span class="emoji" aria-hidden="true">${EMOJI[name] || '🍽️'}</span>${App.esc(name)}</a>`).join('');
    popular.innerHTML = dishes.length ? dishes.slice(0, 4).map(App.dishCard).join('') : 'No dishes available.';
  }

  fetch('api/catalog.php')
    .then((response) => {
      if (!response.ok) throw new Error('Catalog request failed');
      return response.json();
    })
    .then(({ categories, dishes }) => renderCatalog(categories, dishes))
    .catch(() => {
      popular.textContent = 'Could not load popular dishes.';
    });

  document.getElementById('hero-search').addEventListener('submit', (e) => {
    e.preventDefault();
    const q = e.target.elements.q.value.trim();
    location.href = 'menu.html' + (q ? '?q=' + encodeURIComponent(q) : '');
  });

  // user information strip for logged-in users
  const u = App.user();
  if (u) {
    const mine = DB.orders.byUser(u.id);
    const active = mine.find((o) => ['Pending', 'Preparing', 'Delivering'].includes(o.status));
    document.getElementById('welcome').innerHTML = `
      <div class="welcome">
        ${App.avatar(u)}
        <div class="grow"><b>Welcome back, ${App.esc(u.firstName)}!</b><br>
          <span class="muted small">${active ? `Your order #${active.id} is ${App.esc(active.status.toLowerCase())}` : `You have ${mine.length} order${mine.length === 1 ? '' : 's'} so far`}</span></div>
        <a class="btn btn-secondary btn-sm" href="profile.html#orders">My orders</a>
      </div>`;
  }
})();
