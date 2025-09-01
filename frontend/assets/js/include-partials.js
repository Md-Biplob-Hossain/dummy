// File: restaurent/frontend/assets/js/include-partials.js
(function () {
    'use strict';
    const PROJECT_BASE = '/restaurent';
  
    document.addEventListener('DOMContentLoaded', () => {
      async function injectPartial(targetId, partialPath) {
        const el = document.getElementById(targetId);
        if (!el) return;
        const url = PROJECT_BASE + partialPath;
        try {
          const res = await fetch(url, { headers: { 'Accept': 'text/html' } });
          if (!res.ok) throw new Error('Failed to load ' + partialPath + ' (' + res.status + ')');
          const html = await res.text();
          el.insertAdjacentHTML('beforeend', html);
  
          document.querySelectorAll(`#${targetId} a[data-link]`).forEach(a => {
            const target = a.getAttribute('data-link') || '/';
            const href = target.startsWith(PROJECT_BASE) ? target : (PROJECT_BASE + target);
            a.setAttribute('href', href);
          });
        } catch (err) {
          // optional: console.error(err);
        }
      }
  
      injectPartial('siteHeader', '/frontend/partials/header.html');
      injectPartial('siteFooter', '/frontend/partials/footer.html');
    });
  })();
  