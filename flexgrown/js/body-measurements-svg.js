/* =============================================
   FlexGrown – Interactive Body Measurement Illustrations (Phase 5)
   - Tô đỏ đúng vùng giải phẫu trên hình cơ thể người: Eo, Ngực, Vai, Bắp tay, Hông, Đùi
   - Thước dây đo chiều cao + Biểu tượng Mục tiêu Calo & Tỷ lệ mỡ cơ thể
   ============================================= */
const FlexBodyMeasureSVG = (() => {
  'use strict';

  function bodySilhouetteBase(zone, highlightMarkup) {
    const bId = 'fgBmBody_' + zone;
    const rId = 'fgBmRed_' + zone;
    const bodyHtml = highlightMarkup.replaceAll('url(#fgBmRed)', `url(#${rId})`);
    return `
      <svg viewBox="0 0 120 220" class="w-24 h-40 shrink-0 select-none" role="img" aria-label="Minh họa vùng đo cơ thể">
        <defs>
          <linearGradient id="${bId}" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#e2e8f0"/>
            <stop offset="100%" stop-color="#cbd5e1"/>
          </linearGradient>
          <linearGradient id="${rId}" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0%" stop-color="#f87171"/>
            <stop offset="100%" stop-color="#dc2626"/>
          </linearGradient>
        </defs>
        <!-- Head & Neck -->
        <circle cx="60" cy="24" r="13" fill="url(#${bId})" stroke="#94a3b8" stroke-width="1.4"/>
        <rect x="54" y="36" width="12" height="10" rx="4" fill="url(#${bId})" stroke="#94a3b8" stroke-width="1.2"/>
        <!-- Torso + Arms + Legs clean anatomical outline -->
        <path d="M38 48 Q60 43 82 48 L96 56 L104 102 Q104 108 98 108 Q93 108 91 102 L85 68 L81 94 L84 122 L83 186 Q83 206 74 206 Q66 206 65 186 L62 134 L58 134 L55 186 Q54 206 46 206 Q37 206 37 186 L36 122 L39 94 L35 68 L29 102 Q27 108 22 108 Q16 108 16 102 L24 56 Z"
              fill="url(#${bId})" stroke="#94a3b8" stroke-width="1.5" stroke-linejoin="round"/>
        ${bodyHtml}
      </svg>`;
  }

  function renderZone(zone) {
    switch (zone) {
      case 'waist':
        return bodySilhouetteBase('waist', `
          <!-- Red Highlight: Waist (Vòng eo) -->
          <rect x="37" y="88" width="46" height="16" rx="7" fill="url(#fgBmRed)" opacity="0.9"/>
          <line x1="25" y1="96" x2="95" y2="96" stroke="#b91c1c" stroke-width="2" stroke-dasharray="4 3"/>
          <circle cx="25" cy="96" r="3" fill="#dc2626"/><circle cx="95" cy="96" r="3" fill="#dc2626"/>
        `);
      case 'chest':
        return bodySilhouetteBase('chest', `
          <!-- Red Highlight: Chest (Vòng ngực) -->
          <path d="M37 56 Q60 52 83 56 L82 76 Q60 80 38 76 Z" fill="url(#fgBmRed)" opacity="0.9"/>
          <line x1="25" y1="66" x2="95" y2="66" stroke="#b91c1c" stroke-width="2" stroke-dasharray="4 3"/>
          <circle cx="25" cy="66" r="3" fill="#dc2626"/><circle cx="95" cy="66" r="3" fill="#dc2626"/>
        `);
      case 'shoulder':
        return bodySilhouetteBase('shoulder', `
          <!-- Red Highlight: Shoulders (Vai) -->
          <path d="M23 56 Q60 41 97 56 L92 67 Q60 55 28 67 Z" fill="url(#fgBmRed)" opacity="0.92"/>
          <line x1="16" y1="53" x2="104" y2="53" stroke="#b91c1c" stroke-width="2" stroke-dasharray="4 3"/>
          <circle cx="16" cy="53" r="3" fill="#dc2626"/><circle cx="104" cy="53" r="3" fill="#dc2626"/>
        `);
      case 'arm':
        return bodySilhouetteBase('arm', `
          <!-- Red Highlight: Left & Right Biceps (Bắp tay) -->
          <rect x="19" y="68" width="14" height="22" rx="6" transform="rotate(10 26 79)" fill="url(#fgBmRed)" opacity="0.92"/>
          <rect x="87" y="68" width="14" height="22" rx="6" transform="rotate(-10 94 79)" fill="url(#fgBmRed)" opacity="0.92"/>
          <line x1="12" y1="79" x2="38" y2="79" stroke="#b91c1c" stroke-width="1.8" stroke-dasharray="3 2"/>
          <line x1="82" y1="79" x2="108" y2="79" stroke="#b91c1c" stroke-width="1.8" stroke-dasharray="3 2"/>
        `);
      case 'hip':
        return bodySilhouetteBase('hip', `
          <!-- Red Highlight: Hips (Vòng hông) -->
          <path d="M35 108 L85 108 L86 128 Q60 134 34 128 Z" fill="url(#fgBmRed)" opacity="0.9"/>
          <line x1="23" y1="118" x2="97" y2="118" stroke="#b91c1c" stroke-width="2" stroke-dasharray="4 3"/>
          <circle cx="23" cy="118" r="3" fill="#dc2626"/><circle cx="97" cy="118" r="3" fill="#dc2626"/>
        `);
      case 'thigh':
        return bodySilhouetteBase('thigh', `
          <!-- Red Highlight: Left & Right Thighs (Vòng đùi) -->
          <rect x="36" y="134" width="21" height="28" rx="8" fill="url(#fgBmRed)" opacity="0.9"/>
          <rect x="63" y="134" width="21" height="28" rx="8" fill="url(#fgBmRed)" opacity="0.9"/>
          <line x1="28" y1="148" x2="92" y2="148" stroke="#b91c1c" stroke-width="1.8" stroke-dasharray="3 2"/>
        `);
      case 'height':
        return `
          <svg viewBox="0 0 120 220" class="w-24 h-40 shrink-0 select-none" role="img" aria-label="Thước dây đo chiều cao">
            <!-- Standing person outline (left) -->
            <circle cx="46" cy="28" r="12" fill="#e2e8f0" stroke="#94a3b8" stroke-width="1.4"/>
            <path d="M32 48 Q46 43 60 48 L67 96 L60 96 L58 70 L56 126 L56 196 Q56 204 51 204 Q46 204 46 196 L46 138 L44 138 L44 196 Q44 204 39 204 Q34 204 34 196 L34 126 L32 70 L30 96 L24 96 Z"
                  fill="#e2e8f0" stroke="#94a3b8" stroke-width="1.4" stroke-linejoin="round"/>
            <!-- Top & Bottom height guide lines -->
            <line x1="30" y1="15" x2="80" y2="15" stroke="#059669" stroke-width="2" stroke-dasharray="3 2"/>
            <line x1="24" y1="205" x2="80" y2="205" stroke="#059669" stroke-width="2" stroke-dasharray="3 2"/>
            <!-- Vertical Yellow/Emerald Measuring Tape Ruler (right) -->
            <rect x="80" y="14" width="24" height="192" rx="5" fill="#fef3c7" stroke="#d97706" stroke-width="1.8"/>
            <g stroke="#b45309" stroke-width="1.6" stroke-linecap="round">
              <line x1="80" y1="28" x2="92" y2="28"/><line x1="80" y1="40" x2="87" y2="40"/>
              <line x1="80" y1="52" x2="94" y2="52"/><line x1="80" y1="64" x2="87" y2="64"/>
              <line x1="80" y1="76" x2="92" y2="76"/><line x1="80" y1="88" x2="87" y2="88"/>
              <line x1="80" y1="100" x2="95" y2="100"/><line x1="80" y1="112" x2="87" y2="112"/>
              <line x1="80" y1="124" x2="92" y2="124"/><line x1="80" y1="136" x2="87" y2="136"/>
              <line x1="80" y1="148" x2="94" y2="148"/><line x1="80" y1="160" x2="87" y2="160"/>
              <line x1="80" y1="172" x2="92" y2="172"/><line x1="80" y1="184" x2="87" y2="184"/>
              <line x1="80" y1="196" x2="94" y2="196"/>
            </g>
            <text x="92" y="109" text-anchor="middle" font-size="8" font-weight="800" fill="#92400e">cm</text>
          </svg>`;
      case 'calories':
        return `
          <svg viewBox="0 0 120 120" class="w-20 h-20 shrink-0 select-none" role="img" aria-label="Mục tiêu Calo">
            <circle cx="60" cy="60" r="52" fill="#fffbeb" stroke="#fcd34d" stroke-width="4"/>
            <path d="M62 22 C62 22 86 42 86 67 C86 83 74 96 60 96 C46 96 34 83 34 67 C34 55 41 44 48 39 C47 47 51 52 54 53 C52 40 57 29 62 22 Z" fill="#f59e0b"/>
            <path d="M60 56 C60 56 71 65 71 75 C71 83 66 88 60 88 C54 88 49 83 49 75 C49 69 54 62 60 56 Z" fill="#fef3c7"/>
          </svg>`;
      case 'bodyFat':
        return `
          <svg viewBox="0 0 120 120" class="w-20 h-20 shrink-0 select-none" role="img" aria-label="Tỷ lệ mỡ cơ thể">
            <circle cx="60" cy="60" r="52" fill="#fef2f2" stroke="#fca5a5" stroke-width="4"/>
            <circle cx="60" cy="60" r="36" fill="none" stroke="#fee2e2" stroke-width="10"/>
            <path d="M60 24 A36 36 0 1 1 28 76" fill="none" stroke="#ef4444" stroke-width="10" stroke-linecap="round"/>
            <text x="60" y="66" text-anchor="middle" font-size="22" font-weight="900" fill="#b91c1c">%</text>
          </svg>`;
      default:
        return bodySilhouetteBase('default', '');
    }
  }

  return { renderZone };
})();
