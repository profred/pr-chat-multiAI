<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * File được My_App_Router gộp chung với route mọi module — không `$route = [];`
 * vô điều kiện (xem modules/client_portal/config/routes.php).
 */
if (!isset($route) || !is_array($route)) {
    $route = [];
}

/*
 * URL công khai của chatbot widget, thay cho prchat/Chatbot_Controller/...:
 *
 *   chatwidget/<widget_key>                 -> script nhúng (widget)
 *   chatwidget/api/<action>/<widget_key>    -> API widget gọi về (config, message...)
 *   chatwidget/api/upload                   -> upload file từ widget
 *
 * Chạy được trên mọi host dùng chung docroot (poe.*, khaigiang.*...): base_url bám
 * theo host đang truy cập (application/config/config.php mục 4), nên api_url trong
 * script trả về cùng host với URL đã nạp script.
 *
 * Prepend: host public (khaigiang...) có catch-all `(:any)` của zillapage trong
 * my_routes.php, và thứ tự readdir() giữa các module khác nhau local/production —
 * route ở đây phải đứng trước mọi wildcard.
 *
 * URL cũ prchat/Chatbot_Controller/... vẫn chạy (gọi thẳng controller) cho các
 * website đã dán embed code cũ.
 */
$route = [
    'chatwidget/api/upload' => 'prchat/Chatbot_Controller/upload',
    'chatwidget/api/(config|message|history|lead|escalate|suggested_questions|suggested_answer|typing|submit_rating|confirm_escalation)/([A-Za-z0-9]+)'
        => 'prchat/Chatbot_Controller/$1/$2',
    'chatwidget/([A-Za-z0-9]+)' => 'prchat/Chatbot_Controller/widget/$1',

    /*
     * URL ngắn cho các trang admin hiện trên thanh địa chỉ. Chỉ trang, không phải endpoint
     * AJAX — những cái đó vẫn gọi prchat/<Controller>/<method>. URL cũ vẫn chạy.
     * Code nhận diện trang đang mở phải dựa vào router->fetch_method(), không dò
     * REQUEST_URI theo tên method (xem prchat_is_full_view()).
     */
    'admin/messaging'                => 'prchat/Prchat_Controller/chat_full_view',
    'admin/chatbot'                  => 'prchat/Chatbot_Admin/index',
    'admin/chatbot/support'          => 'prchat/Chatbot_Admin/live_chat',
    'admin/chatbot/support/(:num)'   => 'prchat/Chatbot_Admin/live_chat/$1',
    'admin/chatbot/analytics'        => 'prchat/Chatbot_Admin/analytics',
] + $route;
