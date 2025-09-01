// File: frontend/assets/js/utils.js
// Lightweight helpers: toast, alerts, money formatting

export function money(x) {
    return (Math.round((Number(x) + Number.EPSILON) * 100) / 100).toFixed(2);
  }
  
  export function showAlert(el, type, msg) {
    // el: alert container element
    el.className = 'alert alert-' + type;
    el.textContent = msg;
    el.classList.remove('d-none');
  }
  
  export function showToast(message, theme = 'success', delay = 1500) {
    // Create a Bootstrap toast on the fly
    const wrap = document.createElement('div');
    wrap.className = 'position-fixed bottom-0 end-0 p-3';
    wrap.style.zIndex = '1080';
    wrap.innerHTML = `
      <div class="toast align-items-center text-bg-${theme} border-0" role="status" aria-live="polite" aria-atomic="true">
        <div class="d-flex">
          <div class="toast-body">${message}</div>
          <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
      </div>`;
    document.body.appendChild(wrap);
    const toastEl = wrap.querySelector('.toast');
    const t = new bootstrap.Toast(toastEl, { autohide: true, delay });
    t.show();
    toastEl.addEventListener('hidden.bs.toast', () => wrap.remove());
  }
  