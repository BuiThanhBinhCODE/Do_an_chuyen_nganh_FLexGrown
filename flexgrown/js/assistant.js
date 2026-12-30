/* =============================================
   FlexGrown – AI Chatbot Widget (Giai đoạn 3)
   Kết nối trực tiếp qua PHP Backend Proxy (/api/ai_chat.php) – KHÔNG lộ API key, KHÔNG cần cổng 3001
   ============================================= */
(function () {
  function resolveChatEndpoint() {
    if (typeof FlexAPI !== 'undefined' && typeof FlexAPI.apiUrl === 'function') {
      return FlexAPI.apiUrl('/ai_chat.php');
    }
    return window.location.pathname.includes('/pages/') ? '../api/ai_chat.php' : './api/ai_chat.php';
  }

  const CHAT_CONFIG = {
    STORAGE_PREFIX: 'fg_chat_history_v3_',
    MAX_HISTORY_SEND: 8,
    QUICK_REPLIES: [
      'Giải thích chỉ số BMI, BMR, TDEE & Macro của tôi',
      'Gợi ý bữa tối Việt Nam giàu đạm ít calo',
      'Cách tính Calo buổi tập theo Total Volume',
      'Hôm nay tôi nên ăn & uống thêm gì?'
    ]
  };

  function getUserStorageKey() {
    const u = (typeof FlexAuth !== 'undefined' && typeof FlexAuth.currentUser === 'function')
      ? FlexAuth.currentUser()
      : null;
    return CHAT_CONFIG.STORAGE_PREFIX + (u && u.id ? 'u' + u.id : 'guest');
  }

  let isOpen = false;
  let isLoading = false;
  let activeStorageKey = getUserStorageKey();
  let messages = loadHistory();

  function loadHistory() {
    activeStorageKey = getUserStorageKey();
    try {
      const saved = JSON.parse(sessionStorage.getItem(activeStorageKey));
      if (Array.isArray(saved) && saved.length) return saved;
    } catch (_) {}
    return [
      {
        role: 'assistant',
        content: 'Chào bạn! Mình là **Trợ lý AI FlexGrown**. Mình có thể tư vấn chỉ số BMI/BMR/TDEE, món ăn Việt Nam, thay thế thực phẩm giữ Macro, và kỹ thuật tập luyện theo đúng hồ sơ của bạn!'
      }
    ];
  }

  function saveHistory() {
    try {
      sessionStorage.setItem(activeStorageKey, JSON.stringify(messages.slice(-30)));
    } catch (_) {}
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatMessage(text, isUser = false) {
    const codeClass = isUser
      ? 'px-1 py-0.5 rounded bg-white/20 text-white text-xs'
      : 'px-1 py-0.5 rounded bg-gray-100 text-emerald-700 text-xs';
    return escapeHtml(text)
      .replace(/(^|\n)[-*]\s+/g, '$1• ')
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^\*])\*([^*\n]+)\*/g, '$1<em>$2</em>')
      .replace(/`([^`]+)`/g, `<code class="${codeClass}">$1</code>`)
      .replace(/\n/g, '<br>');
  }

  function getClientContext() {
    const ctx = {
      currentPage: window.location.pathname.split('/').pop() || 'index.html'
    };
    try {
      if (typeof FlexAuth !== 'undefined') {
        const user = FlexAuth.currentUser?.();
        if (user) {
          ctx.name = user.name;
          ctx.role = user.role;
        }
        const bio = FlexAuth.currentBio?.();
        if (bio) ctx.biometrics = bio;
        const goal = FlexAuth.currentGoal?.();
        if (goal) ctx.goal = goal;
      }
    } catch (_) {}
    return ctx;
  }

  function renderFlexAiLogoSvg(sizeClass = 'w-8 h-8') {
    return `
      <svg viewBox="0 0 40 40" preserveAspectRatio="xMidYMid meet" aria-hidden="true"
        class="fg-ai-logo-svg ${sizeClass} block shrink-0 select-none">
        <path d="M7.2 21.8C6.4 17 9.6 13.4 14.6 13.8C15.1 18.4 12.2 22 7.2 21.8Z" fill="#a7f3d0" fill-opacity="0.92"/>
        <path d="M11.2 30.2C7.4 23.4 10.2 11.4 22.4 7.8C23.2 18.2 18.8 26.6 11.2 30.2Z" fill="#ffffff"/>
        <path d="M11.8 29.6C14.6 23.6 17.6 17.8 20.8 12.2" fill="none" stroke="#059669" stroke-width="2.05" stroke-linecap="round"/>
        <path d="M9.6 31.2C12 29.4 14.8 28.5 17.8 28.6" fill="none" stroke="#6ee7b7" stroke-width="1.7" stroke-linecap="round"/>
        <path d="M27.6 7.4L17.6 20.6H23.4L19.4 33.2L31.4 18.4H25.2L27.6 7.4Z" fill="#bef264" stroke="#065f46" stroke-width="1.2" stroke-linejoin="round"/>
        <path d="M26.5 10.2L19.6 19.4H23.8L25.1 17.2L26.5 10.2Z" fill="#fde047"/>
        <path d="M33 6.6L33.85 9.35L36.6 10.2L33.85 11.05L33 13.8L32.15 11.05L29.4 10.2L32.15 9.35Z" fill="#ffffff"/>
        <circle cx="34.8" cy="15.8" r="1.15" fill="#fde047"/>
      </svg>`.trim();
  }

  function injectChatStyles() {
    if (document.getElementById('fg-chat-style')) return;
    const st = document.createElement('style');
    st.id = 'fg-chat-style';
    st.textContent = `
      #fg-chat-toggle { position: fixed; right: 16px; bottom: 80px; z-index: 60; width: 56px; height: 56px; border-radius: 9999px; border: 0; cursor: pointer; color: #fff; background: linear-gradient(135deg,#059669,#14b8a6); box-shadow: 0 10px 25px rgba(0,0,0,.25); display: flex; align-items: center; justify-content: center; }
      #fg-chat-toggle .fg-ai-logo-svg { width: 32px; height: 32px; }
      #fg-chat-panel .fg-ai-logo-svg { width: 24px; height: 24px; }
      @media (min-width: 768px) { #fg-chat-toggle { bottom: 20px; right: 20px; } }
      #fg-chat-panel { position: fixed; z-index: 70; right: 8px; left: 8px; top: 64px; bottom: 80px; background: #fff; border-radius: 16px; box-shadow: 0 20px 40px rgba(0,0,0,.25); border: 1px solid #e5e7eb; flex-direction: column; overflow: hidden; }
      @media (min-width: 640px) { #fg-chat-panel { left: auto; top: auto; right: 20px; bottom: 96px; width: 384px; height: 480px; max-height: 70vh; } }
      #fg-chat-messages { flex: 1 1 auto; overflow-y: auto; }
      #fg-chat-quick.fg-chat-quick { overflow-x: auto; overflow-y: hidden; white-space: nowrap; scroll-behavior: smooth; overscroll-behavior-x: contain; -webkit-overflow-scrolling: touch; scrollbar-width: thin; scrollbar-color: #a7f3d0 transparent; padding-bottom: 6px; }
      #fg-chat-quick.fg-chat-quick::-webkit-scrollbar { height: 5px; }
      #fg-chat-quick.fg-chat-quick::-webkit-scrollbar-track { background: transparent; }
      #fg-chat-quick.fg-chat-quick::-webkit-scrollbar-thumb { background: #a7f3d0; border-radius: 999px; }
      #fg-chat-quick.fg-chat-quick::-webkit-scrollbar-thumb:hover { background: #34d399; }
    `;
    document.head.appendChild(st);
  }

  function injectWidget() {
    if (document.getElementById('fg-chat-root')) return;
    injectChatStyles();

    const root = document.createElement('div');
    root.id = 'fg-chat-root';
    root.innerHTML = `
      <button id="fg-chat-toggle" type="button" aria-label="Mở trợ lý AI FlexGrown"
        class="fixed bottom-20 md:bottom-5 right-4 sm:right-5 z-[60] w-14 h-14 rounded-full bg-gradient-to-br from-emerald-600 to-teal-500 hover:brightness-105 text-white shadow-xl flex items-center justify-center transition-transform hover:scale-105">
        ${renderFlexAiLogoSvg('w-8 h-8')}
      </button>

      <div id="fg-chat-panel"
        class="hidden fixed inset-x-2 top-16 bottom-20 sm:inset-x-auto sm:top-auto sm:bottom-24 sm:right-5 z-[70] sm:w-96 sm:h-[480px] sm:max-h-[70vh] bg-white rounded-2xl shadow-2xl border border-gray-200 flex flex-col overflow-hidden">
        <div class="bg-gradient-to-r from-emerald-600 to-teal-500 text-white px-4 py-3 flex items-center justify-between shrink-0">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-full bg-white/15 ring-1 ring-white/30 flex items-center justify-center shrink-0">
              ${renderFlexAiLogoSvg('w-6 h-6')}
            </div>
            <div>
              <div class="font-bold text-sm leading-tight">Trợ lý AI FlexGrown</div>
              <div class="text-[11px] text-emerald-100 flex items-center gap-1">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-200 inline-block"></span> Tập luyện &amp; Dinh dưỡng VN
              </div>
            </div>
          </div>
          <div class="flex items-center gap-1.5">
            <button id="fg-chat-clear" type="button" title="Xóa lịch sử trò chuyện" aria-label="Xóa lịch sử trò chuyện"
              class="w-9 h-9 rounded-full hover:bg-white/20 flex items-center justify-center text-xs">
              <i class="fas fa-trash-alt"></i>
            </button>
            <button id="fg-chat-close" type="button" aria-label="Đóng khung chat"
              class="w-9 h-9 rounded-full hover:bg-white/20 flex items-center justify-center">
              <i class="fas fa-times"></i>
            </button>
          </div>
        </div>

        <div id="fg-chat-messages" class="flex-1 overflow-y-auto p-3.5 space-y-3 bg-slate-50 text-sm"></div>

        <div id="fg-chat-quick" class="px-3 py-2 bg-white border-t border-gray-100 flex gap-1.5 fg-chat-quick shrink-0">
          ${CHAT_CONFIG.QUICK_REPLIES.map(q => `
            <button type="button" data-quick="${escapeHtml(q)}"
              class="whitespace-nowrap shrink-0 text-xs px-2.5 py-1.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 transition">
              ${escapeHtml(q)}
            </button>
          `).join('')}
        </div>

        <form id="fg-chat-form" class="p-3 bg-white border-t border-gray-100 flex items-end gap-2 shrink-0">
          <textarea id="fg-chat-input" rows="1" placeholder="Hỏi về bài tập, món ăn, TDEE..."
            class="flex-1 resize-none max-h-24 text-sm border border-gray-200 rounded-xl px-3 py-2 focus:outline-none focus:ring-2 focus:ring-emerald-400"></textarea>
          <button id="fg-chat-send" type="submit" aria-label="Gửi tin nhắn"
            class="w-10 h-10 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:bg-gray-300 text-white flex items-center justify-center shrink-0 transition">
            <i class="fas fa-paper-plane text-sm"></i>
          </button>
        </form>
      </div>
    `;

    document.body.appendChild(root);

    document.getElementById('fg-chat-toggle').addEventListener('click', () => togglePanel());
    document.getElementById('fg-chat-close').addEventListener('click', () => setOpen(false));
    document.getElementById('fg-chat-clear').addEventListener('click', clearHistory);
    document.getElementById('fg-chat-form').addEventListener('submit', handleSubmit);

    const input = document.getElementById('fg-chat-input');
    input.addEventListener('input', () => {
      input.style.height = 'auto';
      input.style.height = Math.min(input.scrollHeight, 96) + 'px';
    });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        document.getElementById('fg-chat-form').requestSubmit();
      }
    });

    const quick = document.getElementById('fg-chat-quick');
    quick.addEventListener('wheel', (e) => {
      if (quick.scrollWidth <= quick.clientWidth || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;
      e.preventDefault();
      quick.scrollBy({ left: e.deltaY, behavior: 'auto' });
    }, { passive: false });

    document.querySelectorAll('[data-quick]').forEach(btn => {
      btn.addEventListener('click', () => sendMessage(btn.getAttribute('data-quick')));
    });

    renderMessages();
  }

  function setOpen(next) {
    const panel = document.getElementById('fg-chat-panel');
    const toggleBtn = document.getElementById('fg-chat-toggle');
    if (!panel || !toggleBtn) return;
    isOpen = !!next;
    panel.classList.toggle('hidden', !isOpen);
    panel.style.display = isOpen ? 'flex' : 'none';
    toggleBtn.innerHTML = isOpen
      ? '<i class="fas fa-chevron-down text-xl"></i>'
      : renderFlexAiLogoSvg('w-8 h-8');
    if (isOpen) {
      if (document.getElementById('fg-sidebar')?.classList.contains('fg-tablet-expanded')) {
        document.getElementById('fg-sb-backdrop')?.click();
      }
      scrollToBottom();
      setTimeout(() => document.getElementById('fg-chat-input')?.focus(), 50);
    }
  }

  // Mở/đóng khung chat: thuần giao diện, KHÔNG gọi API (API chỉ gọi khi gửi tin nhắn).
  function togglePanel(forceOpen) {
    const wantOpen = typeof forceOpen === 'boolean' ? forceOpen : !isOpen;
    try {
      if (!document.getElementById('fg-chat-panel')) injectWidget();
      if (wantOpen && getUserStorageKey() !== activeStorageKey) {
        messages = loadHistory();
        renderMessages();
      }
    } catch (err) {
      console.warn('[AI Chat] prepare error (bỏ qua, vẫn mở khung):', err);
    }
    setOpen(wantOpen);
  }

  window.FlexChat = {
    open: () => togglePanel(true),
    close: () => setOpen(false),
    toggle: () => togglePanel()
  };

  function clearHistory() {
    messages = [{ role: 'assistant', content: 'Đã làm mới cuộc trò chuyện. Bạn cần mình hỗ trợ gì tiếp theo?' }];
    saveHistory();
    renderMessages();
  }

  function renderMessages() {
    const box = document.getElementById('fg-chat-messages');
    if (!box) return;
    box.innerHTML = messages.map(m => {
      const isUser = m.role === 'user';
      return `
        <div class="flex ${isUser ? 'justify-end' : 'justify-start'}">
          <div class="max-w-[85%] px-3.5 py-2.5 rounded-2xl leading-relaxed shadow-sm ${
            isUser
              ? 'bg-emerald-600 text-white rounded-br-sm'
              : 'bg-white text-gray-800 border border-gray-100 rounded-bl-sm'
          }">
            ${formatMessage(m.content, isUser)}
          </div>
        </div>`;
    }).join('');

    if (isLoading) {
      box.innerHTML += `
        <div class="flex justify-start">
          <div class="bg-white border border-gray-100 rounded-2xl rounded-bl-sm px-4 py-3 shadow-sm flex gap-1">
            <span class="fg-dot"></span><span class="fg-dot"></span><span class="fg-dot"></span>
          </div>
        </div>`;
    }
    scrollToBottom();
  }

  function scrollToBottom() {
    const box = document.getElementById('fg-chat-messages');
    if (box) box.scrollTop = box.scrollHeight;
  }

  function handleSubmit(e) {
    e.preventDefault();
    const input = document.getElementById('fg-chat-input');
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    input.style.height = 'auto';
    sendMessage(text);
  }

  async function sendMessage(text) {
    if (isLoading || !text.trim()) return;
    if (typeof FlexAuth !== 'undefined' && typeof FlexAuth.isLoggedIn === 'function' && !FlexAuth.isLoggedIn()) {
      messages.push({ role: 'user', content: text });
      messages.push({ role: 'assistant', content: '🔒 Vui lòng đăng nhập để chat với Trợ lý AI FlexGrown.' });
      renderMessages();
      return;
    }

    const priorHistory = messages.slice(-CHAT_CONFIG.MAX_HISTORY_SEND);
    messages.push({ role: 'user', content: text });
    saveHistory();

    isLoading = true;
    const sendBtn = document.getElementById('fg-chat-send');
    if (sendBtn) sendBtn.disabled = true;
    renderMessages();

    try {
      const res = await fetch(resolveChatEndpoint(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          message: text,
          history: priorHistory,
          userContext: getClientContext()
        })
      });

      let data = null;
      try { data = await res.json(); } catch (_) {}

      if (!res.ok || (data && data.ok === false)) {
        const errMsg = (data && data.error) ? data.error : `Máy chủ trả lỗi HTTP ${res.status}.`;
        messages.push({ role: 'assistant', content: `⚠️ ${errMsg}` });
        return;
      }

      messages.push({
        role: 'assistant',
        content: (data && data.reply) || 'Mình chưa nhận được phản hồi hợp lệ từ máy chủ.'
      });
    } catch (err) {
      messages.push({
        role: 'assistant',
        content: '⚠️ Không kết nối được máy chủ Trợ lý AI (`/api/ai_chat.php`). Vui lòng kiểm tra kết nối mạng và thử lại sau giây lát.'
      });
    } finally {
      isLoading = false;
      if (sendBtn) sendBtn.disabled = false;
      saveHistory();
      renderMessages();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', injectWidget);
  } else {
    injectWidget();
  }
})();
