<?php

namespace PerfexChat\Neuron\Observability;

/**
 * Đo thời gian từng bước của một lượt trả lời chatbot.
 *
 * Gắn vào agent bằng $agent->observe($timeline): vendor neuron-ai phát event
 * quanh mỗi giai đoạn (nạp tool/MCP, tiền xử lý, tra vector, gọi LLM, chạy
 * tool), nên phần lớn số đo lấy được mà không phải sửa vendor. Những bước nằm
 * ngoài hệ event — ví dụ gọi PACE AI Hub — dùng span() để đo thủ công.
 *
 * Một nhãn có thể lặp lại trong cùng một lượt: model gọi tool thì vòng
 * inference chạy lại. Báo cáo gộp theo nhãn kèm số lần, vì tổng thời gian của
 * cả nhóm mới là thứ cần nhìn.
 */
class ChatbotTimeline implements \SplObserver
{
    /**
     * Event mở => [event đóng, nhãn báo cáo].
     *
     * Cố ý KHÔNG đo chat-start/chat-stop và chat-rag-start/stop: vendor gọi đệ
     * quy chatAsync() sau mỗi lượt tool nên hai cặp này lồng nhau. Tổng thời
     * gian lấy từ lúc khởi tạo timeline, chính xác hơn.
     */
    private const PAIRS = [
        'tools-bootstrapping' => ['tools-bootstrapped', 'tools.bootstrap'],
        'rag-preprocessing'   => ['rag-preprocessed',   'rag.preprocess'],
        'rag-retrieving'      => ['rag-retrieved',      'rag.retrieve'],
        'rag-postprocessing'  => ['rag-postprocessed',  'rag.postprocess'],
        'inference-start'     => ['inference-stop',     'llm.inference'],
        'tool-calling'        => ['tool-called',        'tool.call'],
    ];

    private float $startedAt;

    /** @var array<string, string> event đóng => nhãn */
    private array $closers = [];

    /** @var array<string, float[]> nhãn => stack thời điểm mở */
    private array $open = [];

    /** @var array<string, array{ms: float, n: int}> nhãn => tổng cộng */
    private array $totals = [];

    /** @var string[] ghi chú thêm (model, số tài liệu...) */
    private array $notes = [];

    public function __construct()
    {
        $this->startedAt = microtime(true);

        foreach (self::PAIRS as [$stop, $label]) {
            $this->closers[$stop] = $label;
        }
    }

    /**
     * Nhận event từ agent. Chữ ký theo \SplObserver của vendor.
     */
    public function update(\SplSubject $subject, ?string $event = null, mixed $data = null): void
    {
        if ($event === null) {
            return;
        }

        if (isset(self::PAIRS[$event])) {
            $this->open[self::PAIRS[$event][1]][] = microtime(true);

            return;
        }

        if (!isset($this->closers[$event])) {
            return;
        }

        $label = $this->closers[$event];

        if (empty($this->open[$label])) {
            return;
        }

        $start = array_pop($this->open[$label]);

        if ($start !== null) {
            $this->record($label, (microtime(true) - $start) * 1000);
        }
    }

    /**
     * Đo một đoạn code bất kỳ. Trả lại đúng giá trị callback trả về, và vẫn
     * ghi nhận thời gian khi callback ném exception.
     */
    public function span(string $label, callable $callback): mixed
    {
        $start = microtime(true);

        try {
            return $callback();
        } finally {
            $this->record($label, (microtime(true) - $start) * 1000);
        }
    }

    public function record(string $label, float $milliseconds): void
    {
        if (!isset($this->totals[$label])) {
            $this->totals[$label] = ['ms' => 0.0, 'n' => 0];
        }

        $this->totals[$label]['ms'] += $milliseconds;
        $this->totals[$label]['n']++;
    }

    /**
     * Ghi chú không phải thời gian: model đang dùng, số tài liệu lấy được...
     */
    public function note(string $key, string|int|float $value): void
    {
        $this->notes[$key] = $key . '=' . $value;
    }

    public function totalMs(): float
    {
        return (microtime(true) - $this->startedAt) * 1000;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $steps = [];

        foreach ($this->totals as $label => $entry) {
            $steps[$label] = [
                'ms' => round($entry['ms'], 1),
                'n'  => $entry['n'],
            ];
        }

        return [
            'total_ms' => round($this->totalMs(), 1),
            'steps'    => $steps,
        ];
    }

    /**
     * Một dòng gọn để đọc trong log.
     */
    public function render(string $prefix = ''): string
    {
        $parts = [];

        foreach ($this->totals as $label => $entry) {
            $parts[] = $label . '=' . round($entry['ms']) . 'ms'
                . ($entry['n'] > 1 ? '(x' . $entry['n'] . ')' : '');
        }

        // Bước nào chưa đóng nghĩa là lượt chat chết giữa chừng ở đúng bước đó.
        foreach ($this->open as $label => $pending) {
            if ($pending !== []) {
                $parts[] = $label . '=CHUA-XONG';
            }
        }

        return trim(
            ($prefix !== '' ? $prefix . ' ' : '')
            . 'total=' . round($this->totalMs()) . 'ms'
            . ($this->notes === [] ? '' : ' [' . implode(' ', $this->notes) . ']')
            . ($parts === [] ? '' : ' | ' . implode(' | ', $parts))
        );
    }

    /** Option that turns the timing file on. Absent or anything but "1" means off. */
    public const OPTION = 'chatbot_timing_log';

    /**
     * Is the timing file switched on?
     *
     * Off unless someone turns it on. The file gets a line per visitor
     * message and nothing rotates or deletes it, so leaving it running on a
     * live site means a file that only ever grows. Turn it on in the chatbot
     * Settings tab while measuring, then turn it off again.
     */
    public static function isEnabled(): bool
    {
        return function_exists('get_option')
            && (string) get_option(self::OPTION) === '1';
    }

    /**
     * Ghi ra file riêng, KHÔNG dùng log_message().
     *
     * Lý do: log_threshold của CI ở production là 0 (tắt hẳn) và ở development
     * là 1 (chỉ ERROR), nên mức 'info' không bao giờ được ghi. Trộn số đo vào
     * log lỗi thì vừa mất khi về production vừa làm nhiễu log lỗi thật.
     */
    public function log(string $prefix = ''): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $dir = rtrim((string) (config_item('log_path') ?: APPPATH . 'logs/'), '/\\') . DIRECTORY_SEPARATOR;

        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }

        @file_put_contents(
            $dir . 'prchat-timing-' . date('Y-m-d') . '.log',
            date('Y-m-d H:i:s') . ' ' . $this->render($prefix) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }
}
