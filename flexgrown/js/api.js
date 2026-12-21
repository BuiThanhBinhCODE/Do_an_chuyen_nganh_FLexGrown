/* =============================================
   FlexGrown – Unified Frontend API Client
   Tự nhận diện đường dẫn tương đối cho WampServer / mọi host
   ============================================= */

const FlexAPI = (() => {
  'use strict';

  function getBasePrefix() {
    return window.location.pathname.includes('/pages/') ? '..' : '.';
  }

  function apiUrl(path) {
    const clean = path.startsWith('/') ? path : '/' + path;
    return `${getBasePrefix()}/api${clean}`;
  }

  function pageUrl(pageName) {
    return window.location.pathname.includes('/pages/')
      ? pageName
      : `pages/${pageName}`;
  }

  function homeUrl() {
    return window.location.pathname.includes('/pages/') ? '../index.html' : 'index.html';
  }

  // Ngày hiện tại theo giờ địa phương Việt Nam (tránh lệch ngày UTC lúc 00:00-07:00)
  function getTodayStr() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
  }

  async function request(path, { method = 'GET', body = null, isFormData = false } = {}) {
    const opts = {
      method,
      credentials: 'same-origin',
      headers: {}
    };

    if (body !== null && method !== 'GET') {
      if (isFormData) {
        opts.body = body;
      } else {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
    }

    let res;
    try {
      res = await fetch(apiUrl(path), opts);
    } catch (err) {
      return {
        ok: false,
        status: 0,
        error: 'Không kết nối được máy chủ PHP/Apache. Hãy mở trang qua WampServer (ví dụ: http://localhost/flexgrown/) thay vì mở file HTML trực tiếp.'
      };
    }

    let data = null;
    const text = await res.text();
    try {
      data = text ? JSON.parse(text) : {};
    } catch {
      return {
        ok: false,
        status: res.status,
        error: 'Máy chủ trả về phản hồi không hợp lệ (hãy kiểm tra PHP/WampServer đang chạy đúng cổng).'
      };
    }

    if (!res.ok || data.ok === false) {
      return {
        ok: false,
        status: res.status,
        error: data.error || `Lỗi máy chủ HTTP ${res.status}`,
        errors: data.errors || [data.error || `Lỗi HTTP ${res.status}`],
        code: data.code || null,
        redirect: data.redirect || null,
        data
      };
    }

    return { ok: true, status: res.status, ...data };
  }

  return {
    getBasePrefix,
    apiUrl,
    pageUrl,
    homeUrl,
    getTodayStr,
    request,
    get: (path) => request(path, { method: 'GET' }),
    post: (path, body) => request(path, { method: 'POST', body }),
    put: (path, body) => request(path, { method: 'PUT', body }),
    del: (path, body = null) => request(path, { method: 'DELETE', body }),
    upload: (path, formData) => request(path, { method: 'POST', body: formData, isFormData: true })
  };
})();
