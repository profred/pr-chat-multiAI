<?php

namespace PerfexChat\Neuron\MCP;

use NeuronAI\MCP\McpConnector;
use NeuronAI\MCP\McpException;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolInterface;

/**
 * McpConnector backed by a Streamable HTTP server.
 *
 * Also the first of the three layers that keep a sick MCP server from taking
 * the chatbot down with it:
 *
 *   1. tools() swallows a failing tools/list and returns [], so the server is
 *      simply absent from this reply.
 *   2. a failing tools/call is handed back to the model as text, so it can
 *      say what went wrong or answer from what it already has, instead of the
 *      whole chat turn ending in an exception.
 *   3. chatbot_mcp_tools() wraps each connector separately, so one dead
 *      server never hides the healthy ones.
 */
class HttpConnector extends McpConnector
{
    /** @var array<string, mixed> */
    private array $server;

    /**
     * @param array<string, mixed> $server A normalized entry from chatbot_mcp_servers().
     */
    public function __construct(array $server)
    {
        // Not calling parent::__construct(): it builds the stdio-only client.
        $this->server = $server;

        $this->client = new StreamableHttpClient([
            'url'        => $server['url'] ?? '',
            'headers'    => $server['headers'] ?? [],
            'timeout'    => $server['timeout'] ?? CHATBOT_MCP_DEFAULT_TIMEOUT,
            'verify_ssl' => $server['verify_ssl'] ?? false,
        ]);
    }

    /**
     * @return ToolInterface[]
     */
    public function tools(): array
    {
        try {
            return parent::tools();
        } catch (\Throwable $e) {
            log_message('error', sprintf(
                'prchat MCP: skipping server "%s" (%s): %s',
                $this->server['title'] ?? $this->server['id'] ?? '?',
                $this->server['url'] ?? '?',
                $e->getMessage()
            ));

            return [];
        }
    }

    /**
     * Same conversion as the parent, but a tool that fails at call time
     * reports the failure instead of throwing.
     *
     * @param array<string, mixed> $item
     */
    protected function createTool(array $item): ToolInterface
    {
        $tool = parent::createTool($item);

        if (!$tool instanceof Tool) {
            return $tool;
        }

        $label  = $this->server['title'] ?? ($this->server['url'] ?? 'MCP server');
        $client = $this->client;
        $name   = (string) ($item['name'] ?? '');

        $tool->setCallable(function (...$arguments) use ($client, $name, $item, $label) {
            try {
                $response = $client->callTool($name, $arguments);

                if (array_key_exists('error', $response)) {
                    throw new McpException((string) ($response['error']['message'] ?? 'unknown error'));
                }

                return $this->readContent($response);
            } catch (\Throwable $e) {
                log_message('error', sprintf(
                    'prchat MCP: tool "%s" on "%s" failed: %s',
                    $item['name'] ?? '?',
                    $label,
                    $e->getMessage()
                ));

                // Returned, not thrown: the model reads this and carries on.
                return sprintf(
                    'The tool "%s" (%s) is unavailable right now: %s. '
                    . 'Answer from what you already know, and say that this source could not be reached.',
                    $item['name'] ?? 'unknown',
                    $label,
                    $e->getMessage()
                );
            }
        });

        return $tool;
    }

    /**
     * Flatten an MCP tool result into something the model can read.
     *
     * The parent only looks at the first content item; a server that answers
     * with several text blocks would silently lose all but one, so they are
     * joined here instead.
     *
     * @param array<string, mixed> $response
     * @return string|array<string, mixed>
     */
    private function readContent(array $response)
    {
        $content = $response['result']['content'] ?? [];

        if (!is_array($content) || $content === []) {
            return 'The tool returned no content.';
        }

        $text = [];

        foreach ($content as $part) {
            if (!is_array($part)) {
                continue;
            }

            $type = $part['type'] ?? '';

            if ($type === 'text') {
                $text[] = (string) ($part['text'] ?? '');
            } elseif ($type === 'image') {
                // An image cannot be merged with text; hand it back as-is.
                return $part;
            }
        }

        if ($text === []) {
            return 'The tool returned content in a format this chatbot cannot read.';
        }

        return implode("\n\n", $text);
    }

    /**
     * Handshake only, for the admin "Test" button.
     *
     * @return array{success: bool, message: string, tools?: string[]}
     */
    public function test(): array
    {
        try {
            $tools = $this->client->listTools();
        } catch (McpException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        $names = [];

        foreach ($tools as $tool) {
            if (isset($tool['name'])) {
                $names[] = (string) $tool['name'];
            }
        }

        return [
            'success' => true,
            'message' => sprintf('Kết nối thành công. Server khai báo %d tool.', count($names)),
            'tools'   => $names,
        ];
    }
}
