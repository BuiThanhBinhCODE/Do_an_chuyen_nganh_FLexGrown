/* =============================================
   FlexGrown – UI Utilities, Persistent Left Sidebar & Auth Lock Gate
   - Home page (index.html): Classic Top Navbar (no left sidebar)
   - Feature pages: Fixed Left Sidebar (Desktop & Tablet) + Fixed Bottom Dock (Smartphone)
   - Active page logo/icon lights up clearly; locked features prompt login when not authenticated
   ============================================= */

const FlexUI = (() => {
  'use strict';

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /* ---------- Toast Notifications ---------- */
  function _ensureContainer() {
    let c = document.getElementById('toast-container');
    if (!c) {
      c = document.createElement('div');
      c.id = 'toast-container';
      c.className = 'toast-container';
      document.body.appendChild(c);
    }
    return c;
  }

  function toast(message, type = 'success', duration = 3800, options = null) {
    const container = _ensureContainer();
    const el = document.createElement('div');
    const hasAction = !!(options && (options.actionHref || typeof options.onAction === 'function'));
    el.className = `toast toast-${type}${hasAction ? ' toast-has-action' : ''}`;
    if (hasAction) {
      const msgSpan = document.createElement('span');
      msgSpan.textContent = message;
      el.appendChild(msgSpan);

      const act = document.createElement(options.actionHref ? 'a' : 'button');
      act.className = 'toast-action-btn';
      if (options.actionHref) {
        act.href = options.actionHref;
      } else {
        act.type = 'button';
      }
      act.innerHTML = `${escapeHtml(options.actionText || 'Mở Tracking')} <i class="fas fa-arrow-right text-[10px]"></i>`;
      if (typeof options.onAction === 'function') {
        act.addEventListener('click', (ev) => {
          options.onAction(ev);
          el.remove();
        });
      }
      el.appendChild(act);
    } else {
      el.textContent = message;
    }
    container.appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transform = 'translateY(-10px)';
      el.style.transition = 'opacity .3s, transform .3s';
      setTimeout(() => el.remove(), 350);
    }, duration);
  }

  /* ---------- Universal Double-Submit Button Lock Helper ---------- */
  async function withLock(btnOrEvent, asyncFn, loadingHtml = '<i class="fas fa-spinner fa-spin"></i> Đang xử lý...') {
    let btn = null;
    if (btnOrEvent && typeof btnOrEvent === 'object') {
      if (btnOrEvent.tagName) {
        btn = btnOrEvent;
      } else if (btnOrEvent.submitter) {
        btn = btnOrEvent.submitter;
      } else if (btnOrEvent.currentTarget && btnOrEvent.currentTarget.tagName === 'FORM') {
        btn = btnOrEvent.currentTarget.querySelector('button[type="submit"], button:not([type])');
      } else if (btnOrEvent.currentTarget && btnOrEvent.currentTarget.tagName === 'BUTTON') {
        btn = btnOrEvent.currentTarget;
      }
    }
    if (btn && btn.dataset.fgLocked === '1') return;
    const origHtml = btn ? btn.innerHTML : '';
    const origDisabled = btn ? btn.disabled : false;
    if (btn) {
      btn.dataset.fgLocked = '1';
      btn.disabled = true;
      btn.classList.add('opacity-70', 'cursor-wait');
      if (loadingHtml) btn.innerHTML = loadingHtml;
    }
    try {
      return await asyncFn(btn);
    } finally {
      if (btn) {
        delete btn.dataset.fgLocked;
        btn.disabled = origDisabled;
        btn.classList.remove('opacity-70', 'cursor-wait');
        btn.innerHTML = origHtml;
      }
    }
  }

  /* ---------- Sleek Custom Confirmation Modal (replaces native window.confirm) ---------- */
  function confirmModal({
    title = 'Xác nhận thao tác',
    message = 'Bạn có chắc chắn muốn thực hiện thao tác này?',
    confirmText = 'Xác nhận',
    cancelText = 'Hủy',
    danger = true
  } = {}) {
    return new Promise((resolve) => {
      let wrap = document.getElementById('fg-confirm-modal');
      if (!wrap) {
        wrap = document.createElement('div');
        wrap.id = 'fg-confirm-modal';
        document.body.appendChild(wrap);
      }
      const finish = (val) => {
        wrap.classList.add('hidden');
        wrap.innerHTML = '';
        resolve(val);
      };
      wrap.className = '';
      wrap.innerHTML = `
        <div class="modal-overlay" id="fg-cfm-backdrop">
          <div class="modal-content max-w-sm w-full mx-4 text-center">
            <div class="w-14 h-14 rounded-2xl ${danger ? 'bg-red-100 text-red-600' : 'bg-emerald-100 text-emerald-600'} flex items-center justify-center text-2xl mx-auto mb-3.5">
              <i class="fas ${danger ? 'fa-triangle-exclamation' : 'fa-circle-question'}"></i>
            </div>
            <h3 class="text-lg font-extrabold text-slate-900 mb-1.5">${escapeHtml(title)}</h3>
            <p class="text-sm text-slate-600 leading-relaxed mb-5">${escapeHtml(message)}</p>
            <div class="grid grid-cols-2 gap-2.5">
              <button type="button" id="fg-cfm-cancel" class="btn-outline py-2.5 rounded-xl text-sm justify-center">${escapeHtml(cancelText)}</button>
              <button type="button" id="fg-cfm-ok" class="py-2.5 px-4 rounded-xl text-sm font-extrabold text-white shadow transition ${danger ? 'bg-red-600 hover:bg-red-700' : 'bg-emerald-600 hover:bg-emerald-700'}">${escapeHtml(confirmText)}</button>
            </div>
          </div>
        </div>`;
      document.getElementById('fg-cfm-cancel').addEventListener('click', () => finish(false));
      document.getElementById('fg-cfm-ok').addEventListener('click', () => finish(true));
      document.getElementById('fg-cfm-backdrop').addEventListener('click', (e) => {
        if (e.target === e.currentTarget) finish(false);
      });
    });
  }

  /* ---------- Real Scheduled Water Reminder Engine (FR11 / BR06) ---------- */
  let _waterTimerId = null;
  function _startWaterReminderEngine() {
    if (_waterTimerId) return;
    const checkWaterReminder = () => {
      try {
        if (typeof FlexAuth !== 'undefined' && !FlexAuth.isLoggedIn()) return;
        const raw = localStorage.getItem('fg_water_reminder');
        if (!raw) return;
        const cfg = JSON.parse(raw);
        if (!cfg || !cfg.enabled) return;
        const intervalMin = Math.max(15, Math.min(480, Number(cfg.intervalMin) || 90));
        const now = new Date();
        const hhmm = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
        const start = cfg.startTime || '07:30';
        const end = cfg.endTime || '21:30';
        if (hhmm < start || hhmm > end) return;

        const lastTs = Number(localStorage.getItem('fg_water_last_notified') || 0);
        const nowMs = Date.now();
        if (lastTs > 0 && (nowMs - lastTs) < intervalMin * 60 * 1000) return;

        // First initialization sets baseline timestamp so it reminds after the interval rather than immediately on login
        if (lastTs === 0) {
          localStorage.setItem('fg_water_last_notified', String(nowMs));
          return;
        }
        localStorage.setItem('fg_water_last_notified', String(nowMs));
        toast('💧 Đã đến giờ uống nước! Hãy bổ sung 200–350ml nước lọc để duy trì thể lực nhé.', 'info', 6500);
        if ('Notification' in window && Notification.permission === 'granted') {
          try {
            new Notification('FlexGrown – Nhắc uống nước 💧', {
              body: 'Đã đến chu kỳ uống nước của bạn. Hãy uống 1 ly nước lọc ngay nhé!'
            });
          } catch {}
        }
      } catch {}
    };
    checkWaterReminder();
    _waterTimerId = setInterval(checkWaterReminder, 60 * 1000);
  }

  /* ---------- Classic Top Navbar Scroll Effect (Home page index.html) ---------- */
  function initNavbar() {
    const nav = document.getElementById('navbar');
    if (!nav) return;
    const syncNavbarState = () => {
      if (window.scrollY > 40) {
        nav.classList.remove('navbar-transparent');
        nav.classList.add('navbar-solid');
        nav.querySelectorAll('.nav-link').forEach(a => {
          a.classList.remove('text-white');
          a.classList.add('text-gray-700');
        });
        const logo = nav.querySelector('.nav-logo');
        if (logo) { logo.classList.remove('text-white'); logo.classList.add('text-emerald-600'); }
      } else {
        nav.classList.remove('navbar-solid');
        nav.classList.add('navbar-transparent');
        nav.querySelectorAll('.nav-link').forEach(a => {
          a.classList.remove('text-gray-700');
          a.classList.add('text-white');
        });
        const logo = nav.querySelector('.nav-logo');
        if (logo) { logo.classList.remove('text-emerald-600'); logo.classList.add('text-white'); }
      }
    };
    syncNavbarState();
    window.addEventListener('scroll', syncNavbarState, { passive: true });

    // Smooth scroll only for explicit hash anchor clicks (so native wheel scrolling never stutters)
    document.querySelectorAll('a[href^="#"]').forEach(a => {
      a.addEventListener('click', (e) => {
        const hash = a.getAttribute('href');
        if (!hash || hash.length < 2) return;
        const target = document.querySelector(hash);
        if (target) {
          e.preventDefault();
          target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      });
    });
  }

  /* ---------- Classic Mobile Menu Toggle (Home page index.html) ---------- */
  function initMobileMenu() {
    const btn = document.getElementById('mobile-menu-btn');
    const menu = document.getElementById('mobile-menu');
    if (!btn || !menu) return;
    btn.addEventListener('click', () => menu.classList.toggle('hidden'));
    menu.querySelectorAll('a, button').forEach(el => {
      el.addEventListener('click', () => menu.classList.add('hidden'));
    });
  }

  /* ---------- Role Badge ---------- */
  function roleBadge(role) {
    if (role === 'admin') return '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-400/20 text-emerald-300 border border-emerald-400/30">ADMIN</span>';
    if (role === 'coach') return '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-gradient-to-r from-amber-400 to-yellow-300 text-slate-950 shadow-sm"><i class="fas fa-crown text-[9px]"></i>COACH / PT</span>';
    return '<span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-400/20 text-emerald-100 border border-emerald-300/30">USER</span>';
  }

  function renderAvatarWithBadge(user, { size = 'md', darkSurface = false } = {}) {
    const role = user?.role || 'user';
    const isCoach = role === 'coach';
    const isAdmin = role === 'admin';
    const av = _resolveAvatarUrl(user?.avatarUrl);
    const initial = escapeHtml((user?.name || 'U').trim().charAt(0).toUpperCase() || 'U');

    const sizeCfg = {
      xs: { box: 'w-7 h-7', text: 'text-[11px]', badge: 'w-3.5 h-3.5 text-[7px] -bottom-0.5 -right-0.5' },
      sm: { box: 'w-8 h-8', text: 'text-xs',     badge: 'w-4 h-4 text-[8px] -bottom-0.5 -right-0.5' },
      md: { box: 'w-9 h-9', text: 'text-sm',     badge: 'w-4 h-4 text-[8px] -bottom-0.5 -right-0.5' },
      lg: { box: 'w-12 h-12', text: 'text-base', badge: 'w-5 h-5 text-[9px] -bottom-0.5 -right-0.5' },
      xl: { box: 'w-16 h-16', text: 'text-xl',   badge: 'w-6 h-6 text-[11px] bottom-0 right-0' }
    }[size] || { box: 'w-9 h-9', text: 'text-sm', badge: 'w-4 h-4 text-[8px] -bottom-0.5 -right-0.5' };

    const ring = isCoach
      ? 'ring-2 ring-amber-400 border-2 border-white shadow-md'
      : (darkSurface ? 'border-2 border-emerald-300/70 shadow' : 'border border-slate-200');
    const bgFallback = isCoach
      ? 'bg-gradient-to-br from-indigo-600 to-amber-500 text-white'
      : (darkSurface ? 'bg-emerald-400 text-emerald-950' : 'bg-emerald-100 text-emerald-700');

    const imgOrInit = av
      ? `<img src="${escapeHtml(av)}" alt="${escapeHtml(user?.name || '')}" class="${sizeCfg.box} rounded-full object-cover ${ring}" onerror="this.style.display='none'">`
      : `<span class="${sizeCfg.box} rounded-full ${bgFallback} font-extrabold ${sizeCfg.text} inline-flex items-center justify-center ${ring}">${initial}</span>`;

    const badgeOverlay = isCoach
      ? `<span title="Huy hiệu Coach / PT chính thức" class="absolute ${sizeCfg.badge} rounded-full bg-gradient-to-br from-amber-400 via-yellow-400 to-orange-500 text-slate-950 border-2 border-white flex items-center justify-center shadow-sm"><i class="fas fa-crown"></i></span>`
      : (isAdmin
          ? `<span title="Quản trị viên hệ thống" class="absolute ${sizeCfg.badge} rounded-full bg-emerald-500 text-white border-2 border-white flex items-center justify-center shadow-sm"><i class="fas fa-shield-halved"></i></span>`
          : '');

    return `<span class="relative inline-flex shrink-0">${imgOrInit}${badgeOverlay}</span>`;
  }

  function _inPagesDir() {
    return window.location.pathname.includes('/pages/');
  }

  function _resolveHref(file) {
    if (file === 'index.html') return _inPagesDir() ? '../index.html' : 'index.html';
    return _inPagesDir() ? file : `pages/${file}`;
  }

  function resolveAssetUrl(rawUrl, fallback = '') {
    const pick = (rawUrl !== undefined && rawUrl !== null && String(rawUrl).trim() !== '')
      ? String(rawUrl).trim()
      : String(fallback || '').trim();
    if (!pick) return '';
    if (/^https?:\/\//i.test(pick) || pick.startsWith('data:') || pick.startsWith('blob:')) return pick;
    let clean = pick.replace(/\\/g, '/').replace(/\/{2,}/g, '/');
    const assetsMatch = clean.match(/(?:^|\/)(assets\/.+)$/i);
    if (assetsMatch) {
      clean = assetsMatch[1].replace(/^assets\//i, 'assets/');
    } else {
      clean = clean.replace(/^(\.\.\/|\.\/|\/)+/, '');
      if (/^[a-z0-9_-]+\.(png|jpe?g|webp)$/i.test(clean)) {
        if (/foods\//i.test(String(fallback || ''))) {
          clean = `assets/images/foods/${clean}`;
        } else if (/exercises\//i.test(String(fallback || ''))) {
          clean = `assets/images/exercises/${clean}`;
        }
      }
    }
    if (/^assets\/images\/(foods|exercises|coaches)\//i.test(clean)) {
      clean = clean.toLowerCase();
    }
    return _inPagesDir() ? `../${clean}` : clean;
  }

  function _resolveAvatarUrl(rawUrl) {
    return resolveAssetUrl(rawUrl);
  }

  function handleImgError(imgEl, iconClass = 'fa-image') {
    if (!imgEl || imgEl.dataset.fgFallbackApplied === '1') return;
    if (iconClass === 'fa-utensils' && imgEl.dataset.fgTriedDefault !== '1') {
      imgEl.dataset.fgTriedDefault = '1';
      const defSrc = resolveAssetUrl('assets/images/foods/default_food.png');
      if (defSrc && !String(imgEl.getAttribute('src') || '').endsWith('default_food.png')) {
        imgEl.src = defSrc;
        return;
      }
    }
    if (iconClass === 'fa-dumbbell' && imgEl.dataset.fgTriedDefault !== '1') {
      imgEl.dataset.fgTriedDefault = '1';
      const defSrc = resolveAssetUrl('assets/images/exercises/bench-press.jpg');
      if (defSrc && !String(imgEl.getAttribute('src') || '').includes('bench-press.jpg')) {
        imgEl.style.display = '';
        imgEl.src = defSrc;
        return;
      }
    }
    imgEl.dataset.fgFallbackApplied = '1';
    const box = document.createElement('span');
    box.className = `${imgEl.className} inline-flex items-center justify-center bg-slate-100 text-slate-400`;
    box.setAttribute('aria-hidden', 'true');
    box.innerHTML = `<i class="fas ${escapeHtml(iconClass)} text-sm"></i>`;
    imgEl.replaceWith(box);
  }

  /* ---------- Role-Focused Navigation (Gọn gàng, không nhồi thừa mục giữa 3 vai trò) ---------- */
  function getNavItems(role, activeKey = '') {
    if (role === 'admin') {
      return [
        { key: 'admin',     href: _resolveHref('admin.html'),     icon: 'fa-shield-halved',  label: 'Trung tâm Quản trị', shortLabel: 'Quản trị',   requiresAuth: true  },
        { key: 'workouts',  href: _resolveHref('workouts.html'),  icon: 'fa-dumbbell',       label: 'Thư viện Bài tập',   shortLabel: 'Bài tập',    requiresAuth: true  },
        { key: 'nutrition', href: _resolveHref('nutrition.html'), icon: 'fa-utensils',       label: 'Kho Dinh dưỡng',     shortLabel: 'Dinh dưỡng', requiresAuth: true  },
        { key: 'account',   href: _resolveHref('account.html'),   icon: 'fa-circle-user',    label: 'Bạn & Cài đặt',      shortLabel: 'Bạn',        requiresAuth: true  },
        { key: 'home',      href: _resolveHref('index.html'),     icon: 'fa-house',          label: 'Trang chủ',          shortLabel: 'Trang chủ',  requiresAuth: false }
      ];
    }
    if (role === 'coach') {
      return [
        { key: 'coach',     href: _resolveHref('coach.html'),     icon: 'fa-chalkboard-user', label: 'Coach Studio',      shortLabel: 'Studio',     requiresAuth: true  },
        { key: 'tracking',  href: _resolveHref('tracking.html'),  icon: 'fa-calendar-check',  label: 'Nhật ký cá nhân',   shortLabel: 'Nhật ký',    requiresAuth: true  },
        { key: 'nutrition', href: _resolveHref('nutrition.html'), icon: 'fa-utensils',        label: 'Dinh dưỡng',        shortLabel: 'Dinh dưỡng', requiresAuth: true  },
        { key: 'workouts',  href: _resolveHref('workouts.html'),  icon: 'fa-dumbbell',        label: 'Thư viện Bài tập',  shortLabel: 'Bài tập',    requiresAuth: true  },
        { key: 'account',   href: _resolveHref('account.html'),   icon: 'fa-circle-user',     label: 'Bạn & Cài đặt',     shortLabel: 'Bạn',        requiresAuth: true  },
        { key: 'home',      href: _resolveHref('index.html'),     icon: 'fa-house',           label: 'Trang chủ',         shortLabel: 'Trang chủ',  requiresAuth: false }
      ];
    }
    // User / Guest clean journey
    const items = [
      { key: 'tracking',    href: _resolveHref('tracking.html'),    icon: 'fa-calendar-check', label: 'Hôm nay',             shortLabel: 'Hôm nay',    requiresAuth: true  },
      { key: 'nutrition',   href: _resolveHref('nutrition.html'),   icon: 'fa-utensils',       label: 'Dinh dưỡng & Macro',  shortLabel: 'Dinh dưỡng', requiresAuth: true  },
      { key: 'workouts',    href: _resolveHref('workouts.html'),    icon: 'fa-dumbbell',       label: 'Bài tập & Giáo án',   shortLabel: 'Bài tập',    requiresAuth: true  },
      { key: 'profile',     href: _resolveHref('profile.html'),     icon: 'fa-heart-pulse',    label: 'Chỉ số & Mục tiêu',   shortLabel: 'Chỉ số',     requiresAuth: true  },
      { key: 'account',     href: _resolveHref('account.html'),     icon: 'fa-circle-user',    label: 'Bạn & Cài đặt',       shortLabel: 'Bạn',        requiresAuth: true  },
      { key: 'coach_apply', href: _resolveHref('coach-apply.html'), icon: 'fa-award',          label: 'Đăng ký làm Coach',   shortLabel: 'Làm Coach',  requiresAuth: true  },
      { key: 'home',        href: _resolveHref('index.html'),       icon: 'fa-house',          label: 'Trang chủ',           shortLabel: 'Trang chủ',  requiresAuth: false }
    ];
    if (activeKey === 'coach') {
      items.unshift({ key: 'coach', href: _resolveHref('coach.html'), icon: 'fa-chalkboard-user', label: 'Coach Studio', shortLabel: 'Studio', requiresAuth: true });
    }
    if (activeKey === 'admin') {
      items.unshift({ key: 'admin', href: _resolveHref('admin.html'), icon: 'fa-shield-halved', label: 'Quản trị Admin', shortLabel: 'Quản trị', requiresAuth: true });
    }
    return items;
  }

  function _pageTitleByKey(key) {
    return {
      home: 'Trang chủ FlexGrown',
      tracking: 'Hôm nay – Nhật ký Tracking',
      nutrition: 'Dinh dưỡng & Tính Calo',
      workouts: 'Thư viện Bài tập & Giáo án',
      profile: 'Chỉ số & Mục tiêu Sức khỏe',
      coach_apply: 'Đăng ký trở thành Coach / PT',
      rank: 'Bảng xếp hạng & Đánh giá Coach / PT',
      account: 'Bạn & Cài đặt',
      coach: 'Coach / PT Studio',
      admin: 'Trung tâm Quản trị Admin'
    }[key] || 'FlexGrown';
  }

  /* ---------- Auth Required Modal (dùng trên Trang chủ khi chưa đăng nhập mà bấm chức năng) ---------- */
  function showAuthRequiredModal(featureName = 'chức năng này', adminOnly = false) {
    let modal = document.getElementById('fg-auth-lock-modal');
    if (!modal) {
      modal = document.createElement('div');
      modal.id = 'fg-auth-lock-modal';
      document.body.appendChild(modal);
    }
    const loginHref = adminOnly ? _resolveHref('admin-login.html') : _resolveHref('login.html');
    const regHref = _resolveHref('register.html');

    modal.className = '';
    modal.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-auth-lock-modal').classList.add('hidden')">
        <div class="modal-content max-w-md w-full mx-4 text-center">
          <div class="w-16 h-16 rounded-2xl bg-amber-100 text-amber-600 flex items-center justify-center text-3xl mx-auto mb-4 shadow-sm">
            <i class="fas fa-lock"></i>
          </div>
          <h3 class="text-xl font-extrabold text-slate-900 mb-2">Vui lòng đăng nhập để sử dụng</h3>
          <p class="text-sm text-slate-600 leading-relaxed mb-6">
            Chức năng <strong>${escapeHtml(featureName)}</strong> đang bị khóa. Bạn cần đăng nhập tài khoản FlexGrown để mở khóa và lưu dữ liệu cá nhân của mình.
          </p>
          <div class="flex flex-col sm:flex-row gap-2.5 justify-center">
            <a href="${loginHref}" class="btn-primary py-3 px-6 rounded-xl text-sm justify-center">
              <i class="fas fa-sign-in-alt"></i> Đăng nhập ngay
            </a>
            ${adminOnly ? '' : `
              <a href="${regHref}" class="btn-outline py-3 px-5 rounded-xl text-sm justify-center">
                <i class="fas fa-user-plus"></i> Đăng ký miễn phí
              </a>`}
          </div>
          <button type="button" onclick="document.getElementById('fg-auth-lock-modal').classList.add('hidden')"
            class="mt-4 text-xs font-semibold text-slate-400 hover:text-slate-600">
            Để sau, quay lại xem Trang chủ
          </button>
        </div>
      </div>`;
  }

  /* ---------- Feature Lock Gate (Khóa trực tiếp bên trong <main> khi chưa đăng nhập vào trang chức năng) ---------- */
  function renderFeatureLockGate(activeKey, featureLabel, { adminOnly = false, wrongRoleMsg = null } = {}) {
    const main = document.querySelector('main');
    if (!main) return;
    const loginHref = adminOnly ? _resolveHref('admin-login.html') : _resolveHref('login.html');
    const regHref = _resolveHref('register.html');
    const homeHref = _resolveHref('index.html');
    const title = wrongRoleMsg ? 'Không đủ quyền truy cập' : `Chức năng "${featureLabel}" đang khóa`;
    const desc = wrongRoleMsg || `Bạn phải đăng nhập tài khoản FlexGrown để mở khóa và sử dụng chức năng ${featureLabel}. Toàn bộ dữ liệu tập luyện, dinh dưỡng và chỉ số cơ thể sẽ được đồng bộ riêng theo tài khoản của bạn.`;

    main.innerHTML = `
      <div class="max-w-xl mx-auto my-8 sm:my-16">
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xl p-7 sm:p-10 text-center animate-fade-in-up">
          <div class="w-20 h-20 rounded-3xl bg-gradient-to-br from-amber-100 to-orange-100 text-amber-600 flex items-center justify-center text-3xl mx-auto mb-5 shadow-inner border border-amber-200">
            <i class="fas fa-lock"></i>
          </div>
          <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-xs font-bold mb-3">
            <i class="fas fa-shield-halved"></i> Yêu cầu xác thực tài khoản
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mb-3">${escapeHtml(title)}</h1>
          <p class="text-sm text-slate-600 leading-relaxed mb-7">${escapeHtml(desc)}</p>

          <div class="flex flex-col sm:flex-row gap-3 justify-center mb-5">
            <a href="${loginHref}" class="btn-primary py-3.5 px-7 rounded-2xl text-sm font-extrabold justify-center shadow-lg">
              <i class="fas fa-sign-in-alt"></i> ${adminOnly ? 'Đăng nhập Cổng Admin' : 'Đăng nhập để mở khóa'}
            </a>
            ${adminOnly ? '' : `
              <a href="${regHref}" class="btn-outline py-3.5 px-6 rounded-2xl text-sm font-bold justify-center">
                <i class="fas fa-user-plus"></i> Đăng ký miễn phí
              </a>`}
          </div>

          <div class="pt-4 border-t border-slate-100">
            <a href="${homeHref}" class="text-xs font-semibold text-slate-500 hover:text-emerald-600">
              <i class="fas fa-arrow-left mr-1"></i> Quay về Trang chủ
            </a>
          </div>
        </div>
      </div>`;
  }

  /* ---------- Render Persistent Left Sidebar (Desktop & Tablet) + Fixed Bottom Dock (Smartphone) ---------- */
  let _lastShellSig = '';

  function _startNavProgress() {
    let bar = document.getElementById('fg-nav-progress');
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'fg-nav-progress';
      document.body.appendChild(bar);
    }
    bar.style.opacity = '1';
    bar.style.width = '28%';
    requestAnimationFrame(() => { bar.style.width = '78%'; });
  }

  function _bindSmoothNavLinks(container) {
    if (!container) return;
    container.querySelectorAll('a[href]').forEach(a => {
      const href = a.getAttribute('href') || '';
      if (!href || href.startsWith('#') || a.hasAttribute('onclick')) return;
      a.addEventListener('click', (e) => {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        const targetUrl = new URL(a.href, window.location.href);
        if (targetUrl.pathname === window.location.pathname && !targetUrl.hash) {
          e.preventDefault();
          return;
        }
        // Instant visual active feedback before browser swaps document
        if (a.classList.contains('fg-nav-item')) {
          container.querySelectorAll('.fg-nav-item.fg-nav-active').forEach(x => x.classList.remove('fg-nav-active'));
          a.classList.add('fg-nav-active');
        } else if (a.classList.contains('fg-bottom-item')) {
          container.querySelectorAll('.fg-bottom-item.fg-bottom-active').forEach(x => x.classList.remove('fg-bottom-active'));
          a.classList.add('fg-bottom-active');
        }
        _startNavProgress();
      });
    });
  }

  function renderAppShell(activeKey, user) {
    const role = user ? user.role : 'user';
    const sig = [activeKey, role, user?.id || 0, user?.name || '', user?.avatarUrl || '', user?.reputationScore ?? ''].join('|');
    if (_lastShellSig === sig && document.getElementById('fg-sidebar') && document.getElementById('app-navbar')?.children.length) {
      return; // Skip redundant DOM rebuild -> zero flicker after syncSession()!
    }
    _lastShellSig = sig;

    const items = getNavItems(role, activeKey);
    const isLoggedIn = !!user;
    const themeClass = role === 'admin'
      ? 'fg-sidebar-theme-admin'
      : role === 'coach'
        ? 'fg-sidebar-theme-coach'
        : 'fg-sidebar-theme-user';

    // Persist sidebar theme so the next page paints matching color at 0ms before JS runs
    try { localStorage.setItem('fg_sidebar_theme', role); } catch {}
    document.documentElement.classList.remove('fg-theme-user', 'fg-theme-coach', 'fg-theme-admin');
    document.documentElement.classList.add('fg-theme-' + role);

    document.body.classList.add('fg-has-sidebar');
    const savedCollapsed = localStorage.getItem('fg_sidebar_collapsed') === '1';
    document.documentElement.classList.toggle('fg-sidebar-collapsed', savedCollapsed);
    document.body.classList.toggle('fg-sidebar-collapsed', savedCollapsed);

    // 1. PERSISTENT LEFT SIDEBAR (Desktop >= 1024px & Tablet 768-1023px)
    let sidebar = document.getElementById('fg-sidebar');
    if (!sidebar) {
      sidebar = document.createElement('aside');
      sidebar.id = 'fg-sidebar';
      sidebar.setAttribute('aria-label', 'Menu chức năng FlexGrown');
      document.body.prepend(sidebar);
    }
    sidebar.className = `fg-sidebar ${themeClass} text-white select-none`;

    let sbBackdrop = document.getElementById('fg-sb-backdrop');
    if (!sbBackdrop) {
      sbBackdrop = document.createElement('div');
      sbBackdrop.id = 'fg-sb-backdrop';
      sbBackdrop.className = 'fg-sb-backdrop';
      sbBackdrop.setAttribute('aria-hidden', 'true');
      sidebar.insertAdjacentElement('afterend', sbBackdrop);
      sbBackdrop.addEventListener('click', () => _closeTabletSidebar(true));
    }

    const initial = user ? escapeHtml((user.name || 'U').trim().charAt(0).toUpperCase() || 'U') : '?';
    const loginHref = _resolveHref('login.html');
    const registerHref = _resolveHref('register.html');
    const adminLoginHref = _resolveHref('admin-login.html');
    const startsCompact = window.innerWidth < 1024 ? true : savedCollapsed;

    const mainNavItems = isLoggedIn ? items.filter(it => it.key !== 'home') : items;
    const homeUtilityItem = isLoggedIn ? items.find(it => it.key === 'home') : null;

    sidebar.innerHTML = `
      <!-- Brand + Collapse Toggle (Stacks cleanly when collapsed so toggle NEVER overlaps logo) -->
      <div class="fg-sb-header px-4 py-4 flex items-center justify-between gap-2 border-b border-white/10 shrink-0">
        <a href="${_resolveHref('index.html')}" class="flex items-center gap-2.5 min-w-0">
          <span class="w-10 h-10 rounded-xl bg-white/15 border border-white/20 flex items-center justify-center text-emerald-300 text-lg shrink-0 shadow-sm">
            <i class="fas fa-heartbeat"></i>
          </span>
          <div class="fg-sb-text fg-sb-brand-text min-w-0">
            <div class="font-extrabold text-lg leading-none tracking-tight text-white">Flex<span class="text-emerald-300">Grown</span></div>
            <div class="text-[10px] text-emerald-200/80 font-medium mt-0.5 truncate">Fitness &amp; Calorie Hub</div>
          </div>
        </a>
        <button type="button" id="fg-sb-toggle" title="Thu gọn / Mở rộng thanh menu" aria-label="Thu gọn / Mở rộng thanh menu"
          class="w-9 h-9 rounded-lg bg-white/12 hover:bg-white/25 text-emerald-100 flex items-center justify-center shrink-0 transition">
          <i class="fas ${startsCompact ? 'fa-angles-right' : 'fa-angles-left'} text-xs"></i>
        </button>
      </div>

      <!-- ALL Feature Pages Always Visible + Glowing Active Icon -->
      <div class="flex-1 overflow-y-auto fg-no-scrollbar py-4 space-y-1">
        <div class="fg-sb-section-title px-5 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-emerald-200/60">${isLoggedIn ? 'Chức năng chính' : 'Tất cả chức năng'}</div>
        ${mainNavItems.map(it => {
          const isAct = it.key === activeKey;
          const isLocked = it.requiresAuth && !isLoggedIn;
          return `
            <a href="${it.href}" class="fg-nav-item ${isAct ? 'fg-nav-active' : ''}" title="${escapeHtml(it.label)}${isLocked ? ' (Cần đăng nhập)' : ''}">
              <span class="fg-nav-icon"><i class="fas ${it.icon}"></i></span>
              <span class="fg-sb-text flex-1 truncate">${escapeHtml(it.label)}</span>
              ${isLocked
                ? '<i class="fas fa-lock text-[10px] opacity-70 mr-1.5 fg-sb-dot"></i>'
                : (isAct ? '<span class="fg-sb-dot w-2 h-2 rounded-full bg-emerald-500 mr-1.5 shrink-0"></span>' : '')}
            </a>`;
        }).join('')}

        ${(activeKey !== 'admin' || homeUtilityItem) ? `
        <div class="pt-3.5 mt-3.5 border-t border-white/10 space-y-0.5">
          <div class="fg-sb-section-title px-5 pb-1 text-[10px] font-bold uppercase tracking-widest text-emerald-200/60">Tiện ích nhanh</div>
          ${activeKey !== 'admin' ? `
          <button type="button" onclick="window.FlexChat ? FlexChat.open() : document.getElementById('fg-chat-toggle')?.click()"
            class="fg-nav-item fg-nav-utility w-[calc(100%-0.75rem)] text-left" title="Mở Trợ lý AI FlexGrown">
            <span class="fg-nav-icon text-amber-300"><i class="fas fa-robot"></i></span>
            <span class="fg-sb-text flex-1 truncate">Trợ lý AI FlexGrown</span>
            ${!isLoggedIn ? '<i class="fas fa-lock text-[10px] opacity-70 mr-1.5 fg-sb-dot"></i>' : ''}
          </button>` : ''}
          ${homeUtilityItem ? `
          <a href="${homeUtilityItem.href}" class="fg-nav-item fg-nav-utility" title="Về Trang chủ giới thiệu">
            <span class="fg-nav-icon text-emerald-200/90"><i class="fas ${homeUtilityItem.icon}"></i></span>
            <span class="fg-sb-text flex-1 truncate">${escapeHtml(homeUtilityItem.label)}</span>
          </a>` : ''}
        </div>` : ''}
      </div>

      <!-- User Auth Footer (Click User / Gear -> Bạn & Cài đặt) -->
      <div class="p-3 border-t border-white/10 bg-black/15 shrink-0">
        ${user ? (() => {
          const accHref = _resolveHref('account.html');
          const avHtml = renderAvatarWithBadge(user, { size: 'md', darkSurface: true });
          return `
          <div class="fg-sb-user-row flex items-start gap-2 mb-2.5 px-0.5">
            <a href="${accHref}" class="flex items-center gap-2.5 min-w-0 flex-1 group" title="${escapeHtml(user.name)} · Bạn & Cài đặt">
              ${avHtml}
              <div class="fg-sb-user-meta min-w-0 flex-1">
                <div class="text-xs font-bold text-white group-hover:text-emerald-200 leading-snug break-words line-clamp-2">${escapeHtml(user.name)}</div>
                <div class="mt-0.5 flex flex-wrap items-center gap-1">
                  ${roleBadge(user.role)}
                  ${user.role === 'coach' ? `<span class="px-1.5 py-0.5 rounded-full text-[9px] font-extrabold ${Number(user.reputationScore ?? 90) < 70 ? 'bg-red-500/90 text-white' : 'bg-emerald-400/25 text-emerald-200'}">Uy tín ${Number(user.reputationScore ?? 90)}</span>` : ''}
                </div>
              </div>
            </a>
          </div>
          <button type="button" id="fg-sb-logout"
            class="w-full py-2 px-3 rounded-xl bg-white/10 hover:bg-red-500/80 text-white text-xs font-bold flex items-center justify-center gap-2 transition" title="Đăng xuất">
            <i class="fas fa-sign-out-alt"></i>
            <span class="fg-sb-text">Đăng xuất</span>
          </button>`;
        })() : `
          <div class="space-y-1.5">
            <a href="${loginHref}" class="w-full py-2 px-3 rounded-xl bg-white text-emerald-800 hover:bg-emerald-50 text-xs font-extrabold flex items-center justify-center gap-1.5 transition shadow-sm" title="Đăng nhập">
              <i class="fas fa-sign-in-alt"></i>
              <span class="fg-sb-text">Đăng nhập</span>
            </a>
            <a href="${registerHref}" class="w-full py-2 px-3 rounded-xl bg-white/15 hover:bg-white/25 text-white text-xs font-bold flex items-center justify-center gap-1.5 transition" title="Đăng ký miễn phí">
              <i class="fas fa-user-plus"></i>
              <span class="fg-sb-text">Đăng ký miễn phí</span>
            </a>
          </div>
        `}
      </div>
    `;

    document.getElementById('fg-sb-toggle')?.addEventListener('click', () => {
      document.body.classList.add('fg-sb-animating');
      setTimeout(() => document.body.classList.remove('fg-sb-animating'), 260);
      if (window.innerWidth >= 1024) {
        const next = !document.body.classList.contains('fg-sidebar-collapsed');
        document.documentElement.classList.toggle('fg-sidebar-collapsed', next);
        document.body.classList.toggle('fg-sidebar-collapsed', next);
        localStorage.setItem('fg_sidebar_collapsed', next ? '1' : '0');
        const ic = document.querySelector('#fg-sb-toggle i');
        if (ic) ic.className = `fas ${next ? 'fa-angles-right' : 'fa-angles-left'} text-xs`;
      } else {
        const exp = !sidebar.classList.contains('fg-tablet-expanded');
        sidebar.classList.toggle('fg-tablet-expanded', exp);
        document.body.classList.toggle('fg-sb-open', exp);
        const ic = document.querySelector('#fg-sb-toggle i');
        if (ic) ic.className = `fas ${exp ? 'fa-angles-left' : 'fa-angles-right'} text-xs`;
      }
    });
    sidebar.querySelectorAll('.fg-nav-item').forEach(el => {
      el.addEventListener('click', () => {
        if (window.innerWidth < 1024 && sidebar.classList.contains('fg-tablet-expanded')) {
          _closeTabletSidebar(false);
        }
      });
    });
    _bindSmoothNavLinks(sidebar);

    const doLogout = () => {
      const dest = user && user.role === 'admin' ? adminLoginHref : loginHref;
      FlexAuth.logout(dest);
    };
    document.getElementById('fg-sb-logout')?.addEventListener('click', doLogout);

    // 2. SLIM CONTEXT TOP BAR (Shows active page clearly)
    const slot = document.getElementById('app-navbar');
    if (slot) {
      const _now = new Date();
      const _wd = ['CN', 'Th 2', 'Th 3', 'Th 4', 'Th 5', 'Th 6', 'Th 7'][_now.getDay()];
      const todayFormatted = `${_wd}, ${String(_now.getDate()).padStart(2, '0')}/${String(_now.getMonth() + 1).padStart(2, '0')}/${_now.getFullYear()}`;
      const activeItem = items.find(i => i.key === activeKey);
      slot.innerHTML = `
        <header class="fg-topbar-shell sticky top-0 z-30 w-full max-w-full bg-white/95 backdrop-blur border-b border-slate-200/80 px-3.5 sm:px-6 h-14 flex items-center justify-between gap-2 sm:gap-3">
          <div class="flex items-center gap-2 min-w-0 flex-1">
            <a href="${_resolveHref('index.html')}" class="md:hidden inline-flex items-center gap-1.5 font-extrabold text-base text-slate-900 shrink-0" aria-label="FlexGrown Trang chủ">
              <span class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-600 inline-flex items-center justify-center"><i class="fas fa-heartbeat"></i></span>
              <span class="hidden sm:inline">Flex<span class="text-emerald-500">Grown</span></span>
            </a>
            <span class="hidden sm:inline md:hidden text-slate-300">/</span>
            <div class="flex items-center gap-2 min-w-0 flex-1">
              <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-emerald-500 text-white text-xs shadow-sm shrink-0">
                <i class="fas ${activeItem ? activeItem.icon : 'fa-heartbeat'}"></i>
              </span>
              <span class="text-[13px] sm:text-sm font-extrabold text-slate-800 truncate">${escapeHtml(_pageTitleByKey(activeKey))}</span>
            </div>
          </div>

          <div class="flex items-center gap-1.5 sm:gap-2.5 shrink-0">
            <span class="hidden xl:inline text-xs font-medium text-slate-500 whitespace-nowrap"><i class="far fa-calendar mr-1 text-emerald-500"></i>${escapeHtml(todayFormatted)}</span>
            ${user ? (() => {
              const accHref = _resolveHref('account.html');
              const profHref = _resolveHref('profile.html');
              const homeHref = _resolveHref('index.html');
              const miniAv = renderAvatarWithBadge(user, { size: 'xs', darkSurface: false });
              return `
              <div class="fg-dd-wrap relative shrink-0" id="fg-topbar-user-dd">
                <button type="button" class="fg-dd-trigger flex items-center gap-2 h-9 px-2 sm:px-2.5 rounded-xl hover:bg-slate-100 border border-transparent hover:border-slate-200/80 transition"
                  aria-haspopup="menu" aria-expanded="false" title="${escapeHtml(user.name)} · Tài khoản &amp; Cài đặt">
                  ${miniAv}
                  <span class="hidden sm:inline text-xs font-bold text-slate-700 max-w-[190px] md:max-w-[260px] lg:max-w-[340px] xl:max-w-none truncate">${escapeHtml(user.name)}</span>
                  <i class="fas fa-gear text-[11px] text-slate-400"></i>
                  <i class="fas fa-chevron-down text-[9px] text-slate-400"></i>
                </button>
                <div class="fg-dd-panel fg-dd-origin-tr absolute right-0 top-full pt-2 w-60 z-50" role="menu">
                  <div class="bg-white rounded-2xl shadow-xl border border-slate-200/80 py-2 overflow-hidden">
                    <div class="px-4 py-2.5 border-b border-slate-100">
                      <div class="text-xs font-extrabold text-slate-900 break-words leading-snug">${escapeHtml(user.name)}</div>
                      <div class="text-[11px] text-slate-500 mt-0.5">${user.role === 'admin' ? 'Quản trị viên hệ thống' : user.role === 'coach' ? 'Huấn luyện viên (Coach / PT)' : 'Thành viên FlexGrown'}</div>
                    </div>
                    <a href="${accHref}" role="menuitem" class="min-h-[40px] px-4 flex items-center gap-2.5 text-xs font-bold text-slate-700 hover:bg-emerald-50 hover:text-emerald-700 transition">
                      <i class="fas fa-circle-user w-4 text-emerald-600"></i><span>Bạn &amp; Hồ sơ cá nhân</span>
                    </a>
                    <a href="${accHref}#settings" role="menuitem" class="min-h-[40px] px-4 flex items-center gap-2.5 text-xs font-bold text-slate-700 hover:bg-emerald-50 hover:text-emerald-700 transition">
                      <i class="fas fa-gear w-4 text-slate-500"></i><span>Cài đặt &amp; Bảo mật</span>
                    </a>
                    ${user.role !== 'admin' ? `
                    <a href="${profHref}" role="menuitem" class="min-h-[40px] px-4 flex items-center gap-2.5 text-xs font-semibold text-slate-700 hover:bg-emerald-50 hover:text-emerald-700 transition">
                      <i class="fas fa-heart-pulse w-4 text-cyan-600"></i><span>Chỉ số &amp; Mục tiêu</span>
                    </a>` : ''}
                    <a href="${homeHref}" role="menuitem" class="min-h-[38px] px-4 flex items-center gap-2.5 text-xs font-medium text-slate-500 hover:bg-slate-50 hover:text-slate-800 transition">
                      <i class="fas fa-house w-4 text-slate-400"></i><span>Về Trang chủ</span>
                    </a>
                    <hr class="my-1 border-slate-100">
                    <button type="button" id="fg-top-logout" role="menuitem" class="w-full min-h-[40px] px-4 flex items-center gap-2.5 text-xs font-extrabold text-red-600 hover:bg-red-50 transition">
                      <i class="fas fa-sign-out-alt w-4"></i><span>Đăng xuất</span>
                    </button>
                  </div>
                </div>
              </div>`;
            })() : `
              <a href="${loginHref}" class="h-9 px-3.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold inline-flex items-center justify-center whitespace-nowrap">Đăng nhập</a>
            `}
          </div>
        </header>`;
      document.getElementById('fg-top-logout')?.addEventListener('click', doLogout);
      initDropdowns(slot);
    }

    // 3. FIXED BOTTOM DOCK (Smartphone < 768px – strictly 5 crisp items fitting 375px cleanly with ZERO hidden overflow!)
    let bottomBar = document.getElementById('fg-mobile-bottom-nav');
    if (!bottomBar) {
      bottomBar = document.createElement('nav');
      bottomBar.id = 'fg-mobile-bottom-nav';
      bottomBar.setAttribute('aria-label', 'Điều hướng di động cố định');
      document.body.appendChild(bottomBar);
    }
    bottomBar.className = 'md:hidden fg-bottom-dock';
    const mobileKeys = role === 'admin'
      ? ['admin', 'workouts', 'nutrition', 'account', 'home']
      : role === 'coach'
        ? ['coach', 'tracking', 'nutrition', 'workouts', 'account']
        : ['tracking', 'nutrition', 'workouts', 'profile', 'account'];
    const mobileItems = mobileKeys.map(k => items.find(x => x.key === k)).filter(Boolean);

    bottomBar.innerHTML = `
      <div class="grid grid-cols-5 items-stretch max-w-xl mx-auto">
        ${mobileItems.map(it => {
          const isAct = it.key === activeKey;
          const isLocked = it.requiresAuth && !isLoggedIn;
          return `
            <a href="${it.href}" class="fg-bottom-item ${isAct ? 'fg-bottom-active' : ''}">
              <span class="fg-bottom-icon-pill relative">
                <i class="fas ${it.icon}"></i>
                ${isLocked ? '<i class="fas fa-lock text-[8px] absolute -top-0.5 -right-0.5 bg-amber-400 text-slate-900 rounded-full w-3.5 h-3.5 flex items-center justify-center"></i>' : ''}
              </span>
              <span class="truncate max-w-[66px]">${escapeHtml(it.shortLabel || it.label)}</span>
            </a>`;
        }).join('')}
      </div>
    `;
    _bindSmoothNavLinks(bottomBar);
    _startWaterReminderEngine();
  }

  /* ---------- Format Number ---------- */
  function formatNumber(n, decimals = 0) {
    const num = Number(n) || 0;
    return new Intl.NumberFormat('vi-VN', {
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals
    }).format(num);
  }

  /* ---------- Unified Vietnamese Date Formatting (dd/MM/yyyy) ---------- */
  function formatDateVN(val) {
    if (!val) return '';
    const s = String(val).trim();
    if (/^\d{2}\/\d{2}\/\d{4}$/.test(s)) return s;
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) return `${m[3]}/${m[2]}/${m[1]}`;
    const d = new Date(s);
    if (!isNaN(d.getTime())) {
      return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`;
    }
    return s;
  }

  function formatDateTimeVN(val) {
    if (!val) return '';
    const s = String(val).trim();
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2})/);
    if (m) return `${m[3]}/${m[2]}/${m[1]} ${m[4]}`;
    return formatDateVN(s);
  }

  function parseDateVN(str) {
    if (!str) return '';
    const s = String(str).trim();
    let y, mo, da;
    const mVN = s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
    const mISO = s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (mVN) {
      da = parseInt(mVN[1], 10);
      mo = parseInt(mVN[2], 10);
      y = parseInt(mVN[3], 10);
    } else if (mISO) {
      y = parseInt(mISO[1], 10);
      mo = parseInt(mISO[2], 10);
      da = parseInt(mISO[3], 10);
    } else {
      return '';
    }
    if (y < 1900 || y > 2100 || mo < 1 || mo > 12 || da < 1 || da > 31) return '';
    const dt = new Date(y, mo - 1, da);
    if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== da) return '';
    return `${y}-${String(mo).padStart(2, '0')}-${String(da).padStart(2, '0')}`;
  }

  /* Locale-independent dd/MM/yyyy Date Input with visual Calendar Picker */
  function initDateVN(inputOrId, { onChange } = {}) {
    const input = typeof inputOrId === 'string' ? document.getElementById(inputOrId) : inputOrId;
    if (!input || input.dataset.fgDateInit === '1') return;
    input.dataset.fgDateInit = '1';
    input.type = 'text';
    input.placeholder = 'dd/MM/yyyy';
    input.maxLength = 10;
    input.inputMode = 'numeric';
    input.autocomplete = 'off';

    const wrap = document.createElement('div');
    // Inherit explicit width classes (e.g. w-36, w-[9.5rem], sm:w-40) from input so flex date groups stay aligned
    const widthClasses = [...input.classList].filter(c => /^(?:(?:sm|md|lg|xl):)?w-(?!full$|auto$)/.test(c));
    if (widthClasses.length) {
      widthClasses.forEach(c => input.classList.remove(c));
      input.classList.add('w-full');
      wrap.className = `relative flex items-center shrink-0 ${widthClasses.join(' ')}`;
    } else {
      wrap.className = 'relative flex items-center w-full';
    }
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    if (!input.classList.contains('pr-10')) input.classList.add('pr-10');

    const picker = document.createElement('input');
    picker.type = 'date';
    picker.tabIndex = -1;
    picker.setAttribute('aria-hidden', 'true');
    picker.className = 'sr-only';
    picker.style.cssText = 'position:absolute;right:0;top:0;width:36px;height:100%;opacity:0;pointer-events:none;';
    wrap.appendChild(picker);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.title = 'Chọn ngày từ lịch (dd/MM/yyyy)';
    btn.setAttribute('aria-label', 'Chọn ngày từ lịch');
    btn.className = 'absolute right-0 top-1/2 -translate-y-1/2 w-9 h-9 inline-flex items-center justify-center rounded-lg text-slate-400 hover:text-emerald-600 transition';
    btn.innerHTML = '<i class="far fa-calendar-days text-sm"></i>';
    wrap.appendChild(btn);

    input._fgPicker = picker;

    btn.addEventListener('click', () => {
      if (input.dataset.iso) picker.value = input.dataset.iso;
      if (typeof picker.showPicker === 'function') {
        try { picker.showPicker(); return; } catch {}
      }
      picker.style.pointerEvents = 'auto';
      picker.focus();
      picker.click();
      setTimeout(() => { picker.style.pointerEvents = 'none'; }, 200);
    });

    picker.addEventListener('change', () => {
      if (!picker.value) return;
      input.dataset.iso = picker.value;
      input.value = formatDateVN(picker.value);
      if (typeof onChange === 'function') onChange(picker.value);
    });

    input.addEventListener('input', () => {
      const digits = input.value.replace(/\D/g, '').slice(0, 8);
      let out = digits;
      if (digits.length > 4) out = `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}`;
      else if (digits.length > 2) out = `${digits.slice(0, 2)}/${digits.slice(2)}`;
      if (input.value !== out) input.value = out;
      if (digits.length === 8) {
        const iso = parseDateVN(out);
        if (iso) {
          input.dataset.iso = iso;
          picker.value = iso;
          input.classList.remove('error');
          if (typeof onChange === 'function') onChange(iso);
        } else {
          input.classList.add('error');
        }
      } else if (digits.length === 0) {
        input.dataset.iso = '';
        picker.value = '';
        input.classList.remove('error');
      }
    });

    input.addEventListener('blur', () => {
      if (!input.value.trim()) {
        input.dataset.iso = '';
        input.classList.remove('error');
        return;
      }
      const iso = parseDateVN(input.value);
      if (iso) {
        input.dataset.iso = iso;
        input.value = formatDateVN(iso);
        picker.value = iso;
        input.classList.remove('error');
      } else {
        input.classList.add('error');
      }
    });
  }

  function setDateIso(id, iso) {
    const el = document.getElementById(id);
    if (!el) return;
    const clean = parseDateVN(iso || '');
    el.dataset.iso = clean;
    el.value = clean ? formatDateVN(clean) : '';
    el.classList.remove('error');
    if (el._fgPicker) el._fgPicker.value = clean;
  }

  function getDateIso(id) {
    const el = document.getElementById(id);
    if (!el) return '';
    const raw = el.value.trim();
    if (!raw) return '';
    // Strictly return '' on invalid date text — NEVER silently fall back to stale el.dataset.iso!
    return parseDateVN(raw);
  }

  /* ---------- Coach Public Visual Profile, Directory & Lightbox Modals ---------- */
  const _COACH_CAT_META = {
    physique_recent:  { label: 'Physique 1 tuần gần đây', icon: 'fa-person-running', badge: 'bg-emerald-100 text-emerald-800 border-emerald-200' },
    certificate:      { label: 'Chứng chỉ & Bằng cấp',    icon: 'fa-award',          badge: 'bg-amber-100 text-amber-800 border-amber-200' },
    training_journey: { label: 'Hành trình tập luyện',    icon: 'fa-fire',           badge: 'bg-purple-100 text-purple-800 border-purple-200' },
    coaching_1on1:    { label: 'Kèm tập 1-1 học viên',    icon: 'fa-people-arrows',  badge: 'bg-sky-100 text-sky-800 border-sky-200' }
  };

  let _coachProfileCache = null;

  function _resolveMediaUrl(rawUrl) {
    return _resolveAvatarUrl(rawUrl);
  }

  function openImageLightbox(url, title = '', caption = '') {
    let lb = document.getElementById('fg-image-lightbox');
    if (!lb) {
      lb = document.createElement('div');
      lb.id = 'fg-image-lightbox';
      document.body.appendChild(lb);
    }
    lb.className = '';
    lb.innerHTML = `
      <div class="fixed inset-0 z-[120] bg-slate-950/90 backdrop-blur-sm flex items-center justify-center p-4" onclick="if(event.target===this) document.getElementById('fg-image-lightbox').classList.add('hidden')">
        <div class="max-w-4xl w-full bg-slate-900 rounded-3xl overflow-hidden border border-white/15 shadow-2xl">
          <div class="flex items-center justify-between gap-3 px-5 py-3.5 border-b border-white/10 text-white">
            <div class="min-w-0">
              <div class="font-extrabold text-sm sm:text-base truncate">${escapeHtml(title || 'Xem ảnh chi tiết')}</div>
              ${caption ? `<div class="text-xs text-slate-300 truncate mt-0.5">${escapeHtml(caption)}</div>` : ''}
            </div>
            <button type="button" aria-label="Đóng" onclick="document.getElementById('fg-image-lightbox').classList.add('hidden')"
              class="w-9 h-9 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center shrink-0">
              <i class="fas fa-times"></i>
            </button>
          </div>
          <div class="bg-black flex items-center justify-center max-h-[78vh] overflow-hidden">
            <img src="${escapeHtml(_resolveMediaUrl(url))}" alt="${escapeHtml(title)}" class="max-w-full max-h-[78vh] object-contain">
          </div>
        </div>
      </div>`;
  }

  function _renderCoachProfileMediaCards(filterCat = 'all') {
    const box = document.getElementById('fg-cp-media-grid');
    if (!box || !_coachProfileCache) return;
    const list = (_coachProfileCache.media || []).filter(m => filterCat === 'all' || m.category === filterCat);

    document.querySelectorAll('.fg-cp-cat-btn').forEach(b => {
      const on = b.getAttribute('data-cp-cat') === filterCat;
      b.className = on
        ? 'fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-extrabold bg-indigo-600 text-white shadow-xs whitespace-nowrap'
        : 'fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100/75 text-slate-600 hover:bg-indigo-50 whitespace-nowrap';
    });
    syncTabGlider('fg-cp-cat-track');

    if (!list.length) {
      box.innerHTML = '<div class="col-span-full py-10 text-center text-xs text-slate-400 bg-slate-50 rounded-2xl border border-dashed border-slate-200">Coach chưa đăng tải ảnh ở danh mục này.</div>';
      return;
    }

    box.innerHTML = list.map((m, idx) => {
      const meta = _COACH_CAT_META[m.category] || { label: m.category, icon: 'fa-image', badge: 'bg-slate-100 text-slate-700' };
      const imgUrl = _resolveMediaUrl(m.imageUrl);
      const dateStr = m.capturedDate ? formatDateVN(m.capturedDate) : '';
      return `
        <div class="group bg-white rounded-2xl border border-slate-200/80 overflow-hidden shadow-xs hover:shadow-md hover:border-indigo-300 transition flex flex-col">
          <button type="button" data-lb-idx="${idx}" onclick="FlexUI._openCoachMediaByIndex(${m.id})" class="relative aspect-[4/3] bg-slate-100 overflow-hidden text-left w-full">
            <img src="${escapeHtml(imgUrl)}" alt="${escapeHtml(m.title)}" onerror="FlexUI.handleImgError(this)" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
            <div class="absolute top-2.5 left-2.5 flex flex-wrap gap-1.5">
              <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold border shadow-xs backdrop-blur bg-white/90 text-slate-900">
                <i class="fas ${meta.icon} mr-1 text-indigo-600"></i>${escapeHtml(meta.label)}
              </span>
              ${m.isRecentWeek ? '<span class="px-2 py-1 rounded-full text-[10px] font-extrabold bg-emerald-600 text-white shadow-xs">Cập nhật tuần này</span>' : ''}
            </div>
            <span class="absolute bottom-2.5 right-2.5 w-8 h-8 rounded-full bg-black/55 text-white text-xs flex items-center justify-center opacity-0 group-hover:opacity-100 transition">
              <i class="fas fa-magnifying-glass-plus"></i>
            </span>
          </button>
          <div class="p-3.5 space-y-1 flex-1 flex flex-col justify-between">
            <div>
              <div class="font-extrabold text-sm text-slate-900 leading-snug">${escapeHtml(m.title)}</div>
              ${m.caption ? `<p class="text-xs text-slate-500 mt-1 leading-relaxed">${escapeHtml(m.caption)}</p>` : ''}
            </div>
            ${dateStr ? `<div class="text-[11px] text-slate-400 font-semibold pt-2"><i class="far fa-calendar mr-1"></i>Chụp ngày ${escapeHtml(dateStr)}</div>` : ''}
          </div>
        </div>`;
    }).join('');
  }

  function _openCoachMediaByIndex(mediaId) {
    if (!_coachProfileCache) return;
    const hit = (_coachProfileCache.media || []).find(x => Number(x.id) === Number(mediaId));
    if (hit) openImageLightbox(hit.imageUrl, hit.title, hit.caption || '');
  }

  async function openCoachProfileModal(coachId) {
    let wrap = document.getElementById('fg-coach-profile-modal');
    if (!wrap) {
      wrap = document.createElement('div');
      wrap.id = 'fg-coach-profile-modal';
      document.body.appendChild(wrap);
    }
    wrap.className = '';
    wrap.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-coach-profile-modal').classList.add('hidden')">
        <div class="modal-content max-w-4xl w-full mx-3 sm:mx-4 max-h-[90vh] overflow-y-auto">
          <div class="py-12 text-center text-slate-500 text-sm"><i class="fas fa-spinner fa-spin text-2xl text-indigo-600 mb-2 block"></i>Đang tải Hồ sơ năng lực Coach...</div>
        </div>
      </div>`;

    const res = await FlexAPI.get('/coach_profile.php?coachId=' + encodeURIComponent(coachId));
    if (!res.ok) {
      wrap.classList.add('hidden');
      toast(res.error || 'Không tải được hồ sơ Coach.', 'error');
      return;
    }

    _coachProfileCache = res;
    const c = res.coach;
    const st = res.stats || {};
    const cc = st.categoryCounts || {};
    const rep = Number(c.reputationScore ?? 90);
    const repBarColor = rep >= 80 ? 'bg-emerald-400' : rep >= 70 ? 'bg-amber-400' : 'bg-red-500';
    const physiquePhoto = (res.media || []).find(m => m.category === 'physique_recent');
    const avatarUser = { ...c, avatarUrl: c.avatarUrl || (physiquePhoto ? physiquePhoto.imageUrl : null) };

    wrap.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-coach-profile-modal').classList.add('hidden')">
        <div class="modal-content max-w-4xl w-full mx-3 sm:mx-4 max-h-[90vh] overflow-y-auto p-0 overflow-x-hidden">
          <!-- Hero Header -->
          <div class="bg-gradient-to-r from-indigo-900 via-indigo-800 to-emerald-800 text-white p-5 sm:p-6 relative">
            <button type="button" aria-label="Đóng" onclick="document.getElementById('fg-coach-profile-modal').classList.add('hidden')"
              class="absolute top-4 right-4 w-9 h-9 rounded-full bg-white/15 hover:bg-white/25 text-white flex items-center justify-center">
              <i class="fas fa-times"></i>
            </button>
            <div class="flex flex-col sm:flex-row sm:items-center gap-4 pr-10">
              ${renderAvatarWithBadge(avatarUser, { size: 'xl', darkSurface: true })}
              <div class="min-w-0 flex-1 space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="px-2.5 py-0.5 rounded-full bg-amber-400 text-slate-950 text-[11px] font-extrabold"><i class="fas fa-crown mr-1"></i>Coach / PT Chính thức</span>
                  <span class="px-2.5 py-0.5 rounded-full bg-white/15 text-emerald-200 text-[11px] font-extrabold"><i class="fas fa-calendar-check mr-1"></i>${c.experienceYears} năm kinh nghiệm</span>
                  <span class="px-2.5 py-0.5 rounded-full bg-white/15 text-amber-200 text-[11px] font-extrabold"><i class="fas fa-shield-halved mr-1"></i>Uy tín ${rep}/100</span>
                </div>
                <h3 class="text-xl sm:text-2xl font-extrabold truncate">${escapeHtml(c.name)}</h3>
                <p class="text-xs sm:text-sm text-indigo-100">${escapeHtml(c.specialty || 'Huấn luyện thể hình & dinh dưỡng')}</p>
              </div>
            </div>

            <!-- Reputation Progress Strip -->
            <div class="mt-4 pt-3 border-t border-white/15 grid sm:grid-cols-12 gap-3 items-center">
              <div class="sm:col-span-7">
                <div class="flex justify-between text-[11px] font-bold mb-1">
                  <span>Thanh Uy Tín Coach</span>
                  <span class="text-amber-300">${rep}/100 điểm ${c.acceptingStudentsLocked ? '(Tạm khóa nhận HV mới)' : '(Đủ chuẩn)'}</span>
                </div>
                <div class="h-2 rounded-full bg-black/25 overflow-hidden">
                  <div class="h-full ${repBarColor} rounded-full" style="width:${Math.max(4, Math.min(100, rep))}%"></div>
                </div>
              </div>
              <div class="sm:col-span-5 flex flex-wrap sm:justify-end gap-2 text-[11px] font-bold">
                <span class="px-2.5 py-1 rounded-lg bg-white/10"><i class="fas fa-users mr-1 text-emerald-300"></i>${st.students || 0} học viên</span>
                <span class="px-2.5 py-1 rounded-lg bg-white/10"><i class="fas fa-images mr-1 text-amber-300"></i>${st.totalPhotos || 0} ảnh thực tế</span>
                ${c.socialLink ? `<a href="${escapeHtml(c.socialLink)}" target="_blank" rel="noopener noreferrer" class="px-2.5 py-1 rounded-lg bg-white/20 hover:bg-white/30 text-white"><i class="fas fa-arrow-up-right-from-square mr-1"></i>Kênh MXH</a>` : ''}
              </div>
            </div>
          </div>

          <!-- Body -->
          <div class="p-5 sm:p-6 space-y-5">
            ${(c.bioText || c.coachingPackage) ? `
              <div class="grid md:grid-cols-2 gap-3">
                ${c.bioText ? `<div class="rounded-2xl bg-slate-50 border border-slate-200/80 p-3.5 text-xs text-slate-700"><div class="font-extrabold text-slate-900 mb-1"><i class="fas fa-user-check text-indigo-600 mr-1"></i>Giới thiệu</div>${escapeHtml(c.bioText)}</div>` : ''}
                ${c.coachingPackage ? `<div class="rounded-2xl bg-emerald-50/70 border border-emerald-200 p-3.5 text-xs text-emerald-900"><div class="font-extrabold text-emerald-950 mb-1"><i class="fas fa-tags text-emerald-600 mr-1"></i>Gói Coaching &amp; Định giá minh bạch</div>${escapeHtml(c.coachingPackage)}</div>` : ''}
              </div>` : ''}

            <!-- 4 Category Filter Bar -->
            <div class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h4 class="font-extrabold text-sm sm:text-base text-slate-900"><i class="fas fa-photo-film text-indigo-600 mr-1.5"></i>Minh chứng &amp; Hồ sơ năng lực trực quan</h4>
                <span class="text-[11px] text-slate-400">Bấm vào ảnh để phóng to rõ nét</span>
              </div>
              <div id="fg-cp-cat-track" data-fg-glider class="flex gap-1.5 overflow-x-auto fg-no-scrollbar fg-scroll-fade pb-1">
                <button type="button" data-cp-cat="all" onclick="FlexUI._filterCoachProfileMedia('all')" class="fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-extrabold bg-indigo-600 text-white whitespace-nowrap">Tất cả (${st.totalPhotos || 0})</button>
                <button type="button" data-cp-cat="physique_recent" onclick="FlexUI._filterCoachProfileMedia('physique_recent')" class="fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100/75 text-slate-600 whitespace-nowrap">💪 Physique 1 tuần (${cc.physique_recent || 0})</button>
                <button type="button" data-cp-cat="certificate" onclick="FlexUI._filterCoachProfileMedia('certificate')" class="fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100/75 text-slate-600 whitespace-nowrap">🏅 Chứng chỉ &amp; Bằng cấp (${cc.certificate || 0})</button>
                <button type="button" data-cp-cat="training_journey" onclick="FlexUI._filterCoachProfileMedia('training_journey')" class="fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100/75 text-slate-600 whitespace-nowrap">🔥 Hành trình tập (${cc.training_journey || 0})</button>
                <button type="button" data-cp-cat="coaching_1on1" onclick="FlexUI._filterCoachProfileMedia('coaching_1on1')" class="fg-cp-cat-btn px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100/75 text-slate-600 whitespace-nowrap">🤝 Kèm 1-1 học viên (${cc.coaching_1on1 || 0})</button>
              </div>
            </div>

            <div id="fg-cp-media-grid" class="grid sm:grid-cols-2 gap-4"></div>
          </div>
        </div>
      </div>`;

    _renderCoachProfileMediaCards('all');
    initScrollFade(wrap);
    initTabGliders(wrap);
  }

  async function openCoachDirectoryModal() {
    let wrap = document.getElementById('fg-coach-dir-modal');
    if (!wrap) {
      wrap = document.createElement('div');
      wrap.id = 'fg-coach-dir-modal';
      document.body.appendChild(wrap);
    }
    wrap.className = '';
    wrap.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-coach-dir-modal').classList.add('hidden')">
        <div class="modal-content max-w-4xl w-full mx-3 sm:mx-4 max-h-[90vh] overflow-y-auto">
          <div class="py-10 text-center text-slate-500 text-sm"><i class="fas fa-spinner fa-spin text-2xl text-indigo-600 mb-2 block"></i>Đang tải đội ngũ Coach / PT...</div>
        </div>
      </div>`;

    const res = await FlexAPI.get('/coach_profile.php');
    if (!res.ok) {
      wrap.classList.add('hidden');
      toast(res.error || 'Không tải được danh sách Coach.', 'error');
      return;
    }
    const list = res.coaches || [];
    wrap.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-coach-dir-modal').classList.add('hidden')">
        <div class="modal-content max-w-4xl w-full mx-3 sm:mx-4 max-h-[90vh] overflow-y-auto space-y-5">
          <div class="flex items-start justify-between gap-3">
            <div>
              <h3 class="text-lg sm:text-xl font-extrabold text-slate-900 flex items-center gap-2">
                <i class="fas fa-chalkboard-user text-indigo-600"></i> Đội ngũ Coach / PT Thực chiến (Hồ sơ minh bạch)
              </h3>
              <p class="text-xs text-slate-500 mt-0.5">Xem trực tiếp ảnh Physique cập nhật trong tuần, Chứng chỉ bằng cấp, Hành trình tập luyện &amp; Ảnh kèm 1-1 học viên.</p>
            </div>
            <button type="button" aria-label="Đóng" onclick="document.getElementById('fg-coach-dir-modal').classList.add('hidden')" class="w-9 h-9 rounded-full inline-flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 shrink-0"><i class="fas fa-times text-lg"></i></button>
          </div>

          <div class="grid md:grid-cols-2 gap-4">
            ${list.length ? list.map(c => {
              const thumbs = (c.previewPhotos || []).slice(0, 4);
              const firstPhy = thumbs.find(t => t.category === 'physique_recent') || thumbs[0];
              const avUser = { ...c, avatarUrl: c.avatarUrl || (firstPhy ? firstPhy.imageUrl : null) };
              return `
                <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-xs hover:border-indigo-300 hover:shadow-md transition flex flex-col justify-between">
                  <div class="p-4 space-y-3">
                    <div class="flex items-center gap-3">
                      ${renderAvatarWithBadge(avUser, { size: 'lg' })}
                      <div class="min-w-0 flex-1">
                        <div class="font-extrabold text-slate-900 truncate">${escapeHtml(c.name)}</div>
                        <div class="text-xs text-indigo-700 font-semibold truncate">${escapeHtml(c.specialty || 'Coach / PT')}</div>
                        <div class="flex flex-wrap gap-1.5 mt-1">
                          <span class="badge bg-emerald-100 text-emerald-800 text-[10px]"><i class="fas fa-shield-halved mr-0.5"></i>Uy tín ${c.reputationScore}/100</span>
                          <span class="badge bg-slate-100 text-slate-700 text-[10px]">${c.experienceYears} năm KN</span>
                          <span class="badge bg-amber-100 text-amber-800 text-[10px]">${c.totalPhotos} ảnh thực tế</span>
                        </div>
                      </div>
                    </div>

                    ${thumbs.length ? `
                      <div class="grid grid-cols-4 gap-1.5">
                        ${thumbs.map(t => `
                          <div class="relative aspect-square rounded-xl overflow-hidden border border-slate-200 bg-slate-100" title="${escapeHtml(t.title)}">
                            <img src="${escapeHtml(_resolveMediaUrl(t.imageUrl))}" alt="${escapeHtml(t.title)}" onerror="FlexUI.handleImgError(this)" class="w-full h-full object-cover">
                          </div>`).join('')}
                      </div>` : '<div class="text-[11px] text-slate-400 italic">Chưa đăng ảnh hồ sơ.</div>'}

                    ${c.coachingPackage ? `<p class="text-xs text-slate-600 line-clamp-2">${escapeHtml(c.coachingPackage)}</p>` : ''}
                  </div>
                  <div class="px-4 pb-4">
                    <button type="button" onclick="document.getElementById('fg-coach-dir-modal').classList.add('hidden'); FlexUI.openCoachProfileModal(${c.id});"
                      class="w-full py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-extrabold shadow-sm transition">
                      <i class="fas fa-images mr-1.5"></i>Xem full Physique, Chứng chỉ &amp; Ảnh kèm 1-1 →
                    </button>
                  </div>
                </div>`;
            }).join('') : '<div class="col-span-full text-center py-8 text-xs text-slate-400">Hiện chưa có Coach nào đạt chuẩn công khai.</div>'}
          </div>
        </div>
      </div>`;
  }

  /* ---------- Scroll Reveal ---------- */
  function initScrollReveal() {
    const els = document.querySelectorAll('[data-reveal]');
    if (!els.length) return;
    const observer = new IntersectionObserver((entries) => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          entry.target.classList.add('animate-fade-in-up');
          observer.unobserve(entry.target);
        }
      });
    }, { threshold: 0.1 });
    els.forEach(el => {
      el.style.opacity = '0';
      observer.observe(el);
    });
  }

  /* ---------- Tablet Sidebar Helper, Global Modal Esc/Scroll-Lock & Scroll-Fade ---------- */
  function _closeTabletSidebar(restoreFocus = false) {
    const sidebar = document.getElementById('fg-sidebar');
    if (sidebar) sidebar.classList.remove('fg-tablet-expanded');
    document.body.classList.remove('fg-sb-open');
    const ic = document.querySelector('#fg-sb-toggle i');
    if (ic && window.innerWidth < 1024) ic.className = 'fas fa-angles-right text-xs';
    if (restoreFocus) document.getElementById('fg-sb-toggle')?.focus();
  }

  function _isVisibleEl(el) {
    if (!el || !el.isConnected) return false;
    let cur = el;
    while (cur && cur !== document.body && cur !== document.documentElement) {
      if (cur.classList && cur.classList.contains('hidden')) return false;
      cur = cur.parentElement;
    }
    return el.getClientRects().length > 0;
  }

  function _getOpenModalOverlays() {
    const nodes = document.querySelectorAll('.modal-overlay, #fg-image-lightbox > div');
    return [...nodes].filter(_isVisibleEl);
  }

  function _syncModalScrollLock() {
    const hasOpen = _getOpenModalOverlays().length > 0;
    if (document.documentElement.classList.contains('fg-modal-open') !== hasOpen) {
      document.documentElement.classList.toggle('fg-modal-open', hasOpen);
    }
  }

  function _closeTopmostModal() {
    const open = _getOpenModalOverlays();
    if (!open.length) return false;
    const top = open[open.length - 1];
    // Prefer clicking explicit close/cancel button inside modal so any page cleanup runs
    const closeBtn = top.querySelector('#fg-cfm-cancel, button[aria-label="Đóng"], button[data-modal-close]')
      || [...top.querySelectorAll('button')].find(b => b.querySelector('.fa-times, .fa-xmark'));
    if (closeBtn) {
      closeBtn.click();
      return true;
    }
    const wrap = top.parentElement;
    if (wrap && wrap !== document.body && wrap.id) {
      wrap.classList.add('hidden');
    } else {
      top.classList.add('hidden');
    }
    _syncModalScrollLock();
    return true;
  }

  function initScrollFade(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    const els = scope.querySelectorAll('.fg-scroll-fade');
    if (!els.length) return;
    const prefersReduced = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    els.forEach(el => {
      const sync = () => {
        const maxScroll = el.scrollWidth - el.clientWidth;
        if (maxScroll <= 2) {
          el.classList.add('is-start', 'is-end');
          el.classList.remove('is-scrolled');
        } else {
          const atStart = el.scrollLeft <= 2;
          const atEnd = el.scrollLeft >= maxScroll - 2;
          el.classList.toggle('is-start', atStart);
          el.classList.toggle('is-scrolled', !atStart);
          el.classList.toggle('is-end', atEnd);
        }
      };

      const isTableWrap = el.classList.contains('fg-table-scroll') || !!el.querySelector('table');
      // Pure horizontal scrollLeft centering: NEVER call scrollIntoView() because scrollIntoView yanks vertical window scroll!
      const centerActiveHorizontally = (smooth) => {
        if (isTableWrap) return;
        const maxScroll = el.scrollWidth - el.clientWidth;
        if (maxScroll <= 2) return;
        const active = el.querySelector('[aria-selected="true"], .active, .fg-tab-active, .bg-slate-900, .bg-emerald-600, .bg-indigo-600');
        if (!active) return;
        const elRect = el.getBoundingClientRect();
        const actRect = active.getBoundingClientRect();
        const delta = (actRect.left - elRect.left) - (elRect.width / 2 - actRect.width / 2);
        const targetLeft = Math.max(0, Math.min(maxScroll, el.scrollLeft + delta));
        if (Math.abs(el.scrollLeft - targetLeft) <= 2) return;
        el.scrollTo({
          left: targetLeft,
          behavior: (!smooth || prefersReduced()) ? 'auto' : 'smooth'
        });
      };

      if (el.dataset.fgFadeInit !== '1') {
        el.dataset.fgFadeInit = '1';
        el.addEventListener('scroll', sync, { passive: true });
        if (typeof ResizeObserver !== 'undefined') {
          const ro = new ResizeObserver(sync);
          ro.observe(el);
        } else {
          window.addEventListener('resize', sync, { passive: true });
        }
        // Only horizontally center when the user actually clicks a tab inside this strip (never on background mutations!)
        if (!isTableWrap) {
          el.addEventListener('click', (ev) => {
            if (ev.target.closest('button, a')) {
              requestAnimationFrame(() => {
                centerActiveHorizontally(true);
                sync();
              });
            }
          });
        }
      }

      requestAnimationFrame(() => {
        centerActiveHorizontally(false);
        sync();
      });
    });
  }

  // Global keyboard / resize / modal observer hooks (bound once)
  if (!window._fgUiGlobalBound) {
    window._fgUiGlobalBound = true;
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      if (_closeTopmostModal()) {
        e.preventDefault();
        return;
      }
      if (document.body.classList.contains('fg-sb-open')) {
        _closeTabletSidebar(true);
        e.preventDefault();
        return;
      }
      document.querySelectorAll('.fg-dd-wrap.is-open').forEach(dd => {
        dd.classList.remove('is-open');
        dd.querySelector('[aria-expanded]')?.setAttribute('aria-expanded', 'false');
      });
    });

    window.addEventListener('resize', () => {
      if ((window.innerWidth < 768 || window.innerWidth >= 1024) && document.body.classList.contains('fg-sb-open')) {
        _closeTabletSidebar(false);
      }
    }, { passive: true });

    const bootObservers = () => {
      if (!document.body) return;
      _syncModalScrollLock();
      initScrollFade(document);
      initDropdowns(document);
      initTabGliders(document);
      initSearchExpand(document);
      initVelocityTilt(document);
      if (typeof MutationObserver !== 'undefined') {
        let rafPending = false;
        const isModalRelated = (node) => {
          if (!node || node.nodeType !== 1) return false;
          if (node.id === 'fg-image-lightbox' || node.classList?.contains('modal-overlay')) return true;
          return !!(node.querySelector && node.querySelector('.modal-overlay, #fg-image-lightbox'));
        };
        const bodyObs = new MutationObserver((mutations) => {
          if (rafPending) return;
          let relevant = false;
          for (let i = 0; i < mutations.length; i++) {
            const m = mutations[i];
            if (m.type === 'attributes') {
              if (isModalRelated(m.target)) { relevant = true; break; }
            } else if (m.type === 'childList') {
              for (const n of m.addedNodes) { if (isModalRelated(n)) { relevant = true; break; } }
              if (relevant) break;
              for (const n of m.removedNodes) { if (isModalRelated(n)) { relevant = true; break; } }
              if (relevant) break;
            }
          }
          if (!relevant) return;
          rafPending = true;
          requestAnimationFrame(() => {
            rafPending = false;
            _syncModalScrollLock();
          });
        });
        bodyObs.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style'] });
      }
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', bootObservers);
    } else {
      bootObservers();
    }
  }

  /* ---------- Instant Synchronous Shell Boot (Zero-wait from cached session before network!) ---------- */
  function _autoBootSidebarShell() {
    if (!document.body || !document.getElementById('app-navbar')) return;
    const p = window.location.pathname.toLowerCase();
    const map = [
      ['tracking.html', 'tracking'],
      ['nutrition.html', 'nutrition'],
      ['workouts.html', 'workouts'],
      ['profile.html', 'profile'],
      ['account.html', 'account'],
      ['coach.html', 'coach'],
      ['coach-apply.html', 'coach_apply'],
      ['admin.html', 'admin']
    ];
    const hit = map.find(([file]) => p.endsWith('/' + file) || p.endsWith(file));
    if (!hit) return;
    const cachedUser = (typeof FlexAuth !== 'undefined' && typeof FlexAuth.currentUser === 'function')
      ? FlexAuth.currentUser()
      : null;
    renderAppShell(hit[1], cachedUser);
  }
  function openRateCoachPlanModal({ coachId, coachName = 'Coach', planType = 'meal', planId = 0, planName = '', onRated = null } = {}) {
    let modal = document.getElementById('fg-rate-coach-modal');
    if (!modal) {
      modal = document.createElement('div');
      modal.id = 'fg-rate-coach-modal';
      document.body.appendChild(modal);
    }
    const typeLbl = planType === 'workout' ? 'Giáo án tập' : 'Thực đơn dinh dưỡng';
    let selectedStars = 5;
    const starNotes = {
      5: '5 sao – Rất hiệu quả! (+5 điểm Uy tín cho Coach)',
      4: '4 sao – Phù hợp, dễ theo dõi (+2 điểm Uy tín cho Coach)',
      3: '3 sao – Tạm ổn, cần tinh chỉnh thêm',
      2: '2 sao – Chưa sát mục tiêu cá nhân',
      1: '1 sao – Chưa hài lòng'
    };

    modal.className = '';
    modal.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-rate-coach-modal').classList.add('hidden')">
        <div class="modal-content max-w-md w-full mx-4 space-y-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[11px] font-extrabold">
                <i class="fas fa-star text-amber-500"></i> Đánh giá sau trải nghiệm thực tế
              </span>
              <h3 class="text-lg font-extrabold text-slate-900 mt-1">Đánh giá ${escapeHtml(coachName)}</h3>
              <p class="text-xs text-slate-500 mt-0.5">${escapeHtml(typeLbl)}: <strong class="text-slate-700">${escapeHtml(planName)}</strong></p>
            </div>
            <button type="button" aria-label="Đóng" onclick="document.getElementById('fg-rate-coach-modal').classList.add('hidden')"
              class="w-9 h-9 rounded-full inline-flex items-center justify-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 shrink-0">
              <i class="fas fa-times"></i>
            </button>
          </div>

          <div class="rounded-2xl bg-amber-50/70 border border-amber-200 p-4 text-center space-y-2">
            <div id="fg-rate-stars-row" class="flex items-center justify-center gap-2">
              ${[1, 2, 3, 4, 5].map(st => `
                <button type="button" data-rate-star="${st}" class="w-11 h-11 rounded-xl bg-white border border-amber-200 text-2xl text-amber-400 hover:scale-110 transition flex items-center justify-center shadow-xs">
                  <i class="fas fa-star"></i>
                </button>`).join('')}
            </div>
            <div id="fg-rate-star-lbl" class="text-xs font-extrabold text-amber-800">${starNotes[5]}</div>
          </div>

          <div>
            <label class="block text-xs font-bold text-slate-700 mb-1">Cảm nhận của bạn sau khi thực hiện</label>
            <textarea id="fg-rate-comment" rows="3" class="form-input text-xs"
              placeholder="VD: Thực đơn dễ ăn, đủ no, tập theo giáo án lên cơ tốt và đúng kỹ thuật!">Áp dụng ${escapeHtml(typeLbl.toLowerCase())} thấy rất hiệu quả, dễ thực hiện và sát mục tiêu!</textarea>
          </div>

          <div class="flex items-center justify-end gap-2 pt-1">
            <button type="button" onclick="document.getElementById('fg-rate-coach-modal').classList.add('hidden')"
              class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold">Để sau</button>
            <button type="button" id="fg-rate-submit-btn"
              class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs sm:text-sm font-extrabold shadow inline-flex items-center gap-1.5">
              <i class="fas fa-paper-plane"></i> Gửi đánh giá &amp; Cộng uy tín
            </button>
          </div>
        </div>
      </div>`;

    const paintStars = (val) => {
      selectedStars = val;
      modal.querySelectorAll('[data-rate-star]').forEach(btn => {
        const s = Number(btn.getAttribute('data-rate-star'));
        btn.className = s <= val
          ? 'w-11 h-11 rounded-xl bg-amber-400 border border-amber-500 text-xl text-white scale-105 transition flex items-center justify-center shadow-sm'
          : 'w-11 h-11 rounded-xl bg-white border border-slate-200 text-xl text-slate-300 hover:text-amber-300 transition flex items-center justify-center';
      });
      const lbl = document.getElementById('fg-rate-star-lbl');
      if (lbl) lbl.textContent = starNotes[val] || '';
    };
    paintStars(5);

    modal.querySelectorAll('[data-rate-star]').forEach(btn => {
      btn.addEventListener('click', () => paintStars(Number(btn.getAttribute('data-rate-star')) || 5));
    });

    document.getElementById('fg-rate-submit-btn')?.addEventListener('click', async function () {
      const comment = (document.getElementById('fg-rate-comment')?.value || '').trim();
      await withLock(this, async () => {
        const res = await FlexAPI.post('/coach_profile.php?action=rate_plan', {
          coachId: Number(coachId) || 0,
          planType,
          planId: Number(planId) || 0,
          planName,
          rating: selectedStars,
          comment
        });
        if (!res.ok) {
          toast(res.error || 'Không thể gửi đánh giá lúc này.', 'error', 4500);
          return;
        }
        toast(res.message || 'Đã gửi đánh giá Coach thành công!', 'success', 5000);
        modal.classList.add('hidden');
        if (typeof onRated === 'function') onRated(res);
      }, '<i class="fas fa-spinner fa-spin mr-1"></i>Đang gửi...');
    });
  }

  /* ---------- Micro-Interactions: Origin-Aware Dropdowns, Tab Pill Glide, Search Expand & Velocity Tilt ---------- */
  function initDropdowns(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    scope.querySelectorAll('.fg-dd-wrap').forEach(wrap => {
      if (wrap.dataset.ddBound === '1') return;
      wrap.dataset.ddBound = '1';
      const trigger = wrap.querySelector('.fg-dd-trigger');
      const panel = wrap.querySelector('.fg-dd-panel');
      if (!trigger || !panel) return;

      if (!panel.classList.contains('fg-dd-origin-tl') && !panel.classList.contains('fg-dd-origin-tr')) {
        panel.classList.add(panel.classList.contains('left-0') ? 'fg-dd-origin-tl' : 'fg-dd-origin-tr');
      }

      wrap.addEventListener('mouseenter', () => {
        document.querySelectorAll('.fg-dd-wrap.is-open').forEach(other => {
          if (other !== wrap) {
            other.classList.remove('is-open');
            other.querySelector('.fg-dd-trigger')?.setAttribute('aria-expanded', 'false');
          }
        });
      });

      wrap.addEventListener('mouseleave', () => {
        wrap.classList.remove('is-force-closed');
      });

      trigger.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        const hasHover = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
        const currentlyVisible = wrap.classList.contains('is-open') || (hasHover && wrap.matches(':hover') && !wrap.classList.contains('is-force-closed'));

        document.querySelectorAll('.fg-dd-wrap').forEach(other => {
          if (other !== wrap) {
            other.classList.remove('is-open', 'is-force-closed');
            other.querySelector('.fg-dd-trigger')?.setAttribute('aria-expanded', 'false');
          }
        });

        if (currentlyVisible) {
          wrap.classList.remove('is-open');
          if (hasHover) wrap.classList.add('is-force-closed');
          trigger.setAttribute('aria-expanded', 'false');
        } else {
          wrap.classList.remove('is-force-closed');
          wrap.classList.add('is-open');
          trigger.setAttribute('aria-expanded', 'true');
        }
      });

      panel.querySelectorAll('a, button').forEach(item => {
        item.addEventListener('click', () => {
          wrap.classList.remove('is-open');
          wrap.classList.add('is-force-closed');
          trigger.setAttribute('aria-expanded', 'false');
        });
      });
    });

    if (!window._fgGlobalDdDocBound) {
      window._fgGlobalDdDocBound = true;
      document.addEventListener('click', (e) => {
        if (e.target.closest('.fg-dd-wrap')) return;
        document.querySelectorAll('.fg-dd-wrap.is-open').forEach(wrap => {
          wrap.classList.remove('is-open');
          wrap.querySelector('.fg-dd-trigger')?.setAttribute('aria-expanded', 'false');
        });
      });
    }
  }

  function _findActiveTabInTrack(track) {
    const items = [...track.querySelectorAll(':scope > button, :scope > a')];
    if (!items.length) return { items, active: null };
    const active = items.find(el =>
      el.getAttribute('aria-selected') === 'true'
      || el.classList.contains('active')
      || el.classList.contains('fg-tab-active')
      || el.classList.contains('bg-emerald-600')
      || el.classList.contains('bg-indigo-600')
      || el.classList.contains('bg-slate-900')
      || el.classList.contains('border-emerald-500')
      || el.classList.contains('border-purple-500')
      || el.classList.contains('border-indigo-500')
      || (el.classList.contains('bg-white') && !items.every(x => x.classList.contains('bg-white')))
    ) || null;
    return { items, active };
  }

  function syncTabGlider(trackOrId, { instant = false } = {}) {
    const track = typeof trackOrId === 'string' ? document.getElementById(trackOrId) : trackOrId;
    if (!track || !track.isConnected) return;
    let pill = track.querySelector(':scope > .fg-tab-glider-pill');
    if (!pill) {
      pill = document.createElement('span');
      pill.className = 'fg-tab-glider-pill';
      pill.setAttribute('aria-hidden', 'true');
      track.appendChild(pill);
    }

    const wasReady = track.classList.contains('is-glider-ready');
    const { items, active } = _findActiveTabInTrack(track);
    items.forEach(el => el.classList.remove('fg-glider-active-item'));
    if (!active || active.offsetWidth === 0) {
      track.classList.remove('is-glider-ready');
      return;
    }

    // Read visual styles of active tab BEFORE applying .fg-glider-active-item transparent override
    const cs = window.getComputedStyle(active);
    const bg = cs.backgroundColor;
    const br = cs.borderRadius;
    const bw = cs.borderTopWidth;
    const bc = cs.borderTopColor;
    const bs = cs.boxShadow;

    const snapNow = instant || !wasReady;
    if (snapNow) {
      pill.style.transition = 'none';
    } else {
      track._fgGlideUntil = Date.now() + 340;
    }

    pill.style.width = `${active.offsetWidth}px`;
    pill.style.height = `${active.offsetHeight}px`;
    pill.style.transform = `translate3d(${active.offsetLeft}px, ${active.offsetTop}px, 0)`;
    pill.style.borderRadius = br || '0.75rem';
    pill.style.backgroundColor = bg && bg !== 'rgba(0, 0, 0, 0)' ? bg : '#ffffff';
    pill.style.border = (parseFloat(bw) > 0) ? `${bw} solid ${bc}` : 'none';
    pill.style.boxShadow = (bs && bs !== 'none') ? bs : '0 2px 8px rgba(15, 23, 42, 0.08)';

    active.classList.add('fg-glider-active-item');
    track.classList.add('fg-glider-track', 'is-glider-ready');

    if (snapNow) {
      void pill.offsetWidth;
      pill.style.transition = '';
    }
  }

  function initTabGliders(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    const tracks = scope.matches && scope.matches('[data-fg-glider]')
      ? [scope, ...scope.querySelectorAll('[data-fg-glider]')]
      : [...scope.querySelectorAll('[data-fg-glider]')];

    tracks.forEach(track => {
      track.classList.add('fg-glider-track');
      if (track.dataset.fgGliderBound !== '1') {
        track.dataset.fgGliderBound = '1';
        track.addEventListener('click', (e) => {
          if (e.target.closest('button, a')) {
            requestAnimationFrame(() => syncTabGlider(track));
          }
        });
        if (typeof ResizeObserver !== 'undefined') {
          const ro = new ResizeObserver(() => {
            const animating = Date.now() < (track._fgGlideUntil || 0);
            requestAnimationFrame(() => syncTabGlider(track, { instant: !animating }));
          });
          ro.observe(track);
        }
      }
      requestAnimationFrame(() => syncTabGlider(track));
    });

    if (!window._fgGliderResizeBound) {
      window._fgGliderResizeBound = true;
      let resizeRaf = null;
      const syncAllOnResize = () => {
        if (resizeRaf) cancelAnimationFrame(resizeRaf);
        resizeRaf = requestAnimationFrame(() => {
          resizeRaf = null;
          document.querySelectorAll('[data-fg-glider]').forEach(tr => {
            tr._fgGlideUntil = 0;
            syncTabGlider(tr, { instant: true });
          });
        });
      };
      window.addEventListener('resize', syncAllOnResize, { passive: true });
      if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(syncAllOnResize).catch(() => {});
      }
    }
  }

  function initSearchExpand(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    scope.querySelectorAll('.fg-search-expand-wrap').forEach(wrap => {
      if (wrap.dataset.fgSearchBound === '1') return;
      const inp = wrap.querySelector('input[type="text"], input[type="search"]');
      if (!inp) return;
      wrap.dataset.fgSearchBound = '1';

      const icon = wrap.querySelector('.fa-search, .fa-magnifying-glass');
      if (icon) icon.classList.add('fg-search-icon');
      if (!inp.classList.contains('pr-9')) inp.classList.add('pr-9');

      const clearBtn = document.createElement('button');
      clearBtn.type = 'button';
      clearBtn.className = 'fg-search-clear-btn';
      clearBtn.setAttribute('aria-label', 'Xóa từ khóa tìm kiếm');
      clearBtn.title = 'Xóa nhanh';
      clearBtn.innerHTML = '<i class="fas fa-times"></i>';
      wrap.appendChild(clearBtn);

      const syncClear = () => {
        clearBtn.classList.toggle('is-visible', inp.value.trim().length > 0);
      };
      inp.addEventListener('input', syncClear);
      clearBtn.addEventListener('click', () => {
        inp.value = '';
        syncClear();
        inp.dispatchEvent(new Event('input', { bubbles: true }));
        inp.focus();
      });
      syncClear();
    });
  }

  function initVelocityTilt(root = document) {
    if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    const MAX_DEG = 3.5; // Strictly <= 4deg

    scope.querySelectorAll('[data-fg-tilt]').forEach(card => {
      if (card.dataset.fgTiltBound === '1') return;
      card.dataset.fgTiltBound = '1';
      let rafId = null;
      let lastX = 0, lastY = 0, vx = 0, vy = 0;

      card.addEventListener('pointerenter', (e) => {
        if (e.pointerType && e.pointerType !== 'mouse') return;
        lastX = e.clientX;
        lastY = e.clientY;
        vx = 0;
        vy = 0;
        card.classList.add('is-tilting');
      }, { passive: true });

      card.addEventListener('pointermove', (e) => {
        if (e.pointerType && e.pointerType !== 'mouse') return;
        const rect = card.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        const dx = e.clientX - lastX;
        const dy = e.clientY - lastY;
        lastX = e.clientX;
        lastY = e.clientY;
        vx = vx * 0.65 + dx * 0.35;
        vy = vy * 0.65 + dy * 0.35;

        const nx = ((e.clientX - rect.left) / rect.width - 0.5) * 2;  // -1..1
        const ny = ((e.clientY - rect.top) / rect.height - 0.5) * 2;  // -1..1
        const rotY = Math.max(-MAX_DEG, Math.min(MAX_DEG, nx * 2.4 + vx * 0.08));
        const rotX = Math.max(-MAX_DEG, Math.min(MAX_DEG, -ny * 2.4 - vy * 0.08));

        if (rafId) cancelAnimationFrame(rafId);
        rafId = requestAnimationFrame(() => {
          card.style.transform = `perspective(960px) rotateX(${rotX.toFixed(2)}deg) rotateY(${rotY.toFixed(2)}deg)`;
        });
      }, { passive: true });

      card.addEventListener('pointerleave', () => {
        if (rafId) { cancelAnimationFrame(rafId); rafId = null; }
        card.classList.remove('is-tilting');
        card.style.transform = '';
      }, { passive: true });
    });
  }

  _autoBootSidebarShell();

  return {
    escapeHtml,
    toast,
    withLock,
    confirmModal,
    initNavbar,
    initMobileMenu,
    roleBadge,
    renderAvatarWithBadge,
    resolveAssetUrl,
    handleImgError,
    initScrollFade,
    initDropdowns,
    initTabGliders,
    syncTabGlider,
    initSearchExpand,
    initVelocityTilt,
    openRateCoachPlanModal,
    showAuthRequiredModal,
    renderFeatureLockGate,
    renderAppShell,
    openImageLightbox,
    openCoachProfileModal,
    openCoachDirectoryModal,
    _filterCoachProfileMedia: _renderCoachProfileMediaCards,
    _openCoachMediaByIndex,
    formatNumber,
    formatDateVN,
    formatDateTimeVN,
    parseDateVN,
    initDateVN,
    setDateIso,
    getDateIso,
    initScrollReveal
  };
})();
