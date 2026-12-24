<?php

namespace PerfexChat\Neuron\Agents;

use NeuronAI\Providers\AIProviderInterface;
use PerfexChat\Neuron\Providers\SecureOpenAI;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use PerfexChat\Neuron\Embeddings\SecureOpenAIEmbeddings;
use NeuronAI\RAG\RAG;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;
use PerfexChat\Neuron\History\ChatbotHistory;
use PerfexChat\Neuron\Observability\ChatbotTimeline;
use PerfexChat\Neuron\Models\Chatbot;
use PerfexChat\Neuron\Models\ChatbotConversation;
use PerfexChat\Neuron\RAG\PreProcessor\RagQueryTranslationPreProcessor;
use PerfexChat\Neuron\VectorStore\ChatbotVectorStore;
use NeuronAI\RAG\PreProcessor\PreProcessorInterface;
use NeuronAI\Chat\Messages\Message;
use PerfexChat\Neuron\Services\AiHubRetriever;

/**
 * ChatbotAgent
 * 
 * The main AI agent that handles chatbot conversations using RAG.
 */
class ChatbotAgent extends RAG
{
    protected Chatbot $chatbot;
    protected ?ChatbotConversation $conversation;
    protected ?string $visitorLanguage;
    protected ChatbotTimeline $timeline;

    /**
     * Create a new ChatbotAgent instance.
     */
    public function __construct(Chatbot $chatbot, ?ChatbotConversation $conversation = null, ?string $visitorLanguage = null)
    {
        $this->chatbot = $chatbot;
        $this->conversation = $conversation;
        $this->visitorLanguage = $visitorLanguage;

        // Đo thời gian từng bước. Đồng hồ chạy từ đây, nên total bao gồm cả
        // phần dựng provider và nạp lịch sử, không chỉ riêng lúc gọi LLM.
        $this->timeline = new ChatbotTimeline();
        $this->observe($this->timeline);
    }

    /**
     * Số đo của lượt chat này, để controller ghi log.
     */
    public function timeline(): ChatbotTimeline
    {
        return $this->timeline;
    }

    /**
     * Get the AI provider.
     */
    protected function provider(): AIProviderInterface
    {
        $model       = $this->chatbot->ai_model ?: 'gpt-4o-mini';
        $temperature = (float) ($this->chatbot->temperature ?: 0.7);
        $maxTokens   = (int) ($this->chatbot->max_output_tokens ?: 500);

        $problem = \chatbot_provider_problem($this->chatbot);

        if ($problem !== '') {
            throw new \Exception($problem . ' Configure it in the chatbot Settings tab.');
        }

        $this->timeline->note('provider', (string) ($this->chatbot->ai_provider ?: 'openai'));
        $this->timeline->note('model', $model);

        return \chatbot_make_chat_provider(
            $this->chatbot->ai_provider,
            $model,
            [
                'temperature' => $temperature,
                'max_tokens'  => $maxTokens,
            ]
        );
    }

    /**
     * Get the embeddings provider.
     */
    protected function embeddings(): EmbeddingsProviderInterface
    {
        $config = \chatbot_resolve_embedding_config();

        // A self-hosted endpoint usually has no auth, so the key is only
        // required when embeddings still go to OpenAI.
        if (!$config['custom'] && trim((string) $config['api_key']) === '') {
            throw new \Exception('OpenAI API key not configured. Set it in Setup → Settings → OpenAI, or in the chatbot API Keys tab.');
        }

        return \chatbot_make_embeddings_provider();
    }

    /**
     * Get the vector store.
     */
    protected function vectorStore(): VectorStoreInterface
    {
        return new ChatbotVectorStore($this->chatbot);
    }

    /**
     * Get the system instructions.
     */
    public function instructions(): string
    {
        $escalationAvailable = !$this->conversation || !$this->conversation->hasUsedEscalation();
        $visitorName = null;
        if ($this->conversation) {
            $info = $this->conversation->getVisitorInfo();
            $visitorName = $info['name'] ?? null;
        }
        // When MCP tools are attached, the prompt must name them as an authorised
        // source - otherwise it tells the model to answer "only from
        // <EXTRA-CONTEXT>" while handing it tools, and the contradiction is what
        // lets it fall back on general knowledge.
        $hasKnowledgeTools = $this->mcpTools() !== [];

        return $this->chatbot->buildSystemPrompt(
            $escalationAvailable,
            $visitorName,
            $this->visitorLanguage,
            $hasKnowledgeTools
        )->__toString();
    }

    public function retrieveDocuments(Message $question): array
    {
        $documents = [];

        try {
            $store = $this->resolveVectorStore();

            // Chưa train gì thì khỏi gọi embedding cho tốn một vòng mạng.
            if (!($store instanceof ChatbotVectorStore) || $store->hasDocuments()) {
                $documents = parent::retrieveDocuments($question);
            }
        } catch (\Throwable $e) {
            log_message(
                'error',
                'prchat RAG retrieval skipped for chatbot ' . $this->chatbot->id . ': '
                . get_class($e) . ': ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine()
            );
        }

        if ($this->chatbot->isAiHubEnabled()) {
            // Hub nằm ngoài hệ event của vendor nên đo thủ công.
            $documents = array_merge(
                $documents,
                $this->timeline->span(
                    'aihub.search',
                    fn (): array => (new AiHubRetriever())->search((string) $question->getContent())
                )
            );
        }

        $this->timeline->note('docs', count($documents));

        return $documents;
    }

    /**
     * Translate visitor questions for vector search when training is in another language.
     *
     * @return PreProcessorInterface[]
     */
    protected function preProcessors(): array
    {
        $processors = parent::preProcessors();

        $processors[] = new RagQueryTranslationPreProcessor(
            $this->chatbot,
            $this->visitorLanguage
        );

        return $processors;
    }

    /**
     * Get the chat history manager.
     */
    protected function chatHistory(): ChatbotHistory
    {
        if (!$this->conversation) {
            throw new \RuntimeException('ChatbotAgent requires a conversation for chat history.');
        }

        return new ChatbotHistory(
            $this->chatbot,
            $this->conversation
        );
    }

    /**
     * Get available tools (e.g., escalation tool).
     * Note: Tools are only enabled for providers that properly support function calling.
     */
    public function tools(): array
    {
        $tools = [];

        if (
            $this->chatbot->escalation_enabled
            && $this->conversation
            && $this->conversation->shouldAIRespond()
            && !$this->conversation->hasUsedEscalation()
        ) {
            $tools[] = new ChatbotEscalationTool($this->conversation);
        }

        // MCP servers are matched to the site the widget declares, so a widget
        // embedded on one site cannot reach another site's data source.
        foreach ($this->mcpTools() as $tool) {
            $tools[] = $tool;
        }

        return $tools;
    }

    /**
     * MCP tools for this request, built once.
     *
     * Building them queries each MCP server over the network, and both
     * instructions() and tools() need them, so the result is held for the
     * lifetime of the agent instead of being fetched twice per message.
     *
     * @var array|null
     */
    private ?array $mcpToolsCache = null;

    private function mcpTools(): array
    {
        if ($this->mcpToolsCache === null) {
            // Mỗi MCP server là một vòng gọi mạng (initialize + tools/list),
            // thường là bước chậm nhất sau LLM nên tách riêng số đo.
            $this->mcpToolsCache = $this->timeline->span(
                'mcp.tools',
                fn (): array => function_exists('chatbot_mcp_tools')
                    ? \chatbot_mcp_tools($this->mcpSite())
                    : []
            );

            $this->timeline->note('mcp_tools', count($this->mcpToolsCache));
        }

        return $this->mcpToolsCache;
    }

    /**
     * The site id this conversation belongs to, used to pick MCP servers.
     *
     * Reads the current request first: that is the live header, and it is also
     * what a visitor who moved between sites is looking at now. The value
     * stored on the conversation is the fallback, so a reply generated outside
     * a widget request - a queued job, a staff-triggered retry - still resolves
     * to the site the conversation started on.
     */
    private function mcpSite(): ?string
    {
        $site = \chatbot_mcp_request_site();

        if ($site !== null) {
            return $site;
        }

        if ($this->conversation) {
            $info = $this->conversation->getVisitorInfo();

            if (!empty($info['site'])) {
                return \chatbot_mcp_normalize_site((string) $info['site']);
            }
        }

        return null;
    }

    /**
     * Get the chatbot instance.
     */
    public function getChatbot(): Chatbot
    {
        return $this->chatbot;
    }

    /**
     * Get the conversation instance.
     */
    public function getConversation(): ?ChatbotConversation
    {
        return $this->conversation;
    }

    /**
     * Resolve and return the vector store (for external use).
     */
    public function resolveVectorStore(): VectorStoreInterface
    {
        return $this->vectorStore();
    }

    /**
     * Resolve and return the embeddings provider (for external use).
     */
    public function resolveEmbeddings(): EmbeddingsProviderInterface
    {
        return $this->embeddings();
    }
}
