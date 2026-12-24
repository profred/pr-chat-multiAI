<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * Gói tiếng Việt của prchat — mới dịch phần widget chatbot mà khách truy cập nhìn thấy.
 *
 * Nạp bản tiếng Anh trước rồi ghi đè: register_language_files() của Perfex chỉ fallback
 * sang english khi KHÔNG có file vietnamese, nên một file thiếu key sẽ làm mọi màn hình
 * prchat của staff dùng tiếng Việt hiện key thô (chatbot_xxx). Key nào chưa dịch ở đây
 * vẫn hiện tiếng Anh như trước.
 */
require __DIR__ . '/../english/chat_lang.php';

$lang['chatbot_language_vietnamese'] = 'Tiếng Việt';

// Admin — điều phối lead
$lang['chatbot_lead_routing'] = 'Điều phối lead';
$lang['chatbot_lead_routing_help'] = 'Lead được khớp với contact sẵn có theo email/SĐT; lead đang mở cùng yêu cầu sẽ được dùng lại thay vì tạo trùng.';
$lang['chatbot_lead_request_name'] = 'Tên yêu cầu';
$lang['chatbot_lead_source'] = 'Nguồn lead';
$lang['chatbot_lead_source_default'] = 'Mặc định — "Chatbot"';
$lang['chatbot_lead_assigned_staff'] = 'Staff phụ trách';
$lang['chatbot_lead_assigned_staff_default'] = 'Staff đang xử lý hội thoại';

// Widget — giao diện chung
$lang['chatbot_widget_welcome']             = 'Xin chào! Tôi có thể giúp gì cho bạn?';
$lang['chatbot_widget_type_message']        = 'Nhập tin nhắn...';
$lang['chatbot_widget_reply_time']          = 'Chúng tôi thường phản hồi trong vài phút';
$lang['chatbot_widget_support_agent']       = 'Nhân viên hỗ trợ';
$lang['chatbot_widget_ai_assistant']        = 'Trợ lý AI';
$lang['chatbot_widget_staff_badge']         = 'Nhân viên';
$lang['chatbot_widget_conversation_ended']  = 'Cuộc trò chuyện đã kết thúc';
$lang['chatbot_widget_conversation_closed'] = 'Cuộc trò chuyện này đã được đóng.';
$lang['chatbot_widget_please_wait']         = 'Vui lòng chờ...';
$lang['chatbot_widget_start_new_chat']      = 'Bắt đầu cuộc trò chuyện mới';
$lang['chatbot_widget_new_message']         = 'Tin nhắn mới...';
$lang['chatbot_widget_choose_language']     = 'Ngôn ngữ';
$lang['chatbot_widget_message_limit']       = 'Bạn đã đạt giới hạn số tin nhắn cho cuộc trò chuyện này. Vui lòng liên hệ trực tiếp với chúng tôi để được hỗ trợ thêm.';
$lang['chatbot_widget_error_generic']       = 'Đã có lỗi xảy ra. Vui lòng thử lại.';
$lang['chatbot_widget_error_network']       = 'Lỗi kết nối mạng. Vui lòng thử lại.';
$lang['chatbot_widget_error_send']          = 'Xin lỗi, đã có lỗi xảy ra. Vui lòng thử lại.';

// Widget — form thông tin trước khi chat
$lang['chatbot_widget_lead_title']     = 'Trước khi bắt đầu';
$lang['chatbot_widget_lead_subtitle']  = 'Vui lòng cho chúng tôi biết đôi chút về bạn';
$lang['chatbot_widget_lead_start']     = 'Bắt đầu trò chuyện';
$lang['chatbot_widget_lead_success']   = 'Cảm ơn bạn! Thông tin đã được lưu. Chúng tôi có thể giúp gì cho bạn hôm nay?';
$lang['chatbot_lead_field_name']       = 'Họ tên';
$lang['chatbot_lead_field_email']      = 'Email';
$lang['chatbot_lead_field_phone']      = 'Số điện thoại';
$lang['chatbot_widget_email_invalid']  = 'Vui lòng nhập địa chỉ email hợp lệ.';
$lang['chatbot_widget_name_required']  = 'Vui lòng nhập họ tên.';
$lang['chatbot_widget_phone_required'] = 'Vui lòng nhập số điện thoại.';
$lang['chatbot_lead_success_default']  = 'Cảm ơn bạn! Chúng tôi sẽ liên hệ lại sớm.';

// Widget — quyền riêng tư
$lang['chatbot_widget_gdpr_default']   = 'Khi trò chuyện, bạn đồng ý với chính sách bảo mật của chúng tôi.';
$lang['chatbot_widget_gdpr_agree']     = 'Tôi đồng ý';
$lang['chatbot_widget_gdpr_required']  = 'Vui lòng chấp nhận chính sách bảo mật để tiếp tục.';
$lang['chatbot_widget_privacy_policy'] = 'Chính sách bảo mật';

// Chuyển sang nhân viên
$lang['chatbot_escalation_lead_title']       = 'Thông tin liên hệ';
$lang['chatbot_escalation_lead_subtitle']    = 'Giúp chúng tôi kết nối bạn với đúng nhân viên hỗ trợ';
$lang['chatbot_escalation_submit']           = 'Gửi và tiếp tục';
$lang['chatbot_escalation_success']          = 'Cảm ơn bạn! Thông tin đã được gửi. Nhân viên hỗ trợ sẽ trao đổi với bạn trong giây lát.';
$lang['chatbot_escalation_form_intro']       = 'Tôi rất sẵn lòng kết nối bạn với nhân viên của chúng tôi. Vui lòng điền thông tin bên dưới để chúng tôi hỗ trợ bạn tốt hơn.';
$lang['chatbot_fallback_suggest_escalation'] = 'Tôi chưa tìm được câu trả lời phù hợp cho bạn. Bạn có muốn trao đổi với nhân viên hỗ trợ không?';
$lang['chatbot_no_staff_available']          = 'Hiện chưa có nhân viên hỗ trợ trực tuyến. Tôi sẽ cố gắng hết sức để giúp bạn. Bạn cần hỗ trợ gì?';
$lang['chatbot_staff_joined']                = '%s đã tham gia cuộc trò chuyện.';
$lang['chatbot_closed_by_staff']             = 'Cuộc trò chuyện đã được %s đóng lại. Cảm ơn bạn đã trò chuyện cùng chúng tôi!';
$lang['chatbot_conversation_has_been_closed'] = 'Cuộc trò chuyện này đã được đóng.';

// Đánh giá cuộc trò chuyện
$lang['chatbot_csat_rate_conversation']   = 'Đánh giá cuộc trò chuyện';
$lang['chatbot_csat_comment_placeholder'] = 'Chia sẻ cảm nhận của bạn (không bắt buộc)';
$lang['chatbot_csat_submit']              = 'Gửi đánh giá';
$lang['chatbot_csat_skip']                = 'Bỏ qua';
$lang['chatbot_csat_thank_you']           = 'Cảm ơn bạn đã góp ý!';

// Gợi ý, popup, trạng thái đang trả lời
$lang['chatbot_proactive_suggested_title']       = 'Câu hỏi gợi ý';
$lang['chatbot_suggested_question_unavailable']  = 'Câu hỏi đã chọn không còn khả dụng.';
$lang['chatbot_launcher_popup_default']          = 'Xin chào! Bạn cần hỗ trợ gì cứ hỏi nhé.';
$lang['chatbot_launcher_popup_dismiss']          = 'Đóng';
$lang['chatbot_thinking_1'] = 'Đang suy nghĩ...';
$lang['chatbot_thinking_2'] = 'Đang phân tích câu hỏi...';
$lang['chatbot_thinking_3'] = 'Đang xử lý...';
$lang['chatbot_thinking_4'] = 'Đang tìm trong cơ sở kiến thức...';
$lang['chatbot_thinking_5'] = 'Đang chuẩn bị câu trả lời...';
$lang['chatbot_thinking_6'] = 'Vui lòng chờ một chút...';
$lang['chatbot_thinking_7'] = 'Đang xử lý yêu cầu...';
$lang['chatbot_error_processing']  = 'Xin lỗi, tôi đang gặp sự cố khi xử lý yêu cầu của bạn. Vui lòng thử lại.';
$lang['chatbot_rate_limit_exceeded'] = 'Bạn gửi tin nhắn quá nhanh. Vui lòng chờ một lát rồi gửi tiếp.';

// Viber-style header last seen (chat_settings.php)
$lang['chatbot_today']     = 'Hôm nay';
$lang['chatbot_yesterday'] = 'Hôm qua';
$lang['chat_at_time']      = 'lúc';
