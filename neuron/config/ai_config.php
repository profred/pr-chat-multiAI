<?php

/**
 * AI Configuration
 *
 * Centralized AI configuration for the chatbot module: the OpenAI key used for
 * chat, and the embeddings endpoint, which may be OpenAI or any server that
 * speaks the same protocol.
 */

defined('BASEPATH') or exit('No direct script access allowed');

/** Fallback when no chunk size is configured. Sized for OpenAI's 8191-token limit. */
const CHATBOT_DEFAULT_CHUNK_CHARS = 6000;

/**
 * Resolve the OpenAI API key.
 *
 * Priority:
 * 1. chatbot-specific key (chatbot_openai_api_key option)
 * 2. openai module key (openai_api_key option) as fallback
 *
 * @return string The API key, or empty string if none found.
 */
function chatbot_resolve_openai_key(): string
{
    $chatbotKey = get_option('chatbot_openai_api_key');
    if (!empty($chatbotKey)) {
        return $chatbotKey;
    }

    return get_option('openai_api_key') ?: '';
}

/**
 * Resolve where embeddings come from.
 *
 * An empty chatbot_embedding_base_url means OpenAI, with the OpenAI key - the
 * behaviour this module had before the setting existed. Clearing the field in
 * the admin screen is therefore a complete rollback, no code change needed.
 *
 * @return array{
 *     base_uri: string, api_key: string, model: string, dimensions: int|null,
 *     query_prefix: string, passage_prefix: string, custom: bool, label: string
 * }
 */
function chatbot_resolve_embedding_config(): array
{
    $baseUrl = trim((string) get_option('chatbot_embedding_base_url'));

    if ($baseUrl === '') {
        return [
            'base_uri'       => \PerfexChat\Neuron\Embeddings\SecureOpenAIEmbeddings::DEFAULT_BASE_URI,
            'api_key'        => chatbot_resolve_openai_key(),
            'model'          => get_option('chatbot_openai_embedding_model') ?: 'text-embedding-3-small',
            'dimensions'     => 1536,
            'query_prefix'   => '',
            'passage_prefix' => '',
            'custom'         => false,
            'label'          => 'OpenAI',
        ];
    }

    $dimensions = trim((string) get_option('chatbot_embedding_dimensions'));

    return [
        'base_uri'       => $baseUrl,
        'api_key'        => (string) get_option('chatbot_embedding_api_key'),
        'model'          => get_option('chatbot_embedding_model') ?: 'all-MiniLM-L6-v2',
        // Blank means "do not send the field": a local server has its own
        // fixed width and a wrong number here is worse than no number.
        'dimensions'     => $dimensions === '' ? null : (int) $dimensions,
        'query_prefix'   => (string) get_option('chatbot_embedding_query_prefix'),
        'passage_prefix' => (string) get_option('chatbot_embedding_passage_prefix'),
        'custom'         => true,
        'label'          => parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl,
    ];
}

/**
 * Build the embeddings provider the whole module shares.
 *
 * @param array<string, mixed>|null $overrides Unsaved form values, for the admin test button.
 */
function chatbot_make_embeddings_provider(?array $overrides = null): \PerfexChat\Neuron\Embeddings\SecureOpenAIEmbeddings
{
    $config = array_merge(chatbot_resolve_embedding_config(), $overrides ?? []);

    return new \PerfexChat\Neuron\Embeddings\SecureOpenAIEmbeddings(
        (string) $config['api_key'],
        (string) $config['model'],
        $config['dimensions'] === null ? null : (int) $config['dimensions'],
        (string) $config['base_uri'],
        30,
        (string) $config['query_prefix'],
        (string) $config['passage_prefix']
    );
}

/**
 * How large a chunk of text may be before indexing splits it.
 *
 * This has to match the embedding model's context window. OpenAI takes 8191
 * tokens, so 6000 characters fits; all-MiniLM-L6-v2 takes 256 and silently
 * truncates everything past roughly 800 characters, which loses most of a
 * document without raising a single error. Hence the setting.
 */
function chatbot_embedding_chunk_chars(): int
{
    $chars = (int) get_option('chatbot_embedding_chunk_chars');

    return $chars > 0 ? $chars : CHATBOT_DEFAULT_CHUNK_CHARS;
}

/**
 * Overlap between consecutive chunks, scaled to the chunk size.
 *
 * The old fixed 300 would be more than a third of an 800-character chunk.
 */
function chatbot_embedding_chunk_overlap(): int
{
    $chars = chatbot_embedding_chunk_chars();

    return max(50, min(300, (int) floor($chars / 8)));
}
