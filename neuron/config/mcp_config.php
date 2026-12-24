<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * MCP server configuration.
 *
 * Servers are stored as a JSON array in a single `options` row, so adding one
 * never needs a schema change. Each entry looks like:
 *
 *   [
 *     'id'          => 'a1b2c3d4',        // stable, generated once
 *     'title'       => 'DMI Knowledge',
 *     'description' => 'Tài liệu nội bộ DMI',
 *     'url'         => 'https://host/mcp',
 *     'headers'     => [['key' => 'X-API-Key', 'value' => '...']],
 *     'sites'       => ['shrm'],           // empty = every site
 *     'timeout'     => 10,
 *     'enabled'     => true,
 *   ]
 *
 * A site is a free-text id the embed tag declares, not a hostname: the widget
 * sends it as X-Site-Search on every request. Hostnames could not tell
 * pace.edu.vn/shrm from pace.edu.vn/dmi, because browsers strip the path from
 * a cross-origin Referer.
 *
 * Header values are secrets. They live server-side only and must never reach
 * the widget config endpoint or any JavaScript.
 */

const CHATBOT_MCP_SERVERS_OPTION = 'chatbot_mcp_servers';

/**
 * Default timeout, in seconds, for one MCP call.
 *
 * Deliberately short: an MCP server is an optional data source, and the
 * visitor is waiting on a chat reply while we talk to it.
 */
const CHATBOT_MCP_DEFAULT_TIMEOUT = 10;

/**
 * All configured MCP servers, in display order.
 *
 * @return array<int, array<string, mixed>>
 */
function chatbot_mcp_servers(): array
{
    $raw = get_option(CHATBOT_MCP_SERVERS_OPTION);

    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    if (!is_array($decoded)) {
        log_message('error', 'prchat: ' . CHATBOT_MCP_SERVERS_OPTION . ' is not valid JSON, ignoring it.');

        return [];
    }

    $servers = [];

    foreach ($decoded as $entry) {
        if (is_array($entry)) {
            $servers[] = chatbot_mcp_normalize_server($entry);
        }
    }

    return $servers;
}

/**
 * Persist the full server list, replacing whatever was stored before.
 *
 * @param array<int, array<string, mixed>> $servers
 */
function chatbot_mcp_save_servers(array $servers): bool
{
    $clean = [];

    foreach ($servers as $entry) {
        if (!is_array($entry)) {
            continue;
        }

        $entry = chatbot_mcp_normalize_server($entry);

        // A server without a URL cannot be called, so it is not worth storing.
        if ($entry['url'] === '') {
            continue;
        }

        $clean[] = $entry;
    }

    return update_option(
        CHATBOT_MCP_SERVERS_OPTION,
        json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    );
}

/**
 * Fill in missing keys and coerce types, so the rest of the code can trust
 * the shape of an entry no matter how old the stored JSON is.
 *
 * @param array<string, mixed> $entry
 * @return array<string, mixed>
 */
function chatbot_mcp_normalize_server(array $entry): array
{
    $headers = [];

    if (isset($entry['headers']) && is_array($entry['headers'])) {
        foreach ($entry['headers'] as $header) {
            if (!is_array($header)) {
                continue;
            }

            $key = trim((string) ($header['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $headers[] = [
                'key'   => $key,
                'value' => (string) ($header['value'] ?? ''),
            ];
        }
    }

    // 'domains' is the pre-rename key; read it so older rows keep working.
    $rawSites = $entry['sites'] ?? $entry['domains'] ?? null;
    $sites    = [];

    if ($rawSites !== null) {
        $list = is_array($rawSites)
            ? $rawSites
            : preg_split('/[\s,]+/', (string) $rawSites);

        foreach ((array) $list as $site) {
            $site = trim((string) $site);

            if ($site !== '') {
                $sites[] = $site;
            }
        }
    }

    $timeout = (int) ($entry['timeout'] ?? CHATBOT_MCP_DEFAULT_TIMEOUT);

    if ($timeout < 1 || $timeout > 120) {
        $timeout = CHATBOT_MCP_DEFAULT_TIMEOUT;
    }

    return [
        'id'          => (string) ($entry['id'] ?? '') !== ''
            ? (string) $entry['id']
            : bin2hex(random_bytes(4)),
        'title'       => trim((string) ($entry['title'] ?? '')),
        'description' => trim((string) ($entry['description'] ?? '')),
        'url'         => trim((string) ($entry['url'] ?? '')),
        'headers'     => $headers,
        'sites'       => $sites,
        'timeout'     => $timeout,
        'enabled'     => !empty($entry['enabled']),
    ];
}

/**
 * One server by id, or null.
 *
 * @return array<string, mixed>|null
 */
function chatbot_mcp_server(string $id): ?array
{
    foreach (chatbot_mcp_servers() as $server) {
        if ($server['id'] === $id) {
            return $server;
        }
    }

    return null;
}

/**
 * The enabled servers that apply to a given site id.
 *
 * A server with no sites applies everywhere - that is how a shared source is
 * declared. A server that names sites applies only to those, and a request
 * that declares no site matches none of them: without a site id there is
 * nothing to go on, and guessing is exactly what must not happen when shrm
 * and dmi sit on the same hostname. Such a request simply chats without MCP.
 *
 * This separates data for honest traffic only. The site id sits in the page's
 * own HTML and the widget key is public, so neither is a security boundary -
 * do not point a widget-reachable MCP server at confidential material.
 *
 * @param string|null $site Site id from the X-Site-Search header.
 * @return array<int, array<string, mixed>>
 */
function chatbot_mcp_servers_for_site(?string $site): array
{
    $site    = chatbot_mcp_normalize_site($site);
    $matched = [];

    foreach (chatbot_mcp_servers() as $server) {
        if (!$server['enabled'] || $server['url'] === '') {
            continue;
        }

        if ($server['sites'] === []) {
            $matched[] = $server;
            continue;
        }

        if ($site !== null && chatbot_mcp_site_matches($site, $server['sites'])) {
            $matched[] = $server;
        }
    }

    return $matched;
}

/**
 * Trim a site id and fold its case, or null if there is nothing usable.
 *
 * Case is folded so "SHRM" in the embed tag still finds "shrm" in settings;
 * a mismatch there would be invisible and maddening to debug.
 */
function chatbot_mcp_normalize_site(?string $site): ?string
{
    if ($site === null) {
        return null;
    }

    $site = strtolower(trim($site));

    return $site === '' ? null : $site;
}

/**
 * Whether a site id appears in a server's site list.
 *
 * @param string[] $siteList
 */
function chatbot_mcp_site_matches(string $site, array $siteList): bool
{
    $site = chatbot_mcp_normalize_site($site);

    if ($site === null) {
        return false;
    }

    foreach ($siteList as $candidate) {
        if (chatbot_mcp_normalize_site((string) $candidate) === $site) {
            return true;
        }
    }

    return false;
}

/**
 * The site id this request declares, or null.
 *
 * Read from the header the widget sends. Not from the Referer: a cross-origin
 * Referer carries no path, so it cannot tell two sections of one host apart.
 */
function chatbot_mcp_request_site(): ?string
{
    $header = $_SERVER['HTTP_X_SITE_SEARCH'] ?? null;

    return chatbot_mcp_normalize_site(is_string($header) ? $header : null);
}

/**
 * Tools from every MCP server that applies to this request.
 *
 * Each server is wrapped on its own, so one that is down, slow or
 * misconfigured costs the chatbot that server's tools and nothing else.
 *
 * @return \NeuronAI\Tools\ToolInterface[]
 */
function chatbot_mcp_tools(?string $site): array
{
    $tools = [];

    // Mọi output lọt ra trong lúc gọi HTTP đều bị nuốt: endpoint của widget trả
    // JSON, một cảnh báo PHP in giữa chừng (Guzzle cũ + PHP 8.2, thấy rõ khi
    // display_errors bật) đủ làm hỏng cả câu trả lời của chatbot.
    ob_start();

    foreach (chatbot_mcp_servers_for_site($site) as $server) {
        try {
            $connector = new \PerfexChat\Neuron\MCP\HttpConnector($server);

            foreach ($connector->tools() as $tool) {
                $tools[] = $tool;
            }
        } catch (\Throwable $e) {
            log_message('error', sprintf(
                'prchat MCP: could not build connector for "%s": %s',
                $server['title'] !== '' ? $server['title'] : $server['url'],
                $e->getMessage()
            ));
        }
    }

    $stray = ob_get_clean();

    if (trim((string) $stray) !== '') {
        log_message('error', sprintf(
            'prchat MCP: %d byte dư thừa bị chặn khi dựng tools: %s',
            strlen($stray),
            substr(preg_replace('/\s+/', ' ', strip_tags($stray)), 0, 300)
        ));
    }

    return $tools;
}

