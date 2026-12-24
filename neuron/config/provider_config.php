<?php

/**
 * Chat provider configuration.
 *
 * Which AI answers a visitor is chosen per chatbot (the ai_provider and
 * ai_model columns); the credentials are shared by the whole installation,
 * one set per provider, so adding a second chatbot does not mean entering
 * the same key twice.
 *
 * Embeddings are configured separately in ai_config.php: a site can answer
 * with Claude while vectorising on a machine in the next room.
 */

defined('BASEPATH') or exit('No direct script access allowed');

/** Used when a chatbot has no provider recorded - every row had this before the setting existed. */
const CHATBOT_DEFAULT_PROVIDER = 'openai';

/**
 * The providers offered in the admin screen.
 *
 * auth_header / auth_prefix are the defaults each vendor documents. They are
 * editable because a gateway or proxy in front of the real API often expects
 * something else, and a wrong guess here is cheap to fix with the test button.
 *
 * The model lists are a convenience, not a whitelist: every provider also
 * accepts a hand-typed name, so a model released after this file was written
 * is never a dead end.
 *
 * @return array<string, array<string, mixed>>
 */
function chatbot_ai_providers(): array
{
    return [
        'openai' => [
            'label'       => 'OpenAI',
            'base_uri'    => 'https://api.openai.com/v1/',
            'auth_header' => 'Authorization',
            'auth_prefix' => 'Bearer ',
            'needs_url'   => false,
            'models'      => [
                'GPT-4o'  => ['gpt-4o-mini', 'gpt-4o'],
                'GPT-4.1' => ['gpt-4.1-nano', 'gpt-4.1-mini', 'gpt-4.1'],
                'GPT-5'   => ['gpt-5-nano', 'gpt-5-mini', 'gpt-5', 'gpt-5.1', 'gpt-5.2'],
                'Other'   => ['gpt-4-turbo', 'gpt-3.5-turbo'],
            ],
        ],
        'anthropic' => [
            'label'       => 'Claude (Anthropic)',
            'base_uri'    => 'https://api.anthropic.com/v1/',
            'auth_header' => 'x-api-key',
            'auth_prefix' => '',
            'needs_url'   => false,
            'models'      => [
                'Claude 5' => ['claude-opus-5-6', 'claude-sonnet-5-6', 'claude-haiku-5-5', 'claude-fable-5-2'],
            ],
        ],
        'gemini' => [
            'label'       => 'Gemini (Google)',
            'base_uri'    => 'https://generativelanguage.googleapis.com/v1beta/models',
            'auth_header' => 'x-goog-api-key',
            'auth_prefix' => '',
            'needs_url'   => false,
            'models'      => [
                'Gemini 4'   => ['gemini-4-carbon', 'gemini-4-neon', 'gemini-4-hydrogen'],
                'Fast/cheap' => ['gemini-3.5-flash-lite'],
            ],
        ],
        'custom' => [
            'label'       => 'Custom (OpenAI-compatible)',
            'base_uri'    => '',
            'auth_header' => 'Authorization',
            'auth_prefix' => 'Bearer ',
            'needs_url'   => true,
            'models'      => [],
        ],
    ];
}

/**
 * Normalise whatever is stored on a chatbot row into a known provider id.
 */
function chatbot_normalize_provider(?string $provider): string
{
    $provider = strtolower(trim((string) $provider));

    return array_key_exists($provider, chatbot_ai_providers())
        ? $provider
        : CHATBOT_DEFAULT_PROVIDER;
}

/**
 * Everything needed to talk to one provider: defaults merged with what the
 * admin screen saved.
 *
 * @return array{
 *     id: string, label: string, base_uri: string, auth_header: string,
 *     auth_prefix: string, api_key: string, needs_url: bool, models: array<string, string[]>
 * }
 */
function chatbot_provider_config(?string $provider): array
{
    $id        = chatbot_normalize_provider($provider);
    $providers = chatbot_ai_providers();
    $defaults  = $providers[$id];

    $header = trim((string) get_option('chatbot_provider_' . $id . '_auth_header'));
    $prefix = (string) get_option('chatbot_provider_' . $id . '_auth_prefix');
    $url    = trim((string) get_option('chatbot_provider_' . $id . '_base_url'));

    // get_option() returns '' for an option that was never written, and an
    // empty prefix is also a legitimate saved choice. The marker tells the
    // two apart, so OpenAI keeps its "Bearer " until someone clears it.
    $prefixSaved = (string) get_option('chatbot_provider_' . $id . '_auth_prefix_set') === '1';

    return [
        'id'          => $id,
        'label'       => $defaults['label'],
        'base_uri'    => $url !== '' ? $url : $defaults['base_uri'],
        'auth_header' => $header !== '' ? $header : $defaults['auth_header'],
        'auth_prefix' => $prefixSaved ? $prefix : $defaults['auth_prefix'],
        'api_key'     => chatbot_resolve_provider_key($id),
        'needs_url'   => (bool) $defaults['needs_url'],
        'models'      => $defaults['models'],
    ];
}

/**
 * The key for one provider.
 *
 * OpenAI keeps its historical fallback chain so an installation that was
 * configured before this screen existed keeps working untouched.
 */
function chatbot_resolve_provider_key(string $provider): string
{
    $key = (string) get_option('chatbot_provider_' . $provider . '_api_key');

    if (trim($key) !== '') {
        return $key;
    }

    return $provider === 'openai' ? chatbot_resolve_openai_key() : '';
}

/**
 * Can this chatbot actually reach an AI? Used by the widget and chat gates.
 *
 * @param object|null $chatbot A Chatbot model, or null for the default provider.
 */
function chatbot_provider_is_configured($chatbot = null): bool
{
    $config = chatbot_provider_config($chatbot->ai_provider ?? null);

    if (trim((string) $config['api_key']) === '') {
        return false;
    }

    // A custom endpoint without its URL has nowhere to send the request.
    if ($config['needs_url'] && trim((string) $config['base_uri']) === '') {
        return false;
    }

    return true;
}

/**
 * Why a chatbot cannot answer, in one sentence. Empty when it can.
 *
 * @param object|null $chatbot
 */
function chatbot_provider_problem($chatbot = null): string
{
    $config = chatbot_provider_config($chatbot->ai_provider ?? null);

    if ($config['needs_url'] && trim((string) $config['base_uri']) === '') {
        return 'Provider "' . $config['label'] . '" has no Base URL.';
    }

    if (trim((string) $config['api_key']) === '') {
        return 'Provider "' . $config['label'] . '" has no API key.';
    }

    return '';
}

/**
 * Translate temperature and max_tokens into what one provider's API expects.
 *
 * The library spreads whatever it is given straight into the request body, so
 * the names have to be right per vendor. Gemini in particular rejects the
 * whole request with "Unknown name max_tokens" because it wants those two
 * inside generationConfig.
 *
 * @param array<string, mixed> $parameters temperature, max_tokens
 * @return array<string, mixed>
 */
function chatbot_provider_parameters(string $provider, array $parameters): array
{
    $temperature = $parameters['temperature'] ?? null;
    $maxTokens   = $parameters['max_tokens'] ?? null;

    if ($provider === 'gemini') {
        $generation = [];

        if ($temperature !== null) {
            $generation['temperature'] = (float) $temperature;
        }

        if ($maxTokens !== null) {
            $generation['maxOutputTokens'] = (int) $maxTokens;
        }

        return $generation === [] ? [] : ['generationConfig' => $generation];
    }

    if ($provider === 'anthropic') {
        // max_tokens is a constructor argument there, not a body parameter,
        // and the Claude 5 family rejects the whole request with
        // "`temperature` is deprecated for this model" - depth is controlled
        // by the model's own effort setting now, not by sampling. Sending
        // nothing keeps both the current models and the older ones working.
        return [];
    }

    return $parameters;
}

/**
 * Build the provider object the agent talks through.
 *
 * Every vendor class here builds its own Guzzle client in the constructor;
 * each one is then replaced with ours so that the configured auth header and
 * the relaxed SSL verification this module has always used both apply.
 *
 * @param array<string, mixed> $parameters temperature, max_tokens
 * @param array<string, mixed> $overrides  unsaved form values, for the test button
 */
function chatbot_make_chat_provider(
    ?string $provider,
    string $model,
    array $parameters = [],
    array $overrides = []
): \NeuronAI\Providers\AIProviderInterface {
    $config = array_merge(chatbot_provider_config($provider), $overrides);
    $id     = $config['id'];
    $key    = (string) $config['api_key'];
    $model  = trim($model);

    if ($model === '') {
        throw new \RuntimeException('No model selected for provider ' . $config['label'] . '.');
    }

    $maxTokens  = (int) ($parameters['max_tokens'] ?? 8192);
    $parameters = chatbot_provider_parameters($id, $parameters);

    switch ($id) {
        case 'anthropic':
            // Strict variant: Anthropic rejects any key beyond role/content,
            // and this module stores its own metadata on messages.
            $instance = new \PerfexChat\Neuron\Providers\StrictAnthropic(
                $key,
                $model,
                '2023-06-01',
                $maxTokens,
                $parameters
            );
            $extraHeaders = ['anthropic-version' => '2023-06-01'];
            break;

        case 'gemini':
            // Strict variant: Gemini 3 requires each function call's thought
            // signature back when the tool loop replays that turn.
            $instance     = new \PerfexChat\Neuron\Providers\StrictGemini($key, $model, $parameters);
            $extraHeaders = [];
            break;

        case 'custom':
            $instance = new \NeuronAI\Providers\OpenAILike(
                rtrim((string) $config['base_uri'], '/') . '/',
                $key,
                $model,
                $parameters
            );
            $extraHeaders = [];
            break;

        case 'openai':
        default:
            $instance     = new \NeuronAI\Providers\OpenAI\OpenAI($key, $model, $parameters);
            $extraHeaders = [];
            break;
    }

    $headers = array_merge([
        'Content-Type' => 'application/json',
        'Accept'       => 'application/json',
    ], $extraHeaders);

    $authHeader = trim((string) $config['auth_header']);

    if ($authHeader !== '' && $key !== '') {
        $headers[$authHeader] = (string) $config['auth_prefix'] . $key;
    }

    $clientConfig = [
        'verify'          => false, // Kept from the original client: local and proxied setups.
        'timeout'         => 120,
        'connect_timeout' => 10,
        'headers'         => $headers,
    ];

    // Gemini puts the whole URL in each request because of the ":" in its
    // paths, so a base_uri would break it.
    if ($id !== 'gemini' && trim((string) $config['base_uri']) !== '') {
        $clientConfig['base_uri'] = rtrim((string) $config['base_uri'], '/') . '/';
    }

    $instance->setClient(new \GuzzleHttp\Client($clientConfig));

    return $instance;
}
