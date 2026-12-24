<?php

namespace PerfexChat\Neuron\MCP;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use NeuronAI\MCP\McpClient;
use NeuronAI\MCP\McpException;

/**
 * MCP client speaking Streamable HTTP (protocol 2025-03-26).
 *
 * The vendored McpClient only supports stdio and throws for a URL config, so
 * this replaces its three JSON-RPC methods with ones that POST to an endpoint.
 * It extends McpClient purely so McpConnector's `protected McpClient $client`
 * type still holds; the parent constructor is never called and the parent's
 * private $transport stays untouched, which is what keeps this safe across a
 * vendor update.
 *
 * The transport allows a server to answer either with a plain JSON body or
 * with an SSE stream carrying one message, so both are parsed here. We never
 * open the long-lived GET stream: a PHP-FPM worker blocked on it would be a
 * worker not serving chat requests.
 */
class StreamableHttpClient extends McpClient
{
    private Client $http;

    private string $url;

    /** @var array<string, string> */
    private array $headers;

    private int $timeout;

    private int $id = 0;

    private ?string $sessionId = null;

    private bool $initialized = false;

    /**
     * @param array<string, mixed> $config url, headers, timeout
     */
    public function __construct(array $config)
    {
        // Intentionally not calling parent::__construct(): it would throw.

        $url = trim((string) ($config['url'] ?? ''));

        if ($url === '') {
            throw new McpException('MCP server URL is required.');
        }

        $this->url     = $url;
        $this->timeout = (int) ($config['timeout'] ?? CHATBOT_MCP_DEFAULT_TIMEOUT);
        $this->headers = [];

        foreach ((array) ($config['headers'] ?? []) as $name => $value) {
            if (is_int($name) && is_array($value)) {
                // Accept the stored [['key' => ..., 'value' => ...]] shape too.
                $name  = $value['key'] ?? '';
                $value = $value['value'] ?? '';
            }

            $name = trim((string) $name);

            if ($name !== '') {
                $this->headers[$name] = (string) $value;
            }
        }

        $this->http = new Client([
            'timeout'         => $this->timeout,
            'connect_timeout' => min(5, $this->timeout),
            'http_errors'     => false,
            'verify'          => (bool) ($config['verify_ssl'] ?? false),
        ]);
    }

    /**
     * Perform the MCP handshake. Called lazily so constructing a client for a
     * server that turns out not to be needed costs nothing.
     */
    protected function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $response = $this->rpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities'    => (object) [],
            'clientInfo'      => (object) [
                'name'    => 'perfex-prchat',
                'version' => '1.0.0',
            ],
        ]);

        if (isset($response['error'])) {
            throw new McpException('MCP initialize failed: ' . $this->errorText($response));
        }

        $this->initialized = true;

        // Fire and forget: a server that rejects the notification is still usable.
        try {
            $this->notify('notifications/initialized');
        } catch (McpException $e) {
            log_message('debug', 'prchat MCP: initialized notification failed: ' . $e->getMessage());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws McpException
     */
    public function listTools(): array
    {
        $this->initialize();

        $tools  = [];
        $cursor = null;

        do {
            $params   = $cursor === null ? [] : ['cursor' => $cursor];
            $response = $this->rpc('tools/list', $params);

            if (isset($response['error'])) {
                throw new McpException('MCP tools/list failed: ' . $this->errorText($response));
            }

            foreach ((array) ($response['result']['tools'] ?? []) as $tool) {
                if (is_array($tool) && isset($tool['name'])) {
                    // A tool with no input schema would break McpConnector's
                    // property loop, so give it an empty one.
                    if (!isset($tool['inputSchema']['properties'])) {
                        $tool['inputSchema']['properties'] = [];
                    }

                    $tools[] = $tool;
                }
            }

            $cursor = $response['result']['nextCursor'] ?? null;
        } while (is_string($cursor) && $cursor !== '');

        return $tools;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws McpException
     */
    public function callTool(string $toolName, array $arguments = []): array
    {
        $this->initialize();

        $arguments = array_filter($arguments, fn ($value): bool => !is_null($value));

        $params = ['name' => $toolName];

        if ($arguments !== []) {
            $params['arguments'] = $arguments;
        }

        return $this->rpc('tools/call', $params);
    }

    /**
     * Send one JSON-RPC request and return the decoded message.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws McpException
     */
    private function rpc(string $method, array $params = []): array
    {
        $id      = ++$this->id;
        $payload = [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => $method,
        ];

        if ($params !== []) {
            $payload['params'] = $params;
        }

        $response = $this->send($payload);
        $body     = (string) $response->getBody();
        $message  = $this->decode($body, $response->getHeaderLine('Content-Type'));

        if ($message === null) {
            throw new McpException(sprintf(
                'MCP server returned no JSON-RPC message for %s (HTTP %d).',
                $method,
                $response->getStatusCode()
            ));
        }

        // A session id is handed out on initialize and must be echoed back.
        $session = $response->getHeaderLine('Mcp-Session-Id');

        if ($session !== '') {
            $this->sessionId = $session;
        }

        if (isset($message['id']) && (int) $message['id'] !== $id) {
            throw new McpException('MCP response id did not match the request.');
        }

        return $message;
    }

    /**
     * Send a notification: no id, and no response body is expected.
     *
     * @param array<string, mixed> $params
     * @throws McpException
     */
    private function notify(string $method, array $params = []): void
    {
        $payload = ['jsonrpc' => '2.0', 'method' => $method];

        if ($params !== []) {
            $payload['params'] = $params;
        }

        $this->send($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @throws McpException
     */
    private function send(array $payload): \Psr\Http\Message\ResponseInterface
    {
        $headers = array_merge($this->headers, [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json, text/event-stream',
        ]);

        if ($this->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        try {
            $response = $this->http->post($this->url, [
                'headers' => $headers,
                'json'    => $payload,
            ]);
        } catch (GuzzleException $e) {
            throw new McpException('MCP server unreachable: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();

        if ($status >= 400) {
            throw new McpException(sprintf(
                'MCP server returned HTTP %d: %s',
                $status,
                $this->snippet((string) $response->getBody())
            ));
        }

        return $response;
    }

    /**
     * Decode a response body that may be JSON or a one-message SSE stream.
     *
     * @return array<string, mixed>|null
     */
    private function decode(string $body, string $contentType): ?array
    {
        $body = trim($body);

        if ($body === '') {
            return null;
        }

        if (stripos($contentType, 'text/event-stream') !== false || strpos($body, 'data:') === 0) {
            $payload = '';

            foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
                if (strpos($line, 'data:') === 0) {
                    $payload .= substr($line, 5);
                }
            }

            $body = trim($payload);
        }

        if ($body === '') {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function errorText(array $response): string
    {
        $message = $response['error']['message'] ?? 'unknown error';
        $code    = $response['error']['code'] ?? null;

        return $code === null ? (string) $message : sprintf('%s (code %s)', $message, $code);
    }

    private function snippet(string $body): string
    {
        $body = trim(preg_replace('/\s+/', ' ', strip_tags($body)));

        return strlen($body) > 200 ? substr($body, 0, 200) . '...' : $body;
    }
}
