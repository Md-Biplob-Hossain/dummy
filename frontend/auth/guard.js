// File: frontend/auth/guard.js
(function () {
    'use strict';
  
    // Absolute project paths under http://localhost/restaurent
    const LOGIN_URL = '/restaurent/frontend/auth/login.html';
    const API_ME    = '/restaurent/backend/auth/current_user.php';
  
    // Check session user; if unauthorized, redirect to login
    fetch(API_ME, {
      method: 'GET',
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin' // send cookies for same-origin requests
    })
      .then(async (res) => {
        if (!res.ok) {
          // 401/403 or network-level error
          window.location.href = LOGIN_URL;
          throw new Error('Unauthorized');
        }
        return res.json();
      })
      .then((data) => {
        if (!data || !data.success || !data.data || !data.data.user_id) {
          window.location.href = LOGIN_URL;
          return;
        }
        // Expose current user for header UI (optional)
        window.__USER__ = data.data;
      })
      .catch(() => {
        // On fetch failure, fail safe to login
        window.location.href = LOGIN_URL;
      });
  })();
  