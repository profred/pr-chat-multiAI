<?php

namespace PerfexChat\Neuron\Services;

use GuzzleHttp\Client;
use NeuronAI\RAG\Document;

/**
 * Lấy thêm ngữ cảnh từ PACE AI Hub (khóa học sắp khai giảng, chương trình, bài
 * kho tri thức) qua POST /api/rag/search — chỉ tìm kiếm, hub không gọi LLM.
 *
 * Hub cố định role "all" phía server, nên khách ẩn danh trên widget không thể lấy
 * dữ liệu nội bộ. Mọi lỗi (hub chết, timeout, thiếu cấu hình) đều trả mảng rỗng:
 * bot vẫn trả lời bằng kho riêng như trước, không được chặn cuộc chat.
 */
class AiHubRetriever
{
    private const TIMEOUT_SECONDS = 3;

    public function __construct(private ?Client $http = null)
    {
    }

    /**
     * @return Document[]
     */
    public function search(string $query, int $limit = 4): array
    {
        $query = trim($query);
        $hubUrl = (string) env('AI_HUB_URL');
        $hubKey = (string) env('AI_HUB_API_KEY');

        if ($query === '' || $hubUrl === '' || $hubKey === '') {
            return [];
        }

        try {
            $response = ($this->http ?? new Client())->post(rtrim($hubUrl, '/') . '/api/rag/search', [
                'headers' => ['X-API-Key' => $hubKey, 'Accept' => 'application/json'],
                'json' => ['query' => mb_substr($query, 0, 1000), 'limit' => $limit],
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
            ]);

            if ($response->getStatusCode() !== 200) {
                log_message('error', 'AI Hub search HTTP ' . $response->getStatusCode());

                return [];
            }

            $body = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            log_message('error', 'AI Hub search failed: ' . $e->getMessage());

            return [];
        }

        $documents = [];
        foreach ((array) ($body['results'] ?? []) as $item) {
            $content = trim((string) ($item['content'] ?? ''));
            if ($content === '') {
                continue;
            }

            $title = trim((string) ($item['title'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));

            $document = new Document($content);
            $document->sourceType = 'PACE';
            // System prompt dặn dẫn nguồn dạng [Title](URL) — đưa sẵn url vào tên nguồn.
            $document->sourceName = $url !== '' ? "{$title} ({$url})" : ($title ?: 'PACE');
            $documents[] = $document;
        }

        return $documents;
    }
}
