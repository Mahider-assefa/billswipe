// Registers the service worker early so the app is installable from the landing page too.
(function () {
  if (!('serviceWorker' in navigator)) return;
  var tag = document.querySelector('script[data-base]');
  var base = tag ? tag.getAttribute('data-base') : '/';
  navigator.serviceWorker.register(base + 'sw.js', { scope: base }).catch(function () {});
})();
