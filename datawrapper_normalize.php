<?php

/**
 * Datawrapper embed normalizer with WPML-aware permalink handling.
 *
 * Usage (via WP-CLI):
 *   wp eval-file datawrapper_normalize.php -- inventory
 *   wp eval-file datawrapper_normalize.php -- normalize 5 1
 *   wp eval-file datawrapper_normalize.php -- normalize 0 0
 *   wp eval-file datawrapper_normalize.php -- normalize 0 0 167685 20
 *
 * Env:
 *   DATAWRAPPER_API_TOKEN=...
 */

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- This is an executable WP-CLI script.

if (!defined('ABSPATH')) {
    fwrite(STDERR, "Run this script with wp eval-file from WP-CLI.\n");
    return;
}

$GLOBALS['dw_last_processed_post_id'] = 0;
$GLOBALS['dw_current_post_id_processing'] = 0;

register_shutdown_function(
    static function (): void {
        $error = error_get_last();
        if (!is_array($error)) {
            return;
        }

        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array($error['type'] ?? 0, $fatalTypes, true)) {
            return;
        }

        $currentPostId = (int) ($GLOBALS['dw_current_post_id_processing'] ?? 0);
        $lastProcessedPostId = (int) ($GLOBALS['dw_last_processed_post_id'] ?? 0);

        if ($currentPostId > 0) {
            fwrite(STDERR, "Fatal error while processing post {$currentPostId}" . PHP_EOL);
        }

        if ($lastProcessedPostId > 0) {
            fwrite(STDERR, "Last fully processed post: {$lastProcessedPostId}" . PHP_EOL);
        }
    }
);

// Accept arguments both from wp eval-file and from a plain CLI invocation.
$rawArgs = [];
if (isset($args) && is_array($args)) {
    $rawArgs = $args;
} elseif (isset($GLOBALS['args']) && is_array($GLOBALS['args'])) {
    $rawArgs = $GLOBALS['args'];
} elseif (isset($argv) && is_array($argv)) {
    $rawArgs = array_slice($argv, 1);
}
$rawArgs = array_values($rawArgs);
if (isset($rawArgs[0]) && $rawArgs[0] === '--') {
    array_shift($rawArgs);
}

// Default to a read-only inventory pass unless normalize is explicitly requested.
$mode   = $rawArgs[0] ?? 'inventory';
$limit  = isset($rawArgs[1]) ? (int) $rawArgs[1] : 0;
$dryRun = isset($rawArgs[2]) ? ($rawArgs[2] === '1') : true;
$startAfterId = isset($rawArgs[3]) ? max(0, (int) $rawArgs[3]) : 0;
$batchSize = isset($rawArgs[4]) ? max(1, (int) $rawArgs[4]) : 20;

fwrite(STDERR, "Parsed args: " . wp_json_encode($rawArgs) . PHP_EOL);
fwrite(STDERR, "Mode parsed: {$mode}" . PHP_EOL);
fwrite(STDERR, "Limit parsed: {$limit}" . PHP_EOL);
fwrite(STDERR, "Dry-run parsed: " . ($dryRun ? 'yes' : 'no') . PHP_EOL);
fwrite(STDERR, "Start-after ID parsed: {$startAfterId}" . PHP_EOL);
fwrite(STDERR, "Batch size parsed: {$batchSize}" . PHP_EOL);

if (!in_array($mode, ['inventory', 'normalize'], true)) {
    fwrite(STDERR, "Unknown mode '{$mode}'. Use inventory or normalize.\n");
    return;
}

$token = getenv('DATAWRAPPER_API_TOKEN');
$baseDir = getcwd() ?: ABSPATH;
$outCsv = rtrim($baseDir, '/') . '/datawrapper_normalize_report.csv';
$backupDir = rtrim($baseDir, '/') . '/dw-normalize-backups';

// Backups are written before any content update, including dry-run capable normalize runs.
if (!is_dir($backupDir)) {
    if (!wp_mkdir_p($backupDir)) {
        fwrite(STDERR, "Could not create backup directory: {$backupDir}" . PHP_EOL);
        return;
    }
}

function dw_wpml_active(): bool
{
    return has_filter('wpml_post_language_details') || has_filter('wpml_permalink');
}

function dw_wpml_post_lang(int $postId): ?string
{
    if (!dw_wpml_active() || !has_filter('wpml_post_language_details')) {
        return null;
    }
    $details = apply_filters('wpml_post_language_details', null, $postId);
    if (is_array($details) && !empty($details['language_code'])) {
        return (string) $details['language_code'];
    }
    return null;
}

function dw_permalink_for_post(int $postId): string
{
    $permalink = get_permalink($postId);
    if (!is_string($permalink) || $permalink === '') {
        return '';
    }
    if (!dw_wpml_active()) {
        return $permalink;
    }
    $lang = dw_wpml_post_lang($postId);
    if (!$lang || !has_filter('wpml_permalink')) {
        return $permalink;
    }
    $localized = apply_filters('wpml_permalink', $permalink, $lang);
    return is_string($localized) && $localized !== '' ? $localized : $permalink;
}

// cURL wrapper used for both Datawrapper API calls and public asset checks.
function dw_http_request(
    string $url,
    array $headers = [],
    string $method = 'GET',
    string $body = ''
): array {
    $defaultHeaders = ['User-Agent: Datawrapper-Normalizer/1.0'];
    $headers = array_merge($defaultHeaders, $headers);

    // Capture response headers so retry-after can be honored on rate limits.
    $responseHeaders = [];
    $ch = curl_init($url);
    if ($ch === false) {
        return [
            'status' => 0,
            'body' => '',
            'error' => 'Failed to initialize cURL.',
            'headers' => $responseHeaders,
        ];
    }

    $optionsSet = curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $header = trim($header);
            if ($header !== '' && strpos($header, ':') !== false) {
                [$name, $value] = explode(':', $header, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return $len;
        },
    ]);

    if ($optionsSet === false) {
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'status' => 0,
            'body' => '',
            'error' => $error !== '' ? $error : 'Failed to configure cURL request.',
            'headers' => $responseHeaders,
        ];
    }

    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    } elseif ($body !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $respBody = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'status' => $status,
        'body' => is_string($respBody) ? $respBody : '',
        'error' => $error,
        'headers' => $responseHeaders,
    ];
}

// Retry 429 responses with exponential backoff, preferring the server's retry-after hint.
function dw_request_with_backoff(
    string $url,
    array $headers = [],
    string $method = 'GET',
    string $body = '',
    int $maxAttempts = 4
): array {
    $attempt = 0;
    $last = ['status' => 0, 'body' => '', 'error' => '', 'headers' => []];
    while ($attempt < $maxAttempts) {
        $last = dw_http_request($url, $headers, $method, $body);
        if ($last['status'] !== 429) {
            return $last;
        }
        $retryAfter = 0;
        if (!empty($last['headers']['retry-after'])) {
            $retryAfter = (int) $last['headers']['retry-after'];
        }
        if ($retryAfter > 0) {
            sleep($retryAfter);
        } else {
            usleep((int) ((500 * (2 ** $attempt)) * 1000));
        }
        $attempt++;
    }
    return $last;
}

function dw_normalize_url_for_request(string $url): string
{
    if (strpos($url, '//') === 0) {
        return 'https:' . $url;
    }
    return $url;
}

// Detect chart IDs in both valid embed markup and malformed legacy variants.
function dw_extract_chart_ids(string $content): array
{
    $ids = [];
    $patterns = [
        '~(?:https?:)?//datawrapper\.dwcdn\.net/([A-Za-z0-9]{5})/\d+/~i',
        '~(?:https?:)?//datawrapper\.dwcdn\.net/([A-Za-z0-9]{5})/(?=["\'?#\s>]|$)~i',
        '~(?:https?:)?//datawrapper\.dwcdn\.net/([A-Za-z0-9]{5})/embed\.js(?:\?[^"\']*)?~i',
        '~(?:https?:)?//datawrapper\.dwcdn\.net/([A-Za-z0-9]{5})/full\.png(?:\?[^"\']*)?~i',
        '~datawrapper\.dwcdn\.net/?([A-Za-z0-9]{5})embed\.js(?:\?[^"\']*)?~i',
        '~\bid=("|\')datawrapper-vis-([A-Za-z0-9]{5})\1~i',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $id = end($m);
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }
    }
    $ids = array_values(array_unique(array_filter($ids)));
    sort($ids);
    return $ids;
}

function dw_standard_script_src(string $chartId): string
{
    return "https://datawrapper.dwcdn.net/{$chartId}/embed.js";
}

function dw_standard_embed_code(string $chartId): string
{
    return '<div style="min-height:400px" id="datawrapper-vis-' . $chartId . '">'
        . '<script type="text/javascript" defer src="https://datawrapper.dwcdn.net/' . $chartId
        . '/embed.js" charset="utf-8" data-target="#datawrapper-vis-' . $chartId . '"></script>'
        . '<noscript><img src="https://datawrapper.dwcdn.net/' . $chartId
        . '/full.png" alt="Datawrapper chart ' . $chartId . '" /></noscript>'
        . '</div>';
}

// Ask the API for a valid chart and keep the embed code exactly as returned by Datawrapper.
function dw_fetch_embed_code(string $chartId, string $token): array
{
    $url = "https://api.datawrapper.de/v3/charts/{$chartId}/embed-codes";
    $resp = dw_request_with_backoff($url, ["Authorization: Bearer {$token}"], 'GET');

    if ($resp['status'] !== 200) {
        return [
            'ok' => false,
            'api_status' => $resp['status'],
            'reason' => $resp['error'] !== '' ? $resp['error'] : 'API request failed',
            'code' => '',
            'script_src' => '',
        ];
    }
    $json = json_decode($resp['body'], true);
    if (!is_array($json)) {
        return [
            'ok' => false,
            'api_status' => $resp['status'],
            'reason' => 'Invalid JSON from API',
            'code' => '',
            'script_src' => '',
        ];
    }

    // Prefer the web component embed when present, then the API's preferred option, then any code at all.
    $selected = null;
    foreach ($json as $item) {
        if (is_array($item) && ($item['id'] ?? '') === 'web-component' && !empty($item['code'])) {
            $selected = $item;
            break;
        }
    }
    if ($selected === null) {
        foreach ($json as $item) {
            if (is_array($item) && !empty($item['preferred']) && !empty($item['code'])) {
                $selected = $item;
                break;
            }
        }
    }
    if ($selected === null) {
        foreach ($json as $item) {
            if (is_array($item) && !empty($item['code'])) {
                $selected = $item;
                break;
            }
        }
    }
    if ($selected === null || empty($selected['code']) || !is_string($selected['code'])) {
        return [
            'ok' => false,
            'api_status' => $resp['status'],
            'reason' => 'No script embed code found in API response',
            'code' => '',
            'script_src' => '',
        ];
    }

    $code = $selected['code'];
    $scriptSrc = '';
    if (preg_match('~<script\b[^>]*\bsrc=("|\')(.*?)\1~is', $code, $m)) {
        $scriptSrc = trim($m[2]);
    }
    if ($scriptSrc === '') {
        return [
            'ok' => false,
            'api_status' => $resp['status'],
            'reason' => 'Could not extract script src from embed code',
            'code' => '',
            'script_src' => '',
        ];
    }
    return [
        'ok' => true,
        'api_status' => $resp['status'],
        'reason' => '',
        'code' => $code,
        'script_src' => $scriptSrc,
    ];
}

// Use HEAD first for speed, but fall back to GET because some hosts reject HEAD.
function dw_asset_status(string $scriptSrc): array
{
    $url = dw_normalize_url_for_request($scriptSrc);
    $resp = dw_http_request($url, [], 'HEAD');
    if ($resp['status'] === 0 || $resp['status'] >= 400) {
        $resp = dw_http_request($url, [], 'GET');
    }
    return [
        'status' => $resp['status'],
        'reason' => $resp['error'] !== '' ? $resp['error'] : '',
        'checked_url' => $url,
    ];
}

// Last-resort public embed assembled from the CDN when the API cannot provide a usable embed.
function dw_public_fallback_embed(string $chartId): array
{
    $scriptSrc = dw_standard_script_src($chartId);
    $asset = dw_asset_status($scriptSrc);

    if (!in_array((int) $asset['status'], [200, 204], true)) {
        return [
            'ok' => false,
            'asset_status' => (string) $asset['status'],
            'reason' => $asset['reason'] !== '' ? $asset['reason'] : 'Public embed asset unavailable',
            'code' => '',
            'script_src' => $scriptSrc,
        ];
    }

    return [
        'ok' => true,
        'asset_status' => (string) $asset['status'],
        'reason' => 'Using public CDN fallback embed',
        'code' => dw_standard_embed_code($chartId),
        'script_src' => $scriptSrc,
    ];
}

// Re-publishing can restore missing public assets for charts that still exist in the account.
function dw_republish_chart(string $chartId, string $token): array
{
    $url = "https://api.datawrapper.de/v3/charts/{$chartId}/publish";
    $resp = dw_request_with_backoff(
        $url,
        ["Authorization: Bearer {$token}", 'Content-Type: application/json'],
        'POST',
        '{}'
    );

    return [
        'status' => $resp['status'],
        'body' => $resp['body'],
        'reason' => $resp['error'] !== '' ? $resp['error'] : '',
    ];
}

// Replace only the first matching block for a chart so repeated embeds are handled one at a time.
function dw_try_replace_pattern(string $content, string $pattern, string $replacement): array
{
    $count = 0;
    $updated = preg_replace($pattern, $replacement, $content, 1, $count);
    if (!is_string($updated)) {
        return ['content' => $content, 'changed' => 0];
    }

    return ['content' => $updated, 'changed' => $count];
}

// Some legacy posts keep a redundant full.png image after the script embed is restored.
function dw_remove_redundant_fullpng(string $content, string $chartId): array
{
    $quoted = preg_quote($chartId, '~');
    $changed = 0;
    $updated = $content;
    $fullPngSrc = '(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted
        . '/full\.png(?:\?[^"\']*)?';

    $patterns = [
        [
            'pattern' => "~<p>\s*<img\b[^>]*\bsrc=(\"|'\\')" . $fullPngSrc . "\1[^>]*>\s*</p>~is",
            'replacement' => '',
        ],
        [
            'pattern' => "~(<p>)\s*<img\b[^>]*\bsrc=(\"|'\\')" . $fullPngSrc . "\2[^>]*>\s*~is",
            'replacement' => '$1',
        ],
        [
            'pattern' => "~<img\b[^>]*\bsrc=(\"|'\\')" . $fullPngSrc . "\1[^>]*>\s*~is",
            'replacement' => '',
        ],
    ];

    foreach ($patterns as $entry) {
        $replaced = preg_replace($entry['pattern'], $entry['replacement'], $updated, -1, $count);
        if (!is_string($replaced)) {
            continue;
        }

        $updated = $replaced;
        if ($count > 0) {
            $changed += $count;
        }
    }

    return ['content' => $updated, 'changed' => $changed];
}

// Cover the embed formats seen in posts/pages, from iframes to Gutenberg wrapper blocks.
function dw_replace_chart_embed(string $content, string $chartId, string $newEmbedCode): array
{
    $quoted = preg_quote($chartId, '~');
    $iframeSrc = '(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted . '/\d+/[^"\']*';
    $iframeSrcNoVersion = '(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted . '/(?=["\'#?\s>]|$)';
    $scriptSrc = '(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted . '/embed\.js(?:\?[^"\']*)?';
    $brokenScriptSrc = 'https://datawrapper\.dwcdn\.net/?' . $quoted . 'embed\.js(?:\?[^"\']*)?';
    $brokenScriptSrcNoSlash = 'https://datawrapper\.dwcdn\.net' . $quoted . '/embed\.js(?:\?[^"\']*)?';
    $brokenScriptSrcWithSlash = 'https://datawrapper\.dwcdn\.net/' . $quoted . 'embed\.js(?:\?[^"\']*)?';
    $wpEmbedReplacement = '<!-- wp:html -->' . "\n" . $newEmbedCode . "\n" . '<!-- /wp:html -->';

    $patterns = [
        [
            'pattern' => '~<div\b[^>]*\bid=("|\')datawrapper-vis-' . $quoted . '\1[^>]*>.*?</div>~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<iframe\b[^>]*\bsrc=("|\')' . $iframeSrc
                . '\1[^>]*>(?:\s*</iframe>)?\s*<script\b[^>]*>.*?datawrapper-height.*?</script>~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<iframe\b[^>]*\bsrc=("|\')' . $iframeSrc . '\1[^>]*>(?:\s*</iframe>)?~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<iframe\b[^>]*\bsrc=("|\')' . $iframeSrcNoVersion
                . '\1[^>]*>(?:\s*</iframe>)?\s*<script\b[^>]*>.*?datawrapper-height.*?</script>~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<iframe\b[^>]*\bsrc=("|\')' . $iframeSrcNoVersion . '\1[^>]*>(?:\s*</iframe>)?~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<script\b[^>]*\bsrc=("|\')' . $scriptSrc
                . '\1[^>]*>\s*</script>\s*(?:<noscript>.*?</noscript>)?~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<script\b[^>]*\bsrc=("|\')' . $brokenScriptSrc
                . '\1[^>]*>\s*</script>\s*(?:<noscript>.*?</noscript>)?~is',
            'replacement' => $newEmbedCode,
        ],
        // Broken script URL variants seen in migrated posts, e.g. dwcdn.netCHART/embed.js or /CHARTembed.js
        [
            'pattern' => '~<script\b[^>]*\bsrc=("|\')' . $brokenScriptSrcNoSlash
                . '\1[^>]*>\s*</script>\s*(?:<noscript>.*?</noscript>)?~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<script\b[^>]*\bsrc=("|\')' . $brokenScriptSrcWithSlash
                . '\1[^>]*>\s*</script>\s*(?:<noscript>.*?</noscript>)?~is',
            'replacement' => $newEmbedCode,
        ],
        [
            'pattern' => '~<!--\s*wp:embed\b[^>]*"url":"(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted
                . '/(?:\d+/)?"[^>]*-->\s*<figure\b[^>]*wp-block-embed-datawrapper[^>]*>\s*'
                . '<div\b[^>]*wp-block-embed__wrapper[^>]*>\s*(?:https?:)?//datawrapper\.dwcdn\.net/'
                . $quoted . '/(?:\d+/)?\s*</div>.*?</figure>\s*<!--\s*/wp:embed\s*-->~is',
            'replacement' => $wpEmbedReplacement,
        ],
        [
            'pattern' => '~<!--\s*wp:embed\b.*?-->\s*<figure\b[^>]*wp-block-embed-datawrapper[^>]*>.*?'
                . '(?:https?:)?//datawrapper\.dwcdn\.net/' . $quoted
                . '/(?:\d+/)?[^"\']*.*?</figure>\s*<!--\s*/wp:embed\s*-->~is',
            'replacement' => $wpEmbedReplacement,
        ],
    ];

    foreach ($patterns as $entry) {
        $result = dw_try_replace_pattern($content, $entry['pattern'], $entry['replacement']);
        if ($result['changed'] > 0) {
            return $result;
        }
    }

    return ['content' => $content, 'changed' => 0];
}

function dw_debug_excerpt_for_chart(string $content, string $chartId): string
{
    $pattern = '~.{0,240}' . preg_quote($chartId, '~') . '.{0,240}~is';
    if (preg_match($pattern, $content, $matches)) {
        return preg_replace('/\s+/', ' ', trim($matches[0])) ?: '';
    }

    return '';
}

// Keep CSV output centralized so every branch of the workflow reports consistently.
function dw_write_csv_row($fp, array $row): void
{
    if (fputcsv($fp, $row) === false) {
        fwrite(STDERR, 'Failed to write CSV row.' . PHP_EOL);
    }
}

function dw_write_result_row(
    $fp,
    object $row,
    int $postId,
    string $permalink,
    string $chartId,
    string $apiStatus,
    string $assetStatus,
    string $republishStatus,
    string $fallbackSource,
    string $action,
    string $reason,
    string $scriptSrc
): void {
    dw_write_csv_row(
        $fp,
        [
            $postId,
            (string) $row->post_type,
            (string) $row->post_status,
            (string) $row->post_title,
            $permalink,
            $chartId,
            $apiStatus,
            $assetStatus,
            $republishStatus,
            $fallbackSource,
            $action,
            $reason,
            $scriptSrc,
        ]
    );
}

// Human-readable reasons make inventory output easier to triage after the run.
function dw_inventory_reason(string $fallbackSource, string $republishStatus): string
{
    if ($fallbackSource !== '') {
        return 'Embed code available via public CDN fallback';
    }

    if ($republishStatus !== '') {
        return 'Embed code available after republish';
    }

    return 'Embed code available';
}

function dw_update_reason(string $fallbackSource, string $republishStatus): string
{
    if ($fallbackSource !== '') {
        return 'Replaced with public CDN fallback embed';
    }

    if ($republishStatus !== '') {
        return 'Republished and replaced with official embed code';
    }

    return 'Replaced with official embed code';
}

function dw_fetch_candidate_post_count(array $postTypes, int $startAfterId): ?int
{
    global $wpdb;

    $placeholders = implode(',', array_fill(0, count($postTypes), '%s'));
    $sql = $wpdb->prepare(
        "SELECT COUNT(ID)
         FROM {$wpdb->posts}
         WHERE post_type IN ($placeholders)
           AND post_status NOT IN ('trash', 'auto-draft')
           AND post_content LIKE %s
           AND ID > %d",
        array_merge($postTypes, ['%datawrapper.dwcdn.net%', $startAfterId])
    );

    if (!is_string($sql) || $sql === '') {
        return null;
    }

    $count = $wpdb->get_var($sql);
    if (!is_numeric($count)) {
        return null;
    }

    return (int) $count;
}

function dw_fetch_candidate_posts(array $postTypes, int $startAfterId, int $batchSize): ?array
{
    global $wpdb;

    $placeholders = implode(',', array_fill(0, count($postTypes), '%s'));
    $sql = $wpdb->prepare(
        "SELECT ID, post_type, post_status, post_title, post_content
         FROM {$wpdb->posts}
         WHERE post_type IN ($placeholders)
           AND post_status NOT IN ('trash', 'auto-draft')
           AND post_content LIKE %s
           AND ID > %d
         ORDER BY ID ASC
         LIMIT %d",
        array_merge($postTypes, ['%datawrapper.dwcdn.net%', $startAfterId, $batchSize])
    );

    if (!is_string($sql) || $sql === '') {
        return null;
    }

    $rows = $wpdb->get_results($sql);
    if (!is_array($rows)) {
        return null;
    }

    return $rows;
}

function dw_release_runtime_memory(int $postId = 0): void
{
    global $wpdb, $wp_object_cache;

    if ($postId > 0) {
        clean_post_cache($postId);
    }

    if (is_object($wpdb) && method_exists($wpdb, 'flush')) {
        $wpdb->flush();
    }

    if (function_exists('wp_cache_flush_runtime')) {
        wp_cache_flush_runtime();
    } elseif (is_object($wp_object_cache) && method_exists($wp_object_cache, 'flush_runtime')) {
        $wp_object_cache->flush_runtime();
    }

    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
}

global $wpdb;
// Restrict the scan to regular editorial content.
$postTypes = ['post', 'page'];
$totalPosts = dw_fetch_candidate_post_count($postTypes, $startAfterId);
if ($totalPosts === null) {
    fwrite(STDERR, 'Failed to prepare or execute the content count query.' . PHP_EOL);
    return;
}

if ($limit > 0) {
    $totalPosts = min($totalPosts, $limit);
}

// Always produce a run report, even when the script is only inventorying candidates.
$fp = fopen($outCsv, 'w');
if ($fp === false) {
    fwrite(STDERR, "Could not open CSV output for writing: {$outCsv}" . PHP_EOL);
    return;
}

dw_write_csv_row(
    $fp,
    [
        'post_id',
        'post_type',
        'post_status',
        'post_title',
        'permalink',
        'chart_id',
        'api_status',
        'asset_status',
        'republish_status',
        'fallback_source',
        'action',
        'reason',
        'script_src',
    ]
);

$updatedPosts = 0;
$changedBlocks = 0;
$current = 0;
$remainingLimit = $limit;
$lastSeenPostId = $startAfterId;

// Process entries in small batches so long runs do not accumulate too much memory.
while (true) {
    if ($limit > 0 && $remainingLimit <= 0) {
        break;
    }

    $currentBatchSize = $batchSize;
    if ($limit > 0) {
        $currentBatchSize = min($currentBatchSize, $remainingLimit);
    }

    $rows = dw_fetch_candidate_posts($postTypes, $lastSeenPostId, $currentBatchSize);
    if ($rows === null) {
        fwrite(STDERR, 'Failed to fetch a batch of content entries from the database.' . PHP_EOL);
        break;
    }

    if ($rows === []) {
        break;
    }

    // Process one entry at a time so backups, output rows, and post updates stay easy to reason about.
    foreach ($rows as $row) {
        $current++;
        $postId = (int) $row->ID;
        $lastSeenPostId = $postId;
        $GLOBALS['dw_current_post_id_processing'] = $postId;

        $content = (string) $row->post_content;
        $chartIds = dw_extract_chart_ids($content);
        $permalink = dw_permalink_for_post($postId);

        $newContent = $content;
        $postChanged = 0;

        // Each chart is validated independently so one failure does not block the whole post/page.
        foreach ($chartIds as $chartId) {
            $apiStatus = '';
            $assetStatus = '';
            $republishStatus = '';
            $fallbackSource = '';
            $action = 'skip';
            $reason = '';
            $scriptSrc = '';

            if ($token === false || $token === '') {
                $reason = 'DATAWRAPPER_API_TOKEN not set';
                dw_write_result_row(
                    $fp,
                    $row,
                    $postId,
                    $permalink,
                    $chartId,
                    $apiStatus,
                    $assetStatus,
                    $republishStatus,
                    $fallbackSource,
                    $action,
                    $reason,
                    $scriptSrc
                );
                continue;
            }

            $embed = dw_fetch_embed_code($chartId, $token);
            $apiStatus = (string) $embed['api_status'];
            $scriptSrc = $embed['script_src'];

            if (!$embed['ok']) {
                // If the chart vanished from the API, try the public CDN before giving up.
                if ((int) $embed['api_status'] === 404) {
                    $fallback = dw_public_fallback_embed($chartId);
                    $fallbackSource = 'public_cdn_check';
                    $assetStatus = $fallback['asset_status'];
                    $scriptSrc = $fallback['script_src'];

                    if ($fallback['ok']) {
                        $embed = [
                            'ok' => true,
                            'api_status' => 404,
                            'reason' => '',
                            'code' => $fallback['code'],
                            'script_src' => $fallback['script_src'],
                        ];
                        $reason = $fallback['reason'];
                    } else {
                        $reason = $fallback['reason'];
                        dw_write_result_row(
                            $fp,
                            $row,
                            $postId,
                            $permalink,
                            $chartId,
                            $apiStatus,
                            $assetStatus,
                            $republishStatus,
                            $fallbackSource,
                            $action,
                            $reason,
                            $scriptSrc
                        );
                        continue;
                    }
                } else {
                    $reason = $embed['reason'];
                    dw_write_result_row(
                        $fp,
                        $row,
                        $postId,
                        $permalink,
                        $chartId,
                        $apiStatus,
                        $assetStatus,
                        $republishStatus,
                        $fallbackSource,
                        $action,
                        $reason,
                        $scriptSrc
                    );
                    continue;
                }
            }

            $asset = dw_asset_status($scriptSrc);
            $assetStatus = (string) $asset['status'];

            // A missing asset on the CDN may be recoverable through a republish.
            if ((int) $asset['status'] === 404) {
                $republish = dw_republish_chart($chartId, $token);
                $republishStatus = (string) $republish['status'];

                if (in_array((int) $republish['status'], [200, 201, 202], true)) {
                    usleep(1500 * 1000);
                    $embedRetry = dw_fetch_embed_code($chartId, $token);
                    $apiStatus = (string) $embedRetry['api_status'];

                    if ($embedRetry['ok']) {
                        $embed = $embedRetry;
                        $scriptSrc = $embed['script_src'];
                        $asset = dw_asset_status($scriptSrc);
                        $assetStatus = (string) $asset['status'];
                    } else {
                        $reason = 'Republished, but failed to fetch embed code again';
                        dw_write_result_row(
                            $fp,
                            $row,
                            $postId,
                            $permalink,
                            $chartId,
                            $apiStatus,
                            $assetStatus,
                            $republishStatus,
                            $fallbackSource,
                            $action,
                            $reason,
                            $scriptSrc
                        );
                        continue;
                    }
                } else {
                    $reason = $republish['reason'] !== '' ? $republish['reason'] : 'Republish failed';
                    dw_write_result_row(
                        $fp,
                        $row,
                        $postId,
                        $permalink,
                        $chartId,
                        $apiStatus,
                        $assetStatus,
                        $republishStatus,
                        $fallbackSource,
                        $action,
                        $reason,
                        $scriptSrc
                    );
                    continue;
                }
            }

            if (!in_array((int) $asset['status'], [200, 204], true)) {
                $reason = $asset['reason'] !== '' ? $asset['reason'] : 'Embed asset unavailable';
                dw_write_result_row(
                    $fp,
                    $row,
                    $postId,
                    $permalink,
                    $chartId,
                    $apiStatus,
                    $assetStatus,
                    $republishStatus,
                    $fallbackSource,
                    $action,
                    $reason,
                    $scriptSrc
                );
                continue;
            }

            // Inventory mode stops after validation; normalize mode continues into replacement.
            if ($mode === 'inventory') {
                $action = 'candidate';
                $reason = dw_inventory_reason($fallbackSource, $republishStatus);
                dw_write_result_row(
                    $fp,
                    $row,
                    $postId,
                    $permalink,
                    $chartId,
                    $apiStatus,
                    $assetStatus,
                    $republishStatus,
                    $fallbackSource,
                    $action,
                    $reason,
                    $scriptSrc
                );
                continue;
            }

            $replace = dw_replace_chart_embed($newContent, $chartId, $embed['code']);
            $newContent = $replace['content'];

            if ($replace['changed'] > 0) {
                // Clean up a leftover static image only after the interactive embed is back in place.
                $cleanup = dw_remove_redundant_fullpng($newContent, $chartId);
                $newContent = $cleanup['content'];

                $action = 'updated';
                $reason = dw_update_reason($fallbackSource, $republishStatus);
                if ($cleanup['changed'] > 0) {
                    $reason .= '; removed redundant full.png image';
                }

                $postChanged += $replace['changed'];
                $changedBlocks += $replace['changed'];
                if ($cleanup['changed'] > 0) {
                    $changedBlocks += $cleanup['changed'];
                }
            } else {
                $action = 'skip';
                $reason = 'No matching embed block found in post content';
                $debugExcerpt = dw_debug_excerpt_for_chart($newContent, $chartId);
                if ($debugExcerpt !== '') {
                    fwrite(
                        STDERR,
                        "Unmatched chart {$chartId} in post {$postId}: {$debugExcerpt}" . PHP_EOL
                    );
                }
            }

            dw_write_result_row(
                $fp,
                $row,
                $postId,
                $permalink,
                $chartId,
                $apiStatus,
                $assetStatus,
                $republishStatus,
                $fallbackSource,
                $action,
                $reason,
                $scriptSrc
            );
        }

        // Persist only when normalize mode actually changed the stored content.
        if ($mode === 'normalize' && $postChanged > 0 && $newContent !== $content) {
            $backupPath = $backupDir . '/' . $postId . '.html';
            if (file_put_contents($backupPath, $content) === false) {
                fwrite(STDERR, "Failed to write backup for post {$postId}: {$backupPath}" . PHP_EOL);
                continue;
            }

            if (!$dryRun) {
                $result = wp_update_post(['ID' => $postId, 'post_content' => $newContent], true);
                if (is_wp_error($result)) {
                    fwrite(STDERR, "Failed to update post {$postId}: " . $result->get_error_message() . PHP_EOL);
                } else {
                    $updatedPosts++;
                }
            } else {
                $updatedPosts++;
            }
        }

        echo "[{$current}/{$totalPosts}] Post {$postId} processed\n";

        $GLOBALS['dw_last_processed_post_id'] = $postId;
        $GLOBALS['dw_current_post_id_processing'] = 0;

        if ($limit > 0) {
            $remainingLimit--;
        }

        unset(
            $content,
            $chartIds,
            $permalink,
            $newContent,
            $postChanged,
            $row
        );

        dw_release_runtime_memory($postId);
    }

    unset($rows);
    dw_release_runtime_memory();
}

fclose($fp);

echo "\nDone.\n";
echo "Mode: {$mode}\n";
echo "CSV: {$outCsv}\n";
echo "Backups: {$backupDir}\n";
echo "Updated posts: {$updatedPosts}\n";
echo "Changed blocks: {$changedBlocks}\n";
echo "Dry-run: " . ($dryRun ? 'yes' : 'no') . "\n";
