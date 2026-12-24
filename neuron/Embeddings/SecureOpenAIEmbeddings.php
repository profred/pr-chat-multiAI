<?php

namespace PerfexChat\Neuron\Embeddings;

use GuzzleHttp\Client;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\Document;

/**
 * Embeddings provider for OpenAI and for anything that speaks the same contract.
 *
 * The endpoint is POST {base_uri}embeddings with {input, model} - the shape
 * OpenAI defined and that AnythingLLM, LocalAI, Ollama and LM Studio all
 * reimplement. Pointing this class at a self-hosted server is therefore only
 * a matter of $baseUri, which is why the whole provider swap lives here.
 *
 * "OpenAI" in the class name means that protocol, not that company: with
 * $baseUri set to a machine on the LAN, no request leaves the network.
 *
 * Two things differ between those servers and OpenAI itself:
 *
 *   - "dimensions" is an OpenAI extension for truncating the vector. Local
 *     servers either reject it or ignore it, and a value that disagrees with
 *     what the model actually returns is worse than silence, so null leaves
 *     the field out entirely.
 *   - Some models (the E5 family, BGE in some setups) need an asymmetric
 *     prefix: stored text and search query are marked differently.
 *     embedText() is what the RAG layer calls for a question, embedPassage()
 *     is what indexing calls for a document, so each gets its own prefix.
 *     Empty prefixes - OpenAI, MiniLM - make the two identical again.
 */
class SecureOpenAIEmbeddings implements EmbeddingsProviderInterface
{
    public const DEFAULT_BASE_URI = 'https://api.openai.com/v1/';

    protected string $apiKey;
    protected string $model;
    protected ?int $dimensions;
    protected string $queryPrefix;
    protected string $passagePrefix;
    protected string $baseUri;
    protected Client $client;

    /**
     * @param string      $apiKey     May be empty: a local server usually has no auth.
     * @param int|null    $dimensions null leaves the field out of the request.
     * @param string|null $baseUri    null means OpenAI. A trailing slash is added if missing.
     */
    public function __construct(
        string $apiKey,
        string $model = 'text-embedding-3-small',
        ?int $dimensions = 1536,
        ?string $baseUri = null,
        int $timeout = 30,
        string $queryPrefix = '',
        string $passagePrefix = ''
    ) {
        $this->apiKey        = $apiKey;
        $this->model         = $model;
        $this->dimensions    = $dimensions;
        $this->queryPrefix   = $queryPrefix;
        $this->passagePrefix = $passagePrefix;

        $baseUri = trim((string) ($baseUri ?? self::DEFAULT_BASE_URI));

        if ($baseUri === '') {
            $baseUri = self::DEFAULT_BASE_URI;
        }

        // Guzzle drops the last path segment of a base_uri that has no trailing
        // slash, which would turn .../v1/openai/ into .../v1/embeddings.
        if (substr($baseUri, -1) !== '/') {
            $baseUri .= '/';
        }

        $this->baseUri = $baseUri;

        $headers = ['Content-Type' => 'application/json'];

        if (trim($this->apiKey) !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        $this->client = new Client([
            'base_uri'        => $this->baseUri,
            'verify'          => false, // Local servers are plain HTTP or self-signed.
            'timeout'         => $timeout,
            'connect_timeout' => min(10, $timeout),
            'http_errors'     => false, // Handled below, with the body included.
            'headers'         => $headers,
        ]);
    }

    /**
     * Embed a search query. The RAG layer calls this with the visitor's question.
     */
    public function embedText(string $text): array
    {
        return $this->request($this->queryPrefix . $text);
    }

    /**
     * Embed a piece of stored knowledge. Indexing calls this one.
     */
    public function embedPassage(string $text): array
    {
        return $this->request($this->passagePrefix . $text);
    }

    /**
     * Embed several texts in one request, as passages.
     *
     * @param string[] $texts
     * @return array<int, array<int, float>>
     */
    public function embedTexts(array $texts): array
    {
        $prefixed = array_map(fn (string $text): string => $this->passagePrefix . $text, $texts);
        $data     = $this->post($prefixed);

        if (!isset($data['data']) || !is_array($data['data'])) {
            throw new \RuntimeException($this->describeBadResponse());
        }

        return array_map(fn (array $item): array => $item['embedding'], $data['data']);
    }

    /**
     * Embed a single document (interface method).
     */
    public function embedDocument(Document $document): Document
    {
        $document->embedding = $this->embedPassage($document->content);

        return $document;
    }

    /**
     * Embed several documents (interface method).
     *
     * @param Document[] $documents
     * @return Document[]
     */
    public function embedDocuments(array $documents): array
    {
        $texts      = array_map(fn (Document $doc): string => $doc->content, $documents);
        $embeddings = $this->embedTexts($texts);

        foreach ($documents as $i => $doc) {
            $doc->embedding = $embeddings[$i];
        }

        return $documents;
    }

    /**
     * The endpoint this provider talks to, for diagnostics and admin screens.
     */
    public function getEndpoint(): string
    {
        return $this->baseUri . 'embeddings';
    }

    /**
     * @return array<int, float>
     */
    private function request(string $text): array
    {
        $data = $this->post($text);

        if (!isset($data['data'][0]['embedding']) || !is_array($data['data'][0]['embedding'])) {
            throw new \RuntimeException($this->describeBadResponse());
        }

        return $data['data'][0]['embedding'];
    }

    /**
     * @param string|string[] $input
     * @return array<string, mixed>
     */
    private function post($input): array
    {
        $payload = [
            'input' => $input,
            'model' => $this->model,
        ];

        // Only OpenAI understands this one; see the class docblock.
        if ($this->dimensions !== null) {
            $payload['dimensions'] = $this->dimensions;
        }

        try {
            $response = $this->client->post('embeddings', ['json' => $payload]);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            throw new \RuntimeException(sprintf(
                'Cannot reach the embeddings endpoint %s: %s',
                $this->getEndpoint(),
                $e->getMessage()
            ));
        }

        $status = $response->getStatusCode();
        $body   = (string) $response->getBody();
        $data   = json_decode($body, true);

        if ($status >= 400) {
            throw new \RuntimeException(sprintf(
                'Embeddings endpoint %s returned HTTP %d: %s',
                $this->getEndpoint(),
                $status,
                $this->errorText($data) ?? $this->snippet($body)
            ));
        }

        if (!is_array($data)) {
            throw new \RuntimeException(sprintf(
                'Embeddings endpoint %s answered HTTP %d with something that is not JSON: %s',
                $this->getEndpoint(),
                $status,
                $this->snippet($body)
            ));
        }

        // A server that reports the failure in the body rather than the status.
        $error = $this->errorText($data);

        if ($error !== null) {
            throw new \RuntimeException(sprintf(
                'Embeddings endpoint %s returned an error: %s',
                $this->getEndpoint(),
                $error
            ));
        }

        return $data;
    }

    /**
     * @param mixed $data
     */
    private function errorText($data): ?string
    {
        if (!is_array($data) || !isset($data['error'])) {
            return null;
        }

        if (is_array($data['error'])) {
            return (string) ($data['error']['message'] ?? json_encode($data['error']));
        }

        return (string) $data['error'];
    }

    private function describeBadResponse(): string
    {
        return sprintf(
            'Embeddings endpoint %s answered without an embedding. Check that "%s" is an embedding '
            . 'model on that server, not a chat model.',
            $this->getEndpoint(),
            $this->model
        );
    }

    private function snippet(string $body): string
    {
        $body = trim(preg_replace('/\s+/', ' ', strip_tags($body)));

        return strlen($body) > 200 ? substr($body, 0, 200) . '...' : $body;
    }
}
