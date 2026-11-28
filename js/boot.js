/* Load the server session before any page checks permissions or draws the cart. */
function script(path) {
  return new Promise((resolve, reject) => {
    const element = document.createElement('script');
    element.src = path;
    element.onload = resolve;
    element.onerror = reject;
    document.head.append(element);
  });
}

try {
  // После возврата из кэша браузера заново читаем сессию, корзину и каталог.
  window.addEventListener('pageshow', (event) => { if (event.persisted) location.reload(); });
  await script('js/server.js');
  await DB.load();
  await script('js/validation.js');
  await script('js/main.js');
  const pageScript = document.querySelector('script[data-page-script]').dataset.pageScript;
  await script('js/' + pageScript + '.js');
} catch (error) {
  console.error(error);
  const notice = document.createElement('p');
  notice.className = 'container startup-error';
  notice.setAttribute('role', 'alert');
  notice.textContent = 'Foodly could not load. Check the PHP server and reload the page.';
  document.body.prepend(notice);
}
