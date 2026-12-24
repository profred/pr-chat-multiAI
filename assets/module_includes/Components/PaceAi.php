<?php
/*
 * PACE AI trong màn chat toàn trang (chat_full_view.php).
 *   loadChatComponent('PaceAi', ['part' => 'panel'])  — trong .content (Content.php)
 *   loadChatComponent('PaceAi', ['part' => 'script']) — sau init_tail (cần jQuery)
 *
 * Panel tách hẳn khỏi luồng chat staff (createChatBox, #pusherMessagesForm,
 * chatmessages): khi mở, .content có class pace-ai-active và mọi phần tử khác bị ẩn.
 * Lịch sử + render dùng chung assets/js/pace-ai.js với widget.
 */
$part = $params['part'] ?? 'panel';
$CI   = &get_instance();
?>
<?php if ($part === 'panel') : ?>
<div id="pace-ai-panel">
    <div class="pace-ai-header">
        <svg onclick="chatBackMobile()" class="chat_back_mobile" viewBox="0 0 24 24">
            <path d="M20,11V13H8L13.5,18.5L12.08,19.92L4.16,12L12.08,4.08L13.5,5.5L8,11H20Z" />
        </svg>
        <span class="pace-ai-avatar">AI</span>
        <div class="pace-ai-header-text">
            <div class="pace-ai-title"><?= _l('chat_ai_name'); ?></div>
            <div class="pace-ai-subtitle"><?= _l('chat_ai_subtitle'); ?></div>
        </div>
    </div>
    <div class="pace-ai-messages"></div>
    <form class="pace-ai-form" autocomplete="off">
        <textarea class="pace-ai-input" rows="1" maxlength="1000" placeholder="<?= _l('chat_type_a_message'); ?>..."></textarea>
        <button type="submit" class="pace-ai-send" title="<?= _l('send'); ?>"><i class="fa fa-paper-plane"></i></button>
    </form>
</div>
<style>
    #frame .content.pace-ai-active > *:not(#pace-ai-panel) { display: none !important; }
    #pace-ai-panel { display: none; height: 100%; flex-direction: column; }
    #frame .content.pace-ai-active > #pace-ai-panel { display: flex; }
    .pace-ai-header { display: flex; align-items: center; gap: 10px; padding: 12px 18px; border-bottom: 1px solid rgba(0, 0, 0, .08); }
    .pace-ai-avatar { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 50%; background: #2563eb; color: #fff; font-weight: 700; font-size: 14px; flex-shrink: 0; }
    .pace-ai-title { font-weight: 600; font-size: 15px; }
    .pace-ai-subtitle { font-size: 12px; opacity: .65; }
    .pace-ai-messages { flex: 1 1 auto; overflow-y: auto; padding: 18px 24px; display: flex; flex-direction: column; gap: 12px; min-height: 0; }
    .pace-ai-row { display: flex; gap: 8px; align-items: flex-start; }
    .pace-ai-row.me { justify-content: flex-end; }
    .pace-ai-row .pace-ai-avatar { width: 32px; height: 32px; font-size: 12px; }
    .pace-ai-bubble { max-width: min(760px, 85%); padding: 10px 14px; border-radius: 14px; line-height: 1.55; font-size: 14px; background: rgba(0, 0, 0, .04); border: 1px solid rgba(0, 0, 0, .06); word-break: break-word; }
    .pace-ai-row.me .pace-ai-bubble { background: #2563eb; color: #fff; border-color: #2563eb; }
    .pace-ai-row.error .pace-ai-bubble { border-color: #f59e0b; }
    .pace-ai-bubble a { text-decoration: underline; }
    .pace-ai-time { display: block; font-size: 11px; opacity: .55; margin-top: 4px; }
    .pace-ai-bubble .prchat-ai-sources { margin-top: 8px; padding-top: 6px; border-top: 1px solid rgba(0, 0, 0, .1); }
    .pace-ai-bubble .prchat-ai-notice { margin-top: 6px; opacity: .7; }
    .pace-ai-typing { display: inline-flex; gap: 4px; padding: 12px 14px; }
    .pace-ai-typing span { width: 6px; height: 6px; border-radius: 50%; background: currentColor; opacity: .4; animation: paceAiDot 1.2s infinite; }
    .pace-ai-typing span:nth-child(2) { animation-delay: .2s; }
    .pace-ai-typing span:nth-child(3) { animation-delay: .4s; }
    @keyframes paceAiDot { 0%, 100% { opacity: .2; } 50% { opacity: .9; } }
    .pace-ai-form { display: flex; gap: 8px; align-items: flex-end; padding: 12px 18px; border-top: 1px solid rgba(0, 0, 0, .08); }
    .pace-ai-input { flex: 1; resize: none; max-height: 140px; border: 1px solid rgba(0, 0, 0, .15); border-radius: 10px; padding: 9px 12px; font-size: 14px; background: transparent; color: inherit; }
    .pace-ai-send { border: 0; background: #2563eb; color: #fff; width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; }
    .pace-ai-send:disabled { opacity: .5; }
    .pace-ai-entry { display: flex; align-items: center; gap: 12px; padding: 14px 16px; cursor: pointer; border-bottom: 1px solid rgba(0, 0, 0, .06); transition: background-color .15s ease; }
    .pace-ai-entry:hover { background: rgba(0, 0, 0, .04); }
    .pace-ai-entry.active { background: rgba(59, 130, 246, .08); }
    .pace-ai-entry .pace-ai-avatar { position: relative; }
    .pace-ai-dot { position: absolute; right: 0; bottom: 0; width: 10px; height: 10px; border-radius: 50%; background: #22c55e; border: 2px solid #fff; }
    .pace-ai-entry-text { display: flex; flex-direction: column; min-width: 0; }
    .pace-ai-entry-name { font-weight: 600; font-size: 14px; }
    .pace-ai-entry-sub { font-size: 12px; opacity: .65; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    body.chat_dark .pace-ai-entry.active { background: rgba(59, 130, 246, .2); }
    body.chat_dark .pace-ai-bubble { background: rgba(255, 255, 255, .06); border-color: rgba(255, 255, 255, .08); }
    body.chat_dark .pace-ai-header, body.chat_dark .pace-ai-form, body.chat_dark .pace-ai-entry { border-color: rgba(255, 255, 255, .08); }
    body.chat_dark .pace-ai-input { border-color: rgba(255, 255, 255, .15); }
</style>
<?php else : ?>
<script src="<?= base_url('modules/prchat/assets/js/pace-ai.js?v=' . VERSIONING . '.1'); ?>"></script>
<script>
    (function($) {
        var staffId = <?= (int) get_staff_user_id(); ?>;
        var askUrl = '<?= admin_url('prchat/Prchat_Controller/askAi'); ?>';
        var csrf = {
            name: '<?= $CI->security->get_csrf_token_name(); ?>',
            hash: '<?= $CI->security->get_csrf_hash(); ?>'
        };
        var L = {
            welcome: <?= json_encode(_l('chat_ai_welcome')); ?>,
            sources: <?= json_encode(_l('chat_ai_sources')); ?>,
            error: <?= json_encode(_l('chat_ai_error')); ?>
        };
        var $panel = $('#pace-ai-panel');
        var $content = $('#frame .content');
        var $list = $panel.find('.pace-ai-messages');
        var $input = $panel.find('.pace-ai-input');
        var $send = $panel.find('.pace-ai-send');
        var messages = [];
        var waiting = false;

        function timeLabel(iso) {
            var m = moment(iso);
            return m.isValid() ? m.format('HH:mm') : '';
        }

        function render() {
            var shown = messages.length ? messages : [{ is_ai: true, sender_id: 'ai', message: L.welcome, time_sent: new Date().toISOString() }];
            var html = shown.map(function(m) {
                var cls = m.is_ai ? 'ai' : 'me';
                if (m.status === 'failed') cls += ' error';
                return '<div class="pace-ai-row ' + cls + '">' +
                    (m.is_ai ? '<span class="pace-ai-avatar">AI</span>' : '') +
                    '<div class="pace-ai-bubble">' + PaceAi.formatHtml(m, L.sources) +
                    '<span class="pace-ai-time">' + timeLabel(m.time_sent) + '</span></div></div>';
            }).join('');
            if (waiting) {
                html += '<div class="pace-ai-row ai"><span class="pace-ai-avatar">AI</span>' +
                    '<div class="pace-ai-bubble pace-ai-typing"><span></span><span></span><span></span></div></div>';
            }
            $list.html(html);
            $list.scrollTop($list[0].scrollHeight);
        }

        function enterAi() {
            messages = PaceAi.loadHistory(staffId);
            $('#contacts li.contact').removeClass('active');
            $('#contacts li a').removeClass('active_chat');
            $('.pace-ai-entry').addClass('active');
            $content.addClass('pace-ai-active');
            if (typeof animateContent === 'function') animateContent();
            render();
            $input.trigger('focus');
        }

        function leaveAi() {
            $content.removeClass('pace-ai-active');
            $('.pace-ai-entry').removeClass('active');
        }

        function send() {
            var question = $.trim($input.val());
            if (!question || waiting) return;
            messages.push({ id: 'ai_q_' + Date.now(), sender_id: staffId, message: question, time_sent: new Date().toISOString(), status: 'sent' });
            $input.val('');
            waiting = true;
            $send.prop('disabled', true);
            render();

            PaceAi.ask(askUrl, question, csrf, L.error).then(function(data) {
                messages.push({
                    id: 'ai_a_' + Date.now(),
                    sender_id: 'ai',
                    is_ai: true,
                    message: data.success ? data.answer : data.message,
                    sources: data.success ? (data.sources || []) : [],
                    ai_notice: data.success ? (data.ai_notice || '') : '',
                    time_sent: new Date().toISOString(),
                    status: data.success ? 'sent' : 'failed'
                });
                waiting = false;
                $send.prop('disabled', false);
                PaceAi.saveHistory(staffId, messages);
                render();
                $input.trigger('focus');
            });
        }

        $('.pace-ai-entry').on('click', enterAi).on('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                enterAi();
            }
        });

        <?php // Capture phase: handler danh sách staff/nhóm/khách `return false` (chặn bubble). ?>
        document.addEventListener('click', function(e) {
            if (e.target.closest && e.target.closest('.chat_contacts_list a, .chat_groups_list a, .chat_clients_list a, #frame .nav-tabs a')) {
                leaveAi();
            }
        }, true);

        $panel.on('submit', '.pace-ai-form', function(e) {
            e.preventDefault();
            send();
        });

        $input.on('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                send();
            }
        });
    })(jQuery);
</script>
<?php endif; ?>
