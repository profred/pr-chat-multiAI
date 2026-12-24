<?php

namespace PerfexChat\Neuron\Agents;

use NeuronAI\Providers\AIProviderInterface;
use PerfexChat\Neuron\Providers\SecureOpenAI;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use PerfexChat\Neuron\Embeddings\SecureOpenAIEmbeddings;
use NeuronAI\RAG\RAG;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;
use PerfexChat\Neuron\History\ChatbotHistory;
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

    /**
     * Create a new ChatbotAgent instance.
     */
    public function __construct(Chatbot $chatbot, ?ChatbotConversation $conversation = null, ?string $visitorLanguage = null)
    {
        $this->chatbot = $chatbot;
        $this->conversation = $conversation;
        $this->visitorLanguage = $visitorLanguage;
    }

    /**
     * Get the AI provider.
     */
    protected function provider(): AIProviderInterface
    {
        $model = $this->chatbot->ai_model ?: 'gpt-4o-mini';
        $temperature = (float) ($this->chatbot->temperature ?: 0.7);
        $maxTokens = (int) ($this->chatbot->max_output_tokens ?: 500);
        $apiKey = \chatbot_resolve_openai_key();

        if (empty($apiKey)) {
            throw new \Exception('OpenAI API key not configured. Set it in Setup → Settings → OpenAI, or in the chatbot API Keys tab.');
        }

        return new SecureOpenAI(
            $apiKey,
            $model,
            [
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ]
        );
    }

    /**
     * Get the embeddings provider.
     */
    protected function embeddings(): EmbeddingsProviderInterface
    {
        $apiKey = \chatbot_resolve_openai_key();
        if (empty($apiKey)) {
            throw new \Exception('OpenAI API key not configured. Set it in Setup → Settings → OpenAI, or in the chatbot API Keys tab.');
        }

        return new SecureOpenAIEmbeddings(
            $apiKey,
            get_option('chatbot_openai_embedding_model') ?: 'text-embedding-3-small',
            1536
        );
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
        return $this->chatbot->buildSystemPrompt($escalationAvailable, $visitorName, $this->visitorLanguage)->__toString();
    }

    /**
     * Kho riêng của bot + (nếu bật) PACE AI Hub, gộp chung vào <EXTRA-CONTEXT>.
     *
     * Hub dùng model embedding riêng nên không đi qua vectorStore() (nhận vector
     * OpenAI); gọi bằng câu hỏi gốc — embedding của hub là đa ngôn ngữ.
     */
    public function retrieveDocuments(Message $question): array
    {
        $documents = parent::retrieveDocuments($question);

        if ($this->chatbot->isAiHubEnabled()) {
            $documents = array_merge(
                $documents,
                (new AiHubRetriever())->search((string) $question->getContent())
            );
        }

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
        if (
            !$this->chatbot->escalation_enabled
            || !$this->conversation
            || !$this->conversation->shouldAIRespond()
            || $this->conversation->hasUsedEscalation()
        ) {
            return [];
        }

        return [
            new ChatbotEscalationTool($this->conversation),
        ];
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
