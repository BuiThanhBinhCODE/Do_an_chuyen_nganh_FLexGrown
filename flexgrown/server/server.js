const path = require('path');
require('dotenv').config({ path: path.join(__dirname, '.env') });
const express = require('express');
const cors = require('cors');

const app = express();
app.use(express.json({ limit: '100kb' }));

const allowedOrigins = (process.env.ALLOWED_ORIGIN || '')
  .split(',')
  .map(s => s.trim())
  .filter(Boolean);

app.use(cors({
  origin: allowedOrigins.length ? allowedOrigins : '*'
}));

const rateMap = new Map();
function isRateLimited(ip) {
  const now = Date.now();
  const recent = (rateMap.get(ip) || []).filter(t => now - t < 60_000);
  if (recent.length >= 15) return true;
  recent.push(now);
  rateMap.set(ip, recent);
  return false;
}

function buildSystemPrompt(userContext) {
  return `Bạn là trợ lý ảo của web FlexGrown. Trả lời tiếng Việt tự nhiên, ngắn gọn (dưới 160 từ cho câu hỏi đơn giản).
Chỉ tư vấn về chỉ số BMI, BMR (Mifflin-St Jeor), TDEE, lượng nước uống, kỹ thuật bài tập, cách tính calo tiêu hao (METs × cân nặng × thời gian) và hướng dẫn dùng FlexGrown.
Nếu người dùng hỏi triệu chứng bệnh/chấn thương nặng thì khuyên đi khám bác sĩ; không bịa tính năng chưa có và không tự ý đề xuất thực đơn món ăn chi tiết.
Dữ liệu người dùng hiện tại: ${JSON.stringify(userContext || {})}`;
}

function buildGeminiContents(history, message) {
  const contents = [];
  const pushTurn = (role, text) => {
    const clean = text.trim().slice(0, 1000);
    if (!clean) return;
    const last = contents[contents.length - 1];
    if (last && last.role === role) {
      last.parts[0].text += '\n' + clean;
    } else {
      contents.push({ role, parts: [{ text: clean }] });
    }
  };

  if (Array.isArray(history)) {
    for (const item of history.slice(-6)) {
      if (!item || typeof item.content !== 'string') continue;
      const role = item.role === 'user' ? 'user' : 'model';
      if (contents.length === 0 && role !== 'user') continue;
      pushTurn(role, item.content);
    }
  }
  pushTurn('user', message);
  return contents;
}

app.post('/api/chat', async (req, res) => {
  if (isRateLimited(req.ip)) {
    return res.status(429).json({ error: 'Bạn gửi quá nhanh, đợi 1 phút rồi hỏi tiếp nhé.' });
  }

  const { message, history, userContext } = req.body || {};
  if (!message || typeof message !== 'string' || message.trim().length > 1000) {
    return res.status(400).json({ error: 'Tin nhắn không hợp lệ (tối đa 1000 ký tự).' });
  }

  const apiKey = process.env.GEMINI_API_KEY;
  const model = process.env.GEMINI_MODEL;
  if (!apiKey || !model) {
    return res.status(500).json({ error: 'Thiếu GEMINI_API_KEY hoặc GEMINI_MODEL trong server/.env.' });
  }

  try {
    const endpoint = `https://generativelanguage.googleapis.com/v1beta/models/${encodeURIComponent(model)}:generateContent`;
    const response = await fetch(endpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'x-goog-api-key': apiKey
      },
      body: JSON.stringify({
        systemInstruction: { parts: [{ text: buildSystemPrompt(userContext) }] },
        contents: buildGeminiContents(history, message),
        generationConfig: {
          temperature: 0.5,
          maxOutputTokens: 1024
        }
      })
    });

    const data = await response.json();
    if (!response.ok) {
      console.error('Gemini API error:', response.status, JSON.stringify(data));
      if (response.status === 404) {
        return res.status(404).json({ error: `Model "${model}" không tồn tại hoặc không hỗ trợ :generateContent.` });
      }
      if (response.status === 429) {
        return res.status(429).json({ error: 'Chạm giới hạn Free Tier hoặc model không nằm trong Free Tier.' });
      }
      return res.status(502).json({ error: 'Lỗi từ dịch vụ AI (xem dòng Gemini API error ở terminal).' });
    }

    const parts = data?.candidates?.[0]?.content?.parts;
    const reply = (Array.isArray(parts)
      ? parts.filter(p => p && !p.thought && typeof p.text === 'string').map(p => p.text).join('').trim()
      : '')
      || 'Xin lỗi, mình chưa tạo được câu trả lời lúc này.';
    res.json({ reply });

  } catch (err) {
    console.error('Server error:', err);
    res.status(500).json({ error: 'Lỗi kết nối máy chủ.' });
  }
});

const port = process.env.PORT || 3001;
app.listen(port, () => console.log(`Chatbot server running at http://localhost:${port}`));
