/* =============================================
   FlexGrown – Authentication Module (PHP Session + MySQL)
   Hỗ trợ 3 thực thể: User / Coach-PT (cổng chung) & Admin (cổng riêng)
   ============================================= */

const FlexAuth = (() => {
  'use strict';

  const CACHE_KEY = 'fg_session_cache';
  let _state = _loadCache();

  function _loadCache() {
    try {
      const raw = sessionStorage.getItem(CACHE_KEY);
      return raw ? JSON.parse(raw) : { user: null, bio: null, goal: null };
    } catch {
      return { user: null, bio: null, goal: null };
    }
  }

  function _saveCache(next) {
    _state = next || { user: null, bio: null, goal: null };
    try {
      if (_state.user) {
        sessionStorage.setItem(CACHE_KEY, JSON.stringify(_state));
      } else {
        sessionStorage.removeItem(CACHE_KEY);
      }
    } catch {}
  }

  function validateEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
  }

  function validatePassword(pw) {
    return pw.length >= 6 && /[a-zA-Z]/.test(pw) && /\d/.test(pw);
  }

  /* Đồng bộ session thật từ PHP backend */
  async function syncSession() {
    const res = await FlexAPI.get('/auth.php?action=me');
    if (res.ok && res.authenticated && res.user) {
      _saveCache({ user: res.user, bio: res.bio || null, goal: res.goal || null });
      return _state;
    }
    if (res.ok && !res.authenticated) {
      _saveCache({ user: null, bio: null, goal: null });
    }
    return _state;
  }

  async function register({ name, email, password, confirmPassword, accountType = 'user', coachCode = '', specialty = '' }) {
    const res = await FlexAPI.post('/auth.php?action=register', {
      name, email, password, confirmPassword, accountType, coachCode, specialty
    });
    if (res.ok && res.user) {
      _saveCache({ user: res.user, bio: null, goal: null });
    }
    return res;
  }

  async function login({ email, password, selectedRole = 'user', coachCode = '' }) {
    const res = await FlexAPI.post('/auth.php?action=login', {
      email, password, selectedRole, coachCode
    });
    if (res.ok && res.user) {
      _saveCache({ user: res.user, bio: null, goal: null });
    }
    return res;
  }

  async function adminLogin({ email, password }) {
    const res = await FlexAPI.post('/auth.php?action=admin_login', { email, password });
    if (res.ok && res.user) {
      _saveCache({ user: res.user, bio: null, goal: null });
    }
    return res;
  }

  async function logout(redirectUrl) {
    await FlexAPI.post('/auth.php?action=logout', {});
    _saveCache({ user: null, bio: null, goal: null });
    if (redirectUrl) {
      window.location.href = redirectUrl;
    }
  }

  function currentUser() {
    return _state.user || null;
  }

  function currentBio() {
    return _state.bio || null;
  }

  function currentGoal() {
    return _state.goal || null;
  }

  function updateCachedBio(bio) {
    _saveCache({ ..._state, bio });
  }

  function updateCachedGoal(goal) {
    _saveCache({ ..._state, goal });
  }

  function isLoggedIn() {
    return !!currentUser();
  }

  function defaultHomeForRole(role, isNewUser = false) {
    if (role === 'admin') return FlexAPI.pageUrl('admin.html');
    if (role === 'coach') return FlexAPI.pageUrl('coach.html');
    return isNewUser ? FlexAPI.pageUrl('profile.html') : FlexAPI.pageUrl('tracking.html');
  }

  async function requireAuth(allowedRoles = null) {
    const s = await syncSession();
    if (!s.user) {
      const target = (allowedRoles && allowedRoles.length === 1 && allowedRoles[0] === 'admin')
        ? FlexAPI.pageUrl('admin-login.html')
        : FlexAPI.pageUrl('login.html');
      window.location.href = target;
      return null;
    }
    if (Array.isArray(allowedRoles) && allowedRoles.length && !allowedRoles.includes(s.user.role)) {
      window.location.href = defaultHomeForRole(s.user.role);
      return null;
    }
    return s;
  }

  return {
    syncSession,
    register,
    login,
    adminLogin,
    logout,
    currentUser,
    currentBio,
    currentGoal,
    updateCachedBio,
    updateCachedGoal,
    isLoggedIn,
    defaultHomeForRole,
    requireAuth,
    validateEmail,
    validatePassword
  };
})();
