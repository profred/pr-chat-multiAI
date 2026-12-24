<?php

namespace PerfexChat\Neuron\Services;

use GuzzleHttp\Client;

/**
 * Liên hệ ảo "PACE AI" trong widget chat staff: hỏi PACE AI Hub qua POST /api/rag/ask
 * (cùng đường bot MS Teams dùng), hub tự tìm tài liệu và sinh câu trả lời.
 *
 * Role cố định "all": hub mới chỉ chứa dữ liệu D1 (khóa học, chương trình, kho tri
 * thức công khai). Hub che email/SĐT trong câu hỏi trước khi gửi LLM.
 */
class AiHubStaffAssistant
{
    private const TIMEOUT_SECONDS = 45;

    public function __construct(private ?Client $http = null)
    {
    }

    /**
     * @return array{success: bool, answer?: string, ai_notice?: string, sources?: array, message?: string}
     */
    public function ask(string $question): array
    {
        $hubUrl = (string) env('AI_HUB_URL');
        $hubKey = (string) env('AI_HUB_API_KEY');

        if ($hubUrl === '' || $hubKey === '') {
            return ['success' => false, 'message' => 'PACE AI chưa được cấu hình trên hệ thống.'];
        }

        try {
            $response = ($this->http ?? new Client())->post(rtrim($hubUrl, '/') . '/api/rag/ask', [
                'headers' => ['X-API-Key' => $hubKey, 'Accept' => 'application/json'],
                'json' => ['query' => $question, 'role' => 'all', 'audience' => 'staff'],
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => 5,
                'http_errors' => false,
            ]);

            if ($response->getStatusCode() !== 200) {
                log_message('error', 'AI Hub ask HTTP ' . $response->getStatusCode());

                return ['success' => false, 'message' => 'PACE AI đang bận, bạn thử lại sau ít phút.'];
            }

            $body = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            log_message('error', 'AI Hub ask failed: ' . $e->getMessage());

            return ['success' => false, 'message' => 'Không kết nối được PACE AI, bạn thử lại sau ít phút.'];
        }

        $answer = trim((string) ($body['answer'] ?? ''));
        if ($answer === '') {
            return ['success' => false, 'message' => 'PACE AI không trả lời được câu này.'];
        }

        $sources = [];
        foreach ((array) ($body['sources'] ?? []) as $source) {
            $title = trim((string) ($source['title'] ?? ''));
            $url = trim((string) ($source['url'] ?? ''));
            if ($title === '') {
                continue;
            }
            // Chỉ nhận link http(s) — url hiển thị thành <a> phía widget.
            $sources[] = ['title' => $title, 'url' => preg_match('#^https?://#i', $url) ? $url : ''];
        }

        return [
            'success' => true,
            'answer' => $answer,
            'ai_notice' => (string) ($body['ai_notice'] ?? ''),
            'sources' => $sources,
        ];
    }
}
