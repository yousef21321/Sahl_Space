<?php
/**
 * Serves Open Graph meta for crawlers on product/category pages, otherwise serves the SPA.
 * Deploy this file alongside dist/index.html on sahl-space.com public_html.
 *
 * Why: the frontend is a Vue SPA (static index.html). Social crawlers (WhatsApp/Facebook/etc.)
 * do not execute JS, so they only see the default OG tags. This script detects crawler requests
 * for product/category URLs, fetches the real data from the backend API, and returns minimal
 * HTML with the correct og:title/og:description/og:image. Normal users get index.html (SPA).
 */

$BACKEND = 'https://sahl-space-backend.first-link-logistics.com';
$SITE = 'https://sahl-space.com';
$DEFAULT_IMAGE = $SITE . '/og-image.png';
$INDEX = __DIR__ . '/index.html';

$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$isBot = (bool) preg_match(
    '/facebookexternalhit|Facebot|Twitterbot|LinkedInBot|WhatsApp|TelegramBot|Discordbot|Slackbot|Pinterest|Applebot|Google-InspectionTool|Googlebot|bingbot|Bytespider|GPTBot|ChatGPT-User|ClaudeBot|curl|wget|python-requests|vkShare|W3C_Validator/i',
    $ua
);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$debug = isset($_GET['debug_og']) && $_GET['debug_og'] === '1';
$debugInfo = ['path' => $path, 'ua' => $ua, 'isBot' => $isBot];

function fetch_json(string $url): ?array
{
    $raw = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: SahlSpace-OG/1.0'],
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false || $status < 200 || $status >= 300) {
            // Retry once without strict SSL verification (some cPanel servers miss CA bundle).
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            $raw = false;
        }
    }

    if ($raw === false) {
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 4,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nUser-Agent: SahlSpace-OG/1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
    }

    if (($raw === false || $raw === '') && function_exists('shell_exec')) {
        $cmd = 'curl -sL --max-time 5 -H ' . escapeshellarg('Accept: application/json') . ' -H ' . escapeshellarg('User-Agent: SahlSpace-OG/1.0') . ' ' . escapeshellarg($url);
        $raw = @shell_exec($cmd);
    }

    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function clean_desc(?string $text, string $fallback): string
{
    if (!$text) {
        return $fallback;
    }
    $clean = preg_replace('/^-\s*/m', '', $text);
    $clean = preg_replace('/\n+/', ' ', $clean);
    $clean = trim((string) $clean);
    if (function_exists('mb_strlen')) {
        if (mb_strlen($clean) > 200) {
            $clean = mb_substr($clean, 0, 197) . '...';
        }
    } else {
        if (strlen($clean) > 200) {
            $clean = substr($clean, 0, 197) . '...';
        }
    }
    return $clean ?: $fallback;
}

function image_abs(?string $url, string $backend, string $default): string
{
    if (!$url) {
        return $default;
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    $url = ltrim($url, '/');
    if (strpos($url, 'storage/') === 0) {
        return $backend . '/' . $url;
    }
    return $backend . '/storage/' . $url;
}

$og = null;
$debugInfo['matched'] = null;
$debugInfo['api'] = null;

if (preg_match('#^/products/([^/?#]+)#', $path, $m)) {
    $slug = rawurlencode($m[1]);
    $debugInfo['matched'] = 'product';
    $debugInfo['slug'] = $m[1];
    $product = fetch_json($BACKEND . '/api/products/' . $slug);
    $debugInfo['api'] = is_array($product) ? ['ok' => true, 'name' => $product['name'] ?? null, 'has_images' => !empty($product['images'])] : ['ok' => false];
    if ($product && !empty($product['name'])) {
        $name = (string) $product['name'];
        $img = $product['images'][0]['image_url'] ?? null;
        $og = [
            'title' => $name . ' - Sahl Space',
            'description' => clean_desc($product['description'] ?? null, "Check out {$name} on Sahl Space."),
            'image' => image_abs(is_string($img) ? $img : null, $BACKEND, $DEFAULT_IMAGE),
            'url' => $SITE . '/products/' . rawurlencode((string) ($product['slug'] ?? $m[1])),
            'type' => 'product',
        ];
    }
} elseif (preg_match('#^/main-categories/([^/?#]+)#', $path, $m)) {
    $slug = rawurlencode($m[1]);
    $debugInfo['matched'] = 'category';
    $debugInfo['slug'] = $m[1];
    $cat = fetch_json($BACKEND . '/api/main-categories/' . $slug);
    $debugInfo['api'] = is_array($cat) ? ['ok' => true, 'name' => $cat['name'] ?? null, 'image_url' => $cat['image_url'] ?? null] : ['ok' => false];
    if ($cat && !empty($cat['name'])) {
        $name = (string) $cat['name'];
        $img = $cat['image_url'] ?? null;
        $og = [
            'title' => $name . ' - Sahl Space',
            'description' => clean_desc($cat['description'] ?? null, "Check out {$name} on Sahl Space."),
            'image' => image_abs(is_string($img) ? $img : null, $BACKEND, $DEFAULT_IMAGE),
            'url' => $SITE . '/main-categories/' . rawurlencode((string) ($cat['slug'] ?? $m[1])),
            'type' => 'website',
        ];
    }
}

if ($debug) {
    header('Content-Type: application/json; charset=UTF-8');
    $debugInfo['og'] = $og;
    echo json_encode($debugInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

if ($og && $isBot) {
    header('Content-Type: text/html; charset=UTF-8');
    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = $esc($og['title']);
    $desc = $esc($og['description']);
    $img = $esc($og['image']);
    $url = $esc($og['url']);
    $type = $esc($og['type']);
    echo "<!DOCTYPE html>\n<html lang=\"en\"><head>\n";
    echo "<meta charset=\"utf-8\">\n";
    echo "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
    echo "<title>{$title}</title>\n";
    echo "<meta name=\"description\" content=\"{$desc}\">\n";
    echo "<link rel=\"canonical\" href=\"{$url}\">\n";
    echo "<meta property=\"og:type\" content=\"{$type}\">\n";
    echo "<meta property=\"og:url\" content=\"{$url}\">\n";
    echo "<meta property=\"og:title\" content=\"{$title}\">\n";
    echo "<meta property=\"og:description\" content=\"{$desc}\">\n";
    echo "<meta property=\"og:image\" content=\"{$img}\">\n";
    echo "<meta property=\"og:image:width\" content=\"1200\">\n";
    echo "<meta property=\"og:image:height\" content=\"630\">\n";
    echo "<meta property=\"og:site_name\" content=\"Sahl Space\">\n";
    echo "<meta name=\"twitter:card\" content=\"summary_large_image\">\n";
    echo "<meta name=\"twitter:title\" content=\"{$title}\">\n";
    echo "<meta name=\"twitter:description\" content=\"{$desc}\">\n";
    echo "<meta name=\"twitter:image\" content=\"{$img}\">\n";
    echo "</head><body><p><a href=\"{$url}\">{$title}</a></p></body></html>";
    exit;
}

// Non-bot (or no OG data): serve the SPA.
if (!is_file($INDEX)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found';
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
readfile($INDEX);
