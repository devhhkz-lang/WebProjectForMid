/* The UI reads a snapshot. All writes go through PHP and return a fresh snapshot. */
window.DB = (() => {
  const endpoint = 'api/app.php?page=' + encodeURIComponent(document.body.dataset.page || '');
  let state;
  let queue = Promise.resolve();

  async function request(options) {
    const response = await fetch(endpoint, options);
    const json = await response.json();
    if (!response.ok) throw new Error(json.error || 'Foodly could not complete the request.');
    return json;
  }

  function mutate(action, data = {}) {
    // Queue writes so rapid clicks cannot overwrite an older cart or use a stale CSRF token.
    const pending = queue.then(async () => {
      const reply = await request({
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
        body: JSON.stringify({ ...data, action }),
      });
      state = reply.state;
      document.dispatchEvent(new CustomEvent('cart:changed'));
      return reply.result;
    });
    queue = pending.catch(() => {});
    return pending;
  }

  const find = (list, id) => list.find((item) => item.id === Number(id)) ?? null;
  const dishes = {
    all: () => state.dishes,
    get: (id) => find(state.dishes, id),
    categories: () => [...new Set(state.dishes.map((dish) => dish.category))],
    add: (data) => mutate('dish-save', data),
    update: (id, data) => mutate('dish-save', { ...data, id }),
    remove: (id) => mutate('dish-delete', { id }),
  };
  const cart = {
    raw: () => state.cart,
    detailed: () => state.cart.flatMap(({ dishId, qty }) => {
      const dish = dishes.get(dishId);
      return dish ? [{ ...dish, dishId, qty }] : [];
    }),
    count: () => cart.detailed().reduce((count, dish) => count + dish.qty, 0),
    add: (id, qty = 1) => mutate('cart', { mode: 'add', id, qty }),
    setQty: (id, qty) => mutate('cart', { mode: 'set', id, qty }),
    remove: (id) => cart.setQty(id, 0),
    clear: () => mutate('cart', { mode: 'clear' }),
  };

  return {
    async load() { state = await request(); },
    get STATUSES() { return state.statuses; },
    get DELIVERY_FEE() { return state.deliveryFee; },
    get FREE_DELIVERY_FROM() { return state.freeDeliveryFrom; },
    get demo() { return state.demo; },
    reports: () => state.reports,
    session: { get: () => state.user?.id, clear: () => mutate('logout') },
    users: {
      all: () => state.users,
      byId: (id) => find(state.users, id),
      add: (data) => mutate('register', data),
      login: (email, password) => mutate('login', { email, password }),
      update: (_id, data) => mutate('profile', data),
      remove: (id) => mutate('user-delete', { id }),
    },
    dishes,
    cart,
    promo: {
      get: () => state.promo,
      valid: (code) => Object.hasOwn(state.promos, code.trim().toUpperCase()),
      set: (code) => mutate('promo', { code }),
      clear: () => mutate('promo', { code: '' }),
    },
    totals(items, code) {
      // Preview for the user. PHP calculates the authoritative amount during checkout.
      const subtotal = items.reduce((total, item) => total + item.price * item.qty, 0);
      const delivery = subtotal && subtotal < state.freeDeliveryFrom ? state.deliveryFee : 0;
      const discount = Math.round(subtotal * (state.promos[code] || 0) / 100);
      return { subtotal, delivery, discount, total: subtotal + delivery - discount };
    },
    orders: {
      all: () => state.orders,
      byUser: (id) => state.orders.filter((order) => order.userId === Number(id)),
      get: (id) => find(state.orders, id),
      add: (data) => mutate('order', data),
      setStatus: (id, status) => mutate('status', { id, status }),
    },
    messages: { add: (data) => mutate('message', data) },
  };
})();
