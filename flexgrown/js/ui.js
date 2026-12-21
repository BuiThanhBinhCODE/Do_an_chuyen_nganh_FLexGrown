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

  function toast(message, type = 'success', duration = 3800) {
    const container = _ensureContainer();
    const el = document.createElement('div');
    el.className = `toast toast-${type}`;
    el.textContent = message;
    container.appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transform = 'translateY(-10px)';
      el.style.transition = 'opacity .3s, transform .3s';
      setTimeout(() => el.remove(), 350);
    }, duration);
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

  function _resolveAvatarUrl(rawUrl) {
    if (!rawUrl) return '';
    const s = String(rawUrl).trim();
    if (!s) return '';
    if (/^https?:\/\//i.test(s) || s.startsWith('data:')) return s;
    if (_inPagesDir()) return s.startsWith('../') ? s : `../${s.replace(/^\.?\//, '')}`;
    return s.replace(/^\.\.\//, '');
  }

  /* ---------- Feature Coming Soon Flag (Đổi thành false khi muốn mở khóa BXH Coach) ---------- */
  const FG_BXH_COMING_SOON = true;

  function showComingSoonModal(featureName = 'Bảng xếp hạng & Đánh giá Coach', desc = '', iconClass = 'fa-trophy') {
    let modal = document.getElementById('fg-coming-soon-modal');
    if (!modal) {
      modal = document.createElement('div');
      modal.id = 'fg-coming-soon-modal';
      document.body.appendChild(modal);
    }
    const bodyText = desc || 'Tính năng Xếp hạng Coach theo điểm đánh giá sao, bình luận/ảnh thực tế, chuỗi giữ tập (Streak) và đặc quyền theo hạng (Đồng → Kim Cương) đang được hoàn thiện và sẽ sớm ra mắt ở bản cập nhật tiếp theo!';

    modal.className = '';
    modal.innerHTML = `
      <div class="modal-overlay" onclick="if(event.target===this) document.getElementById('fg-coming-soon-modal').classList.add('hidden')">
        <div class="modal-content max-w-md w-full mx-4 text-center">
          <div class="relative w-16 h-16 rounded-2xl bg-gradient-to-br from-amber-100 to-orange-100 text-amber-600 flex items-center justify-center text-3xl mx-auto mb-4 shadow-sm border border-amber-200">
            <i class="fas ${escapeHtml(iconClass)}"></i>
            <span class="absolute -bottom-1.5 -right-1.5 w-7 h-7 rounded-full bg-slate-900 text-amber-300 border-2 border-white flex items-center justify-center text-xs shadow">
              <i class="fas fa-lock"></i>
            </span>
          </div>
          <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-100 text-amber-800 text-[11px] font-extrabold uppercase tracking-wider mb-2.5">
            <i class="fas fa-clock"></i> Coming Soon
          </span>
          <h3 class="text-xl font-extrabold text-slate-900 mb-2">${escapeHtml(featureName)}</h3>
          <p class="text-sm text-slate-600 leading-relaxed mb-6">${escapeHtml(bodyText)}</p>
          <button type="button" onclick="document.getElementById('fg-coming-soon-modal').classList.add('hidden')"
            class="btn-primary w-full py-3 rounded-xl text-sm font-extrabold justify-center">
            <i class="fas fa-check"></i> Đã hiểu
          </button>
        </div>
      </div>`;
  }

  function renderComingSoonGate(featureName = 'Bảng xếp hạng & Đánh giá Coach / PT', desc = '') {
    const main = document.querySelector('main');
    if (!main) return;
    const homeHref = _resolveHref('tracking.html');
    const bodyText = desc || 'Tính năng Bảng xếp hạng Coach, chấm sao/bình luận kèm ảnh, chuỗi giữ tập (Streak) và đặc quyền theo hạng hiện đang tạm khóa và sẽ sớm mở khóa trong phiên bản tiếp theo.';
    main.innerHTML = `
      <div class="max-w-xl mx-auto my-8 sm:my-16">
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xl p-7 sm:p-10 text-center animate-fade-in-up">
          <div class="relative w-20 h-20 rounded-3xl bg-gradient-to-br from-amber-100 to-orange-100 text-amber-600 flex items-center justify-center text-3xl mx-auto mb-5 shadow-inner border border-amber-200">
            <i class="fas fa-trophy"></i>
            <span class="absolute -bottom-1.5 -right-1.5 w-8 h-8 rounded-full bg-slate-900 text-amber-300 border-2 border-white flex items-center justify-center text-xs shadow">
              <i class="fas fa-lock"></i>
            </span>
          </div>
          <span class="inline-flex items-center gap-1.5 px-3.5 py-1 rounded-full bg-amber-100 text-amber-800 border border-amber-200 text-xs font-extrabold uppercase tracking-wider mb-3">
            <i class="fas fa-clock"></i> Coming Soon
          </span>
          <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 mb-3">${escapeHtml(featureName)}</h1>
          <p class="text-sm text-slate-600 leading-relaxed mb-7">${escapeHtml(bodyText)}</p>
          <div class="flex flex-col sm:flex-row gap-3 justify-center">
            <a href="${homeHref}" class="btn-primary py-3 px-6 rounded-2xl text-sm font-extrabold justify-center shadow">
              <i class="fas fa-arrow-left"></i> Quay lại Nhật ký Tracking
            </a>
          </div>
        </div>
      </div>`;
  }

  function openBxhOrComingSoon(e) {
    if (FG_BXH_COMING_SOON) {
      if (e && typeof e.preventDefault === 'function') e.preventDefault();
      showComingSoonModal('Bảng xếp hạng & Đánh giá Coach');
      return false;
    }
    window.location.href = _resolveHref('coaches-rank.html');
    return true;
  }

  /* ---------- Full List of All Feature Pages (Always Visible in Fixed Menu) ---------- */
  function getNavItems(role, activeKey = '') {
    const base = [
      { key: 'home',      href: _resolveHref('index.html'),     icon: 'fa-house',          label: 'Trang chủ',        shortLabel: 'Trang chủ',  requiresAuth: false },
      { key: 'tracking',  href: _resolveHref('tracking.html'),  icon: 'fa-calendar-check', label: 'Nhật ký Tracking', shortLabel: 'Nhật ký',    requiresAuth: true  },
      { key: 'nutrition', href: _resolveHref('nutrition.html'), icon: 'fa-utensils',       label: 'Dinh dưỡng',       shortLabel: 'Dinh dưỡng', requiresAuth: true  },
      { key: 'workouts',  href: _resolveHref('workouts.html'),  icon: 'fa-dumbbell',       label: 'Thư viện Bài tập', shortLabel: 'Bài tập',    requiresAuth: true  },
      { key: 'profile',   href: _resolveHref('profile.html'),   icon: 'fa-heart-pulse',    label: 'Sinh trắc học',    shortLabel: 'Sinh trắc',  requiresAuth: true  },
      { key: 'rank',      href: _resolveHref('coaches-rank.html'), icon: 'fa-trophy',      label: 'BXH & Review Coach', shortLabel: 'BXH Coach', requiresAuth: true, comingSoon: FG_BXH_COMING_SOON },
      { key: 'account',   href: _resolveHref('account.html'),   icon: 'fa-circle-user',    label: 'Bạn & Cài đặt',    shortLabel: 'Bạn',        requiresAuth: true  }
    ];
    if (role === 'coach' || activeKey === 'coach') {
      base.splice(1, 0, { key: 'coach', href: _resolveHref('coach.html'), icon: 'fa-chalkboard-user', label: 'Coach Studio', shortLabel: 'Coach', requiresAuth: true });
    }
    if (role === 'admin' || activeKey === 'admin') {
      base.splice(1, 0, { key: 'admin', href: _resolveHref('admin.html'), icon: 'fa-shield-halved', label: 'Quản trị Admin', shortLabel: 'Quản trị', requiresAuth: true });
    }
    return base;
  }

  function _pageTitleByKey(key) {
    return {
      home: 'Trang chủ FlexGrown',
      tracking: 'Nhật ký Tracking Hằng ngày',
      nutrition: 'Dinh dưỡng & Tính Calo (3 cách)',
      workouts: 'Thư viện Bài tập & METs',
      profile: 'Sinh trắc học & Máy tính Sức khỏe',
      rank: 'Bảng xếp hạng & Đánh giá Coach / PT',
      account: 'Bạn & Cài đặt Tài khoản',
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
  const _prefetchedUrls = new Set();

  function _prefetchUrl(href) {
    if (!href || href.startsWith('#') || _prefetchedUrls.has(href)) return;
    _prefetchedUrls.add(href);
    const link = document.createElement('link');
    link.rel = 'prefetch';
    link.as = 'document';
    link.href = href;
    document.head.appendChild(link);
  }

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
      a.addEventListener('pointerenter', () => _prefetchUrl(href), { passive: true });
      a.addEventListener('touchstart', () => _prefetchUrl(href), { passive: true });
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
    const sig = [activeKey, role, user?.id || 0, user?.name || '', user?.avatarUrl || '', FG_BXH_COMING_SOON ? '1' : '0'].join('|');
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

    const initial = user ? escapeHtml((user.name || 'U').trim().charAt(0).toUpperCase() || 'U') : '?';
    const loginHref = _resolveHref('login.html');
    const registerHref = _resolveHref('register.html');
    const adminLoginHref = _resolveHref('admin-login.html');
    const startsCompact = window.innerWidth < 1024 ? true : savedCollapsed;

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
        <button type="button" id="fg-sb-toggle" title="Thu gọn / Mở rộng thanh menu"
          class="w-8 h-8 rounded-lg bg-white/12 hover:bg-white/25 text-emerald-100 flex items-center justify-center shrink-0 transition">
          <i class="fas ${startsCompact ? 'fa-angles-right' : 'fa-angles-left'} text-xs"></i>
        </button>
      </div>

      <!-- ALL Feature Pages Always Visible + Glowing Active Icon -->
      <div class="flex-1 overflow-y-auto fg-no-scrollbar py-4 space-y-1">
        <div class="fg-sb-section-title px-5 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-emerald-200/60">Tất cả chức năng</div>
        ${items.map(it => {
          const isAct = it.key === activeKey;
          const isSoon = !!it.comingSoon;
          const isLocked = it.requiresAuth && !isLoggedIn;
          const soonClick = isSoon ? ` onclick="event.preventDefault(); FlexUI.showComingSoonModal('${escapeHtml(it.label)}');"` : '';
          return `
            <a href="${isSoon ? '#coming-soon' : it.href}"${soonClick} class="fg-nav-item ${isAct ? 'fg-nav-active' : ''} ${isSoon ? 'opacity-80' : ''}" title="${escapeHtml(it.label)}${isSoon ? ' (Coming Soon)' : (isLocked ? ' (Cần đăng nhập)' : '')}">
              <span class="fg-nav-icon"><i class="fas ${it.icon}"></i></span>
              <span class="fg-sb-text flex-1 truncate">${escapeHtml(it.label)}</span>
              ${isSoon
                ? '<span class="fg-sb-dot inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md bg-amber-400/20 text-amber-300 border border-amber-300/30 text-[9px] font-extrabold mr-1 shrink-0"><i class="fas fa-lock text-[8px]"></i>Soon</span>'
                : (isLocked
                    ? '<i class="fas fa-lock text-[10px] opacity-70 mr-1.5 fg-sb-dot"></i>'
                    : (isAct ? '<span class="fg-sb-dot w-2 h-2 rounded-full bg-emerald-500 mr-1.5 shrink-0"></span>' : ''))}
            </a>`;
        }).join('')}

        ${(activeKey !== 'admin' || role !== 'admin') ? `
        <div class="pt-4 mt-4 border-t border-white/10">
          <div class="fg-sb-section-title px-5 pb-1.5 text-[10px] font-bold uppercase tracking-widest text-emerald-200/60">Tiện ích nhanh</div>
          ${activeKey !== 'admin' ? `
            <button type="button" onclick="document.getElementById('fg-chat-toggle')?.click()"
              class="fg-nav-item w-[calc(100%-0.75rem)] text-left" title="Mở Trợ lý AI FlexGrown">
              <span class="fg-nav-icon text-amber-300"><i class="fas fa-robot"></i></span>
              <span class="fg-sb-text flex-1 truncate">Trợ lý AI FlexGrown</span>
              ${!isLoggedIn ? '<i class="fas fa-lock text-[10px] opacity-70 mr-1.5 fg-sb-dot"></i>' : ''}
            </button>
            <a href="#coming-soon-community"
              onclick="event.preventDefault(); FlexUI.showComingSoonModal('Cộng đồng &amp; Blog FlexGrown', 'Không gian diễn đàn &amp; blog để người tập và Coach giao lưu, chia sẻ hành trình thay đổi vóc dáng, kinh nghiệm tập luyện, tips dinh dưỡng và mẹo sửa kỹ thuật. Tính năng đang được giữ lại để phát triển mở rộng ở giai đoạn tiếp theo!', 'fa-comments');"
              class="fg-nav-item opacity-80" title="Cộng đồng &amp; Blog FlexGrown (Coming Soon)">
              <span class="fg-nav-icon text-emerald-300"><i class="fas fa-comments"></i></span>
              <span class="fg-sb-text flex-1 truncate">Cộng đồng &amp; Blog</span>
              <span class="fg-sb-dot inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md bg-amber-400/20 text-amber-300 border border-amber-300/30 text-[9px] font-extrabold mr-1 shrink-0"><i class="fas fa-lock text-[8px]"></i>Soon</span>
            </a>` : ''}
        </div>` : ''}
      </div>

      <!-- User Auth Footer (Click User / Gear -> Bạn & Cài đặt) -->
      <div class="p-3 border-t border-white/10 bg-black/15 shrink-0">
        ${user ? (() => {
          const accHref = _resolveHref('account.html');
          const avHtml = renderAvatarWithBadge(user, { size: 'md', darkSurface: true });
          return `
          <div class="fg-sb-user-row flex items-center gap-2 mb-2.5 px-1">
            <a href="${accHref}" class="flex items-center gap-2.5 min-w-0 flex-1 group" title="Mở trang Bạn & Cài đặt">
              ${avHtml}
              <div class="fg-sb-user-meta min-w-0 flex-1">
                <div class="text-xs font-bold text-white group-hover:text-emerald-200 truncate">${escapeHtml(user.name)}</div>
                <div class="mt-0.5">${roleBadge(user.role)}</div>
              </div>
            </a>
            <a href="${accHref}#settings" title="Cài đặt (Bạn)"
              class="fg-sb-user-meta w-8 h-8 rounded-lg bg-white/10 hover:bg-white/25 text-emerald-100 flex items-center justify-center shrink-0 transition">
              <i class="fas fa-gear text-xs"></i>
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
        sidebar.classList.toggle('fg-tablet-expanded');
        const exp = sidebar.classList.contains('fg-tablet-expanded');
        const ic = document.querySelector('#fg-sb-toggle i');
        if (ic) ic.className = `fas ${exp ? 'fa-angles-left' : 'fa-angles-right'} text-xs`;
      }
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
        <header class="fg-topbar-shell sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200/80 px-4 sm:px-6 lg:px-8 h-14 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <a href="${_resolveHref('index.html')}" class="md:hidden flex items-center gap-1.5 font-extrabold text-base text-slate-900 shrink-0">
              <i class="fas fa-heartbeat text-emerald-500"></i>Flex<span class="text-emerald-500">Grown</span>
            </a>
            <span class="md:hidden text-slate-300">/</span>
            <div class="flex items-center gap-2 min-w-0">
              <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-emerald-500 text-white text-xs shadow-sm shrink-0">
                <i class="fas ${activeItem ? activeItem.icon : 'fa-heartbeat'}"></i>
              </span>
              <span class="text-sm font-extrabold text-slate-800 truncate">${escapeHtml(_pageTitleByKey(activeKey))}</span>
            </div>
          </div>

          <div class="flex items-center gap-3 shrink-0">
            <span class="hidden lg:inline text-xs font-medium text-slate-500"><i class="far fa-calendar mr-1 text-emerald-500"></i>${escapeHtml(todayFormatted)}</span>
            ${user ? (() => {
              const accHref = _resolveHref('account.html');
              const miniAv = renderAvatarWithBadge(user, { size: 'xs', darkSurface: false });
              return `
              <div class="flex items-center gap-2">
                <a href="${accHref}" class="flex items-center gap-2 px-2 py-1 rounded-xl hover:bg-slate-100 transition" title="Bạn & Hồ sơ cá nhân">
                  ${miniAv}
                  <span class="hidden sm:inline text-xs font-bold text-slate-700 max-w-[140px] truncate">${escapeHtml(user.name)}</span>
                </a>
                <a href="${accHref}#settings" title="Cài đặt (Bạn)"
                  class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-emerald-100 text-slate-700 hover:text-emerald-800 text-xs font-bold transition">
                  <i class="fas fa-gear"></i><span class="hidden sm:inline">Cài đặt</span>
                </a>
                <button type="button" id="fg-top-logout" class="md:hidden px-2.5 py-1.5 rounded-lg bg-red-50 text-red-600 text-xs font-bold"><i class="fas fa-sign-out-alt"></i></button>
              </div>`;
            })() : `
              <a href="${loginHref}" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold">Đăng nhập</a>
            `}
          </div>
        </header>`;
      document.getElementById('fg-top-logout')?.addEventListener('click', doLogout);
    }

    // 3. FIXED BOTTOM DOCK (Smartphone < 768px – permanently pinned while scrolling!)
    let bottomBar = document.getElementById('fg-mobile-bottom-nav');
    if (!bottomBar) {
      bottomBar = document.createElement('nav');
      bottomBar.id = 'fg-mobile-bottom-nav';
      bottomBar.setAttribute('aria-label', 'Điều hướng di động cố định');
      document.body.appendChild(bottomBar);
    }
    bottomBar.className = 'md:hidden fg-bottom-dock';
    bottomBar.innerHTML = `
      <div class="flex items-stretch overflow-x-auto fg-no-scrollbar max-w-xl mx-auto">
        ${items.map(it => {
          const isAct = it.key === activeKey;
          const isSoon = !!it.comingSoon;
          const isLocked = it.requiresAuth && !isLoggedIn;
          const soonClick = isSoon ? ` onclick="event.preventDefault(); FlexUI.showComingSoonModal('${escapeHtml(it.label)}');"` : '';
          return `
            <a href="${isSoon ? '#coming-soon' : it.href}"${soonClick} class="fg-bottom-item flex-1 min-w-[58px] ${isAct ? 'fg-bottom-active' : ''}">
              <span class="fg-bottom-icon-pill relative">
                <i class="fas ${it.icon}"></i>
                ${(isSoon || isLocked) ? '<i class="fas fa-lock text-[8px] absolute -top-0.5 -right-0.5 bg-amber-400 text-slate-900 rounded-full w-3.5 h-3.5 flex items-center justify-center"></i>' : ''}
              </span>
              <span class="truncate max-w-[56px]">${escapeHtml(it.shortLabel || it.label)}</span>
            </a>`;
        }).join('')}
      </div>
    `;
    _bindSmoothNavLinks(bottomBar);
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
    wrap.className = 'relative flex items-center w-full';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    if (!input.classList.contains('pr-9')) input.classList.add('pr-9');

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
    btn.className = 'absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-emerald-600 p-1 transition';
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
    if (!el.value.trim()) return '';
    const parsed = parseDateVN(el.value);
    return parsed || el.dataset.iso || '';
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
      ['admin.html', 'admin'],
      ['coaches-rank.html', 'rank']
    ];
    const hit = map.find(([file]) => p.endsWith('/' + file) || p.endsWith(file));
    if (!hit) return;
    const cachedUser = (typeof FlexAuth !== 'undefined' && typeof FlexAuth.currentUser === 'function')
      ? FlexAuth.currentUser()
      : null;
    renderAppShell(hit[1], cachedUser);
  }
  _autoBootSidebarShell();

  return {
    escapeHtml,
    toast,
    initNavbar,
    initMobileMenu,
    roleBadge,
    renderAvatarWithBadge,
    isBxhComingSoon: FG_BXH_COMING_SOON,
    showComingSoonModal,
    renderComingSoonGate,
    openBxhOrComingSoon,
    showAuthRequiredModal,
    renderFeatureLockGate,
    renderAppShell,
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
