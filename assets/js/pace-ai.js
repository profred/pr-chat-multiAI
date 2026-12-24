/**
 * PACE AI — phần dùng chung giữa widget chat (chat_toggled_new.php) và màn chat
 * toàn trang (Components/PaceAi.php): lịch sử trong sessionStorage, gọi askAi,
 * render câu trả lời an toàn.
 *
 * Lịch sử chỉ nằm trên trình duyệt của staff (không lưu server), cùng một khoá
 * cho cả hai màn nên hỏi ở widget thì màn toàn trang cũng thấy.
 */
(function (window) {
  'use strict';

  var MAX_HISTORY = 50;

  function storageKey(staffId) {
    return 'prchat_ai_' + staffId;
  }

  function loadHistory(staffId) {
    try {
      return JSON.parse(window.sessionStorage.getItem(storageKey(staffId))) || [];
    } catch (e) {
      return [];
    }
  }

  function saveHistory(staffId, messages) {
    try {
      var keep = messages
        .filter(function (m) { return m.status !== 'pending'; })
        .slice(-MAX_HISTORY)
        .map(function (m) {
          return {
            id: m.id, sender_id: m.sender_id, is_ai: !!m.is_ai, message: m.message,
            time_sent: m.time_sent, status: m.status, sources: m.sources || [], ai_notice: m.ai_notice || ''
          };
        });
      window.sessionStorage.setItem(storageKey(staffId), JSON.stringify(keep));
    } catch (e) {
      // sessionStorage có thể bị chặn (chế độ riêng tư) — chỉ mất lịch sử, chat vẫn chạy.
    }
  }

  function escapeHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function link(url, text) {
    return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + text + '</a>';
  }

  /**
   * Escape toàn bộ trước, sau đó chỉ dựng lại link http(s), chữ đậm, xuống dòng.
   * @param {object} message {message, is_ai, sources[{title,url}], ai_notice}
   * @param {string} sourcesLabel nhãn "Nguồn"
   */
  function formatHtml(message, sourcesLabel) {
    var html = escapeHtml(message.message)
      .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, function (m, text, url) { return link(url, text); })
      .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
      .replace(/\n/g, '<br>');

    if (message.is_ai && message.sources && message.sources.length) {
      html += '<div class="prchat-ai-sources"><small><strong>' + escapeHtml(sourcesLabel) + ':</strong><br>' +
        message.sources.map(function (s) {
          return /^https?:\/\//i.test(s.url || '') ? link(escapeHtml(s.url), escapeHtml(s.title)) : escapeHtml(s.title);
        }).join('<br>') +
        '</small></div>';
    }
    if (message.is_ai && message.ai_notice) {
      html += '<div class="prchat-ai-notice"><small><em>' + escapeHtml(message.ai_notice) + '</em></small></div>';
    }
    return html;
  }

  /**
   * Gửi câu hỏi tới Prchat_Controller::askAi. Luôn resolve (không reject):
   * {success, answer, sources, ai_notice} hoặc {success:false, message}.
   */
  function ask(url, question, csrf, fallbackError) {
    var formData = new FormData();
    formData.append('question', question);
    if (csrf && csrf.name) {
      formData.append(csrf.name, csrf.hash);
    }
    return window.fetch(url, {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: formData
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        return data && data.success ? data : { success: false, message: (data && data.message) || fallbackError };
      })
      .catch(function () {
        return { success: false, message: fallbackError };
      });
  }

  window.PaceAi = {
    loadHistory: loadHistory,
    saveHistory: saveHistory,
    formatHtml: formatHtml,
    escapeHtml: escapeHtml,
    ask: ask
  };
})(window);
