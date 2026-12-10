<?php


/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * Modified 2026-12-10 for transactional reindex publication.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace SolarEclipse\Component\SeAiChat\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\ParameterType;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\DocumentTextExtractor;

class KbCrawlerHelper
{
    private static int $maxPages = 100;
    // Smaller chunks retrieve more precisely: a 600-word chunk matched a query
    // on one sentence and dragged 590 unrelated words into the AI's context.
    private static int $chunkSize = 300; // approximate words per chunk
    private static int $chunkOverlap = 40; // word overlap between chunks

    /**
     * Central dispatcher: given a source (id or row object), run the correct
     * processor for its source_type. This is the single source of truth for
     * source_type => processor routing, shared by the admin controller, the CLI
     * reindexer, the cron plugin and the system plugin, so routing can never
     * drift between them again.
     *
     * @param   int|object  $source   Source id, or a row object exposing id + source_type.
     * @return  array  ['pages' => int, 'chunks' => int, 'skipped' => bool, 'type' => string]
     */
    public static function processSource($source): array
    {
        // Resolve id + type from either a row object or a bare id.
        if (is_object($source)) {
            $id   = (int) ($source->id ?? 0);
            $type = (string) ($source->source_type ?? 'url');
        } else {
            $id  = (int) $source;
            $db  = Factory::getContainer()->get('DatabaseDriver');
            $q   = $db->createQuery()
                ->select($db->quoteName('source_type'))
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER);
            $db->setQuery($q);
            $type = (string) ($db->loadResult() ?: 'url');
        }

        if ($id <= 0) {
            throw new \RuntimeException('Invalid source id.');
        }

        switch ($type) {
            case 'articles':
                $result = self::processArticleSource($id);
                break;
            case 'sppb':
                $result = self::processSppbSource($id);
                break;
            case 'text':
                $result = self::processTextSource($id);
                break;
            case 'docman':
                $result = self::processDocmanSource($id);
                break;
            case 'edocman':
                $result = self::processEdocmanSource($id);
                break;
            case 'rsfiles':
                $result = self::processRsfilesSource($id);
                break;
            case 'zoo':
                $result = self::processZooSource($id);
                break;
            case 'mtree':
                $result = self::processMtreeSource($id);
                break;
            case 'hikashop':
                $result = self::processHikashopSource($id);
                break;
            case 'virtuemart':
                $result = self::processVirtuemartSource($id);
                break;
            case 'gdocs':
                $result = self::processGoogleSource($id);
                break;
            default: // url
                $result = self::crawlSource($id);
                break;
        }

        $result['pages']   = $result['pages']  ?? 0;
        $result['chunks']  = $result['chunks'] ?? 0;
        $result['skipped'] = false;
        $result['type']    = $type;

        return $result;
    }

    /**
     * Crawl a documentation source and store chunks.
     */
    public static function crawlSource(int $sourceId): array
    {
        return self::withSourceIndexLock($sourceId, static function ($db) use ($sourceId): array {
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $sourceId, ParameterType::INTEGER);
            $db->setQuery($query);
            $source = $db->loadObject();

            if (!$source || $source->source_type !== 'url') {
                throw new \RuntimeException('Website URL source not found.');
            }

            $signature = self::indexSourceSignature($source);
            $update = new \stdClass();
            $update->id = $sourceId;
            $update->crawl_status = 'crawling';
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');

            try {
                $shadowId = -$sourceId;
                self::clearSourceRows($db, $shadowId);
                $baseUrl = rtrim($source->url, '/');
                $crawled = [];
                $toCrawl = [$baseUrl];
                $pageCount = 0;
                $chunkCount = 0;
                $now = Factory::getDate()->toSql();

                while ($toCrawl !== [] && $pageCount < self::$maxPages && count($crawled) < self::$maxPages * 3) {
                    $url = array_shift($toCrawl);
                    $normalised = self::normaliseUrl($url);
                    if (isset($crawled[$normalised])) {
                        continue;
                    }
                    $crawled[$normalised] = true;

                    $html = self::fetchUrl($url);
                    $text = $html === '' ? '' : self::scrubUtf8(self::extractText($html));
                    if (strlen(trim($text)) < 50) {
                        if ($url === $baseUrl) {
                            throw new \RuntimeException('No public HTML page could be indexed. Check the URL and redirections.');
                        }
                        continue;
                    }

                    $title = self::scrubUtf8(self::extractTitle($html));
                    $page = new \stdClass();
                    $page->source_id = $shadowId;
                    $page->url = $url;
                    $page->title = mb_substr($title, 0, 500, 'UTF-8');
                    $page->content_hash = hash('sha256', $text);
                    $page->crawled = $now;
                    $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                    $pageCount++;

                    foreach (self::chunkText($text) as $index => $content) {
                        $chunk = new \stdClass();
                        $chunk->source_id = $shadowId;
                        $chunk->page_id = (int) $page->id;
                        $chunk->page_title = $page->title;
                        $chunk->page_url = $url;
                        $chunk->content = $content;
                        $chunk->keywords = self::extractKeywords($content . ' ' . $title);
                        $chunk->chunk_index = $index;
                        $chunk->token_count = (int) (str_word_count($content) * 1.3);
                        $chunk->access = 0;
                        $db->insertObject('#__seaichat_kb_chunks', $chunk);
                        $chunkCount++;
                    }

                    foreach (self::extractLinks($html, $baseUrl) as $link) {
                        $normLink = self::normaliseUrl($link);
                        if (!isset($crawled[$normLink]) && !in_array($link, $toCrawl, true)) {
                            $toCrawl[] = $link;
                        }
                    }
                }

                if ($chunkCount === 0) {
                    throw new \RuntimeException('No public HTML page could be indexed. Check the URL and redirections.');
                }

                $db->transactionStart();
                try {
                    // A long HTTP crawl must not publish after the source was edited or removed.
                    $db->setQuery('SELECT * FROM ' . $db->quoteName('#__seaichat_kb_sources')
                        . ' WHERE ' . $db->quoteName('id') . ' = ' . $sourceId . ' FOR UPDATE');
                    $current = $db->loadObject();
                    if (!$current || self::indexSourceSignature($current) !== $signature) {
                        throw new \RuntimeException('Source settings changed during indexing. Start a new run.');
                    }
                    self::replaceSourceIndexRows($db, $sourceId);

                    $update->crawl_status = 'complete';
                    $update->last_crawled = $now;
                    $update->page_count = $pageCount;
                    $update->chunk_count = $chunkCount;
                    $update->crawl_error = '';
                    $update->reindex_run = null;
                    $db->updateObject('#__seaichat_kb_sources', $update, 'id', true);
                    $db->transactionCommit();
                } catch (\Throwable $e) {
                    try {
                        $db->transactionRollback();
                    } catch (\Throwable $rollbackError) {
                        // The original failure is more useful if the connection was lost.
                    }
                    throw $e;
                }

                return ['pages' => $pageCount, 'chunks' => $chunkCount];
            } catch (\Throwable $e) {
                try {
                    self::clearSourceRows($db, -$sourceId);
                } catch (\Throwable $cleanupError) {
                    // The next run clears any remaining staged rows.
                }
                self::markSourceError($db, $sourceId, $e->getMessage());
                throw $e;
            }
        });
    }

    /**
     * Fetch public HTML. Skip permanently unavailable or unsupported pages.
     * Abort a crawl on transient retrieval failures to preserve its live index.
     */
    private static function fetchUrl(string $url): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('URL indexing requires PHP cURL.');
        }

        for ($hop = 0; $hop <= 5; $hop++) {
            $target = self::publicFetchTarget($url);
            if ($target === null) {
                return '';
            }

            $body = '';
            $tooLarge = false;
            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY          => '',
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; SEAiChatBot/3.9)',
                CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml'],
                CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                    if (strlen($body) + strlen($chunk) > 4 * 1024 * 1024) {
                        $tooLarge = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if ($target['resolve'] !== '') {
                $options[CURLOPT_RESOLVE] = [$target['resolve']];
            }

            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('Could not initialize an HTML request.');
            }
            try {
                if (!curl_setopt_array($ch, $options)) {
                    throw new \RuntimeException('Could not configure an HTML request.');
                }
                if (curl_exec($ch) === false) {
                    if ($tooLarge) {
                        return '';
                    }
                    throw new \RuntimeException('A public HTML page could not be fetched. Retry indexing later.');
                }
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            } finally {
                curl_close($ch);
            }

            if (in_array($code, [301, 302, 303, 307, 308], true) && is_string($redirect) && $redirect !== '') {
                // Every hop repeats validation and uses a pinned DNS result.
                $url = $redirect;
                continue;
            }
            if ($code === 408 || $code === 429 || ($code >= 500 && $code < 600)) {
                throw new \RuntimeException('A public HTML page returned HTTP ' . $code . '. Retry indexing later.');
            }
            if ($code !== 200 || ($type !== '' && !preg_match('~^(?:text/html|application/xhtml\+xml)\b~i', $type))) {
                return '';
            }
            return self::convertToUtf8($body, $type);
        }

        return '';
    }

    private static function publicFetchTarget(string $url): ?array
    {
        if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false || str_contains($url, '\\')) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $scheme === 'https' ? 443 : 80;
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? $port) !== $port) {
            return null;
        }

        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicAddress($ip) ? ['resolve' => ''] : null;
        }
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*\z/i', $host)) {
            return null;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? '';
            if ($ip === '') {
                continue;
            }
            if (!self::isPublicAddress($ip)) {
                return null;
            }
            $addresses[$ip] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if (!$addresses) {
            return null;
        }

        return ['resolve' => $host . ':' . $port . ':' . implode(',', $addresses)];
    }

    private static function isPublicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (defined('FILTER_FLAG_GLOBAL_RANGE') && !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $bytes = inet_pton($address);
        if (strlen($bytes) === 16) {
            // Only global unicast; exclude special-purpose, tunnelling and documentation ranges.
            return (ord($bytes[0]) & 0xe0) === 0x20
                && !(substr($bytes, 0, 2) === "\x20\x01" && ord($bytes[2]) < 2)
                && substr($bytes, 0, 4) !== "\x20\x01\x0d\xb8"
                && substr($bytes, 0, 2) !== "\x20\x02"
                && !(substr($bytes, 0, 2) === "\x3f\xff" && (ord($bytes[2]) & 0xf0) === 0);
        }
        [$a, $b, $c] = array_values(unpack('C*', $bytes));
        return $a > 0 && $a < 224
            && !($a === 100 && $b >= 64 && $b <= 127)
            && !($a === 192 && (($b === 0 && in_array($c, [0, 2], true)) || ($b === 88 && $c === 99)))
            && !($a === 198 && (in_array($b, [18, 19], true) || ($b === 51 && $c === 100)))
            && !($a === 203 && $b === 0 && $c === 113);
    }

    /**
     * Convert fetched HTML to UTF-8.
     *
     * External sites frequently serve ISO-8859-1 / Windows-1252 (e.g. many
     * German government sites such as gesetze-im-internet.de). Inserting the
     * raw bytes into a utf8mb4 column fails with:
     *   "Incorrect string value: '\xDF...' for column ...content"
     *
     * Charset is resolved in priority order:
     *   1. HTTP Content-Type header (charset=...)
     *   2. HTML <meta charset="..."> or <meta http-equiv="Content-Type" content="...charset=...">
     *   3. Byte inspection — if the body is not valid UTF-8, assume Windows-1252
     *      (a practical superset of ISO-8859-1)
     */
    private static function convertToUtf8(string $html, string $contentType = ''): string
    {
        if ($html === '') {
            return $html;
        }

        $charset = '';

        // 1) HTTP header, e.g. "text/html; charset=ISO-8859-1"
        if ($contentType !== '' && preg_match('/charset\s*=\s*["\']?([A-Za-z0-9._\-]+)/i', $contentType, $m)) {
            $charset = strtoupper($m[1]);
        }

        // 2) HTML meta tag (covers both <meta charset="..."> and http-equiv forms).
        //    Only inspect the first 4KB — meta charset must appear early anyway.
        if ($charset === '' && preg_match('/<meta[^>]+charset\s*=\s*["\']?([A-Za-z0-9._\-]+)/i', substr($html, 0, 4096), $m)) {
            $charset = strtoupper($m[1]);
        }

        // Normalise common aliases; treat Latin-1 as Windows-1252 (superset)
        if (in_array($charset, ['ISO-8859-1', 'ISO8859-1', 'LATIN1', 'CP1252', 'WINDOWS-1252', 'WIN-1252'], true)) {
            $charset = 'Windows-1252';
        } elseif ($charset === 'UTF8') {
            $charset = 'UTF-8';
        }

        // Convert from the declared charset if it isn't already UTF-8
        if ($charset !== '' && $charset !== 'UTF-8') {
            try {
                $converted = @mb_convert_encoding($html, 'UTF-8', $charset);
                if (is_string($converted) && $converted !== '') {
                    $html = $converted;
                }
            } catch (\Throwable $e) {
                // Unknown encoding name — fall through to byte inspection below
            }
        }

        // 3) Declared UTF-8 (or nothing declared) but bytes are invalid:
        //    almost always mislabelled Latin-1/Windows-1252
        if (!mb_check_encoding($html, 'UTF-8')) {
            try {
                $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
            } catch (\Throwable $e) {
                // Ignore — final scrub below removes anything still invalid
            }
        }

        return self::scrubUtf8($html);
    }

    /**
     * Guarantee a string is valid UTF-8 by replacing any remaining invalid
     * byte sequences. Used as a final safety net before DB insertion so a
     * single bad byte can never abort an entire crawl with a SQL error.
     */
    private static function scrubUtf8(string $text): string
    {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        // UTF-8 → UTF-8 conversion substitutes invalid sequences
        return (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * Extract the page title from HTML.
     */
    private static function extractTitle(string $html): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/si', $html, $matches)) {
            return html_entity_decode(trim($matches[1]), ENT_QUOTES, 'UTF-8');
        }

        if (preg_match('/<h1[^>]*>(.*?)<\/h1>/si', $html, $matches)) {
            return html_entity_decode(strip_tags(trim($matches[1])), ENT_QUOTES, 'UTF-8');
        }

        return 'Untitled';
    }

    /**
     * Extract readable text content from HTML, stripping nav, footer, scripts, etc.
     */
    private static function extractText(string $html): string
    {
        // Pick the main content area with a real DOM parser. The previous regex
        // (".*?</div>") stopped at the first closing tag, so any page with nested
        // divs or several <article> blocks was indexed as a small fragment.
        if (class_exists('\\DOMDocument') && trim($html) !== '') {
            try {
                $prev = libxml_use_internal_errors(true);
                $dom  = new \DOMDocument();
                $ok   = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
                libxml_clear_errors();
                libxml_use_internal_errors($prev);

                if ($ok) {
                    $xpath = new \DOMXPath($dom);

                    // Site chrome. A <header> inside the article usually holds its
                    // title, so only page-level headers are dropped.
                    $junk = $xpath->query(
                        '//script | //style | //noscript | //template | //svg | //nav | //footer | //aside'
                        . ' | //header[not(ancestor::article) and not(ancestor::main)]'
                    );
                    $remove = [];
                    foreach ($junk ?: [] as $node) {
                        $remove[] = $node;
                    }
                    foreach ($remove as $node) {
                        if ($node->parentNode) {
                            $node->parentNode->removeChild($node);
                        }
                    }

                    $candidates = [
                        '//main',
                        '//*[@role="main"]',
                        '//*[@itemprop="articleBody"]',
                        '//*[@id="content" or @id="main" or @id="main-content" or @id="maincontent"]',
                    ];
                    $target = null;
                    foreach ($candidates as $expr) {
                        $best    = null;
                        $bestLen = 0;
                        foreach ($xpath->query($expr) ?: [] as $node) {
                            $len = strlen(trim((string) $node->textContent));
                            if ($len > $bestLen) {
                                $best    = $node;
                                $bestLen = $len;
                            }
                        }
                        if ($best !== null && $bestLen >= 200) {
                            $target = $best;
                            break;
                        }
                    }

                    // A lone <article> is the content; several (a blog listing)
                    // means the whole body is.
                    if ($target === null) {
                        $articles = $xpath->query('//article');
                        if ($articles && $articles->length === 1
                            && strlen(trim((string) $articles->item(0)->textContent)) >= 200) {
                            $target = $articles->item(0);
                        }
                    }
                    if ($target === null) {
                        $bodies = $dom->getElementsByTagName('body');
                        $target = $bodies->length > 0 ? $bodies->item(0) : null;
                    }

                    if ($target !== null) {
                        $text = self::htmlToText((string) $dom->saveHTML($target));
                        if ($text !== '') {
                            return $text;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // fall through to the tag-stripping fallback
            }
        }

        $html = (string) preg_replace('/<(nav|footer|aside)\b[^>]*>.*?<\/\1>/si', ' ', $html);

        return self::htmlToText($html);
    }

    /**
     * Convert an HTML fragment to readable plain text, keeping its structure.
     *
     * Plain strip_tags() glues neighbouring blocks together ("<li>Red</li><li>Blue</li>"
     * becomes "RedBlue", a price table becomes "Small10.00Large12.00"), which both
     * breaks keyword search and feeds the AI unreadable data. Here block elements
     * become line breaks, list items get a dash and table cells are separated
     * with " | ", so a table row stays one readable line.
     */
    public static function htmlToText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // preg_replace returns null on a backtrack-limit failure with very large
        // inputs — keep the previous value in that case rather than losing the text.
        $rules = [
            '#<(script|style|noscript|template|svg)\b[^>]*>.*?</\1>#si' => ' ',
            '/<!--.*?-->/s'                => ' ',
            '#</t[dh]>\s*<t[dh]\b[^>]*>#i' => ' | ',
            '#<li\b[^>]*>#i'               => "\n- ",
            '#<br\s*/?>#i'                 => "\n",
            '#</?(?:p|div|section|article|main|header|footer|aside|nav|h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|caption|blockquote|pre|hr|figure|figcaption|form|fieldset|address|details|summary)\b[^>]*>#i' => "\n",
        ];
        foreach ($rules as $pattern => $replacement) {
            $html = preg_replace($pattern, $replacement, $html) ?? $html;
        }

        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text); // non-breaking space

        $text = preg_replace('/[ \t\r\f\x0B]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ ?\n ?/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{2,}/', "\n", $text) ?? $text;
        $text = preg_replace('/^-\s*$/m', '', $text) ?? $text; // empty list items

        return trim($text);
    }

    /**
     * Whether a Joomla view level id is visible to guests (not logged in).
     *
     * Chunk access is stored as 0 = public, 1 = members only. Joomla's own
     * "Public" view level has id 1, so copying the raw level id into the chunk
     * marked every public article as members-only and hid it from guests.
     */
    private static function chunkAccessForViewLevel($viewLevel): int
    {
        static $guestLevels = null;

        $viewLevel = (int) $viewLevel;
        if ($viewLevel <= 0) {
            return 0;
        }

        if ($guestLevels === null) {
            try {
                $guestLevels = array_map('intval', (array) \Joomla\CMS\Access\Access::getAuthorisedViewLevels(0));
            } catch (\Throwable $e) {
                $guestLevels = [];
            }
            if (empty($guestLevels)) {
                $guestLevels = [1, 5]; // Joomla defaults: Public, Guest
            }
        }

        return in_array($viewLevel, $guestLevels, true) ? 0 : 1;
    }

    /**
     * Extract internal links from HTML.
     */
    private static function extractLinks(string $html, string $baseUrl): array
    {
        $links = [];
        $baseParsed = parse_url($baseUrl);
        $baseHost = $baseParsed['host'] ?? '';
        $basePath = rtrim($baseParsed['path'] ?? '', '/');

        preg_match_all('/<a[^>]+href\s*=\s*["\']([^"\'#]+)/i', $html, $matches);

        foreach ($matches[1] ?? [] as $href) {
            $href = trim($href);

            // Skip non-web links
            if (preg_match('/^(mailto:|tel:|javascript:|#)/i', $href)) {
                continue;
            }

            // Skip file downloads
            if (preg_match('/\.(pdf|zip|tar|gz|exe|dmg|jpg|jpeg|png|gif|svg|css|js|xml|json)$/i', $href)) {
                continue;
            }

            // Resolve relative URLs
            if (!preg_match('#^https?://#i', $href)) {
                if (strpos($href, '/') === 0) {
                    $href = $baseParsed['scheme'] . '://' . $baseHost . $href;
                } else {
                    $href = rtrim($baseUrl, '/') . '/' . $href;
                }
            }

            // Only follow links on the same host and under the base path
            $hrefParsed = parse_url($href);
            $hrefHost = $hrefParsed['host'] ?? '';
            $hrefPath = $hrefParsed['path'] ?? '';

            if ($hrefHost === $baseHost && (empty($basePath) || strpos($hrefPath, $basePath) === 0)) {
                // Remove query string and fragment
                $cleanUrl = $hrefParsed['scheme'] . '://' . $hrefHost . $hrefPath;
                $links[] = $cleanUrl;
            }
        }

        return array_unique($links);
    }

    /**
     * Chunk text into overlapping segments.
     */
    private static function chunkText(string $text, string $header = ''): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        if (self::countWords($text) <= self::$chunkSize) {
            return [$text];
        }

        // Break on natural boundaries — lines first, then sentences, and only
        // cut mid-sentence when a single sentence is longer than a whole chunk —
        // so a chunk never starts or ends in the middle of a table row or fact.
        $units = [];
        foreach (preg_split('/\n+/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (self::countWords($line) <= self::$chunkSize) {
                $units[] = $line;
                continue;
            }
            foreach (preg_split('/(?<=[.!?。！？])\s+/u', $line) ?: [] as $sentence) {
                $sentence = trim($sentence);
                if ($sentence === '') {
                    continue;
                }
                if (self::countWords($sentence) <= self::$chunkSize) {
                    $units[] = $sentence;
                    continue;
                }
                $words = preg_split('/\s+/u', $sentence) ?: [];
                foreach (array_chunk($words, self::$chunkSize) as $piece) {
                    $units[] = implode(' ', $piece);
                }
            }
        }

        $chunks       = [];
        $current      = [];
        $currentWords = 0;

        foreach ($units as $unit) {
            $unitWords = self::countWords($unit);

            if ($currentWords > 0 && $currentWords + $unitWords > self::$chunkSize) {
                $chunks[] = implode("\n", $current);

                // Carry the tail of the finished chunk over as overlap.
                $carry      = [];
                $carryWords = 0;
                for ($i = count($current) - 1; $i >= 0; $i--) {
                    $w = self::countWords($current[$i]);
                    if ($carryWords + $w > self::$chunkOverlap) {
                        break;
                    }
                    array_unshift($carry, $current[$i]);
                    $carryWords += $w;
                }
                $current      = $carry;
                $currentWords = $carryWords;
            }

            $current[]     = $unit;
            $currentWords += $unitWords;
        }

        if (!empty($current)) {
            $chunks[] = implode("\n", $current);
        }

        // Continuation chunks repeat the record header (e.g. product name, SKU
        // and price), so each chunk still says what it is about when it is
        // retrieved without the first one.
        $header = trim($header);
        if ($header !== '') {
            foreach ($chunks as $i => $chunk) {
                if ($i > 0) {
                    $chunks[$i] = $header . "\n" . $chunk;
                }
            }
        }

        return $chunks;
    }

    private static function countWords(string $text): int
    {
        $text = trim($text);
        if ($text === '') {
            return 0;
        }

        $parts = preg_split('/\s+/u', $text);

        return is_array($parts) ? count($parts) : 1;
    }

    /**
     * Extract keywords from text for search matching.
     */
    private static function extractKeywords(string $text): string
    {
        // Guard against invalid UTF-8 — the /u modifier below would otherwise
        // make preg_replace return null and wipe the keywords entirely
        $text = self::scrubUtf8($text);

        // Keep letters/digits of ANY script (umlauts, ß, Cyrillic, etc.).
        // The previous [^a-z0-9] class destroyed non-English words
        // (e.g. "straße" became "stra e"), degrading KB search quality.
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
        $words = preg_split('/\s+/u', (string) $text);

        // Remove common stop words
        $stopWords = ['the', 'a', 'an', 'is', 'are', 'was', 'were', 'be', 'been', 'being',
            'have', 'has', 'had', 'do', 'does', 'did', 'will', 'would', 'could', 'should',
            'may', 'might', 'can', 'shall', 'to', 'of', 'in', 'for', 'on', 'with', 'at',
            'by', 'from', 'as', 'into', 'through', 'during', 'before', 'after', 'above',
            'below', 'between', 'and', 'but', 'or', 'nor', 'not', 'so', 'yet', 'both',
            'either', 'neither', 'each', 'every', 'all', 'any', 'few', 'more', 'most',
            'other', 'some', 'such', 'no', 'only', 'own', 'same', 'than', 'too', 'very',
            'just', 'because', 'if', 'when', 'where', 'how', 'what', 'which', 'who',
            'this', 'that', 'these', 'those', 'it', 'its', 'they', 'them', 'their',
            'we', 'us', 'our', 'you', 'your', 'he', 'she', 'him', 'her', 'his',
            'i', 'me', 'my', 'about', 'up', 'out', 'then', 'also', 'over', 'new'];

        $filtered = array_filter($words, function ($w) use ($stopWords) {
            return mb_strlen($w, 'UTF-8') > 2 && !in_array($w, $stopWords);
        });

        // Get word frequency and take top keywords
        $freq = array_count_values($filtered);
        arsort($freq);
        $topWords = array_slice(array_keys($freq), 0, 50);

        return implode(' ', $topWords);
    }

    /**
     * Normalise a URL for deduplication.
     */
    private static function normaliseUrl(string $url): string
    {
        $url = trim($url);
        $url = rtrim($url, '/');
        $url = (string) preg_replace('/[#?].*$/', '', $url);

        // Lowercase only the scheme and host — URL paths are case-sensitive,
        // so lowercasing the whole URL made /Page and /page dedupe to one
        // entry and the second page was silently skipped during crawling.
        if (preg_match('#^(https?://[^/]+)(/.*)?$#i', $url, $m)) {
            $url = strtolower($m[1]) . ($m[2] ?? '');
        }

        return $url;
    }


    /**
     * Process SP Page Builder pages as a KB source.
     */
    public static function processSppbSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = ' . (int) $sourceId);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'sppb') {
            throw new \RuntimeException('Source is not an SP Page Builder type.');
        }

        // Update status
        $update = new \stdClass();
        $update->id = $sourceId;
        $update->crawl_status = 'processing';
        $update->crawl_error = '';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        try {
            // Delete existing chunks and pages
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();

            // Detect which SP Page Builder table exists
            // SP PB 4+ uses #__sppagebuilder_pages, SP PB 3 uses #__sppagebuilder
            $sppbTable = null;
            $tableColumns = [];
            $tables = $db->getTableList();
            $prefix = $db->getPrefix();

            // Check all known SP Page Builder table names
            $candidates = [
                $prefix . 'sppagebuilder_pages',  // SP PB 4+
                $prefix . 'sppagebuilder',         // SP PB 3
            ];

            foreach ($candidates as $candidate) {
                if (in_array($candidate, $tables)) {
                    // Convert back to Joomla prefix notation
                    $sppbTable = '#__' . substr($candidate, strlen($prefix));
                    $tableColumns = array_keys($db->getTableColumns($sppbTable));
                    break;
                }
            }

            if (!$sppbTable) {
                // List available tables for debugging
                $sppbTables = array_filter($tables, function($t) { return stripos($t, 'sppagebuilder') !== false || stripos($t, 'sppb') !== false; });
                $hint = !empty($sppbTables) ? ' Found similar tables: ' . implode(', ', $sppbTables) : ' No tables containing "sppagebuilder" found.';
                throw new \RuntimeException('SP Page Builder tables not found. Is SP Page Builder installed?' . $hint);
            }

            // Build query
            $hasContent = in_array('content', $tableColumns);
            $hasText = in_array('text', $tableColumns);
            $hasCatid = in_array('catid', $tableColumns);
            $hasPublished = in_array('published', $tableColumns);
            $hasActive = in_array('active', $tableColumns);
            $hasAccess = in_array('access', $tableColumns);
            $hasLanguage = in_array('language', $tableColumns) && self::chunksHaveLanguage($db);

            $selectCols = 'a.id, a.title';
            if ($hasContent) $selectCols .= ', a.content';
            if ($hasText) $selectCols .= ', a.text';
            if ($hasAccess) $selectCols .= ', a.access';
            if ($hasLanguage) $selectCols .= ', a.language';

            $sppbQuery = $db->getQuery(true)
                ->select($selectCols)
                ->from($db->quoteName($sppbTable, 'a'));

            // Filter by published/active status
            if ($hasPublished) {
                $sppbQuery->where($db->quoteName('a.published') . ' = 1');
            } elseif ($hasActive) {
                $sppbQuery->where($db->quoteName('a.active') . ' = 1');
            }

            // Filter by categories if specified
            $selectedCats = trim($source->categories ?? '');
            if (!empty($selectedCats) && $selectedCats !== '0' && $hasCatid) {
                $catIds = array_filter(array_map('intval', explode(',', $selectedCats)));
                if (!empty($catIds)) {
                    $sppbQuery->where($db->quoteName('a.catid') . ' IN (' . implode(',', $catIds) . ')');
                }
            }

            $sppbQuery->order('a.id ASC');
            $db->setQuery($sppbQuery);
            $pages = $db->loadObjectList() ?: [];

            $now = Factory::getDate()->toSql();
            $totalChunks = 0;
            $pageCount = 0;

            foreach ($pages as $sppbPage) {
                // Extract text from SP Page Builder content
                $rawContent = '';

                // Try JSON content first (SP Page Builder 3+/4+)
                $jsonContent = $sppbPage->content ?? $sppbPage->text ?? '';
                if (!empty($jsonContent)) {
                    $decoded = json_decode($jsonContent, true);
                    if (is_array($decoded)) {
                        $rawContent = self::extractSppbText($decoded);
                    }
                }

                // If JSON extraction yielded nothing, try as HTML
                if (empty(trim($rawContent))) {
                    $htmlContent = $sppbPage->text ?? $sppbPage->content ?? '';
                    if (!empty($htmlContent) && !json_decode($htmlContent)) {
                        $rawContent = self::htmlToText($htmlContent);
                    }
                }

                $text = html_entity_decode($rawContent, ENT_QUOTES, 'UTF-8');
                $text = preg_replace('/[ \t]+/', ' ', $text);
                $text = preg_replace('/\s*\n\s*/', "\n", (string) $text);
                $text = trim((string) $text);

                if (strlen($text) < 30) {
                    continue;
                }

                $pageTitle = $sppbPage->title ?? 'SP Page ' . $sppbPage->id;

                // Create page entry
                $page = new \stdClass();
                $page->source_id = $sourceId;
                $page->url = 'sppb://' . (int) $sppbPage->id;
                $page->title = mb_substr($pageTitle, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                // Chunk the text
                $chunks = self::chunkText($text);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $keywords = self::extractKeywords($chunkText . ' ' . $pageTitle);
                    $chunk = new \stdClass();
                    $chunk->source_id = $sourceId;
                    $chunk->page_id = $pageId;
                    $chunk->page_title = mb_substr($pageTitle, 0, 500, 'UTF-8');
                    $chunk->page_url = 'sppb://' . (int) $sppbPage->id;
                    $chunk->content = $chunkText;
                    $chunk->keywords = $keywords;
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    // Not every SP Page Builder table version exposes an access
                    // column — fall back to public (0) when it doesn't exist rather
                    // than guessing.
                    $chunk->access      = $hasAccess ? self::chunkAccessForViewLevel($sppbPage->access ?? 0) : 0;
                    if ($hasLanguage) {
                        $chunk->language = self::chunkLanguage($sppbPage->language ?? '*');
                    }
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            // Update source
            $update = new \stdClass();
            $update->id = $sourceId;
            $update->crawl_status = 'complete';
            $update->last_crawled = $now;
            $update->page_count = $pageCount;
            $update->chunk_count = $totalChunks;
            $update->crawl_error = '';
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];
        } catch (\Exception $e) {
            $update = new \stdClass();
            $update->id = $sourceId;
            $update->crawl_status = 'error';
            $update->crawl_error = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');
            throw $e;
        }
    }

    /**
     * Recursively extract text content from SP Page Builder JSON structure.
     * Handles sections > columns > addons > nested addons.
     */
    private static function extractSppbText(array $data): string
    {
        $texts = [];

        foreach ($data as $item) {
            if (!is_array($item)) continue;

            // Extract from addon settings
            if (isset($item['settings']) || isset($item['attrs'])) {
                $settings = $item['settings'] ?? $item['attrs'] ?? [];
                if (is_array($settings)) {
                    // Common text fields in SP Page Builder addons
                    $textFields = ['text', 'title', 'subtitle', 'content', 'description',
                                   'button_text', 'heading', 'feature_text', 'tab_title',
                                   'accordion_title', 'accordion_text', 'testimonial_text',
                                   'testimonial_name', 'pricing_title', 'pricing_text',
                                   'counter_title', 'progress_label', 'alert_text',
                                   'blockquote_text', 'list_items'];
                    foreach ($textFields as $field) {
                        if (!empty($settings[$field])) {
                            $val = $settings[$field];
                            if (is_string($val)) {
                                $clean = self::htmlToText($val);
                                if (!empty(trim($clean))) {
                                    $texts[] = trim($clean);
                                }
                            } elseif (is_array($val)) {
                                // Handle arrays (e.g. list_items, tab content)
                                foreach ($val as $subItem) {
                                    if (is_string($subItem)) {
                                        $clean = self::htmlToText($subItem);
                                        if (!empty(trim($clean))) $texts[] = trim($clean);
                                    } elseif (is_array($subItem)) {
                                        // Nested items with title/content
                                        foreach (['title', 'text', 'content', 'description'] as $sf) {
                                            if (!empty($subItem[$sf]) && is_string($subItem[$sf])) {
                                                $clean = self::htmlToText($subItem[$sf]);
                                                if (!empty(trim($clean))) $texts[] = trim($clean);
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Recurse into columns
            if (!empty($item['columns']) && is_array($item['columns'])) {
                $texts[] = self::extractSppbText($item['columns']);
            }

            // Recurse into addons
            if (!empty($item['addons']) && is_array($item['addons'])) {
                $texts[] = self::extractSppbText($item['addons']);
            }

            // Recurse into children (SP PB 4)
            if (!empty($item['children']) && is_array($item['children'])) {
                $texts[] = self::extractSppbText($item['children']);
            }

            // Recurse into inner items
            if (!empty($item['inner']) && is_array($item['inner'])) {
                $texts[] = self::extractSppbText($item['inner']);
            }
        }

        return implode("\n", array_filter($texts));
    }

    /**
     * Process DOCman (Joomlatools) documents as a KB source.
     *
     * Uses the #__docman_document_contents table for pre-extracted full text,
     * with title, description, category path and tags as supplementary context.
     * Falls back gracefully when the contents table is empty or absent.
     */
    public static function processDocmanSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = ' . (int) $sourceId);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'docman') {
            throw new \RuntimeException('Source is not a DOCman type.');
        }

        // Confirm DOCman is installed
        $tables = $db->getTableList();
        $prefix = $db->getPrefix();
        if (!in_array($prefix . 'docman_documents', $tables)) {
            throw new \RuntimeException(
                'DOCman is not installed or the #__docman_documents table was not found.'
            );
        }

        $hasContentsTable  = in_array($prefix . 'docman_document_contents', $tables);
        $hasTagsTable      = in_array($prefix . 'docman_tags', $tables)
                          && in_array($prefix . 'docman_tags_relations', $tables);
        $hasRelationsTable = in_array($prefix . 'docman_category_relations', $tables);
        $hasFilesContainers = in_array($prefix . 'files_containers', $tables);

        // Resolve the base directory for stored files from #__files_containers
        // storage_path in each document is relative to this base path
        $docmanFilesBase = '';
        if ($hasFilesContainers) {
            try {
                $cq = $db->getQuery(true)
                    ->select('path')
                    ->from($db->quoteName('#__files_containers'))
                    ->where($db->quoteName('slug') . ' = ' . $db->quote('docman-files'));
                $db->setQuery($cq);
                $containerPath = $db->loadResult();
                if (!empty($containerPath)) {
                    // path may be absolute or relative to JPATH_ROOT
                    if (!str_starts_with($containerPath, '/') && !preg_match('/^[A-Za-z]:\\/', $containerPath)) {
                        $containerPath = JPATH_ROOT . '/' . $containerPath;
                    }
                    $docmanFilesBase = rtrim($containerPath, '/\\');
                }
            } catch (\Exception $e) {
                // Ignore — file extraction will just be skipped
            }
        }

        // Fall back to common default paths if container table lookup failed
        if (empty($docmanFilesBase)) {
            foreach ([
                JPATH_ROOT . '/media/com_docman/files',
                JPATH_ROOT . '/images/docman',
                JPATH_ROOT . '/media/docman',
            ] as $candidate) {
                if (is_dir($candidate)) { $docmanFilesBase = $candidate; break; }
            }
        }

        // Update status to processing
        $upd = new \stdClass();
        $upd->id           = $sourceId;
        $upd->crawl_status = 'processing';
        $upd->crawl_error  = '';
        $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

        try {
            // Clear existing chunks and pages
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks')
                . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages')
                . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();

            // Build category name map: docman_category_id => title
            $catNames = [];
            if (in_array($prefix . 'docman_categories', $tables)) {
                $cq = $db->getQuery(true)
                    ->select(['docman_category_id', 'title'])
                    ->from($db->quoteName('#__docman_categories'));
                $db->setQuery($cq);
                foreach ($db->loadObjectList() ?: [] as $cat) {
                    $catNames[(int) $cat->docman_category_id] = $cat->title;
                }
            }

            // Build category ancestor path map using the closure table (if available)
            // e.g. [3 => 'Root > Parent > Child']
            $catPaths = [];
            if ($hasRelationsTable && !empty($catNames)) {
                $rq = $db->getQuery(true)
                    ->select(['r.descendant_id', 'r.ancestor_id', 'r.level'])
                    ->from($db->quoteName('#__docman_category_relations', 'r'))
                    ->order('r.descendant_id ASC, r.level DESC');  // level DESC = root first
                $db->setQuery($rq);
                $relations = $db->loadObjectList() ?: [];

                $byDescendant = [];
                foreach ($relations as $rel) {
                    $byDescendant[(int) $rel->descendant_id][] = $rel;
                }
                foreach ($byDescendant as $descId => $rels) {
                    // Sort ancestors root-first (highest level = root = furthest ancestor)
                    usort($rels, function($a, $b) { return (int)$b->level - (int)$a->level; });
                    $parts = [];
                    foreach ($rels as $rel) {
                        $ancId = (int) $rel->ancestor_id;
                        if ($ancId !== $descId && isset($catNames[$ancId])) {
                            $parts[] = $catNames[$ancId];
                        }
                    }
                    if (isset($catNames[$descId])) {
                        $parts[] = $catNames[$descId];
                    }
                    if (!empty($parts)) {
                        $catPaths[$descId] = implode(' > ', $parts);
                    }
                }
            }

            // Main document query
            $docQuery = $db->getQuery(true)
                ->select([
                    'd.docman_document_id',
                    'd.title',
                    'd.slug',
                    'd.description',
                    'd.storage_path',
                    'd.storage_type',
                    'd.docman_category_id',
                    'd.uuid',
                ])
                ->from($db->quoteName('#__docman_documents', 'd'))
                ->where($db->quoteName('d.enabled') . ' = 1')
                ->order('d.docman_category_id ASC, d.ordering ASC, d.docman_document_id ASC');

            // Category filter (stored as comma-separated category IDs)
            $selectedCats = trim($source->categories ?? '');
            if (!empty($selectedCats) && $selectedCats !== '0') {
                $catIds = array_filter(array_map('intval', explode(',', $selectedCats)));
                if (!empty($catIds)) {
                    $docQuery->where(
                        $db->quoteName('d.docman_category_id') . ' IN (' . implode(',', $catIds) . ')'
                    );
                }
            }

            // Left-join pre-extracted full text
            if ($hasContentsTable) {
                $docQuery->select('dc.contents AS file_contents')
                    ->join(
                        'LEFT',
                        $db->quoteName('#__docman_document_contents', 'dc')
                        . ' ON dc.docman_document_id = d.docman_document_id'
                    );
            }

            $db->setQuery($docQuery);
            $documents = $db->loadObjectList() ?: [];

            // Load the configured members-only tag from component params
            $componentParams = \Joomla\CMS\Component\ComponentHelper::getParams('com_seaichat');
            $membersTag      = strtolower(trim($componentParams->get('aichat_members_tag', 'members-only')));

            // Build tag map: uuid => ['tag1', 'tag2', ...]
            $tagMap = [];
            if ($hasTagsTable) {
                $tq = $db->getQuery(true)
                    ->select(['tr.row', 't.title'])
                    ->from($db->quoteName('#__docman_tags_relations', 'tr'))
                    ->join('INNER', $db->quoteName('#__docman_tags', 't')
                        . ' ON t.tag_id = tr.tag_id');
                $db->setQuery($tq);
                foreach ($db->loadObjectList() ?: [] as $tagRow) {
                    $tagMap[$tagRow->row][] = $tagRow->title;
                }
            }

            $now         = Factory::getDate()->toSql();
            $totalChunks = 0;
            $pageCount   = 0;

            foreach ($documents as $doc) {
                $docTitle = trim($doc->title ?? '');
                if (empty($docTitle)) continue;

                // Resolve category path label
                $catId    = (int) ($doc->docman_category_id ?? 0);
                $catLabel = $catPaths[$catId] ?? ($catNames[$catId] ?? '');
                $fullTitle = !empty($catLabel) ? $catLabel . ' > ' . $docTitle : $docTitle;

                // ---- Full text: prefer docman_document_contents, fall back to direct extraction ----
                $fileText = '';

                if (!empty($doc->file_contents)) {
                    // DOCman Connect cloud service has already extracted the text.
                    // Unlike the direct-extraction fallback below, this text never
                    // passes through DocumentTextExtractor::extract(), so it hasn't
                    // been through UTF-8 sanitisation — cloud OCR/extraction output
                    // can contain malformed or unexpected multi-byte sequences that
                    // abort the INSERT into our utf8mb4 columns with "Incorrect
                    // string value" errors. Sanitise it the same way.
                    $fileText = DocumentTextExtractor::sanitizeUtf8(self::htmlToText(trim($doc->file_contents)));
                } elseif (!empty($doc->storage_path) && $doc->storage_type === 'file' && !empty($docmanFilesBase)) {
                    // Cloud extraction not available — extract ourselves from the raw file
                    $absPath = $docmanFilesBase . '/' . ltrim(trim($doc->storage_path), '/\\');
                    if (is_file($absPath)) {
                        $fileText = DocumentTextExtractor::extract($absPath);
                    }
                }

                // ---- Metadata block ----
                $metaParts = [];

                $description = DocumentTextExtractor::sanitizeUtf8(self::htmlToText((string) ($doc->description ?? '')));
                if (!empty(trim($description))) {
                    $metaParts[] = trim($description);
                }

                // storage_path gives us the filename for keyword context
                if (!empty($doc->storage_path)) {
                    $metaParts[] = 'File: ' . basename(trim($doc->storage_path));
                }

                // storage_type (local, url, etc.)
                if (!empty($doc->storage_type) && $doc->storage_type !== 'local') {
                    $metaParts[] = 'Storage: ' . trim($doc->storage_type);
                }

                // Tags from docman_tags
                $uuid       = trim($doc->uuid ?? '');
                $docTags    = !empty($uuid) ? ($tagMap[$uuid] ?? []) : [];
                $docAccess  = 0; // default public

                if (!empty($docTags)) {
                    $metaParts[] = 'Tags: ' . implode(', ', $docTags);
                    // Check if this document has the members-only tag
                    foreach ($docTags as $tag) {
                        if (strtolower(trim($tag)) === $membersTag) {
                            $docAccess = 1;
                            break;
                        }
                    }
                }

                $metaText = implode("\n", $metaParts);

                // ---- Combine ----
                if (!empty($fileText)) {
                    $text = $docTitle . "\n\n" . $fileText;
                    if (!empty($metaText)) {
                        $text .= "\n\n" . $metaText;
                    }
                } else {
                    $text = $fullTitle . (!empty($metaText) ? "\n\n" . $metaText : '');
                }

                $text = preg_replace('/\s+/', ' ', $text);
                $text = trim($text);
                if (empty($text)) continue;

                // Stored as a pseudo-scheme (matches article://, sppb://, zoo://)
                // and resolved to a real, root-relative link at render time by
                // AiChatHelper::resolveSourceUrl — that's where the Itemid and
                // id/alias get assembled and passed through Joomla's Route::_(),
                // which is what keeps the link root-relative regardless of what
                // page it's clicked from.
                $pageUrl = 'docman://' . (int) ($doc->docman_document_id ?? 0);

                // Store page record
                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = mb_substr($fullTitle, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                // Chunk and store
                $chunks = self::chunkText($text);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $keywords             = self::extractKeywords($chunkText . ' ' . $fullTitle);
                    $chunk                = new \stdClass();
                    $chunk->source_id     = $sourceId;
                    $chunk->page_id       = $pageId;
                    $chunk->page_title    = mb_substr($fullTitle, 0, 500, 'UTF-8');
                    $chunk->page_url      = $pageUrl;
                    $chunk->content       = $chunkText;
                    $chunk->keywords      = $keywords;
                    $chunk->chunk_index   = $chunkIdx;
                    $chunk->token_count   = (int) (str_word_count($chunkText) * 1.3);
                    $chunk->access        = $docAccess;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pageCount;
            $upd->chunk_count  = $totalChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

    /**
     * Process EDocman (JoomDonation) documents as a KB source.
     *
     * Distinct from DOCman (Joomlatools). EDocman stores documents in
     * #__edocman_documents with a flat category_id FK into #__edocman_categories,
     * and keeps the physical files under a configurable document folder. Full text
     * is extracted from the stored file via DocumentTextExtractor; title,
     * description and category path provide supplementary context.
     *
     * Column presence is detected at runtime so the processor tolerates schema
     * differences between EDocman versions and simply skips fields it doesn't find.
     */
    public static function processEdocmanSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'edocman') {
            throw new \RuntimeException('Source is not an EDocman type.');
        }

        $tables = $db->getTableList();
        $prefix = $db->getPrefix();

        if (!in_array($prefix . 'edocman_documents', $tables)) {
            throw new \RuntimeException(
                'EDocman is not installed or the #__edocman_documents table was not found.'
            );
        }

        // Mark as crawling and clear prior data for this source.
        $update = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = 'crawling';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        $delChunks = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_chunks'))
            ->where($db->quoteName('source_id') . ' = :sid')
            ->bind(':sid', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delChunks)->execute();

        $delPages = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_pages'))
            ->where($db->quoteName('source_id') . ' = :sid2')
            ->bind(':sid2', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delPages)->execute();

        $now         = Factory::getDate()->toSql();
        $pageCount   = 0;
        $totalChunks = 0;

        try {
            // ---- Detect available columns so we only select what exists ----
            $docCols = array_keys($db->getTableColumns('#__edocman_documents'));
            $has = static function (string $col) use ($docCols): bool {
                return in_array($col, $docCols, true);
            };

            // Resolve the physical document folder. EDocman keeps this in its
            // component params ("document_folder"); fall back to common defaults.
            $edocmanBase = '';
            try {
                $params = \Joomla\CMS\Component\ComponentHelper::getParams('com_edocman');
                $configured = trim((string) $params->get('document_folder', ''));
                if ($configured !== '') {
                    // May be absolute or relative to JPATH_ROOT.
                    $candidate = $configured;
                    if (!preg_match('#^(/|[A-Za-z]:\\\\)#', $candidate)) {
                        $candidate = JPATH_ROOT . '/' . ltrim($candidate, '/\\');
                    }
                    if (is_dir($candidate)) {
                        $edocmanBase = rtrim($candidate, '/\\');
                    }
                }
            } catch (\Throwable $ignore) {
                // params not available — fall through to defaults
            }

            if ($edocmanBase === '') {
                foreach ([
                    JPATH_ROOT . '/media/com_edocman/documents',
                    JPATH_ROOT . '/images/edocman',
                    JPATH_ROOT . '/media/edocman',
                ] as $cand) {
                    if (is_dir($cand)) { $edocmanBase = $cand; break; }
                }
            }

            // ---- Category name map (id => title) ----
            $catNames = [];
            if (in_array($prefix . 'edocman_categories', $tables)) {
                $catCols = array_keys($db->getTableColumns('#__edocman_categories'));
                if (in_array('id', $catCols, true) && in_array('title', $catCols, true)) {
                    $catQ = $db->createQuery()
                        ->select([$db->quoteName('id'), $db->quoteName('title')])
                        ->from($db->quoteName('#__edocman_categories'));
                    $db->setQuery($catQ);
                    foreach ($db->loadObjectList() as $cat) {
                        $catNames[(int) $cat->id] = $cat->title;
                    }
                }
            }

            // ---- Build the document SELECT from columns that exist ----
            $select = [$db->quoteName('id')];
            foreach (['title', 'alias', 'description', 'introtext', 'file_name',
                      'file_path', 'category_id', 'access', 'created_date',
                      'published', 'state'] as $optCol) {
                if ($has($optCol)) {
                    $select[] = $db->quoteName($optCol);
                }
            }

            $docQ = $db->createQuery()
                ->select($select)
                ->from($db->quoteName('#__edocman_documents'));

            // Only published where a state column exists.
            if ($has('published')) {
                $docQ->where($db->quoteName('published') . ' = 1');
            } elseif ($has('state')) {
                $docQ->where($db->quoteName('state') . ' = 1');
            }

            // Optional category filter from the source's "categories" field.
            $catIds = array_filter(array_map('intval', explode(',', (string) ($source->categories ?? ''))));
            if (!empty($catIds) && $has('category_id')) {
                $docQ->where($db->quoteName('category_id') . ' IN (' . implode(',', $catIds) . ')');
            }

            if ($has('category_id')) {
                $docQ->order($db->quoteName('category_id') . ' ASC, ' . $db->quoteName('id') . ' ASC');
            } else {
                $docQ->order($db->quoteName('id') . ' ASC');
            }

            $db->setQuery($docQ);
            $documents = $db->loadObjectList();

            foreach ($documents as $doc) {
                $docTitle = trim((string) ($doc->title ?? ''));
                if ($docTitle === '') {
                    continue;
                }

                $catId     = (int) ($doc->category_id ?? 0);
                $catLabel  = $catNames[$catId] ?? '';
                $fullTitle = $catLabel !== '' ? $catLabel . ' > ' . $docTitle : $docTitle;

                // ---- Full text from the physical file ----
                $fileText = '';
                $fileName = trim((string) ($doc->file_name ?? ''));

                if ($fileName !== '' && $edocmanBase !== '') {
                    // file_path (if present) may hold a sub-path; otherwise file_name is relative to base.
                    $rel     = trim((string) ($doc->file_path ?? ''));
                    $absPath = $rel !== ''
                        ? $edocmanBase . '/' . ltrim($rel, '/\\')
                        : $edocmanBase . '/' . ltrim($fileName, '/\\');

                    if (is_file($absPath)) {
                        $fileText = DocumentTextExtractor::extract($absPath);
                    }
                }

                // ---- Metadata block ----
                $metaParts = [];

                $description = self::htmlToText((string) ($doc->description ?? '') . "\n" . ($doc->introtext ?? ''));
                if (trim($description) !== '') {
                    $metaParts[] = trim($description);
                }

                if ($fileName !== '') {
                    $metaParts[] = 'File: ' . basename($fileName);
                }

                $metaText = implode("\n", $metaParts);

                // ---- Combine ----
                if ($fileText !== '') {
                    $text = $docTitle . "\n\n" . $fileText;
                    if ($metaText !== '') {
                        $text .= "\n\n" . $metaText;
                    }
                } else {
                    $text = $fullTitle . ($metaText !== '' ? "\n\n" . $metaText : '');
                }

                $text = trim(preg_replace('/\s+/', ' ', $text));
                if ($text === '') {
                    continue;
                }

                // Access: Joomla public view level is 1 — anything else is treated as members-only.
                $docAccess = ((int) ($doc->access ?? 1) <= 1) ? 0 : 1;

                $pageUrl = 'index.php?option=com_edocman&view=document&id=' . (int) $doc->id;

                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = mb_substr($fullTitle, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                $chunks = self::chunkText($text);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $chunk              = new \stdClass();
                    $chunk->source_id   = $sourceId;
                    $chunk->page_id     = $pageId;
                    $chunk->page_title  = mb_substr($fullTitle, 0, 500, 'UTF-8');
                    $chunk->page_url    = $pageUrl;
                    $chunk->content     = $chunkText;
                    $chunk->keywords    = self::extractKeywords($chunkText . ' ' . $fullTitle);
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    $chunk->access      = $docAccess;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pageCount;
            $upd->chunk_count  = $totalChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

    /**
     * Process RSFiles! (RSJoomla) documents as a KB source.
     *
     * RSFiles! stores files and folders in #__rsfiles_files, with the file's
     * relative path in a FilePath column, under a configurable download root.
     * Folder rows are skipped naturally because their path is not a real file.
     * Full text is extracted from the physical file via DocumentTextExtractor.
     *
     * Column names are detected at runtime (RSFiles uses mixed-case columns such
     * as FilePath), so the processor tolerates version differences.
     */
    public static function processRsfilesSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'rsfiles') {
            throw new \RuntimeException('Source is not an RSFiles type.');
        }

        $tables = $db->getTableList();
        $prefix = $db->getPrefix();

        if (!in_array($prefix . 'rsfiles_files', $tables)) {
            throw new \RuntimeException(
                'RSFiles! is not installed or the #__rsfiles_files table was not found.'
            );
        }

        // Mark as crawling and clear prior data for this source.
        $update = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = 'crawling';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        $delChunks = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_chunks'))
            ->where($db->quoteName('source_id') . ' = :sid')
            ->bind(':sid', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delChunks)->execute();

        $delPages = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_pages'))
            ->where($db->quoteName('source_id') . ' = :sid2')
            ->bind(':sid2', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delPages)->execute();

        $now         = Factory::getDate()->toSql();
        $pageCount   = 0;
        $totalChunks = 0;

        try {
            // Resolve real column names (RSFiles uses mixed-case, e.g. FilePath).
            $colMap = $db->getTableColumns('#__rsfiles_files'); // name => type
            $find = static function (array $names) use ($colMap): ?string {
                foreach ($colMap as $real => $type) {
                    foreach ($names as $want) {
                        if (strcasecmp($real, $want) === 0) {
                            return $real;
                        }
                    }
                }
                return null;
            };

            $colId      = $find(['id']);
            $colPath    = $find(['FilePath', 'path', 'filepath', 'file_path']);
            $colName    = $find(['name', 'title']);
            $colDesc    = $find(['description', 'desc']);
            $colPub     = $find(['published', 'state']);
            $colAccess  = $find(['access']);

            if ($colId === null || $colPath === null) {
                throw new \RuntimeException(
                    'RSFiles! #__rsfiles_files is missing expected id/path columns.'
                );
            }

            // Resolve the download root. RSFiles keeps it in its component params
            // (Settings → Files). Fall back to common defaults.
            $rsBase = '';
            try {
                $params = \Joomla\CMS\Component\ComponentHelper::getParams('com_rsfiles');
                foreach (['path', 'download_folder', 'files_path', 'root', 'folder'] as $pk) {
                    $configured = trim((string) $params->get($pk, ''));
                    if ($configured !== '') {
                        $candidate = $configured;
                        if (!preg_match('#^(/|[A-Za-z]:\\\\)#', $candidate)) {
                            $candidate = JPATH_ROOT . '/' . ltrim($candidate, '/\\');
                        }
                        if (is_dir($candidate)) { $rsBase = rtrim($candidate, '/\\'); break; }
                    }
                }
            } catch (\Throwable $ignore) {
                // params unavailable — fall through
            }
            if ($rsBase === '') {
                foreach ([
                    JPATH_ROOT . '/images/rsfiles',
                    JPATH_ROOT . '/media/com_rsfiles',
                    JPATH_ROOT . '/rsfiles',
                ] as $cand) {
                    if (is_dir($cand)) { $rsBase = $cand; break; }
                }
            }

            // Build the SELECT from resolved columns.
            $select = [$db->quoteName($colId, 'id'), $db->quoteName($colPath, 'filepath')];
            if ($colName)   { $select[] = $db->quoteName($colName, 'name'); }
            if ($colDesc)   { $select[] = $db->quoteName($colDesc, 'description'); }
            if ($colAccess) { $select[] = $db->quoteName($colAccess, 'access'); }

            $q = $db->createQuery()
                ->select($select)
                ->from($db->quoteName('#__rsfiles_files'));
            if ($colPub) {
                $q->where($db->quoteName($colPub) . ' = 1');
            }
            $q->order($db->quoteName($colId) . ' ASC');
            $db->setQuery($q);
            $rows = $db->loadObjectList();

            foreach ($rows as $row) {
                $relPath = trim((string) ($row->filepath ?? ''));
                if ($relPath === '' || $rsBase === '') {
                    continue;
                }

                $absPath = $rsBase . '/' . ltrim($relPath, '/\\');
                // Folder rows and missing files are skipped: only real files pass.
                if (!is_file($absPath)) {
                    continue;
                }

                $fileTitle = trim((string) ($row->name ?? '')) ?: basename($relPath);

                $fileText = DocumentTextExtractor::extract($absPath);

                $description = self::htmlToText((string) ($row->description ?? ''));

                if ($fileText !== '') {
                    $text = $fileTitle . "\n\n" . $fileText;
                    if (trim($description) !== '') {
                        $text .= "\n\n" . trim($description);
                    }
                } else {
                    $text = $fileTitle . (trim($description) !== '' ? "\n\n" . trim($description) : '');
                }

                $text = trim(preg_replace('/\s+/', ' ', $text));
                if ($text === '') {
                    continue;
                }

                $rsAccess = ((int) ($row->access ?? 1) <= 1) ? 0 : 1;

                // Best-effort citation URL. RSFiles secure downloads may require a
                // path token; adjust the task here if your site uses SEF routing.
                $pageUrl = 'index.php?option=com_rsfiles&task=files.download&file=' . (int) $row->id;

                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = mb_substr($fileTitle, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                $chunks = self::chunkText($text);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $chunk              = new \stdClass();
                    $chunk->source_id   = $sourceId;
                    $chunk->page_id     = $pageId;
                    $chunk->page_title  = mb_substr($fileTitle, 0, 500, 'UTF-8');
                    $chunk->page_url    = $pageUrl;
                    $chunk->content     = $chunkText;
                    $chunk->keywords    = self::extractKeywords($chunkText . ' ' . $fileTitle);
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    $chunk->access      = $rsAccess;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pageCount;
            $upd->chunk_count  = $totalChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

    /**
     * Resolve the element_id => human-readable field name map for a ZOO
     * item's type, so indexed text can be labelled ("Ethernet Ports: 4")
     * instead of a pile of anonymous strings.
     *
     * ZOO stores each type's field definitions as a JSON file on disk —
     * never in the database — at a fixed, hardcoded path registered by
     * ZOO's own bootstrap (admin/config.php): media/zoo/applications/
     * {application_group}/types/{type}.config. This applies identically to
     * ZOO's bundled demo applications and to custom applications built
     * through the ZOO admin UI — there is only one storage location.
     *
     * Returns [] if the application/type/file can't be resolved, in which
     * case the caller falls back to unlabelled extraction rather than
     * failing the whole source.
     */
    private static function getZooElementLabels(int $applicationId, string $type, \Joomla\Database\DatabaseDriver $db, array &$groupCache): array
    {
        if ($applicationId <= 0 || $type === '') {
            return [];
        }

        if (!array_key_exists($applicationId, $groupCache)) {
            $gq = $db->createQuery()
                ->select($db->quoteName('application_group'))
                ->from($db->quoteName('#__zoo_application'))
                ->where($db->quoteName('id') . ' = :aid')
                ->bind(':aid', $applicationId, ParameterType::INTEGER);
            $db->setQuery($gq);
            $groupCache[$applicationId] = (string) ($db->loadResult() ?: '');
        }

        $group = $groupCache[$applicationId];
        if ($group === '') {
            return [];
        }

        $safeType = preg_replace('/[^a-zA-Z0-9_\-]/', '', $type);
        $configPath = JPATH_ROOT . '/media/zoo/applications/' . $group . '/types/' . $safeType . '.config';

        if (!is_file($configPath)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($configPath), true);
        if (!is_array($decoded) || empty($decoded['elements']) || !is_array($decoded['elements'])) {
            return [];
        }

        $labels = [];
        foreach ($decoded['elements'] as $uuid => $def) {
            if (is_array($def) && !empty($def['name']) && is_string($def['name'])) {
                $labels[$uuid] = [
                    'name'    => $def['name'],
                    // For select/option fields, ZOO items may store the option's
                    // value or its numeric key rather than its display name —
                    // keep the option map so values can be resolved to a label too.
                    'options' => (is_array($def['option'] ?? null)) ? $def['option'] : null,
                ];
            }
        }

        return $labels;
    }

    /**
     * Recursively collect human-readable, field-labelled text from a decoded
     * ZOO elements blob. Each top-level key of $elements is an element UUID;
     * when a label map is available, collected values are prefixed with the
     * field's real name ("Ethernet Ports: 4") instead of being added as bare,
     * anonymous strings. Falls back to unlabelled collection for any element
     * not found in the label map (e.g. the label map is empty, or the
     * type.config couldn't be resolved) — indexing still works, just without
     * field context for that value.
     */
    private static function collectZooText($elements, array &$out, array $labels = []): void
    {
        if (!is_array($elements) && !is_object($elements)) {
            return;
        }

        foreach ((array) $elements as $uuid => $node) {
            $label = $labels[$uuid]['name'] ?? null;
            $options = $labels[$uuid]['options'] ?? null;

            $values = [];
            self::collectZooScalarValues($node, $values, 0);

            foreach ($values as $v) {
                // Resolve select/option values to their display name where possible.
                if ($options !== null) {
                    foreach ($options as $opt) {
                        if (is_array($opt) && isset($opt['value']) && (string) $opt['value'] === $v && !empty($opt['name'])) {
                            $v = $opt['name'];
                            break;
                        }
                    }
                }

                if ($label !== null) {
                    // Labelled values are kept even if purely numeric — "Input
                    // Voltage: 12" is meaningful even though a bare "12" isn't.
                    $out[] = $label . ': ' . $v;
                } elseif (!preg_match('/^[0-9\s.,:-]+$/', $v)) {
                    // Unlabelled bare numbers/punctuation are usually noise
                    // (internal ids, ordering indices) — drop them, same as
                    // the original unlabelled-only implementation did.
                    $out[] = $v;
                }
            }
        }
    }

    /**
     * Depth-first walk collecting scalar string values out of a single
     * element's raw content (which may be a plain string, or a nested
     * array/object shape depending on element type). Filters out pure
     * UUIDs on their own — but note that once a value is labelled by the
     * caller ("Input Voltage: 12"), it's no longer a bare number and won't
     * be discarded, unlike in the previous unlabelled-only implementation.
     */
    private static function collectZooScalarValues($node, array &$out, int $depth): void
    {
        if ($depth > 12) {
            return;
        }
        if (is_string($node)) {
            // Tags are converted before entities are decoded, so text that was
            // deliberately escaped (&lt;b&gt;) is kept instead of being stripped.
            $s = self::htmlToText($node);
            if ($s !== ''
                && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-/i', $s)
                && mb_strlen($s) > 0) {
                $out[] = $s;
            }
            return;
        }
        if (is_array($node) || is_object($node)) {
            foreach ((array) $node as $child) {
                self::collectZooScalarValues($child, $out, $depth + 1);
            }
        }
    }

    /**
     * Process ZOO (YOOtheme) items as a KB source.
     *
     * Reads #__zoo_item, extracts text from the elements JSON blob, pulls optional
     * SEO metadata from the params blob (metadata.title/description/keywords flat
     * dot-keys), and filters by ZOO category via #__zoo_category_item when the
     * source specifies categories.
     */
    public static function processZooSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'zoo') {
            throw new \RuntimeException('Source is not a ZOO type.');
        }

        $tables = $db->getTableList();
        $prefix = $db->getPrefix();

        if (!in_array($prefix . 'zoo_item', $tables)) {
            throw new \RuntimeException(
                'ZOO is not installed or the #__zoo_item table was not found.'
            );
        }

        // Mark as crawling and clear prior data for this source.
        $update = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = 'crawling';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        $delChunks = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_chunks'))
            ->where($db->quoteName('source_id') . ' = :sid')
            ->bind(':sid', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delChunks)->execute();

        $delPages = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_pages'))
            ->where($db->quoteName('source_id') . ' = :sid2')
            ->bind(':sid2', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delPages)->execute();

        $now         = Factory::getDate()->toSql();
        $pageCount   = 0;
        $totalChunks = 0;

        try {
            $itemCols = array_keys($db->getTableColumns('#__zoo_item'));
            $hasState  = in_array('state', $itemCols, true);
            $hasAccess = in_array('access', $itemCols, true);

            // Optional category filter (ZOO category ids) → restrict item ids.
            $catIds     = array_filter(array_map('intval', explode(',', (string) ($source->categories ?? ''))));
            $allowedIds = null;
            if (!empty($catIds) && in_array($prefix . 'zoo_category_item', $tables)) {
                $ciQ = $db->createQuery()
                    ->select('DISTINCT ' . $db->quoteName('item_id'))
                    ->from($db->quoteName('#__zoo_category_item'))
                    ->where($db->quoteName('category_id') . ' IN (' . implode(',', $catIds) . ')');
                $db->setQuery($ciQ);
                $allowedIds = array_map('intval', $db->loadColumn() ?: []);
                if (empty($allowedIds)) {
                    // Category selected but no items — nothing to index.
                    $upd = new \stdClass();
                    $upd->id = $sourceId; $upd->crawl_status = 'complete';
                    $upd->last_crawled = $now; $upd->page_count = 0; $upd->chunk_count = 0;
                    $upd->crawl_error = '';
                    $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
                    return ['pages' => 0, 'chunks' => 0];
                }
            }

            $select = [
                $db->quoteName('id'),
                $db->quoteName('name'),
                $db->quoteName('elements'),
            ];
            foreach (['alias', 'params', 'type', 'application_id'] as $opt) {
                if (in_array($opt, $itemCols, true)) {
                    $select[] = $db->quoteName($opt);
                }
            }
            if ($hasAccess) { $select[] = $db->quoteName('access'); }

            $itemQ = $db->createQuery()
                ->select($select)
                ->from($db->quoteName('#__zoo_item'));
            if ($hasState) {
                $itemQ->where($db->quoteName('state') . ' = 1');
            }
            if ($allowedIds !== null) {
                $itemQ->where($db->quoteName('id') . ' IN (' . implode(',', $allowedIds) . ')');
            }
            $itemQ->order($db->quoteName('id') . ' ASC');
            $db->setQuery($itemQ);
            $items = $db->loadObjectList();

            // Per-run caches so the application_group lookup and each type's
            // .config file are only read once per (application, type) pair,
            // not once per item — most items in a source share a type.
            $groupCache = [];
            $labelCache = [];

            foreach ($items as $item) {
                $itemName = trim((string) ($item->name ?? ''));
                if ($itemName === '') {
                    continue;
                }

                // Resolve field labels for this item's type, so extracted values
                // can be prefixed with their real field name where possible.
                $appId    = (int) ($item->application_id ?? 0);
                $itemType = (string) ($item->type ?? '');
                $labelKey = $appId . ':' . $itemType;
                if (!array_key_exists($labelKey, $labelCache)) {
                    $labelCache[$labelKey] = self::getZooElementLabels($appId, $itemType, $db, $groupCache);
                }
                $elementLabels = $labelCache[$labelKey];

                // Extract text from the elements JSON blob.
                $parts = [];
                $elements = json_decode((string) ($item->elements ?? ''), true);
                if (is_array($elements)) {
                    self::collectZooText($elements, $parts, $elementLabels);
                }
                // De-duplicate while preserving order.
                $parts = array_values(array_unique($parts));
                $bodyText = implode("\n", $parts);

                // Optional SEO metadata from params (flat dot-keys).
                $metaBits = [];
                if (!empty($item->params)) {
                    $params = json_decode((string) $item->params, true);
                    if (is_array($params)) {
                        foreach (['metadata.description', 'metadata.title', 'metadata.keywords'] as $mk) {
                            if (!empty($params[$mk]) && is_string($params[$mk])) {
                                $metaBits[] = trim(strip_tags($params[$mk]));
                            }
                        }
                    }
                }

                $text = $itemName . "\n\n" . $bodyText;
                if (!empty($metaBits)) {
                    $text .= "\n\n" . implode("\n", $metaBits);
                }
                $text = trim(preg_replace('/\s+/', ' ', $text));
                if ($text === '' || $text === $itemName) {
                    // Nothing beyond the title — still index the title alone if non-empty.
                    if ($itemName === '') {
                        continue;
                    }
                }

                $zooAccess = ($hasAccess && (int) ($item->access ?? 1) > 1) ? 1 : 0;

                $pageUrl = 'index.php?option=com_zoo&task=item&item_id=' . (int) $item->id;

                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = mb_substr($itemName, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                $chunks = self::chunkText($text);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $chunk              = new \stdClass();
                    $chunk->source_id   = $sourceId;
                    $chunk->page_id     = $pageId;
                    $chunk->page_title  = mb_substr($itemName, 0, 500, 'UTF-8');
                    $chunk->page_url    = $pageUrl;
                    $chunk->content     = $chunkText;
                    $chunk->keywords    = self::extractKeywords($chunkText . ' ' . $itemName);
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    $chunk->access      = $zooAccess;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pageCount;
            $upd->chunk_count  = $totalChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Mosets Tree (com_mtree) — v3.7.0
    // -------------------------------------------------------------------------

    /**
     * Mosets Tree core field types => #__mt_links column holding the value.
     * Name and description are handled separately and are always indexed.
     */
    private const MTREE_CORE_COLUMNS = [
        'coreaddress'   => 'address',
        'corecity'      => 'city',
        'corestate'     => 'state',
        'corecountry'   => 'country',
        'corepostcode'  => 'postcode',
        'coretelephone' => 'telephone',
        'corefax'       => 'fax',
        'coreemail'     => 'email',
        'corewebsite'   => 'website',
        'coreprice'     => 'price',
    ];

    /** Labels used when #__mt_customfields has no row for a core column. */
    private const MTREE_CORE_LABELS = [
        'address'   => 'Address',
        'city'      => 'City',
        'state'     => 'State',
        'country'   => 'Country',
        'postcode'  => 'Postcode',
        'telephone' => 'Telephone',
        'fax'       => 'Fax',
        'email'     => 'Email',
        'website'   => 'Website',
        'price'     => 'Price',
    ];

    /**
     * Core columns treated as contact details. Only indexed when the source's
     * "Include contact details" option is on, because anything indexed can be
     * handed out by the chatbot on request.
     */
    private const MTREE_CONTACT_COLUMNS = ['address', 'city', 'state', 'postcode', 'country', 'telephone', 'fax', 'email'];

    /**
     * Read a KB source's JSON params (added in v3.7.0) as an array.
     */
    private static function getSourceParams(object $source): array
    {
        $raw = (string) ($source->params ?? '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Flatten stored Mosets values to plain text: strip markup, decode
     * entities, collapse whitespace.
     */
    private static function mtreeCleanText(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::htmlToText($value)));
    }

    /**
     * Does a custom field look like contact data? Covers Mosets' own email /
     * phone field types and plain text fields a site owner has captioned as
     * contact details (e.g. an mtext field called "Mobile").
     */
    private static function mtreeIsContactField(string $fieldType, string $caption): bool
    {
        if (preg_match('/e-?mail|phone|tel|fax|address/i', $fieldType)) {
            return true;
        }

        return (bool) preg_match('/\b(e-?mail|phone|telephone|tel|mobile|cell|fax|address)\b/i', $caption);
    }

    /**
     * Mosets Tree categories as a flat, depth-ordered list for the admin
     * category picker. Each entry: id, title, level (1 = top level).
     * Returns [] when Mosets Tree isn't installed.
     */
    public static function getMtreeCategoryTree(): array
    {
        try {
            $db     = Factory::getContainer()->get('DatabaseDriver');
            $tables = $db->getTableList();

            if (!in_array($db->getPrefix() . 'mt_cats', $tables, true)) {
                return [];
            }

            $cols = array_keys($db->getTableColumns('#__mt_cats'));
            foreach (['cat_id', 'cat_name', 'cat_parent'] as $required) {
                if (!in_array($required, $cols, true)) {
                    return [];
                }
            }

            $query = $db->createQuery()
                ->select($db->quoteName(['cat_id', 'cat_name', 'cat_parent']))
                ->from($db->quoteName('#__mt_cats'));
            if (in_array('cat_published', $cols, true)) {
                $query->where($db->quoteName('cat_published') . ' = 1');
            }
            if (in_array('cat_approved', $cols, true)) {
                $query->where($db->quoteName('cat_approved') . ' = 1');
            }
            $query->order($db->quoteName('cat_name') . ' ASC');
            $db->setQuery($query);
            $rows = $db->loadObjectList() ?: [];

            $byId     = [];
            $children = [];
            foreach ($rows as $row) {
                $id = (int) $row->cat_id;
                // Mosets keeps a hidden root row (id 0 / parent -1); skip it.
                if ($id <= 0 || (int) $row->cat_parent < 0) {
                    continue;
                }
                $byId[$id] = $row;
            }
            foreach ($byId as $id => $row) {
                $parent = (int) $row->cat_parent;
                // Parent 0 is top level; a parent that isn't listed is
                // unpublished, so its whole branch stays out of the picker.
                if ($parent === 0 || isset($byId[$parent])) {
                    $children[$parent][] = $id;
                }
            }

            $out  = [];
            $walk = static function (int $parentId, int $level) use (&$walk, &$out, $children, $byId): void {
                foreach ($children[$parentId] ?? [] as $id) {
                    $out[] = (object) [
                        'id'    => $id,
                        'title' => (string) $byId[$id]->cat_name,
                        'level' => $level,
                    ];
                    if ($level < 20) {
                        $walk($id, $level + 1);
                    }
                }
            };
            $walk(0, 1);

            return $out;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Ids of Mosets categories a visitor can actually reach: published and
     * approved, with every ancestor published and approved as well (a
     * published category under an unpublished parent is not public).
     * Always includes 0, the root that top-level listings are filed under.
     * Returns null when #__mt_cats can't be read, meaning "don't filter".
     */
    private static function mtreeVisibleCategoryIds($db): ?array
    {
        $cols = array_keys($db->getTableColumns('#__mt_cats'));
        if (!in_array('cat_id', $cols, true) || !in_array('cat_parent', $cols, true)) {
            return null;
        }

        $select = ['cat_id', 'cat_parent'];
        foreach (['cat_published', 'cat_approved'] as $opt) {
            if (in_array($opt, $cols, true)) {
                $select[] = $opt;
            }
        }
        $query = $db->createQuery()
            ->select($db->quoteName($select))
            ->from($db->quoteName('#__mt_cats'));
        $db->setQuery($query);

        $cats = [];
        foreach ($db->loadObjectList() ?: [] as $row) {
            $cats[(int) $row->cat_id] = [
                'parent' => (int) $row->cat_parent,
                'on'     => (!isset($row->cat_published) || (int) $row->cat_published === 1)
                         && (!isset($row->cat_approved) || (int) $row->cat_approved === 1),
            ];
        }

        $visible = [0 => true];
        foreach ($cats as $id => $cat) {
            if ($id <= 0) {
                continue;
            }
            $ok    = true;
            $cur   = $id;
            $guard = 0;
            // Walk up to the root; any switched-off ancestor hides the branch.
            while ($cur > 0 && $guard++ < 50) {
                if (!isset($cats[$cur]) || !$cats[$cur]['on']) {
                    $ok = false;
                    break;
                }
                $cur = $cats[$cur]['parent'];
            }
            if ($ok) {
                $visible[$id] = true;
            }
        }

        return array_keys($visible);
    }

    /**
     * Expand a set of Mosets category ids to include all their descendants.
     */
    private static function mtreeExpandSubcategories(array $catIds, $db): array
    {
        $query = $db->createQuery()
            ->select($db->quoteName(['cat_id', 'cat_parent']))
            ->from($db->quoteName('#__mt_cats'));
        $db->setQuery($query);
        $rows = $db->loadObjectList() ?: [];

        $children = [];
        foreach ($rows as $row) {
            $children[(int) $row->cat_parent][] = (int) $row->cat_id;
        }

        $result = array_fill_keys($catIds, true);
        $queue  = $catIds;
        while (!empty($queue)) {
            $current = array_shift($queue);
            foreach ($children[$current] ?? [] as $childId) {
                if ($childId > 0 && !isset($result[$childId])) {
                    $result[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        return array_map('intval', array_keys($result));
    }

    /**
     * Index public Mosets categories as their own KB entries (v3.7.0): name,
     * full category path, description and SEO metadata, linked to the
     * category page. Only categories a visitor can reach are indexed, and
     * when the source is limited to certain categories, only those (with
     * subcategories if that option is on).
     *
     * @return array{0:int,1:int} [entries, chunks]
     */
    private static function indexMtreeCategories($db, int $sourceId, string $now, ?array $selectedCatIds): array
    {
        $cols = array_keys($db->getTableColumns('#__mt_cats'));
        if (!in_array('cat_id', $cols, true) || !in_array('cat_name', $cols, true)) {
            return [0, 0];
        }

        $visible = self::mtreeVisibleCategoryIds($db);
        if ($visible === null) {
            return [0, 0];
        }
        $visible = array_fill_keys($visible, true);

        $select = ['cat_id', 'cat_name'];
        foreach (['cat_parent', 'cat_desc', 'title', 'metadesc', 'metakey'] as $opt) {
            if (in_array($opt, $cols, true)) {
                $select[] = $opt;
            }
        }
        $query = $db->createQuery()
            ->select($db->quoteName($select))
            ->from($db->quoteName('#__mt_cats'));
        $db->setQuery($query);
        $rows = $db->loadObjectList() ?: [];

        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->cat_id] = $row;
        }

        $wanted = $selectedCatIds !== null ? array_fill_keys($selectedCatIds, true) : null;
        $pages  = 0;
        $chunks = 0;

        foreach ($byId as $id => $row) {
            if ($id <= 0 || !isset($visible[$id]) || ($wanted !== null && !isset($wanted[$id]))) {
                continue;
            }

            $name = self::mtreeCleanText((string) $row->cat_name);
            if ($name === '') {
                continue;
            }

            // Full path, e.g. "Property › Residential › Flats".
            $path  = [$name];
            $cur   = (int) ($row->cat_parent ?? 0);
            $guard = 0;
            while ($cur > 0 && isset($byId[$cur]) && $guard++ < 20) {
                array_unshift($path, self::mtreeCleanText((string) $byId[$cur]->cat_name));
                $cur = (int) ($byId[$cur]->cat_parent ?? 0);
            }

            $parts = [$name . ' (directory category)'];
            if (count($path) > 1) {
                $parts[] = 'Category path: ' . implode(' › ', $path);
            }
            foreach (['title', 'cat_desc', 'metadesc', 'metakey'] as $field) {
                $val = self::mtreeCleanText((string) ($row->$field ?? ''));
                if ($val !== '' && $val !== $name && !in_array($val, $parts, true)) {
                    $parts[] = $val;
                }
            }

            $text    = implode("\n", $parts);
            $title   = mb_substr($name, 0, 500, 'UTF-8');
            $pageUrl = 'mtreecat://' . $id;

            $page               = new \stdClass();
            $page->source_id    = $sourceId;
            $page->url          = $pageUrl;
            $page->title        = $title;
            $page->content_hash = md5($text);
            $page->crawled      = $now;
            $db->insertObject('#__seaichat_kb_pages', $page, 'id');
            $pages++;

            foreach (self::chunkText($text) as $chunkIdx => $chunkText) {
                $chunk              = new \stdClass();
                $chunk->source_id   = $sourceId;
                $chunk->page_id     = (int) $page->id;
                $chunk->page_title  = $title;
                $chunk->page_url    = $pageUrl;
                $chunk->content     = $chunkText;
                $chunk->keywords    = self::extractKeywords($chunkText . ' ' . $name);
                $chunk->chunk_index = $chunkIdx;
                $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                $chunk->access      = 0;
                $db->insertObject('#__seaichat_kb_chunks', $chunk);
                $chunks++;
            }
        }

        return [$pages, $chunks];
    }

    /**
     * Process Mosets Tree directory listings as a KB source.
     *
     * Indexes published, approved listings that are inside their publish
     * window: name, main category, description, visible custom field values
     * (labelled with their captions) and meta description/keywords.
     *
     * Deliberately excluded: fields flagged hidden or unpublished in Mosets,
     * file/image/media fields, reviews, and — unless the source's "Include
     * contact details" option is on — address, phone, fax and email data.
     *
     * The schema is introspected rather than assumed so a Mosets version with
     * missing optional columns degrades instead of failing; only link_id and
     * link_name are required.
     */
    public static function processMtreeSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $sourceId, ParameterType::INTEGER);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'mtree') {
            throw new \RuntimeException('Source is not a Mosets Tree type.');
        }

        // Record setup failures on the source so they show in the list (and
        // after cron runs), not just as a one-off admin message. Previously
        // indexed content is left in place.
        $setupError = static function (string $message) use ($db, $sourceId): \RuntimeException {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $message;
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return new \RuntimeException($message);
        };

        $tables = $db->getTableList();
        $prefix = $db->getPrefix();
        $has    = static function (string $table) use ($tables, $prefix): bool {
            return in_array($prefix . $table, $tables, true);
        };

        if (!$has('mt_links')) {
            throw $setupError('Mosets Tree is not installed or the #__mt_links table was not found.');
        }

        $linkCols = array_keys($db->getTableColumns('#__mt_links'));
        foreach (['link_id', 'link_name'] as $required) {
            if (!in_array($required, $linkCols, true)) {
                throw $setupError('Unrecognised Mosets Tree database structure: #__mt_links has no ' . $required . ' column.');
            }
        }
        $hasLinkCol = static function (string $col) use ($linkCols): bool {
            return in_array($col, $linkCols, true);
        };

        $params         = self::getSourceParams($source);
        $includeContact = !empty($params['mtree_include_contact']);
        $includeSubcats = !array_key_exists('mtree_include_subcats', $params) || !empty($params['mtree_include_subcats']);

        // Mark as crawling and clear prior data for this source.
        $update               = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = 'crawling';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        $delChunks = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_chunks'))
            ->where($db->quoteName('source_id') . ' = :sid')
            ->bind(':sid', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delChunks)->execute();

        $delPages = $db->createQuery()
            ->delete($db->quoteName('#__seaichat_kb_pages'))
            ->where($db->quoteName('source_id') . ' = :sid2')
            ->bind(':sid2', $sourceId, ParameterType::INTEGER);
        $db->setQuery($delPages)->execute();

        $now         = Factory::getDate()->toSql();
        $nowTs       = time();
        $pageCount   = 0;
        $totalChunks = 0;

        // Category entries are indexed first; their counts are added here.
        $catPages  = 0;
        $catChunks = 0;

        $finish = static function (int $pages, int $chunks) use ($db, $sourceId, $now, &$catPages, &$catChunks): array {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pages + $catPages;
            $upd->chunk_count  = $chunks + $catChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return [
                'pages'      => $pages + $catPages,
                'chunks'     => $chunks + $catChunks,
                'listings'   => $pages,
                'categories' => $catPages,
            ];
        };

        try {
            // ---- Category filter → allowed listing ids -----------------------
            $catIds     = array_values(array_filter(array_map('intval', explode(',', (string) ($source->categories ?? '')))));
            $allowedIds = null;

            if (!empty($catIds) && $has('mt_cl')) {
                if ($includeSubcats && $has('mt_cats')) {
                    $catIds = self::mtreeExpandSubcategories($catIds, $db);
                }
            }

            if ($has('mt_cats')) {
                [$catPages, $catChunks] = self::indexMtreeCategories($db, $sourceId, $now, !empty($catIds) ? $catIds : null);
            }

            if (!empty($catIds) && $has('mt_cl')) {

                $clQ = $db->createQuery()
                    ->select('DISTINCT ' . $db->quoteName('link_id'))
                    ->from($db->quoteName('#__mt_cl'))
                    ->whereIn($db->quoteName('cat_id'), $catIds);
                $db->setQuery($clQ);
                $allowedIds = array_map('intval', $db->loadColumn() ?: []);

                if (empty($allowedIds)) {
                    return $finish(0, 0);
                }
            }

            // ---- Only listings in a publicly visible category ----------------
            // A listing filed only under unpublished (or unapproved) categories
            // isn't public on the site, so it must not be public in the chatbot.
            $visibleCats = ($has('mt_cl') && $has('mt_cats')) ? self::mtreeVisibleCategoryIds($db) : null;
            if ($visibleCats !== null) {
                $vQ = $db->createQuery()
                    ->select('DISTINCT ' . $db->quoteName('link_id'))
                    ->from($db->quoteName('#__mt_cl'))
                    ->whereIn($db->quoteName('cat_id'), $visibleCats);
                $db->setQuery($vQ);
                $visibleIds = array_map('intval', $db->loadColumn() ?: []);

                $allowedIds = $allowedIds === null
                    ? $visibleIds
                    : array_values(array_intersect($allowedIds, $visibleIds));

                if (empty($allowedIds)) {
                    return $finish(0, 0);
                }
            }

            // ---- Field definitions -------------------------------------------
            // cf_id => [type, caption, core column or null]
            $fieldDefs   = [];
            $coreColumns = []; // column => label, for core fields to index
            $blockedCore = []; // core columns switched off in Mosets

            if ($has('mt_customfields')) {
                $cfCols = array_keys($db->getTableColumns('#__mt_customfields'));
                if (in_array('cf_id', $cfCols, true) && in_array('field_type', $cfCols, true)) {
                    $cfSelect = ['cf_id', 'field_type'];
                    foreach (['caption', 'published', 'hidden', 'ordering'] as $opt) {
                        if (in_array($opt, $cfCols, true)) {
                            $cfSelect[] = $opt;
                        }
                    }
                    $cfQ = $db->createQuery()
                        ->select($db->quoteName($cfSelect))
                        ->from($db->quoteName('#__mt_customfields'));
                    if (in_array('ordering', $cfCols, true)) {
                        $cfQ->order($db->quoteName('ordering') . ' ASC');
                    }
                    $db->setQuery($cfQ);

                    foreach ($db->loadObjectList() ?: [] as $cf) {
                        $type     = strtolower((string) $cf->field_type);
                        $caption  = self::mtreeCleanText((string) ($cf->caption ?? ''));
                        $disabled = (isset($cf->published) && (int) $cf->published !== 1)
                            || (!empty($cf->hidden));
                        $coreCol  = self::MTREE_CORE_COLUMNS[$type] ?? null;

                        if ($coreCol !== null) {
                            if ($disabled) {
                                $blockedCore[$coreCol] = true;
                            } else {
                                $coreColumns[$coreCol] = $caption !== '' ? $caption : self::MTREE_CORE_LABELS[$coreCol];
                            }
                            continue;
                        }

                        // Core types without a column mapping (name, desc,
                        // rating, hits, dates...) and anything disabled are
                        // not indexed as custom values.
                        if ($disabled || strpos($type, 'core') === 0) {
                            continue;
                        }

                        // Files, images and media carry no useful text.
                        if (preg_match('/file|image|photo|video|audio|media|captcha|map|rating|vote/i', $type)) {
                            continue;
                        }

                        if (!$includeContact && self::mtreeIsContactField($type, $caption)) {
                            continue;
                        }

                        $fieldDefs[(int) $cf->cf_id] = ['type' => $type, 'caption' => $caption];
                    }
                }
            }

            // Core columns with no customfields row at all: fall back to the
            // default label, unless Mosets has that field switched off.
            foreach (self::MTREE_CORE_LABELS as $col => $label) {
                if (!isset($coreColumns[$col]) && !isset($blockedCore[$col])) {
                    $coreColumns[$col] = $label;
                }
            }
            foreach (array_keys($coreColumns) as $col) {
                if (!$hasLinkCol($col) || (!$includeContact && in_array($col, self::MTREE_CONTACT_COLUMNS, true))) {
                    unset($coreColumns[$col]);
                }
            }

            // ---- Listings ----------------------------------------------------
            $select = ['link_id', 'link_name'];
            foreach (['link_desc', 'metadesc', 'metakey', 'publish_up', 'publish_down'] as $opt) {
                if ($hasLinkCol($opt)) {
                    $select[] = $opt;
                }
            }
            foreach (array_keys($coreColumns) as $col) {
                $select[] = $col;
            }

            $linkQ = $db->createQuery()
                ->select($db->quoteName(array_values(array_unique($select))))
                ->from($db->quoteName('#__mt_links'));
            if ($hasLinkCol('link_published')) {
                $linkQ->where($db->quoteName('link_published') . ' = 1');
            }
            if ($hasLinkCol('link_approved')) {
                // Exactly 1: Mosets stores pending owner edits as extra rows
                // with other values, and those must never be indexed.
                $linkQ->where($db->quoteName('link_approved') . ' = 1');
            }
            if ($allowedIds !== null) {
                $linkQ->whereIn($db->quoteName('link_id'), $allowedIds);
            }
            $linkQ->order($db->quoteName('link_id') . ' ASC');
            $db->setQuery($linkQ);
            $links = $db->loadObjectList() ?: [];

            // Publish window checked in PHP: Mosets has used both NULL and
            // 0000-00-00 for "no date" across versions, and comparing zero
            // dates in SQL fails under strict modes.
            $links = array_values(array_filter($links, static function ($link) use ($nowTs): bool {
                $up   = (string) ($link->publish_up ?? '');
                $down = (string) ($link->publish_down ?? '');
                $upTs   = ($up !== '' && strpos($up, '0000-00-00') !== 0) ? strtotime($up) : false;
                $downTs = ($down !== '' && strpos($down, '0000-00-00') !== 0) ? strtotime($down) : false;

                if ($upTs !== false && $upTs > 0 && $upTs > $nowTs) {
                    return false;
                }
                if ($downTs !== false && $downTs > 0 && $downTs < $nowTs) {
                    return false;
                }

                return true;
            }));

            if (empty($links)) {
                return $finish(0, 0);
            }

            $linkIds = array_map(static fn ($l): int => (int) $l->link_id, $links);

            // ---- Main category name per listing ------------------------------
            $mainCat = [];
            if ($has('mt_cl') && $has('mt_cats')) {
                $clCols = array_keys($db->getTableColumns('#__mt_cl'));
                foreach (array_chunk($linkIds, 500) as $batch) {
                    $mcQ = $db->createQuery()
                        ->select([$db->quoteName('cl.link_id'), $db->quoteName('cl.cat_id'), $db->quoteName('c.cat_name')])
                        ->from($db->quoteName('#__mt_cl', 'cl'))
                        ->join('INNER', $db->quoteName('#__mt_cats', 'c'), $db->quoteName('c.cat_id') . ' = ' . $db->quoteName('cl.cat_id'))
                        ->whereIn($db->quoteName('cl.link_id'), $batch);
                    if (in_array('main', $clCols, true)) {
                        $mcQ->order($db->quoteName('cl.main') . ' DESC');
                    }
                    $db->setQuery($mcQ);
                    foreach ($db->loadObjectList() ?: [] as $row) {
                        $lid = (int) $row->link_id;
                        $cid = (int) $row->cat_id;
                        // Never name the hidden root or a non-public category.
                        if ($cid <= 0 || ($visibleCats !== null && !in_array($cid, $visibleCats, true))) {
                            continue;
                        }
                        if (!isset($mainCat[$lid])) {
                            $mainCat[$lid] = self::mtreeCleanText((string) $row->cat_name);
                        }
                    }
                }
            }

            // ---- Custom field values -----------------------------------------
            $values = []; // link_id => [cf_id => text]
            if (!empty($fieldDefs) && $has('mt_cfvalues')) {
                $cfvCols = array_keys($db->getTableColumns('#__mt_cfvalues'));
                if (in_array('cf_id', $cfvCols, true) && in_array('link_id', $cfvCols, true) && in_array('value', $cfvCols, true)) {
                    $cfIds = array_keys($fieldDefs);
                    foreach (array_chunk($linkIds, 500) as $batch) {
                        $vQ = $db->createQuery()
                            ->select($db->quoteName(['cf_id', 'link_id', 'value']))
                            ->from($db->quoteName('#__mt_cfvalues'))
                            ->whereIn($db->quoteName('link_id'), $batch)
                            ->whereIn($db->quoteName('cf_id'), $cfIds);
                        $db->setQuery($vQ);

                        foreach ($db->loadObjectList() ?: [] as $v) {
                            $cfId = (int) $v->cf_id;
                            $raw  = (string) ($v->value ?? '');
                            // Multi-value fields are stored pipe-separated.
                            if (preg_match('/select|check|radio|tag|multi|list/i', $fieldDefs[$cfId]['type'])) {
                                $raw = str_replace('|', ', ', $raw);
                            }
                            $text = self::mtreeCleanText($raw);
                            if ($text !== '') {
                                $values[(int) $v->link_id][$cfId] = $text;
                            }
                        }
                    }
                }
            }

            // ---- Build pages + chunks ----------------------------------------
            foreach ($links as $link) {
                $linkId   = (int) $link->link_id;
                $linkName = self::mtreeCleanText((string) $link->link_name);
                if ($linkName === '') {
                    continue;
                }

                $parts = [$linkName];
                if (!empty($mainCat[$linkId])) {
                    $parts[] = 'Category: ' . $mainCat[$linkId];
                }

                $desc = self::mtreeCleanText((string) ($link->link_desc ?? ''));
                if ($desc !== '') {
                    $parts[] = $desc;
                }

                foreach ($coreColumns as $col => $label) {
                    $val = self::mtreeCleanText((string) ($link->$col ?? ''));
                    // Mosets stores an empty price as 0.00.
                    if ($val === '' || ($col === 'price' && is_numeric($val) && (float) $val == 0.0)) {
                        continue;
                    }
                    // The driver can hand back 12.50 as "12.5"; show money properly.
                    if ($col === 'price' && is_numeric($val)) {
                        $val = number_format((float) $val, 2, '.', '');
                    }
                    $parts[] = $label . ': ' . $val;
                }

                foreach ($values[$linkId] ?? [] as $cfId => $val) {
                    $caption = $fieldDefs[$cfId]['caption'];
                    $parts[] = $caption !== '' ? $caption . ': ' . $val : $val;
                }

                foreach (['metadesc', 'metakey'] as $mk) {
                    $meta = self::mtreeCleanText((string) ($link->$mk ?? ''));
                    if ($meta !== '' && $meta !== $desc) {
                        $parts[] = $meta;
                    }
                }

                $text  = implode("\n", array_values(array_unique($parts)));
                $title = mb_substr($linkName, 0, 500, 'UTF-8');

                $pageUrl = 'mtree://' . $linkId;

                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = $title;
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                foreach (self::chunkText($text) as $chunkIdx => $chunkText) {
                    $chunk              = new \stdClass();
                    $chunk->source_id   = $sourceId;
                    $chunk->page_id     = $pageId;
                    $chunk->page_title  = $title;
                    $chunk->page_url    = $pageUrl;
                    $chunk->content     = $chunkText;
                    $chunk->keywords    = self::extractKeywords($chunkText . ' ' . $linkName);
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    // Mosets listings have no per-listing access level; the
                    // source's own Public / Members setting governs visibility.
                    $chunk->access      = 0;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            return $finish($pageCount, $totalChunks);

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

    /**
     * Search the knowledge base for relevant chunks.
     */

    /**
     * Process Joomla articles as a KB source.
     */
    public static function processArticleSource(int $sourceId): array
    {
        return self::runBatchedFull($sourceId, 'articles');
    }

    /**
     * Published articles of a source (all, or its selected categories).
     * Shared by the batch reader and the progress total so they always agree.
     */
    private static function articleBaseQuery($db, object $source)
    {
        $query = $db->getQuery(true)
            ->from($db->quoteName('#__content', 'a'))
            ->where($db->quoteName('a.state') . ' = 1');

        // Filter by categories if specified
        $selectedCats = trim((string) ($source->categories ?? ''));
        if (!empty($selectedCats) && $selectedCats !== '0') {
            $catIds = array_filter(array_map('intval', explode(',', $selectedCats)));
            if (!empty($catIds)) {
                $query->where($db->quoteName('a.catid') . ' IN (' . implode(',', $catIds) . ')');
            }
        }

        return $query;
    }

    /**
     * Index one batch of Joomla articles: the next $maxItems published
     * articles with an id above $cursor.
     *
     * @param   object  $source    The knowledge base source row (for its settings).
     * @param   int     $sourceId  The id the rows are written under — the negative
     *                             source id while a batched run is in progress.
     *
     * @return  array  ['scanned' => int, 'cursor' => int, 'pages' => int, 'chunks' => int]
     */
    private static function articleIndexBatch($db, object $source, int $sourceId, int $cursor, int $maxItems): array
    {
        $artQuery = self::articleBaseQuery($db, $source)
            ->select('a.id, a.title, a.introtext, a.fulltext, a.alias, a.catid, a.access, a.created, a.publish_up, a.language, c.title AS category_title')
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where($db->quoteName('a.id') . ' > ' . $cursor)
            ->order($db->quoteName('a.id') . ' ASC');
        $db->setQuery($artQuery, 0, $maxItems);
        $articles = $db->loadObjectList() ?: [];

        $now         = Factory::getDate()->toSql();
        $totalChunks = 0;
        $pageCount   = 0;
        $withLanguage = self::chunksHaveLanguage($db);

        foreach ($articles as $article) {
            $cursor = (int) $article->id;

            // Combine introtext and fulltext, strip HTML
            $rawHtml = ($article->introtext ?? '') . "\n" . ($article->fulltext ?? '');
            // Content-plugin placeholders are not content.
            $rawHtml = preg_replace('/\{(?:loadposition|loadmodule|loadmoduleid)\s[^}]*\}/i', ' ', $rawHtml) ?? $rawHtml;
            $text = self::scrubUtf8(self::htmlToText($rawHtml));

            if (strlen($text) < 30) {
                continue;
            }

            // Prefix with the category path, unless the article sits in Joomla's
            // built-in "Uncategorised" category (id 2 in virtually every install —
            // every article has *some* catid, so this is the only reliable way to
            // tell "genuinely uncategorised" apart from a real category named
            // similarly).
            $articleTitle = (string) $article->title;
            if (!empty($article->category_title) && (int) $article->catid !== 2) {
                $articleTitle = $article->category_title . ' > ' . $article->title;
            }

            // Create page entry
            $page = new \stdClass();
            $page->source_id = $sourceId;
            $page->url = 'article://' . (int) $article->id;
            $page->title = mb_substr($articleTitle, 0, 500, 'UTF-8');
            $page->content_hash = md5($text);
            $page->crawled = $now;
            $db->insertObject('#__seaichat_kb_pages', $page, 'id');
            $pageId = (int) $page->id;
            $pageCount++;

            // Publication date for recency-aware retrieval. publish_up is the
            // true publication date in Joomla; fall back to created. Joomla
            // stores "not set" as NULL or the zero date depending on version.
            $pubDate = null;
            foreach ([$article->publish_up ?? null, $article->created ?? null] as $cand) {
                if (!empty($cand) && strpos((string) $cand, '0000-00-00') !== 0) {
                    $pubDate = (string) $cand;
                    break;
                }
            }

            // Chunk the text
            $chunks = self::chunkText($text);
            foreach ($chunks as $chunkIdx => $chunkText) {
                $keywords = self::extractKeywords($chunkText . ' ' . $articleTitle);
                $chunk = new \stdClass();
                $chunk->source_id = $sourceId;
                $chunk->page_id = $pageId;
                $chunk->page_title = mb_substr($articleTitle, 0, 500, 'UTF-8');
                $chunk->page_url = 'article://' . (int) $article->id;
                $chunk->content = $chunkText;
                $chunk->keywords = $keywords;
                $chunk->chunk_index = $chunkIdx;
                $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                // Respect the article's own Joomla access level, so a restricted
                // article isn't served to guests just because the KB source as a
                // whole is public.
                $chunk->access      = self::chunkAccessForViewLevel($article->access ?? 0);
                $chunk->content_date = $pubDate;
                // v3.9.0: the article's own language, so a visitor is answered
                // from the articles written in their language.
                if ($withLanguage) {
                    $chunk->language = self::chunkLanguage($article->language ?? '*');
                }
                $db->insertObject('#__seaichat_kb_chunks', $chunk);
                $totalChunks++;
            }
        }

        return [
            'scanned' => count($articles),
            'cursor'  => $cursor,
            'pages'   => $pageCount,
            'chunks'  => $totalChunks,
        ];
    }

    /**
     * Find the knowledge base chunks relevant to a visitor message.
     *
     * @param   string  $query         The message to search for.
     * @param   int     $limit         Maximum number of chunks to return.
     * @param   bool    $isGuest       Restrict to public sources/chunks.
     * @param   string  $contextQuery  Previous visitor message, used at reduced
     *                                 weight so short follow-ups keep their subject.
     *
     * @param   string  $language      v3.9.0: language tag of the visitor's page.
     *                                 When given, content in that language (or
     *                                 marked "All") is preferred, and other
     *                                 languages are only a fallback. Empty =
     *                                 search everything, as before.
     *
     * @return  object[]  Chunk rows, most relevant first. Empty when nothing in
     *                    the knowledge base is relevant enough.
     */
    public static function searchKnowledge(string $query, int $limit = 5, bool $isGuest = false, string $contextQuery = '', string $language = ''): array
    {
        if ($language === '' || !preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language)) {
            return self::searchKnowledgeFiltered($query, $limit, $isGuest, $contextQuery, '');
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        // A source set to one language applies to everything in it; otherwise
        // each chunk carries its own (Joomla articles, SP Page Builder pages)
        // or '*' when the source type has no per-item language.
        $effective = '(CASE WHEN s.' . $db->quoteName('language') . " <> '*' THEN s." . $db->quoteName('language')
            . ' ELSE c.' . $db->quoteName('language') . ' END)';
        $own = $db->quote($language) . ", '*'";

        try {
            $results = self::searchKnowledgeFiltered($query, $limit, $isGuest, $contextQuery, ' AND ' . $effective . ' IN (' . $own . ')');

            // Enough in the visitor's language: other languages would only
            // repeat the same pages untranslated.
            if (count($results) >= min($limit, self::LANGUAGE_FALLBACK_BELOW)) {
                return $results;
            }

            // Little or nothing in this language — the page may simply not be
            // translated. Top up from the other languages; the AI answers in
            // the visitor's language either way.
            $seen = [];
            foreach ($results as $row) {
                $seen[(int) ($row->id ?? 0)] = true;
            }

            $others = self::searchKnowledgeFiltered($query, $limit, $isGuest, $contextQuery, ' AND ' . $effective . ' NOT IN (' . $own . ')');
            foreach ($others as $row) {
                if (count($results) >= $limit) {
                    break;
                }
                if (!isset($seen[(int) ($row->id ?? 0)])) {
                    $results[] = $row;
                }
            }

            return $results;
        } catch (\Throwable $e) {
            // e.g. the language columns are missing because the upgrade's
            // table changes did not run. Never lose the knowledge base over it.
            \SolarEclipse\Component\SeAiChat\Administrator\Helper\LogHelper::add(
                'SE AI Chat language-aware KB search failed, searching all languages: ' . $e->getMessage(),
                \Joomla\CMS\Log\Log::WARNING,
                'com_seaichat'
            );

            return self::searchKnowledgeFiltered($query, $limit, $isGuest, $contextQuery, '');
        }
    }

    /**
     * With fewer hits than this in the visitor's language, other languages
     * are searched as well.
     */
    private const LANGUAGE_FALLBACK_BELOW = 3;

    /** @var bool|null  Whether #__seaichat_kb_chunks has the language column. */
    private static ?bool $chunkLanguageColumn = null;

    /**
     * Chunks only get a language when the column exists, so indexing keeps
     * working on a site whose tables were not upgraded.
     */
    private static function chunksHaveLanguage($db): bool
    {
        if (self::$chunkLanguageColumn === null) {
            try {
                self::$chunkLanguageColumn = array_key_exists('language', $db->getTableColumns('#__seaichat_kb_chunks'));
            } catch (\Throwable $e) {
                self::$chunkLanguageColumn = false;
            }
        }

        return self::$chunkLanguageColumn;
    }

    /** A content item's language as stored on a chunk: a tag, or '*' for all. */
    private static function chunkLanguage($language): string
    {
        $language = trim((string) $language);

        return preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language) ? $language : '*';
    }

    /**
     * The search itself.
     *
     * @param   string  $extraFilter  Extra SQL for the sources join (language).
     */
    private static function searchKnowledgeFiltered(string $query, int $limit, bool $isGuest, string $contextQuery, string $extraFilter): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Guest users only see sources marked as public (access = 0)
        // Two-level access filter:
        // - Source level: entire KB source must be marked public
        // - Chunk level: individual DOCman document must not be tagged members-only
        $accessFilter = ($isGuest ? ' AND s.access = 0 AND c.access = 0' : '') . $extraFilter;

        // Strip stop words and short words from the user query to improve matching
        $stopWords = ['the', 'a', 'an', 'is', 'are', 'was', 'were', 'be', 'been', 'being',
            'have', 'has', 'had', 'do', 'does', 'did', 'will', 'would', 'could', 'should',
            'may', 'might', 'can', 'shall', 'to', 'of', 'in', 'for', 'on', 'with', 'at',
            'by', 'from', 'as', 'into', 'through', 'during', 'before', 'after', 'above',
            'below', 'between', 'and', 'but', 'or', 'nor', 'not', 'so', 'yet', 'both',
            'either', 'neither', 'each', 'every', 'all', 'any', 'few', 'more', 'most',
            'other', 'some', 'such', 'no', 'only', 'own', 'same', 'than', 'too', 'very',
            'just', 'because', 'if', 'when', 'where', 'how', 'what', 'which', 'who',
            'this', 'that', 'these', 'those', 'it', 'its', 'they', 'them', 'their',
            'we', 'us', 'our', 'you', 'your', 'he', 'she', 'him', 'her', 'his',
            'i', 'me', 'my', 'about', 'up', 'out', 'then', 'also', 'over', 'new',
            'tell', 'know', 'get', 'got', 'like', 'want', 'need', 'find', 'show',
            'give', 'make', 'made', 'let', 'see', 'say', 'said', 'ask', 'asked',
            'think', 'use', 'used', 'much', 'many', 'well', 'way', 'look', 'thing',
            'went', 'come', 'came', 'take', 'took', 'put', 'back', 'still', 'here',
            'there', 'why', 'did', 'play', 'played', 'game', 'match', 'against',
            'happen', 'happened', 'result', 'results', 'info', 'information', 'details'];

        // Use mb_strtolower for proper multibyte (CJK, accented) handling
        $rawWords = preg_split('/\s+/u', mb_strtolower(trim($query), 'UTF-8'));

        // Detect whether the query contains CJK (Chinese/Japanese/Korean) characters.
        // MySQL/MariaDB boolean fulltext mode does NOT support CJK without an ngram parser —
        // stripping non-ASCII chars produces an empty boolean query which causes SQL 1064.
        // For CJK queries we skip straight to the LIKE fallback which works correctly.
        $hasCjk = (bool) preg_match('/[\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $query);

        $cjkRange = '\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}';

        if ($hasCjk) {
            // CJK languages have no spaces between words, so splitting on whitespace
            // leaves the whole phrase as one un-matchable token. Instead, segment each
            // run of CJK characters into overlapping n-grams (1, 2 and 3 chars) so that
            // meaningful sub-strings like names (史路比) can match KB content directly.
            // Common interrogative/grammatical CJK characters are dropped as stop words.
            $cjkStop = ['的', '了', '是', '在', '有', '和', '與', '及', '或', '嗎', '呢',
                '吧', '啊', '呀', '我', '你', '他', '她', '它', '們', '這', '那', '哪',
                '裏', '裡', '中', '個', '請', '問', '俾', '比', '多', '少', '幾', '歲',
                '住', '居', '會', '要', '到', '為', '什', '麼', '怎', '樣', '誰', '甚'];
            // (Note: single chars that are also part of names — e.g. 比 in 史路比 — are
            //  handled because we still emit 2- and 3-grams that contain them.)

            $keywords = [];
            // Pull out CJK runs and ASCII words separately
            preg_match_all('/[' . $cjkRange . ']+/u', $query, $cjkRuns);
            foreach ($cjkRuns[0] as $run) {
                $len = mb_strlen($run, 'UTF-8');
                // Trigrams (most specific — best for names/phrases)
                for ($n = 3; $n >= 2; $n--) {
                    for ($p = 0; $p + $n <= $len; $p++) {
                        $gram = mb_substr($run, $p, $n, 'UTF-8');
                        $keywords[] = $gram;
                    }
                }
                // Single characters that are not stop words (helps very short names)
                for ($p = 0; $p < $len; $p++) {
                    $ch = mb_substr($run, $p, 1, 'UTF-8');
                    if (!in_array($ch, $cjkStop, true)) {
                        $keywords[] = $ch;
                    }
                }
            }
            // Also keep any ASCII words from a mixed-language query
            preg_match_all('/[a-z0-9]{3,}/u', mb_strtolower($query, 'UTF-8'), $asciiWords);
            foreach ($asciiWords[0] as $aw) {
                if (!in_array($aw, $stopWords, true)) {
                    $keywords[] = $aw;
                }
            }
            // De-duplicate while preserving order (longer n-grams first = higher priority)
            $keywords = array_values(array_unique($keywords));
        } else {
            $keywords = array_values(array_filter($rawWords, function ($w) use ($stopWords) {
                // Use mb_strlen so CJK chars (3 bytes each) are counted as 1 character
                return mb_strlen($w, 'UTF-8') > 2 && !in_array($w, $stopWords);
            }));

            // If all words were stripped, fall back to raw words > 2 chars
            if (empty($keywords)) {
                $keywords = array_values(array_filter($rawWords, function ($w) {
                    return mb_strlen($w, 'UTF-8') > 2;
                }));
            }
        }

        // For very short queries (single CJK word, 1-2 chars) keep the original query
        if (empty($keywords) && mb_strlen(trim($query), 'UTF-8') > 0) {
            $keywords = [trim($query)];
        }

        if (empty($keywords)) {
            return [];
        }

        // ------------------------------------------------------------------
        // Intent detection: recency + source scoping + title-first matching.
        // ------------------------------------------------------------------

        $queryLower = mb_strtolower($query, 'UTF-8');

        // 1) Does the query ask for the latest/newest content? (EN + AR)
        $recencyTerms = [
            // English
            'latest', 'newest', 'most recent', 'recent', 'recently', 'this month', 'this week', 'this year',
            // Arabic: أحدث (newest), آخر (latest/last), الأخيرة/الأخير (the latest),
            // جديد/الجديدة (new), مؤخرا (recently), حديثة/حديث (recent)
            'أحدث', 'احدث', 'آخر', 'اخر', 'الأخيرة', 'الاخيرة', 'الأخير', 'الاخير',
            'الجديدة', 'الجديد', 'مؤخرا', 'مؤخراً', 'حديثة', 'حديث',
        ];
        $wantsRecent = false;
        foreach ($recencyTerms as $term) {
            if (mb_strpos($queryLower, mb_strtolower($term, 'UTF-8')) !== false) {
                $wantsRecent = true;
                break;
            }
        }

        // 2) Does the query name a knowledge source? If the significant words of a
        //    published source's name all appear in the query (any language — this
        //    matches whatever the admin actually called the source, e.g. Arabic
        //    names), scope retrieval to those sources. This is what stops a
        //    "success stories" query being answered from the News source, and
        //    stops small sources (Tenders) being drowned out by large ones.
        $sourceNameWords = [];
        $matchedSourceIds = [];
        try {
            $srcQ = $db->getQuery(true)
                ->select($db->quoteName(['id', 'name']))
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('published') . ' = 1');
            $db->setQuery($srcQ);
            foreach ($db->loadObjectList() ?: [] as $src) {
                $nameWords = array_values(array_filter(
                    preg_split('/\s+/u', mb_strtolower(trim((string) $src->name), 'UTF-8')),
                    function ($w) { return mb_strlen($w, 'UTF-8') > 2; }
                ));
                if (empty($nameWords)) {
                    continue;
                }
                $allPresent = true;
                foreach ($nameWords as $nw) {
                    if (mb_strpos($queryLower, $nw) === false) {
                        $allPresent = false;
                        break;
                    }
                }
                if ($allPresent) {
                    $matchedSourceIds[] = (int) $src->id;
                    $sourceNameWords = array_merge($sourceNameWords, $nameWords);
                }
            }
        } catch (\Exception $e) {
            $matchedSourceIds = [];
        }

        // Scope every subsequent pass to the matched sources by extending the
        // shared join filter — all passes below use $accessFilter verbatim.
        if (!empty($matchedSourceIds)) {
            $accessFilter .= ' AND s.id IN (' . implode(',', array_unique($matchedSourceIds)) . ')';
        }

        // Remove recency terms and matched source-name words from the keyword
        // list: they've done their job as signals and would only pollute
        // content matching ("latest" appears in no article body usefully).
        $signalWords = array_map(function ($t) { return mb_strtolower($t, 'UTF-8'); },
            array_merge($recencyTerms, $sourceNameWords));
        $contentKeywords = array_values(array_filter($keywords, function ($w) use ($signalWords) {
            return !in_array(mb_strtolower($w, 'UTF-8'), $signalWords, true);
        }));

        // 3) Recency-first pass: when the query asks for the latest content,
        //    rank by publication date instead of text relevance. Only first
        //    chunks (chunk_index = 0) are returned so each result represents
        //    one distinct piece of content (its lead), giving the AI the top
        //    of the N most recent items rather than N chunks of one item.
        if ($wantsRecent) {
            $dateBase = $db->getQuery(true)
                ->select('c.*')
                ->from($db->quoteName('#__seaichat_kb_chunks', 'c'))
                ->join('INNER', $db->quoteName('#__seaichat_kb_sources', 's') . ' ON s.id = c.source_id AND s.published = 1' . $accessFilter)
                ->where($db->quoteName('c.content_date') . ' IS NOT NULL')
                ->where($db->quoteName('c.chunk_index') . ' = 0')
                ->order($db->quoteName('c.content_date') . ' DESC');

            // If content keywords remain (e.g. "latest water projects"), require
            // at least one of them to match, so recency doesn't override topic.
            $recencyResults = [];
            if (!empty($contentKeywords)) {
                $kwConds = [];
                $kwBinds = [];
                $ki = 0;
                foreach (array_slice($contentKeywords, 0, 8) as $word) {
                    $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $word);
                    if ($clean === '') continue;
                    $p = ':rkw' . $ki++;
                    $kwConds[] = '(' . $db->quoteName('c.content') . ' LIKE ' . $p
                        . ' OR ' . $db->quoteName('c.keywords') . ' LIKE ' . $p
                        . ' OR ' . $db->quoteName('c.page_title') . ' LIKE ' . $p . ')';
                    $kwBinds[$p] = '%' . $clean . '%';
                }
                if (!empty($kwConds)) {
                    $kwQuery = clone $dateBase;
                    $kwQuery->where('(' . implode(' OR ', $kwConds) . ')');
                    foreach (array_keys($kwBinds) as $param) {
                        $kwQuery->bind($param, $kwBinds[$param]);
                    }
                    try {
                        $db->setQuery($kwQuery, 0, $limit);
                        $recencyResults = $db->loadObjectList() ?: [];
                    } catch (\Exception $e) {
                        $recencyResults = [];
                    }
                }
            }

            // Pure date order straight away only when the query named no topic at
            // all. When it did ("latest price of X") and no dated item matched,
            // the ranked search further down gets the first try; the newest
            // items are used only if that finds nothing either.
            if (empty($recencyResults) && empty($contentKeywords)) {
                try {
                    $db->setQuery($dateBase, 0, $limit);
                    $recencyResults = $db->loadObjectList() ?: [];
                } catch (\Exception $e) {
                    $recencyResults = [];
                }
            }

            if (!empty($recencyResults)) {
                return $recencyResults;
            }
            // Fall through to the standard passes if nothing dated exists yet
            // (e.g. sources indexed before the content_date column existed).
        }

        // Use content keywords (signal words stripped) for the standard passes
        // when available; otherwise keep the original keyword list.
        if (!empty($contentKeywords)) {
            $keywords = $contentKeywords;
        }

        // =========================================================================
        // Specification-aware search
        // Purpose: preserve and prioritise structured product requirements such as
        // "4 port", "2 SFP", "90W", "PoE+" and "PoE++" before the broad full-text
        // fallbacks below. This prevents large comparison/kit tables from
        // outranking a specific product merely through repeated keywords.
        //
        // Full-text engines commonly ignore short numeric terms such as "4",
        // which means a query such as "4 port PoE+ switch" can degrade into a
        // broad search for only "port", "PoE" and "switch". Large comparison
        // tables then tend to outrank the individual product that actually
        // satisfies the requested port count.
        //
        // Detect common number + unit/feature pairs in the original query and
        // require each pair to occur, in order, in the indexed chunk. Examples:
        //   4 port, 2 SFP, 90W, 48V, 1000Mbps, 10Gbps, 80km
        //
        // Runs after recency/source-scoping/title-match above (so a spec query
        // that also names a source, e.g. "4 port switches in Products", stays
        // correctly scoped), but before the generic full-text/LIKE fallbacks.
        // =========================================================================
        $specPatterns = [];
        $requestedPortNumbers = [];
        if (preg_match_all(
            '/\b(\d+(?:\.\d+)?)\s*(?:[-x×*]\s*)?(ports?|sfp(?:\+)?|watts?|w|vdc|vac|volts?|v|mbps|gbps|km)\b/iu',
            $query,
            $specMatches,
            PREG_SET_ORDER
        )) {
            foreach ($specMatches as $match) {
                $number = preg_quote(mb_strtolower($match[1], 'UTF-8'), '/');
                $unit   = preg_quote(mb_strtolower($match[2], 'UTF-8'), '/');

                // Match the requested number as a complete number. A plain LIKE
                // pattern "%4%port%" would also match "24 ports".
                // Allow up to 120 characters between the number and unit so
                // text such as "4* 10/100/1000Base-T copper ports" still matches.
                // Bidirectional: matches natural phrasing ("4 port") and the
                // labelled field format our own ZOO indexer produces
                // ("Ethernet Ports: 4") — the number can come before or after
                // the unit word depending on how the source content is written.
                $forward  = '(^|[^0-9])' . $number . '([^0-9].{0,120})?' . $unit;
                $backward = $unit . '[[:space:]]*:?[[:space:]]*' . $number . '([^0-9]|$)';
                $specPatterns[] = '(' . $forward . '|' . $backward . ')';

                if (preg_match('/^ports?$/iu', $match[2])) {
                    $requestedPortNumbers[] = $number;
                }
            }
            $specPatterns = array_values(array_unique($specPatterns));
            $requestedPortNumbers = array_values(array_unique($requestedPortNumbers));
        }

        // PoE generation is a specification, not punctuation. The general
        // keyword cleaner intentionally removes symbols, which otherwise makes
        // "PoE+", "PoE++" and plain "PoE" indistinguishable. Preserve explicit
        // PoE+ / PoE++ requests as mandatory content requirements here.
        $requestedPoePattern = null;
        if (preg_match('/poe\s*\+\+/iu', $query)) {
            $requestedPoePattern = 'poe[[:space:]]*\+\+';
            $specPatterns[] = $requestedPoePattern;
        } elseif (preg_match('/poe\s*\+/iu', $query)) {
            // A PoE+ request may also be satisfied by a PoE++ port.
            $requestedPoePattern = 'poe[[:space:]]*\+\+?';
            $specPatterns[] = $requestedPoePattern;
        }

        // When port count and PoE generation are both requested, require them
        // to describe the same nearby feature. Without this relationship,
        // "24 PoE+ ports plus 4 SFP ports" incorrectly satisfies "4 port PoE+".
        //
        // Note: the original prose-oriented relationship pattern (requiring
        // the literal word "ports" to reappear a second time near the PoE
        // mention) does not match our own ZOO indexer's field-per-line output
        // ("Ethernet Ports: 4" ... "PoE Type: PoE+" as separate structured
        // fields) — verified by testing against real indexed content. Use a
        // bounded-proximity relationship instead, while still excluding the
        // "N SFP ports" decoy by requiring the number not be immediately
        // qualified by a different port type such as SFP.
        foreach ($requestedPortNumbers as $number) {
            if ($requestedPoePattern !== null) {
                $portSpecMatched =
                    '((^|[^0-9])' . $number . '(?!\s*sfp)([^0-9].{0,120})?ports?'
                    . '|ports?[[:space:]]*:?[[:space:]]*' . $number . '([^0-9]|$))';
                $specPatterns[] =
                    '(' . $portSpecMatched . '.{0,250}' . $requestedPoePattern
                    . '|' . $requestedPoePattern . '.{0,250}' . $portSpecMatched . ')';
            }
        }
        $specPatterns = array_values(array_unique($specPatterns));

        if (!empty($specPatterns)) {
            $specConditions = [];
            $rankParts      = [];
            $specBinds      = [];
            $excludeSfp     = (bool) preg_match(
                '/(?:do\s+not\s+need|don[\'’]t\s+need|without|no)\s+(?:any\s+)?(?:sfp|fiber|fibre)(?:\s+ports?)?/iu',
                $query
            );

            foreach ($specPatterns as $i => $pattern) {
                $param = ':spec' . $i;
                $specConditions[] = $db->quoteName('c.content') . ' REGEXP ' . $param;
                $specBinds[$param] = $pattern;
            }

            // Score each distinct non-numeric search term once. This measures
            // how many requested concepts are present, rather than rewarding a
            // long table merely because it repeats "port" or "PoE" many times.
            $rankWords = [];
            foreach ($keywords as $word) {
                $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $word);
                if ($clean === '' || preg_match('/^\d+(?:\.\d+)?$/', $clean)) {
                    continue;
                }
                if ($excludeSfp && in_array(mb_strtolower($clean, 'UTF-8'), ['sfp', 'fiber', 'fibre'], true)) {
                    continue;
                }
                $rankWords[] = mb_strtolower($clean, 'UTF-8');
            }
            $rankWords = array_slice(array_values(array_unique($rankWords)), 0, 12);

            foreach ($rankWords as $i => $word) {
                $param = ':rank' . $i;
                $rankParts[] = '(CASE WHEN CONCAT_WS(\' \', '
                    . $db->quoteName('c.content') . ', '
                    . $db->quoteName('c.keywords') . ', '
                    . $db->quoteName('c.page_title')
                    . ') LIKE ' . $param . ' THEN 1 ELSE 0 END)';
                $specBinds[$param] = '%' . $word . '%';
            }

            // Prefer records that explicitly identify themselves via a
            // structured "Product Type: ..." field (e.g. a dedicated Zoo/CCK
            // field an admin has added for this purpose). Keeps incidental
            // keyword matches in unrelated tables behind actual matching
            // products without excluding them from other relevant searches.
            if (preg_match('/\bswitch(?:es)?\b/iu', $query)) {
                $rankParts[] = '(CASE WHEN ' . $db->quoteName('c.content')
                    . ' REGEXP ' . $db->quote(
                        'product[[:space:]]+type:[[:space:]]*(industrial[[:space:]]+)?ethernet[[:space:]]+switch'
                    )
                    . ' THEN 10 ELSE 0 END)';
            }

            $rankExpression = !empty($rankParts) ? implode(' + ', $rankParts) : '0';

            $specQuery = $db->getQuery(true)
                ->select('c.*, (' . $rankExpression . ') AS relevance')
                ->from($db->quoteName('#__seaichat_kb_chunks', 'c'))
                ->join('INNER', $db->quoteName('#__seaichat_kb_sources', 's')
                    . ' ON s.id = c.source_id AND s.published = 1' . $accessFilter)
                ->where('(' . implode(' AND ', $specConditions) . ')');

            if ($excludeSfp) {
                // Exclude genuine SFP-equipped products, while allowing clean
                // records with no SFP reference and structured statements such
                // as "SFP ports: 0", "no SFP" or "without SFP".
                $specQuery->where(
                    '(' . $db->quoteName('c.content') . ' NOT LIKE ' . $db->quote('%SFP%')
                    . ' OR ' . $db->quoteName('c.content') . ' REGEXP '
                    . $db->quote('(sfp.{0,20}(:|is|are)?[[:space:]]*0|no[[:space:]]+sfp|without[[:space:]]+sfp)')
                    . ')'
                );
            }

            $specQuery->order('relevance DESC, c.id ASC');

            // Bind directly against the array's own storage (not a reused loop
            // variable) — Joomla's bind() takes its value by reference, so a
            // plain "foreach ($binds as $k => $v) bind($k, $v)" would silently
            // collapse every placeholder to the loop's final value once the
            // query actually executes.
            foreach (array_keys($specBinds) as $param) {
                $specQuery->bind($param, $specBinds[$param]);
            }

            $db->setQuery($specQuery, 0, $limit);
            // The port/SFP disambiguation uses a regex lookahead, which MySQL 8+
            // (ICU) and MariaDB (PCRE) support but MySQL 5.7's regex engine does
            // not. On an incompatible engine this throws — degrade to the
            // standard search passes below rather than losing KB context for
            // the whole message (searchKnowledge's caller treats an exception
            // as "no KB results at all").
            try {
                $specResults = $db->loadObjectList() ?: [];
            } catch (\Exception $e) {
                $specResults = [];
            }

            if (!empty($specResults)) {
                return $specResults;
            }
        }

        $results = self::rankedSearch($db, $query, $contextQuery, $signalWords, $accessFilter, $limit);

        // "Latest ..." with a topic that matched nothing anywhere: the newest
        // items are still the most useful thing to show.
        if (empty($results) && $wantsRecent && isset($dateBase)) {
            try {
                $db->setQuery($dateBase, 0, $limit);
                $results = $db->loadObjectList() ?: [];
            } catch (\Exception $e) {
                $results = [];
            }
        }

        return $results;
    }

    /**
     * Score-based retrieval used by searchKnowledge() once the special-case
     * passes (recency, product specifications) have not produced a result.
     *
     * @param   \Joomla\Database\DatabaseInterface  $db
     * @param   string    $query         Current visitor message.
     * @param   string    $contextQuery  Previous visitor message (may be empty).
     * @param   string[]  $signalWords   Words already consumed as intent signals.
     * @param   string    $accessFilter  Extra SQL for the sources join.
     * @param   int       $limit         Maximum number of chunks.
     *
     * @return  object[]
     */
    private static function rankedSearch($db, string $query, string $contextQuery, array $signalWords, string $accessFilter, int $limit): array
    {
        // =========================================================================
        // Ranked search
        //
        // Replaces the old cascade (boolean AND, boolean OR, LIKE on any keyword,
        // 4-letter prefix on any keyword) in which the first pass to return
        // anything won. That cascade practically never came back empty, so the
        // AI was handed loosely related or random chunks labelled as
        // documentation and answered from them — or around them.
        //
        // Here every candidate chunk is scored, and a chunk is only returned
        // when it covers a meaningful share of what was asked:
        //   - each term is weighted by how rare it is in this knowledge base, so
        //     filler words count for almost nothing in any language;
        //   - a whole-word match beats a word-stem match, which beats a match
        //     inside a longer word; matches in the page title count extra;
        //   - chunks below the coverage threshold are dropped, and an empty
        //     result is a valid answer: the chat then tells the AI that nothing
        //     relevant was found instead of giving it noise.
        // =========================================================================
        $terms = self::buildSearchTerms($query, 1.0);

        // Terms from the previous visitor message keep a short follow-up
        // ("and how much is it?") anchored to its subject. They weigh less than
        // the current message, so a change of topic still wins.
        if (trim($contextQuery) !== '') {
            foreach (self::buildSearchTerms($contextQuery, 0.6) as $key => $term) {
                if (!isset($terms[$key])) {
                    $terms[$key] = $term;
                }
            }
        }

        // Recency words and matched source names were signals, not content.
        foreach ($signalWords as $signal) {
            unset($terms[self::foldText((string) $signal)]);
        }

        if (empty($terms)) {
            return [];
        }

        $terms = array_values(array_slice($terms, 0, 16, true));
        $join  = $db->quoteName('#__seaichat_kb_sources', 's') . ' ON s.id = c.source_id AND s.published = 1' . $accessFilter;

        // --- 1) How common is each term? One pass over the visible chunks. ---
        $likeBinds = [];
        $dfSelect  = ['COUNT(*) AS ' . $db->quoteName('total')];
        foreach ($terms as $i => $term) {
            $param = ':st' . $i;
            // The table collation already ignores most accents, but treats "ł"
            // as its own letter. "_" (any single character) lets a term typed
            // without Polish characters still find it; the scoring below
            // re-checks every candidate precisely.
            $likeBinds[$param] = '%' . str_replace('l', '_', $term['stem']) . '%';
            $dfSelect[]        = 'SUM(CASE WHEN ' . $db->quoteName('c.content') . ' LIKE ' . $param
                . ' OR ' . $db->quoteName('c.page_title') . ' LIKE ' . $param
                . ' THEN 1 ELSE 0 END) AS ' . $db->quoteName('df' . $i);
        }

        $dfQuery = $db->getQuery(true)
            ->select($dfSelect)
            ->from($db->quoteName('#__seaichat_kb_chunks', 'c'))
            ->join('INNER', $join);
        foreach (array_keys($likeBinds) as $param) {
            $dfQuery->bind($param, $likeBinds[$param]);
        }
        $db->setQuery($dfQuery);
        $dfRow = $db->loadAssoc() ?: [];

        $total = (int) ($dfRow['total'] ?? 0);
        if ($total <= 0) {
            return [];
        }

        $maxIdf    = log(1 + ($total + 0.5) / 0.5);
        $weightSum = 0.0;
        $active    = [];
        foreach ($terms as $i => $term) {
            $df = (int) ($dfRow['df' . $i] ?? 0);

            if ($df <= 0) {
                // Asked about, but nowhere in the knowledge base. It still counts
                // against coverage — at half weight, because the visitor's wording
                // often simply differs from the content's ("cost" vs "price").
                $weightSum += 0.5 * $maxIdf * $term['weight'];
                continue;
            }

            $term['idf']   = log(1 + ($total - $df + 0.5) / ($df + 0.5)) * $term['weight'];
            $term['param'] = ':st' . $i;
            $weightSum    += $term['idf'];
            $active[]      = $term;
        }

        if (empty($active) || $weightSum <= 0.0) {
            return [];
        }

        // --- 2) Candidate chunks: anything containing a known term, best first. ---
        $conds      = [];
        $scoreParts = [];
        $candBinds  = [];
        foreach ($active as $term) {
            $p       = $term['param'];
            $inBody  = $db->quoteName('c.content') . ' LIKE ' . $p;
            $inTitle = $db->quoteName('c.page_title') . ' LIKE ' . $p;
            $idfSql  = sprintf('%.4F', $term['idf']);

            $conds[]       = '(' . $inBody . ' OR ' . $inTitle . ')';
            $scoreParts[]  = '(CASE WHEN ' . $inBody . ' OR ' . $inTitle . ' THEN ' . $idfSql . ' ELSE 0 END)';
            $scoreParts[]  = '(CASE WHEN ' . $inTitle . ' THEN ' . sprintf('%.4F', $term['idf'] * 0.6) . ' ELSE 0 END)';
            $candBinds[$p] = $likeBinds[$p];
        }

        $candQuery = $db->getQuery(true)
            ->select('c.*, (' . implode(' + ', $scoreParts) . ') AS relevance')
            ->from($db->quoteName('#__seaichat_kb_chunks', 'c'))
            ->join('INNER', $join)
            ->where('(' . implode(' OR ', $conds) . ')')
            ->order('relevance DESC, c.id ASC');
        foreach (array_keys($candBinds) as $param) {
            $candQuery->bind($param, $candBinds[$param]);
        }
        $db->setQuery($candQuery, 0, 80);
        $candidates = $db->loadObjectList() ?: [];

        if (empty($candidates)) {
            return [];
        }

        // --- 3) Precise scoring in PHP. ---
        $lengths = [];
        foreach ($candidates as $row) {
            $lengths[] = mb_strlen((string) ($row->content ?? ''), 'UTF-8');
        }
        $avgLen = max(1.0, array_sum($lengths) / count($lengths));

        // A chunk must cover at least this share of the (weighted) question.
        $minCoverage = 0.3;

        $scored = [];
        foreach ($candidates as $idx => $row) {
            $title   = self::foldText((string) ($row->page_title ?? ''));
            $hay     = $title . "\n" . self::foldText((string) ($row->content ?? ''));
            $lenNorm = 0.4 + 0.6 * ($lengths[$idx] / $avgLen);

            $score   = 0.0;
            $covered = 0.0;
            foreach ($active as $term) {
                [$quality, $count] = self::matchTerm($term, $hay);
                if ($quality <= 0.0) {
                    continue;
                }
                [$titleQuality] = self::matchTerm($term, $title);

                // Repeats help, with quickly diminishing returns.
                $tf       = $count / ($count + 1.2 * $lenNorm);
                $score   += $term['idf'] * $quality * $tf * (1.0 + 0.6 * $titleQuality);
                $covered += $term['idf'] * $quality;
            }

            $coverage = $covered / $weightSum;
            if ($coverage < $minCoverage) {
                continue;
            }

            $final          = $score * (0.5 + $coverage);
            $row->relevance = round($final, 4);
            $scored[]       = ['row' => $row, 'score' => $final];
        }

        if (empty($scored)) {
            return [];
        }

        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        // Drop the long tail, and stop one long page from filling every slot.
        $cutoff  = $scored[0]['score'] * 0.35;
        $perPage = [];
        $results = [];
        foreach ($scored as $item) {
            if ($item['score'] < $cutoff || count($results) >= $limit) {
                break;
            }
            $pageKey           = (int) ($item['row']->page_id ?? 0);
            $perPage[$pageKey] = ($perPage[$pageKey] ?? 0) + 1;
            if ($perPage[$pageKey] > 3) {
                continue;
            }
            $results[] = $item['row'];
        }

        return $results;
    }

    /**
     * Process a "Google Docs & Sheets" source (v3.8.0, Pro).
     *
     * Reindexing is incremental: every page row stores a signature of what it
     * was built from. Documents whose signature is unchanged keep their chunks
     * (with a service account the Drive modifiedTime is compared, so unchanged
     * documents are not even downloaded). Each changed document is replaced
     * inside its own transaction, so a failure part-way through never leaves
     * the source half-empty. One broken link doesn't stop the others — its
     * error is recorded and shown on the source.
     */
    public static function processGoogleSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $q = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = ' . (int) $sourceId);
        $db->setQuery($q);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }
        if (($source->source_type ?? '') !== 'gdocs') {
            throw new \RuntimeException('Source is not a Google Docs & Sheets source.');
        }

        $params    = json_decode((string) ($source->params ?? ''), true) ?: [];
        $mode      = ($params['gdocs_auth'] ?? 'public') === 'service' ? 'service' : 'public';
        $showLinks = !array_key_exists('gdocs_show_links', $params) || !empty($params['gdocs_show_links']);
        $parsed    = GoogleDocsHelper::parseUrlList((string) ($params['gdocs_urls'] ?? ''));

        if (empty($parsed['valid'])) {
            $msg = 'No Google Docs, Sheets or Drive links found. Add one link per line and save.';
            if (!empty($parsed['invalid'])) {
                $msg .= ' Not recognised: ' . implode(', ', array_slice($parsed['invalid'], 0, 3));
            }
            self::markSourceError($db, $sourceId, $msg);
            throw new \RuntimeException($msg);
        }

        $update = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = 'processing';
        $update->crawl_error  = '';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $warnings = [];
        foreach ($parsed['invalid'] as $bad) {
            $warnings[] = 'Not a Google Docs/Sheets/Drive link: ' . mb_substr($bad, 0, 120);
        }

        $now          = Factory::getDate()->toSql();
        // Signature prefix: bump GoogleDocsHelper::INDEX_VERSION whenever the way
        // documents are turned into chunks changes, so an upgrade re-extracts
        // documents that are unchanged in Google.
        $optsSig      = GoogleDocsHelper::INDEX_VERSION . '|' . $mode . '|' . ($showLinks ? 1 : 0);
        $seenKeys     = [];   // page url => true, for pages to keep
        $processed    = 0;    // documents (re)indexed this run
        $unchanged    = 0;    // documents skipped as unchanged
        $failed       = 0;

        try {
            // ---- Existing pages, keyed by url ----
            $q = $db->getQuery(true)
                ->select($db->quoteName(['id', 'url', 'content_hash']))
                ->from($db->quoteName('#__seaichat_kb_pages'))
                ->where($db->quoteName('source_id') . ' = ' . (int) $sourceId);
            $db->setQuery($q);
            $existing = [];
            foreach ($db->loadObjectList() ?: [] as $row) {
                $existing[(string) $row->url] = $row;
            }

            // Pages already stored for a document (its key, or key + "/tab").
            $pagesFor = static function (string $docKey) use (&$existing): array {
                $out = [];
                foreach ($existing as $url => $row) {
                    if ($url === $docKey || strpos($url, $docKey . '/') === 0) {
                        $out[$url] = $row;
                    }
                }
                return $out;
            };

            // Replace one document's pages + chunks atomically.
            // $pages: list of ['key', 'title', 'link', 'chunks' => string[], 'date' => ?string]
            $replaceDoc = function (string $docKey, string $sig, array $pages) use ($db, $sourceId, $now, $pagesFor, &$seenKeys, &$existing): void {
                $old = $pagesFor($docKey);

                $db->transactionStart();
                try {
                    if (!empty($old)) {
                        $ids = implode(',', array_map(static fn($r) => (int) $r->id, $old));
                        $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE page_id IN (' . $ids . ')');
                        $db->execute();
                        $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE id IN (' . $ids . ')');
                        $db->execute();
                    }

                    foreach ($pages as $p) {
                        $page = new \stdClass();
                        $page->source_id    = $sourceId;
                        $page->url          = $p['key'];
                        $page->title        = mb_substr($p['title'], 0, 500, 'UTF-8');
                        $page->content_hash = $sig;
                        $page->crawled      = $now;
                        $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                        $pageId = (int) $page->id;

                        foreach (array_values($p['chunks']) as $idx => $chunkText) {
                            $chunkText = self::scrubUtf8($chunkText);
                            $chunk = new \stdClass();
                            $chunk->source_id    = $sourceId;
                            $chunk->page_id      = $pageId;
                            $chunk->page_title   = mb_substr($p['title'], 0, 500, 'UTF-8');
                            $chunk->page_url     = $p['link'];
                            $chunk->content      = $chunkText;
                            $chunk->keywords     = self::extractKeywords($chunkText . ' ' . $p['title']);
                            $chunk->chunk_index  = $idx;
                            $chunk->token_count  = (int) (count(preg_split('/\s+/u', $chunkText, -1, PREG_SPLIT_NO_EMPTY) ?: []) * 1.3);
                            $chunk->access       = 0; // governed by the source's own visibility
                            $chunk->content_date = $p['date'];
                            $db->insertObject('#__seaichat_kb_chunks', $chunk);
                        }
                        $seenKeys[$p['key']] = true;
                    }

                    $db->transactionCommit();
                } catch (\Throwable $e) {
                    $db->transactionRollback();
                    throw $e;
                }

                foreach (array_keys($old) as $url) {
                    unset($existing[$url]);
                }
            };

            // Keep a document's existing pages if they were built from the same signature.
            $keepIfUnchanged = static function (string $docKey, string $sig) use ($pagesFor, &$seenKeys): bool {
                $old = $pagesFor($docKey);
                if (empty($old)) {
                    return false;
                }
                foreach ($old as $row) {
                    if ((string) $row->content_hash !== $sig) {
                        return false;
                    }
                }
                foreach (array_keys($old) as $url) {
                    $seenKeys[$url] = true;
                }
                return true;
            };

            // Tab title shown to visitors: "Spreadsheet › Tab"
            $sheetPages = static function (string $docKey, string $title, array $tabs, string $link, ?string $date, bool $multiTab, callable $linkFor): array {
                $pages = [];
                foreach ($tabs as $tab) {
                    $tabTitle = (string) $tab['title'];
                    $chunks   = GoogleDocsHelper::rowsToChunks($tab['rows'], $tabTitle, self::$chunkSize);
                    if (empty($chunks)) {
                        continue;
                    }
                    $pages[] = [
                        'key'    => $multiTab ? $docKey . '/' . $tab['id'] : $docKey,
                        'title'  => $multiTab ? $title . ' › ' . $tabTitle : $title,
                        'link'   => $linkFor($tab['id']),
                        'chunks' => $chunks,
                        'date'   => $date,
                    ];
                }
                return $pages;
            };

            if ($mode === 'public') {
                foreach ($parsed['valid'] as $item) {
                    $label  = $item['url'];
                    $docKey = 'gdrive://' . $item['id'] . ($item['kind'] === 'sheet' && $item['gid'] !== null ? '#' . $item['gid'] : '');
                    try {
                        if ($item['kind'] === 'doc') {
                            $doc = GoogleDocsHelper::fetchPublicDoc($item['id']);
                            $sig = md5($optsSig . '|' . $doc['title'] . '|' . $doc['text']);
                            if ($keepIfUnchanged($docKey, $sig)) {
                                $unchanged++;
                                continue;
                            }
                            $chunks = $doc['text'] !== '' ? self::chunkText($doc['text']) : [];
                            if (empty($chunks)) {
                                throw new GoogleDocsException('The document is empty.');
                            }
                            $replaceDoc($docKey, $sig, [[
                                'key'    => $docKey,
                                'title'  => $doc['title'],
                                'link'   => $showLinks ? GoogleDocsHelper::viewUrl('doc', $item['id']) : '',
                                'chunks' => $chunks,
                                'date'   => null,
                            ]]);
                        } elseif ($item['kind'] === 'sheet') {
                            $sheet = GoogleDocsHelper::fetchPublicSheet($item['id'], $item['gid']);
                            $sig   = md5($optsSig . '|' . $sheet['title'] . '|' . json_encode($sheet['rows']));
                            if ($keepIfUnchanged($docKey, $sig)) {
                                $unchanged++;
                                continue;
                            }
                            $pages = $sheetPages(
                                $docKey,
                                $sheet['title'],
                                [['id' => (int) ($item['gid'] ?? 0), 'title' => $sheet['title'], 'rows' => $sheet['rows']]],
                                '',
                                null,
                                false,
                                static fn($gid) => $showLinks ? GoogleDocsHelper::viewUrl('sheet', $item['id'], $item['gid']) : ''
                            );
                            if (empty($pages)) {
                                throw new GoogleDocsException('The sheet is empty.');
                            }
                            $replaceDoc($docKey, $sig, $pages);
                        } else {
                            throw new GoogleDocsException(
                                $item['kind'] === 'folder'
                                    ? 'Folders need the service account access method.'
                                    : 'Only Google Docs and Google Sheets links work with public links. Use the service account access method for Slides and uploaded files.'
                            );
                        }
                        $processed++;
                    } catch (GoogleDocsException $e) {
                        $failed++;
                        $warnings[] = mb_substr($label, 0, 120) . ' — ' . $e->getMessage();
                        // Keep what we had for this document rather than dropping it
                        // because of a temporary error.
                        foreach (array_keys($pagesFor($docKey)) as $url) {
                            $seenKeys[$url] = true;
                        }
                    }
                }
            } else {
                $sa = GoogleDocsHelper::getStoredServiceAccount();
                if ($sa === null) {
                    throw new GoogleDocsException('No Google service account key is saved. Add one under SE AI Chatbot → Settings → Advanced → Google Docs & Sheets, or switch this source to public links.');
                }
                $token = GoogleDocsHelper::getAccessToken($sa);

                // Expand links (folders → their files) into a de-duplicated file list
                $files = [];
                foreach ($parsed['valid'] as $item) {
                    try {
                        $meta = GoogleDocsHelper::apiGetFile($token, $item['id'], $sa);
                        if (!empty($meta['trashed'])) {
                            throw new GoogleDocsException('This file is in the Google Drive trash.');
                        }
                        if (($meta['mimeType'] ?? '') === GoogleDocsHelper::MIME_FOLDER) {
                            $children = GoogleDocsHelper::apiListFolder($token, (string) $meta['id'], $sa);
                            if (empty($children)) {
                                $warnings[] = mb_substr($item['url'], 0, 120) . ' — folder is empty, or nothing in it is shared with ' . $sa['client_email'] . '.';
                            }
                            foreach ($children as $child) {
                                $files[(string) $child['id']] = $child;
                            }
                        } else {
                            $files[(string) $meta['id']] = $meta;
                        }
                    } catch (GoogleDocsException $e) {
                        $failed++;
                        $warnings[] = mb_substr($item['url'], 0, 120) . ' — ' . $e->getMessage();
                        // Keep previously indexed pages for this link
                        foreach (array_keys($pagesFor('gdrive://' . $item['id'])) as $url) {
                            $seenKeys[$url] = true;
                        }
                    }
                    if (count($files) >= GoogleDocsHelper::MAX_FILES) {
                        $warnings[] = 'Stopped at ' . GoogleDocsHelper::MAX_FILES . ' files — split this source into several smaller ones.';
                        break;
                    }
                }

                foreach ($files as $fileId => $f) {
                    $fileId   = (string) $fileId;
                    $mime     = (string) ($f['mimeType'] ?? '');
                    $name     = (string) ($f['name'] ?? $fileId);
                    $docKey   = 'gdrive://' . $fileId;
                    $modified = (string) ($f['modifiedTime'] ?? '');
                    $date     = GoogleDocsHelper::toSqlDate($modified);
                    $sig      = md5($optsSig . '|' . $modified . '|' . $name);

                    try {
                        if ($modified !== '' && $keepIfUnchanged($docKey, $sig)) {
                            $unchanged++;
                            continue;
                        }

                        if ($mime === GoogleDocsHelper::MIME_DOC || $mime === GoogleDocsHelper::MIME_SLIDES) {
                            $kind = $mime === GoogleDocsHelper::MIME_DOC ? 'doc' : 'slides';
                            $text = $kind === 'doc'
                                ? GoogleDocsHelper::cleanMarkdown(GoogleDocsHelper::apiExport($token, $fileId, 'text/markdown', $sa))
                                : trim(GoogleDocsHelper::apiExport($token, $fileId, 'text/plain', $sa));
                            $chunks = $text !== '' ? self::chunkText($text) : [];
                            if (empty($chunks)) {
                                throw new GoogleDocsException('The document is empty.');
                            }
                            $replaceDoc($docKey, $sig, [[
                                'key'    => $docKey,
                                'title'  => $name,
                                'link'   => $showLinks ? GoogleDocsHelper::viewUrl($kind, $fileId) : '',
                                'chunks' => $chunks,
                                'date'   => $date,
                            ]]);
                        } elseif ($mime === GoogleDocsHelper::MIME_SHEET) {
                            $sheet = GoogleDocsHelper::apiSheetValues($token, $fileId, $sa);
                            $title = $sheet['title'] !== '' ? $sheet['title'] : $name;
                            $pages = $sheetPages(
                                $docKey,
                                $title,
                                $sheet['tabs'],
                                '',
                                $date,
                                count($sheet['tabs']) > 1,
                                static fn($gid) => $showLinks ? GoogleDocsHelper::viewUrl('sheet', $fileId, (int) $gid) : ''
                            );
                            if (empty($pages)) {
                                throw new GoogleDocsException('The spreadsheet is empty.');
                            }
                            $replaceDoc($docKey, $sig, $pages);
                        } elseif (strpos($mime, 'application/vnd.google-apps.') === 0) {
                            // Forms, Drawings, Sites etc. — nothing to index; skip quietly.
                            continue;
                        } else {
                            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                            if (!in_array($ext, GoogleDocsHelper::EXTRACTABLE_EXTENSIONS, true)) {
                                continue; // images, video, archives…
                            }
                            $text = self::extractDriveFileText(GoogleDocsHelper::apiDownload($token, $fileId, $sa), $ext);
                            $chunks = $text !== '' ? self::chunkText($text) : [];
                            if (empty($chunks)) {
                                throw new GoogleDocsException('No readable text found in this file.');
                            }
                            $replaceDoc($docKey, $sig, [[
                                'key'    => $docKey,
                                'title'  => preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $name) ?: $name,
                                'link'   => $showLinks ? GoogleDocsHelper::viewUrl('file', $fileId) : '',
                                'chunks' => $chunks,
                                'date'   => $date,
                            ]]);
                        }
                        $processed++;
                    } catch (GoogleDocsException $e) {
                        $failed++;
                        $warnings[] = mb_substr($name, 0, 120) . ' — ' . $e->getMessage();
                        foreach (array_keys($pagesFor($docKey)) as $url) {
                            $seenKeys[$url] = true;
                        }
                    }
                }
            }

            // ---- Remove documents that are no longer in the list/folder ----
            $removeIds = [];
            foreach ($existing as $url => $row) {
                if (!isset($seenKeys[$url])) {
                    $removeIds[] = (int) $row->id;
                }
            }
            if (!empty($removeIds)) {
                foreach (array_chunk($removeIds, 500) as $batch) {
                    $ids = implode(',', $batch);
                    $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE page_id IN (' . $ids . ')');
                    $db->execute();
                    $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE id IN (' . $ids . ')');
                    $db->execute();
                }
            }
        } catch (GoogleDocsException $e) {
            // Source-wide problem (e.g. service account missing / login refused)
            self::markSourceError($db, $sourceId, $e->getMessage());
            throw new \RuntimeException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            self::markSourceError($db, $sourceId, $e->getMessage());
            throw $e;
        }

        // ---- Totals ----
        $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE source_id = ' . (int) $sourceId);
        $pageCount = (int) $db->loadResult();
        $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE source_id = ' . (int) $sourceId);
        $chunkCount = (int) $db->loadResult();

        $allFailed = $failed > 0 && $processed === 0 && $unchanged === 0;

        $update = new \stdClass();
        $update->id           = $sourceId;
        $update->crawl_status = $allFailed ? 'error' : 'complete';
        $update->last_crawled = $now;
        $update->page_count   = $pageCount;
        $update->chunk_count  = $chunkCount;
        $update->crawl_error  = mb_substr(implode("\n", $warnings), 0, 4000, 'UTF-8');
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        if ($allFailed) {
            throw new \RuntimeException(implode(' | ', array_slice($warnings, 0, 3)));
        }

        return [
            'pages'     => $pageCount,
            'chunks'    => $chunkCount,
            'documents' => $processed,
            'unchanged' => $unchanged,
            'failed'    => $failed,
            'warnings'  => $warnings,
        ];
    }

    /**
     * Extract text from a downloaded Drive file via DocumentTextExtractor
     * (which works on a file path, choosing the parser by extension).
     */
    private static function extractDriveFileText(string $bytes, string $ext): string
    {
        $tmpDir = '';
        try {
            $tmpDir = (string) Factory::getApplication()->get('tmp_path');
        } catch (\Throwable $e) {
        }
        if ($tmpDir === '' || !is_dir($tmpDir) || !is_writable($tmpDir)) {
            $tmpDir = sys_get_temp_dir();
        }

        $path = rtrim($tmpDir, '/\\') . '/seaichat_gdrive_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($path, $bytes) === false) {
            throw new GoogleDocsException('Could not write a temporary file to extract text (check Joomla\'s tmp folder is writable).');
        }

        try {
            $text = DocumentTextExtractor::extract($path);
        } finally {
            @unlink($path);
        }

        $text = trim((string) preg_replace('/[ \t]+/u', ' ', (string) $text));

        return (string) preg_replace("/\n{3,}/", "\n\n", $text);
    }

    private static function markSourceError($db, int $sourceId, string $message): void
    {
        try {
            $update = new \stdClass();
            $update->id           = $sourceId;
            $update->crawl_status = 'error';
            $update->crawl_error  = mb_substr($message, 0, 4000, 'UTF-8');
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');
        } catch (\Throwable $e) {
        }
    }

    /**
     * Process a text-based KB source into chunks.
     */
    public static function processTextSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Load the source
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = ' . (int) $sourceId);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if ($source->source_type !== 'text' || empty($source->content)) {
            throw new \RuntimeException('No text content to process. Please paste your documentation text and save first.');
        }

        // Update status to processing
        $update = new \stdClass();
        $update->id = $sourceId;
        $update->crawl_status = 'processing';
        $update->crawl_error = '';
        $db->updateObject('#__seaichat_kb_sources', $update, 'id');

        try {
            // Delete existing chunks and pages for this source
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE source_id = ' . (int) $sourceId);
            $db->execute();

            $content = $source->content;
            $title = $source->title;
            $now = Factory::getDate()->toSql();

            // Split content into sections by double newlines or headings
            $sections = self::splitTextIntoSections($content, $title);

            $totalChunks = 0;

            foreach ($sections as $idx => $section) {
                $sectionTitle = $section['title'];
                $sectionText = trim($section['text']);

                if (empty($sectionText) || strlen($sectionText) < 20) {
                    continue;
                }

                // Create a "page" entry for each section
                $page = new \stdClass();
                $page->source_id = $sourceId;
                $page->url = 'text://' . $sourceId . '/section/' . ($idx + 1);
                $page->title = $sectionTitle;
                $page->content_hash = md5($sectionText);
                $page->crawled = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;

                // Chunk the section text
                $chunks = self::chunkText($sectionText);

                foreach ($chunks as $chunkIdx => $chunkText) {
                    $keywords = self::extractKeywords($chunkText);

                    $chunk = new \stdClass();
                    $chunk->source_id = $sourceId;
                    $chunk->page_id = $pageId;
                    $chunk->page_title = $sectionTitle;
                    $chunk->page_url = 'text://' . $sourceId . '/section/' . ($idx + 1);
                    $chunk->content = $chunkText;
                    $chunk->keywords = $keywords;
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    $chunk->access      = 0;
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            // Update source with results
            $update = new \stdClass();
            $update->id = $sourceId;
            $update->crawl_status = 'complete';
            $update->last_crawled = $now;
            $update->page_count = count($sections);
            $update->chunk_count = $totalChunks;
            $update->crawl_error = '';
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');

            return ['pages' => count($sections), 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $update = new \stdClass();
            $update->id = $sourceId;
            $update->crawl_status = 'error';
            $update->crawl_error = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');

            throw $e;
        }
    }

    /**
     * Split a block of text into logical sections.
     * Splits on double newlines, markdown-style headings, or lines ending with colons.
     */
    private static function splitTextIntoSections(string $text, string $defaultTitle): array
    {
        $sections = [];
        $lines = explode("\n", $text);
        $currentTitle = $defaultTitle;
        $currentText = '';

        foreach ($lines as $line) {
            $trimmed = trim($line);

            // Detect headings: markdown # headings, lines ending with colon, or ALL CAPS short lines
            $isHeading = false;
            if (preg_match('/^#{1,4}\s+(.+)$/', $trimmed, $m)) {
                $isHeading = true;
                $headingTitle = trim($m[1]);
            } elseif (preg_match('/^[A-Z][A-Za-z0-9 \-&]{2,80}:$/', $trimmed)) {
                $isHeading = true;
                $headingTitle = rtrim($trimmed, ':');
            } elseif (strlen($trimmed) > 3 && strlen($trimmed) < 100 && $trimmed === strtoupper($trimmed) && preg_match('/[A-Z]/', $trimmed)) {
                $isHeading = true;
                $headingTitle = $trimmed;
            }

            if ($isHeading && !empty(trim($currentText))) {
                $sections[] = ['title' => $currentTitle, 'text' => $currentText];
                $currentTitle = $headingTitle ?? $trimmed;
                $currentText = '';
            } elseif ($isHeading) {
                $currentTitle = $headingTitle ?? $trimmed;
            } else {
                $currentText .= $line . "\n";
            }
        }

        // Don't forget the last section
        if (!empty(trim($currentText))) {
            $sections[] = ['title' => $currentTitle, 'text' => $currentText];
        }

        // If no sections were created, treat the whole text as one section
        if (empty($sections)) {
            $sections[] = ['title' => $defaultTitle, 'text' => $text];
        }

        return $sections;
    }

// =========================================================================
// HIKASHOP SUPPORT
// =========================================================================

    /**
     * Process HikaShop products as a KB source.
     *
     * Each product becomes a structured chunk containing: name, description,
     * price, category path, tags, and a per-variant block for every size/colour
     * combination so the chatbot can recommend specific variants.
     */
    public static function processHikashopSource(int $sourceId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('id') . ' = ' . (int) $sourceId);
        $db->setQuery($query);
        $source = $db->loadObject();

        if (!$source) {
            throw new \RuntimeException('Source not found.');
        }

        if (($source->source_type ?? '') !== 'hikashop') {
            throw new \RuntimeException('Source is not a HikaShop type.');
        }

        // Confirm HikaShop is installed
        $tables = $db->getTableList();
        $prefix = $db->getPrefix();
        if (!in_array($prefix . 'hikashop_product', $tables)) {
            throw new \RuntimeException(
                'HikaShop is not installed or the #__hikashop_product table was not found.'
            );
        }

        // Note: characteristic VARIANTS need BOTH the characteristic and
        // characteristic_value tables. Some HikaShop installs/versions don't
        // create characteristic_value, so we require all three to be present.
        $hasCharacteristicTbl     = in_array($prefix . 'hikashop_characteristic', $tables);
        $hasCharacteristicValTbl  = in_array($prefix . 'hikashop_characteristic_value', $tables);
        $hasCharacteristics       = $hasCharacteristicTbl && $hasCharacteristicValTbl;
        $hasProductCharacteristic = in_array($prefix . 'hikashop_product_characteristic', $tables);
        $hasCategory              = in_array($prefix . 'hikashop_category', $tables);
        $hasProductCategory       = in_array($prefix . 'hikashop_product_category', $tables);
        $hasPriceTbl              = in_array($prefix . 'hikashop_price', $tables);
        $hasTag                   = in_array($prefix . 'hikashop_tag', $tables);
        $hasTagRelation           = in_array($prefix . 'hikashop_tag_relation', $tables);

        // Detect custom attribute columns on the product table (e.g. screensize, os, colour, genre).
        // HikaShop adds these as real columns via its custom fields feature.
        // We exclude known system/non-descriptive columns and capture everything else.
        $productCols = array_keys($db->getTableColumns('#__hikashop_product'));
        $systemCols  = [
            'product_id', 'product_parent_id', 'product_name', 'product_description',
            'product_description_raw', 'product_description_type',
            'product_quantity', 'product_code', 'product_published', 'product_hit',
            'product_created', 'product_modified', 'product_sale_start', 'product_sale_end',
            'product_delay_id', 'product_tax_id', 'product_type', 'product_vendor_id',
            'product_manufacturer_id', 'product_url', 'product_weight', 'product_weight_unit',
            'product_keywords', 'product_meta_description', 'product_dimension_unit',
            'product_width', 'product_length', 'product_height',
            'product_max_per_order', 'product_min_per_order',
            'product_access', 'product_group_after_purchase', 'product_contact',
            'product_display_quantity_field', 'product_last_seen_date', 'product_sales',
            'product_waitlist', 'product_layout', 'product_average_score', 'product_total_vote',
            'product_page_title', 'product_alias', 'product_canonical',
            'product_price_percentage', 'product_msrp', 'product_sort_price',
            'product_warehouse_id', 'product_quantity_layout',
            'product_option_method', 'product_condition',
        ];
        $customAttrCols = array_diff($productCols, $systemCols);

        // Update status
        $upd = new \stdClass();
        $upd->id = $sourceId;
        $upd->crawl_status = 'processing';
        $upd->crawl_error  = '';
        $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

        try {
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks') . ' WHERE source_id = ' . $sourceId);
            $db->execute();
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_pages') . ' WHERE source_id = ' . $sourceId);
            $db->execute();

            // ---- Build category path map (category_id => 'Parent > Child') ----
            $catPaths = [];
            if ($hasCategory) {
                try {
                    $cq = $db->getQuery(true)
                        ->select(['category_id', 'category_parent_id', 'category_name'])
                        ->from($db->quoteName('#__hikashop_category'));
                    $db->setQuery($cq);
                    $cats = $db->loadObjectList('category_id') ?: [];
                    foreach ($cats as $catId => $cat) {
                        $path   = [];
                        $cur    = $cat;
                        $safety = 0;
                        while ($cur && $safety++ < 10) {
                            if (!empty($cur->category_name)) {
                                array_unshift($path, $cur->category_name);
                            }
                            $parentId = (int) ($cur->category_parent_id ?? 0);
                            $cur      = ($parentId > 0) ? ($cats[$parentId] ?? null) : null;
                        }
                        $catPaths[$catId] = implode(' > ', array_filter($path));
                    }
                } catch (\Exception $e) {
                    $catPaths = [];
                }
            }

            // ---- Build product→category map from #__hikashop_product_category ----
            // product_id => first category_id found
            $productCatMap = [];
            if ($hasProductCategory) {
                try {
                    $pcatq = $db->getQuery(true)
                        ->select(['product_id', 'category_id'])
                        ->from($db->quoteName('#__hikashop_product_category'))
                        ->order('product_id ASC');
                    $db->setQuery($pcatq);
                    foreach ($db->loadObjectList() ?: [] as $pc) {
                        $pid = (int) $pc->product_id;
                        if (!isset($productCatMap[$pid])) {
                            $productCatMap[$pid] = (int) $pc->category_id;
                        }
                    }
                } catch (\Exception $e) {
                    $productCatMap = [];
                }
            }

            // ---- Build characteristic value map for child products ----
            $charValues = [];
            if ($hasCharacteristics) {
                try {
                    $cvq = $db->getQuery(true)
                        ->select(['v.characteristic_value_id', 'v.characteristic_value', 'c.characteristic_name'])
                        ->from($db->quoteName('#__hikashop_characteristic_value', 'v'))
                        ->join('LEFT', $db->quoteName('#__hikashop_characteristic', 'c')
                            . ' ON c.characteristic_id = v.characteristic_id');
                    $db->setQuery($cvq);
                    foreach ($db->loadObjectList() ?: [] as $cv) {
                        $charValues[(int) $cv->characteristic_value_id] = [
                            'name'  => $cv->characteristic_name,
                            'value' => $cv->characteristic_value,
                        ];
                    }
                } catch (\Exception $e) {
                    // Characteristic tables missing or structured differently — skip variants
                    $charValues       = [];
                    $hasCharacteristics = false;
                }
            }

            // ---- Build price map (product_id => lowest price_value) ----
            $priceMap = [];
            if ($hasPriceTbl) {
                try {
                    $pq = $db->getQuery(true)
                        ->select(['price_product_id', 'MIN(price_value) AS price_value'])
                        ->from($db->quoteName('#__hikashop_price'))
                        ->group('price_product_id');
                    $db->setQuery($pq);
                    foreach ($db->loadObjectList() ?: [] as $pr) {
                        $priceMap[(int) $pr->price_product_id] = (float) $pr->price_value;
                    }
                } catch (\Exception $e) {
                    $priceMap = [];
                }
            }

            // ---- Build child-product variant map ----
            // parent_id => [ child_id => ['Size: XL', 'Colour: Red'], ... ]
            $childVariants = [];
            if ($hasProductCharacteristic && $hasCharacteristics) {
                try {
                    $pcq = $db->getQuery(true)
                        ->select(['pc.product_id', 'pc.characteristic_value_id', 'p.product_parent_id'])
                        ->from($db->quoteName('#__hikashop_product_characteristic', 'pc'))
                        ->join('LEFT', $db->quoteName('#__hikashop_product', 'p')
                            . ' ON p.product_id = pc.product_id AND p.product_parent_id > 0');
                    $db->setQuery($pcq);
                    foreach ($db->loadObjectList() ?: [] as $pc) {
                        $parentId = (int) ($pc->product_parent_id ?: 0);
                        if ($parentId <= 0) continue;
                        $cvId = (int) $pc->characteristic_value_id;
                        $cv   = $charValues[$cvId] ?? null;
                        if (!$cv) continue;
                        $childVariants[$parentId][(int) $pc->product_id][] = $cv['name'] . ': ' . $cv['value'];
                    }
                } catch (\Exception $e) {
                    $childVariants = [];
                }
            }

            // ---- Tag map (product_id => ['tag1', 'tag2']) ----
            $tagMap = [];
            if ($hasTag && $hasTagRelation) {
                try {
                    $tq = $db->getQuery(true)
                        ->select(['tr.tag_product_id', 't.tag_name'])
                        ->from($db->quoteName('#__hikashop_tag_relation', 'tr'))
                        ->join('INNER', $db->quoteName('#__hikashop_tag', 't') . ' ON t.tag_id = tr.tag_tag_id');
                    $db->setQuery($tq);
                    foreach ($db->loadObjectList() ?: [] as $tr) {
                        $tagMap[(int) $tr->tag_product_id][] = $tr->tag_name;
                    }
                } catch (\Exception $e) {
                    $tagMap = [];
                }
            }

            // ---- Main product query (parent products only) ----
            // Core columns — always selected
            $selectCols = [
                'p.' . $db->quoteName('product_id'),
                'p.' . $db->quoteName('product_name'),
                'p.' . $db->quoteName('product_description'),
                'p.' . $db->quoteName('product_code'),
                'p.' . $db->quoteName('product_alias'),
                'p.' . $db->quoteName('product_keywords'),
                'p.' . $db->quoteName('product_meta_description'),
                'p.' . $db->quoteName('product_published'),
                'p.' . $db->quoteName('product_access'),
            ];
            // Custom attribute columns — quoted to handle reserved words (e.g. `public`)
            foreach ($customAttrCols as $col) {
                $selectCols[] = 'p.' . $db->quoteName($col) . ' AS ' . $db->quoteName('attr_' . $col);
            }

            $pQuery = $db->getQuery(true)
                ->select($selectCols)
                ->from($db->quoteName('#__hikashop_product', 'p'))
                ->where($db->quoteName('p.product_published') . ' = 1')
                ->where('(' . $db->quoteName('p.product_parent_id') . ' = 0 OR '
                    . $db->quoteName('p.product_parent_id') . ' IS NULL)')
                ->order('p.product_id ASC');

            // Category filter — uses product_category link table
            $selectedCats = trim($source->categories ?? '');
            if (!empty($selectedCats) && $selectedCats !== '0' && $hasProductCategory) {
                $catIds = array_filter(array_map('intval', explode(',', $selectedCats)));
                if (!empty($catIds)) {
                    $pQuery->join('INNER', $db->quoteName('#__hikashop_product_category', 'pc_filter')
                        . ' ON pc_filter.product_id = p.product_id'
                        . ' AND pc_filter.category_id IN (' . implode(',', $catIds) . ')');
                }
            }

            // Run the main query — catch SQL errors (e.g. reserved-word column names)
            // and surface them as a clear crawl_error rather than silently returning 0.
            try {
                $db->setQuery($pQuery);
                $products = $db->loadObjectList() ?: [];
            } catch (\Exception $sqlEx) {
                // A column in $customAttrCols may be a reserved SQL word even after quoting.
                // Fall back to core columns only.
                $fallbackCols = [
                    'p.' . $db->quoteName('product_id'),
                    'p.' . $db->quoteName('product_name'),
                    'p.' . $db->quoteName('product_description'),
                    'p.' . $db->quoteName('product_code'),
                    'p.' . $db->quoteName('product_alias'),
                    'p.' . $db->quoteName('product_keywords'),
                    'p.' . $db->quoteName('product_meta_description'),
                    'p.' . $db->quoteName('product_published'),
                    'p.' . $db->quoteName('product_access'),
                ];
                $customAttrCols = []; // disable custom attr processing for this run
                $fallbackQuery = $db->getQuery(true)
                    ->select($fallbackCols)
                    ->from($db->quoteName('#__hikashop_product', 'p'))
                    ->where($db->quoteName('p.product_published') . ' = 1')
                    ->where('(' . $db->quoteName('p.product_parent_id') . ' = 0 OR '
                        . $db->quoteName('p.product_parent_id') . ' IS NULL)')
                    ->order('p.product_id ASC');
                $db->setQuery($fallbackQuery);
                $products = $db->loadObjectList() ?: [];
            }

            if (empty($products)) {
                throw new \RuntimeException(
                    'No published HikaShop products found. '
                    . 'Make sure products exist, are published, and have product_parent_id = 0.'
                );
            }

            $now         = Factory::getDate()->toSql();
            $totalChunks = 0;
            $pageCount   = 0;

            foreach ($products as $product) {
                $productId   = (int) $product->product_id;
                $productName = html_entity_decode(strip_tags($product->product_name ?? ''), ENT_QUOTES, 'UTF-8');
                if (empty(trim($productName))) continue;

                // Resolve category from the product_category link table
                $catId    = $productCatMap[$productId] ?? 0;
                $catLabel = $catPaths[$catId] ?? '';
                $fullTitle = !empty($catLabel) ? $catLabel . ' > ' . $productName : $productName;

                $parts = [];
                $parts[] = 'Product: ' . $productName;

                if (!empty($product->product_code)) {
                    $parts[] = 'SKU: ' . $product->product_code;
                }
                if (!empty($catLabel)) {
                    $parts[] = 'Category: ' . $catLabel;
                }

                $price = $priceMap[$productId] ?? null;
                if ($price !== null) {
                    $parts[] = 'Price: ' . number_format($price, 2);
                }

                // Tags
                $tags = $tagMap[$productId] ?? [];
                if (!empty($tags)) {
                    $parts[] = 'Tags: ' . implode(', ', $tags);
                }

                // Keywords / meta description as supplementary search text
                $kw = trim(strip_tags($product->product_keywords ?? ''));
                if (!empty($kw)) $parts[] = 'Keywords: ' . $kw;

                // Custom attribute columns (screensize, os, bluetooth, ram, genre, etc.)
                // Selected with attr_ prefix alias to avoid reserved word clashes
                if (!empty($customAttrCols)) {
                    $attrLines = [];
                    foreach ($customAttrCols as $col) {
                        $aliasedKey = 'attr_' . $col;
                        $val = trim(strip_tags((string) ($product->$aliasedKey ?? '')));
                        if (!empty($val)) {
                            $label = ucwords(str_replace('_', ' ', $col));
                            $attrLines[] = '  ' . $label . ': ' . $val;
                        }
                    }
                    if (!empty($attrLines)) {
                        $parts[] = "\nProduct attributes:";
                        foreach ($attrLines as $al) $parts[] = $al;
                    }
                }

                // Description
                $desc = self::htmlToText((string) ($product->product_description ?? ''));
                if (!empty($desc)) {
                    $parts[] = "\nDescription:\n" . $desc;
                }

                // Variants from characteristics table
                $variants = $childVariants[$productId] ?? [];
                if (!empty($variants)) {
                    $parts[] = "\nAvailable variants:";
                    foreach ($variants as $childId => $attrs) {
                        $variantPrice = $priceMap[$childId] ?? null;
                        $attrStr      = implode(', ', $attrs);
                        $parts[]      = $variantPrice !== null
                            ? '  - ' . $attrStr . ' — ' . number_format($variantPrice, 2)
                            : '  - ' . $attrStr;
                    }
                }

                $text = implode("\n", $parts);
                $text = trim($text);
                if (empty($text)) continue;

                $pageUrl = 'index.php?option=com_hikashop&ctrl=product&task=show&name='
                    . urlencode($product->product_alias ?? (string) $productId);

                $page               = new \stdClass();
                $page->source_id    = $sourceId;
                $page->url          = $pageUrl;
                $page->title        = mb_substr($fullTitle, 0, 500, 'UTF-8');
                $page->content_hash = md5($text);
                $page->crawled      = $now;
                $db->insertObject('#__seaichat_kb_pages', $page, 'id');
                $pageId = (int) $page->id;
                $pageCount++;

                // Long descriptions span several chunks — repeat the identifying
                // lines so a later chunk still carries the product name and price.
                $chunkHeader = implode("\n", array_values(array_filter($parts, static function ($line) {
                    return (bool) preg_match('/^(Product|SKU|Price): /', (string) $line);
                })));

                $chunks = self::chunkText($text, $chunkHeader);
                foreach ($chunks as $chunkIdx => $chunkText) {
                    $keywords           = self::extractKeywords($chunkText . ' ' . $fullTitle . ' ' . implode(' ', $tags));
                    $chunk              = new \stdClass();
                    $chunk->source_id   = $sourceId;
                    $chunk->page_id     = $pageId;
                    $chunk->page_title  = mb_substr($fullTitle, 0, 500, 'UTF-8');
                    $chunk->page_url    = $pageUrl;
                    $chunk->content     = $chunkText;
                    $chunk->keywords    = $keywords;
                    $chunk->chunk_index = $chunkIdx;
                    $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                    // Respect the product's own HikaShop access level (Joomla view
                    // level id) rather than always marking it public.
                    $chunk->access      = (int) ($product->product_access ?? 0);
                    $db->insertObject('#__seaichat_kb_chunks', $chunk);
                    $totalChunks++;
                }
            }

            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'complete';
            $upd->last_crawled = $now;
            $upd->page_count   = $pageCount;
            $upd->chunk_count  = $totalChunks;
            $upd->crawl_error  = '';
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');

            return ['pages' => $pageCount, 'chunks' => $totalChunks];

        } catch (\Exception $e) {
            $upd               = new \stdClass();
            $upd->id           = $sourceId;
            $upd->crawl_status = 'error';
            $upd->crawl_error  = $e->getMessage();
            $db->updateObject('#__seaichat_kb_sources', $upd, 'id');
            throw $e;
        }
    }

// =========================================================================
// VIRTUEMART SUPPORT
// =========================================================================

    /**
     * Process VirtueMart products as a KB source.
     *
     * Builds a rich product chunk per product including name, description,
     * SKU, price, category path, custom attributes (including size/colour
     * variants) and manufacturer — so the chatbot can recommend specific items.
     */
    public static function processVirtuemartSource(int $sourceId): array
    {
        return self::runBatchedFull($sourceId, 'virtuemart');
    }

    /**
     * Index one batch of VirtueMart products: the next $maxItems published
     * parent products with an id above $cursor.
     *
     * @param   object  $source    The knowledge base source row (for its settings).
     * @param   int     $sourceId  The id the rows are written under — the negative
     *                             source id while a batched run is in progress.
     *
     * @return  array  ['scanned' => int, 'cursor' => int, 'pages' => int, 'chunks' => int]
     */
    private static function vmIndexBatch($db, object $source, int $sourceId, int $cursor, int $maxItems): array
    {
        // Confirm VirtueMart is installed
        $tables = $db->getTableList();
        $prefix = $db->getPrefix();
        if (!in_array($prefix . 'virtuemart_products', $tables)) {
            throw new \RuntimeException(
                'VirtueMart is not installed or the #__virtuemart_products table was not found.'
            );
        }

        $hasProductsI18n     = in_array($prefix . 'virtuemart_products_en_gb', $tables)
                            || in_array($prefix . 'virtuemart_products_' . strtolower(str_replace('-', '_', 'en-GB')), $tables);
        $hasCategoryI18n     = in_array($prefix . 'virtuemart_categories_en_gb', $tables);
        $hasProductPrices    = in_array($prefix . 'virtuemart_product_prices', $tables);
        $hasProductCustom    = in_array($prefix . 'virtuemart_product_customfields', $tables);
        $hasCustom           = in_array($prefix . 'virtuemart_customs', $tables);
        $hasManufacturers    = in_array($prefix . 'virtuemart_manufacturers', $tables);
        $hasManuI18n         = in_array($prefix . 'virtuemart_manufacturers_en_gb', $tables);
        $hasProductCategory  = in_array($prefix . 'virtuemart_product_categories', $tables);
        $hasCategoryTree     = in_array($prefix . 'virtuemart_categories', $tables);

        // Detect the i18n language table suffix. VirtueMart writes product names
        // into #__virtuemart_products_xx_xx for the site default language, so try
        // that first, then en_gb, then any language table that exists.
        $vmLang      = '';
        $siteLang    = (string) \Joomla\CMS\Component\ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $siteLangSfx = strtolower(str_replace('-', '_', $siteLang));
        $vmCandidates = [$siteLangSfx, 'en_gb'];
        // v3.9.0: a source set to one language indexes VirtueMart's
        // translation for that language, so a shop can have one source per
        // language.
        $sourceLang = self::chunkLanguage($source->language ?? '*');
        if ($sourceLang !== '*') {
            array_unshift($vmCandidates, strtolower(str_replace('-', '_', $sourceLang)));
        }
        foreach ($vmCandidates as $lc) {
            if (in_array($prefix . 'virtuemart_products_' . $lc, $tables)) {
                $vmLang = $lc;
                break;
            }
        }
        if ($vmLang === '') {
            $pattern = '/^' . preg_quote($prefix . 'virtuemart_products_', '/') . '([a-z]{2,3}_[a-z]{2,4})$/';
            foreach ($tables as $t) {
                if (preg_match($pattern, $t, $m)) {
                    $vmLang = $m[1];
                    break;
                }
            }
        }
        if ($vmLang === '') {
            $vmLang = 'en_gb';
        }
        $productsI18nTable  = '#__virtuemart_products_' . $vmLang;
        $categoryI18nTable  = '#__virtuemart_categories_' . $vmLang;
        $manuI18nTable      = '#__virtuemart_manufacturers_' . $vmLang;

        $hasProductsI18n  = in_array($prefix . 'virtuemart_products_' . $vmLang, $tables);
        $hasCategoryI18n  = in_array($prefix . 'virtuemart_categories_' . $vmLang, $tables);
        $hasManuI18n      = in_array($prefix . 'virtuemart_manufacturers_' . $vmLang, $tables);

        // ---- Which products are in this batch? ----
        // Every lookup below is limited to these ids, so memory and time per
        // batch stay flat however large the shop is.
        $productCols = array_keys($db->getTableColumns('#__virtuemart_products'));
        $idQuery     = self::vmProductIdQuery($db, $productCols)
            ->select('p.virtuemart_product_id')
            ->where($db->quoteName('p.virtuemart_product_id') . ' > ' . $cursor)
            ->order($db->quoteName('p.virtuemart_product_id') . ' ASC');
        $db->setQuery($idQuery, 0, $maxItems);
        $batchIds = array_map('intval', $db->loadColumn() ?: []);

        if (empty($batchIds)) {
            return ['scanned' => 0, 'cursor' => $cursor, 'pages' => 0, 'chunks' => 0];
        }
        $idList = implode(',', $batchIds);


        // ---- Category path map: virtuemart_category_id => 'Parent > Child' ----
        $catPaths = [];
        if ($hasCategoryTree && $hasCategoryI18n) {
            // Newer VM stores the parent on #__virtuemart_categories; older VM
            // only has it in the #__virtuemart_category_categories link table.
            $catCols = array_keys($db->getTableColumns('#__virtuemart_categories'));
            $cq = $db->getQuery(true)
                ->select(['c.virtuemart_category_id', 'ci.category_name'])
                ->from($db->quoteName('#__virtuemart_categories', 'c'))
                ->join('LEFT', $db->quoteName($categoryI18nTable, 'ci')
                    . ' ON ci.virtuemart_category_id = c.virtuemart_category_id');
            if (in_array('category_parent_id', $catCols, true)) {
                $cq->select('c.category_parent_id');
            } elseif (in_array($prefix . 'virtuemart_category_categories', $tables)) {
                $cq->select('COALESCE(cc.category_parent_id, 0) AS category_parent_id')
                    ->join('LEFT', $db->quoteName('#__virtuemart_category_categories', 'cc')
                        . ' ON cc.category_child_id = c.virtuemart_category_id');
            } else {
                $cq->select('0 AS category_parent_id');
            }
            $db->setQuery($cq);
            $cats = $db->loadObjectList('virtuemart_category_id') ?: [];
            foreach ($cats as $catId => $cat) {
                $path   = [];
                $cur    = $cat;
                $safety = 0;
                while ($cur && $safety++ < 10) {
                    if (!empty($cur->category_name)) {
                        array_unshift($path, $cur->category_name);
                    }
                    $cur = $cats[$cur->category_parent_id] ?? null;
                }
                $catPaths[$catId] = implode(' > ', array_filter($path));
            }
        }

        // ---- Manufacturer map: virtuemart_manufacturer_id => name ----
        $manuMap = [];
        if ($hasManufacturers && $hasManuI18n) {
            $mq = $db->getQuery(true)
                ->select(['m.virtuemart_manufacturer_id', 'mi.mf_name'])
                ->from($db->quoteName('#__virtuemart_manufacturers', 'm'))
                ->join('LEFT', $db->quoteName($manuI18nTable, 'mi')
                    . ' ON mi.virtuemart_manufacturer_id = m.virtuemart_manufacturer_id');
            $db->setQuery($mq);
            foreach ($db->loadObjectList() ?: [] as $mf) {
                $manuMap[(int) $mf->virtuemart_manufacturer_id] = $mf->mf_name;
            }
        }

        // ---- Price map: virtuemart_product_id => ['label' => ..., 'text' => ...] ----
        // A product can have several price rows (per shopper group, per
        // quantity). Taking MIN() over all of them could quote a wholesale
        // price to every visitor, so prefer the row that applies to all
        // shopper groups, and say which currency the amount is in — a bare
        // number left the AI guessing the currency.
        $priceMap = [];
        if ($hasProductPrices) {
            $ppCols      = array_keys($db->getTableColumns('#__virtuemart_product_prices'));
            $hasGroupCol = in_array('virtuemart_shoppergroup_id', $ppCols, true);
            $hasOverride = in_array('override', $ppCols, true) && in_array('product_override_price', $ppCols, true);
            $hasCurrency = in_array('product_currency', $ppCols, true)
                && in_array($prefix . 'virtuemart_currencies', $tables)
                && in_array('currency_code_3', array_keys($db->getTableColumns('#__virtuemart_currencies')), true);

            // With tax/discount rules published, the stored amount is only the
            // base the shop calculates from, not what the visitor pays.
            $hasCalcRules = false;
            if (in_array($prefix . 'virtuemart_calcs', $tables)) {
                try {
                    $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__virtuemart_calcs')
                        . ' WHERE ' . $db->quoteName('published') . ' = 1');
                    $hasCalcRules = (int) $db->loadResult() > 0;
                } catch (\Exception $e) {
                    $hasCalcRules = false;
                }
            }

            $prq = $db->getQuery(true)
                ->select(['pp.virtuemart_product_id', 'pp.product_price'])
                ->from($db->quoteName('#__virtuemart_product_prices', 'pp'))
                ->where('pp.virtuemart_product_id IN (' . $idList . ')');
            if ($hasGroupCol) {
                $prq->select('COALESCE(pp.virtuemart_shoppergroup_id, 0) AS price_group');
            } else {
                $prq->select('0 AS price_group');
            }
            if ($hasOverride) {
                $prq->select(['pp.override AS price_override', 'pp.product_override_price']);
            }
            if ($hasCurrency) {
                $prq->select('cur.currency_code_3')
                    ->join('LEFT', $db->quoteName('#__virtuemart_currencies', 'cur')
                        . ' ON cur.virtuemart_currency_id = pp.product_currency');
            }
            // All-groups rows first, then cheapest.
            $prq->order('pp.virtuemart_product_id ASC, price_group ASC, pp.product_price ASC');
            $db->setQuery($prq);

            foreach ($db->loadObjectList() ?: [] as $pr) {
                $pid = (int) $pr->virtuemart_product_id;
                if (isset($priceMap[$pid])) {
                    continue;
                }

                $amount  = (float) $pr->product_price;
                $isFinal = !$hasCalcRules;
                if ($hasOverride && (int) ($pr->price_override ?? 0) === 1 && (float) ($pr->product_override_price ?? 0) > 0) {
                    // override = 1 replaces the final price outright
                    $amount  = (float) $pr->product_override_price;
                    $isFinal = true;
                }
                if ($amount <= 0) {
                    continue;
                }

                $currency = trim((string) ($pr->currency_code_3 ?? ''));
                $priceMap[$pid] = [
                    // Fallback only: at chat time this line is replaced by the price
                // VirtueMart calculates for the visitor (AiChatHelper::vmLivePrices).
                'label' => $isFinal ? 'Price' : 'Net price (excluding tax)',
                    'text'  => number_format($amount, 2, '.', '') . ($currency !== '' ? ' ' . $currency : ''),
                ];
            }
        }

        // ---- Custom fields map: virtuemart_product_id => [['name'=>..., 'value'=>...], ...] ----
        // Covers colour swatches, size selectors, and any other attribute type
        $customMap = [];
        if ($hasProductCustom && $hasCustom) {
            // Column names differ between VirtueMart versions:
            //   VM 3/4: customfield_value  |  VM 2: custom_value
            //   #__virtuemart_customs.field_type in all versions
            $pcfCols = array_keys($db->getTableColumns('#__virtuemart_product_customfields'));
            $cCols   = array_keys($db->getTableColumns('#__virtuemart_customs'));

            $valueCol = null;
            foreach (['customfield_value', 'custom_value'] as $candidate) {
                if (in_array($candidate, $pcfCols, true)) { $valueCol = $candidate; break; }
            }
            $typeCol = in_array('field_type', $cCols, true) ? 'field_type' : null;

            if ($valueCol !== null && in_array('custom_title', $cCols, true)) {
                $cufq = $db->getQuery(true)
                    ->select([
                        'pcf.virtuemart_product_id',
                        'c.custom_title',
                        $db->quoteName('pcf.' . $valueCol, 'cf_value'),
                    ])
                    ->from($db->quoteName('#__virtuemart_product_customfields', 'pcf'))
                    ->join('INNER', $db->quoteName('#__virtuemart_customs', 'c')
                        . ' ON c.virtuemart_custom_id = pcf.virtuemart_custom_id')
                    ->where($db->quoteName('pcf.' . $valueCol) . ' IS NOT NULL')
                    ->where($db->quoteName('pcf.' . $valueCol) . " != ''")
                    ->where('pcf.virtuemart_product_id IN (' . $idList . ')');

                if ($typeCol !== null) {
                    $cufq->select($db->quoteName('c.' . $typeCol, 'cf_type'));
                }
                if (in_array('published', $pcfCols, true)) {
                    $cufq->where($db->quoteName('pcf.published') . ' = 1');
                }
                if (in_array('published', $cCols, true)) {
                    $cufq->where($db->quoteName('c.published') . ' = 1');
                }
                if (in_array('admin_only', $cCols, true)) {
                    $cufq->where($db->quoteName('c.admin_only') . ' = 0');
                }

                // Types whose stored value is an ID or internal reference, not
                // shopper-readable text: M media, R related products, Z related
                // categories, A/G/C child-variant builders, E plugin.
                $skipTypes = ['M', 'R', 'Z', 'A', 'G', 'C', 'E'];

                $db->setQuery($cufq);
                foreach ($db->loadObjectList() ?: [] as $cf) {
                    $type = (string) ($cf->cf_type ?? '');
                    if ($type !== '' && in_array($type, $skipTypes, true)) continue;
                    $pid   = (int) $cf->virtuemart_product_id;
                    $title = trim(strip_tags((string) ($cf->custom_title ?? '')));
                    $val   = trim(strip_tags((string) ($cf->cf_value ?? '')));
                    if ($title === '' || $val === '') continue;
                    $customMap[$pid][] = ['name' => $title, 'value' => $val, 'type' => $type];
                }
            }
        }

        // ---- Product category link map: virtuemart_product_id => [cat_ids] ----
        $productCatMap = [];
        if ($hasProductCategory) {
            $pcq = $db->getQuery(true)
                ->select(['virtuemart_product_id', 'virtuemart_category_id'])
                ->from($db->quoteName('#__virtuemart_product_categories'))
                ->where($db->quoteName('virtuemart_product_id') . ' IN (' . $idList . ')');
            $db->setQuery($pcq);
            foreach ($db->loadObjectList() ?: [] as $pc) {
                $productCatMap[(int) $pc->virtuemart_product_id][] = (int) $pc->virtuemart_category_id;
            }
        }

        // ---- Product manufacturer link map: virtuemart_product_id => manufacturer_id ----
        // VM 3/4 link products to manufacturers through #__virtuemart_product_manufacturers;
        // there is no manufacturer column on #__virtuemart_products.
        $productManuMap = [];
        $productCols    = array_keys($db->getTableColumns('#__virtuemart_products'));
        if (in_array($prefix . 'virtuemart_product_manufacturers', $tables)) {
            $pmq = $db->getQuery(true)
                ->select(['virtuemart_product_id', 'virtuemart_manufacturer_id'])
                ->from($db->quoteName('#__virtuemart_product_manufacturers'))
                ->where($db->quoteName('virtuemart_product_id') . ' IN (' . $idList . ')');
            $db->setQuery($pmq);
            foreach ($db->loadObjectList() ?: [] as $pm) {
                $pmPid = (int) $pm->virtuemart_product_id;
                if (!isset($productManuMap[$pmPid])) {
                    $productManuMap[$pmPid] = (int) $pm->virtuemart_manufacturer_id;
                }
            }
        }

        // ---- Main product query ----
        // Only virtuemart_product_id is assumed; every other column is checked first.
        $pQuery = $db->getQuery(true)
            ->select('p.virtuemart_product_id')
            ->from($db->quoteName('#__virtuemart_products', 'p'))
            ->where('p.virtuemart_product_id IN (' . $idList . ')')
            ->order('p.virtuemart_product_id ASC');

        if (in_array('product_sku', $productCols, true)) {
            $pQuery->select('p.product_sku');
        }
        if (in_array('virtuemart_manufacturer_id', $productCols, true)) {
            $pQuery->select('p.virtuemart_manufacturer_id');
        }
        if (in_array('published', $productCols, true)) {
            $pQuery->where($db->quoteName('p.published') . ' = 1');
        }
        if (in_array('product_parent_id', $productCols, true)) {
            $pQuery->where('(' . $db->quoteName('p.product_parent_id') . ' = 0 OR '
                . $db->quoteName('p.product_parent_id') . ' IS NULL)');
        }

        if ($hasProductsI18n) {
            $piCols   = array_keys($db->getTableColumns($productsI18nTable));
            $piSelect = array_map(
                static fn (string $c): string => 'pi.' . $c,
                array_values(array_intersect(['product_name', 'product_s_desc', 'product_desc', 'slug'], $piCols))
            );
            if ($piSelect) {
                $pQuery->select($piSelect)
                    ->join('LEFT', $db->quoteName($productsI18nTable, 'pi')
                        . ' ON pi.virtuemart_product_id = p.virtuemart_product_id');
            }
        }

        $db->setQuery($pQuery);
        $products = $db->loadObjectList() ?: [];

        // Category filter
        $selectedCats = trim($source->categories ?? '');
        $filterCatIds = [];
        if (!empty($selectedCats) && $selectedCats !== '0') {
            $filterCatIds = array_filter(array_map('intval', explode(',', $selectedCats)));
        }

        $now         = Factory::getDate()->toSql();
        $totalChunks = 0;
        $pageCount   = 0;

        foreach ($products as $product) {
            $productId   = (int) $product->virtuemart_product_id;
            $productName = html_entity_decode(strip_tags($product->product_name ?? ''), ENT_QUOTES, 'UTF-8');
            if (empty(trim($productName))) continue;

            // Category filter: product must be in at least one of the selected categories
            if (!empty($filterCatIds)) {
                $prodCats = $productCatMap[$productId] ?? [];
                if (empty(array_intersect($filterCatIds, $prodCats))) continue;
            }

            // Build category label from first linked category
            $prodCatIds = $productCatMap[$productId] ?? [];
            $catLabel   = '';
            foreach ($prodCatIds as $pcid) {
                if (!empty($catPaths[$pcid])) { $catLabel = $catPaths[$pcid]; break; }
            }

            $fullTitle = !empty($catLabel) ? $catLabel . ' > ' . $productName : $productName;

            // Build structured text
            $parts = [];
            $parts[] = 'Product: ' . $productName;

            if (!empty($product->product_sku)) {
                $parts[] = 'SKU: ' . $product->product_sku;
            }
            if (!empty($catLabel)) {
                $parts[] = 'Category: ' . $catLabel;
            }

            $manuId = $productManuMap[$productId] ?? (int) ($product->virtuemart_manufacturer_id ?? 0);
            if ($manuId && isset($manuMap[$manuId])) {
                $parts[] = 'Brand: ' . $manuMap[$manuId];
            }

            $price = $priceMap[$productId] ?? null;
            if ($price !== null) {
                $parts[] = $price['label'] . ': ' . $price['text'];
            }

            // Lines repeated at the top of every continuation chunk.
            $chunkHeader = implode("\n", $parts);

            // Short description
            $sDesc = self::htmlToText((string) ($product->product_s_desc ?? ''));
            $sDesc = trim((string) preg_replace('/\s+/u', ' ', $sDesc));
            if (!empty($sDesc)) {
                $parts[] = 'Summary: ' . $sDesc;
            }

            // Full description
            $desc = self::htmlToText((string) ($product->product_desc ?? ''));
            if (!empty($desc)) {
                $parts[] = "\nDescription:\n" . $desc;
            }

            // Custom attributes (size, colour, material, etc.)
            $customs = $customMap[$productId] ?? [];
            if (!empty($customs)) {
                // Group by name so "Size: S, M, L, XL" appears as one line
                $grouped = [];
                foreach ($customs as $cf) {
                    $grouped[$cf['name']][] = $cf['value'];
                }
                $parts[] = "\nProduct options:";
                foreach ($grouped as $attrName => $attrValues) {
                    $parts[] = '  ' . $attrName . ': ' . implode(', ', array_unique($attrValues));
                }
            }

            $text = implode("\n", $parts);
            $text = trim($text);
            if (empty($text)) continue;

            $slug    = $product->slug ?? (string) $productId;
            // Stored non-SEF; AiChatHelper::resolveSourceUrl() routes it to a
            // SEF link with the right category and menu Itemid at chat time.
            $pageUrl = 'index.php?option=com_virtuemart&view=productdetails&virtuemart_product_id='
                . $productId;

            $page               = new \stdClass();
            $page->source_id    = $sourceId;
            $page->url          = $pageUrl;
            $page->title        = mb_substr($fullTitle, 0, 500, 'UTF-8');
            $page->content_hash = md5($text);
            $page->crawled      = $now;
            $db->insertObject('#__seaichat_kb_pages', $page, 'id');
            $pageId = (int) $page->id;
            $pageCount++;

            $chunks = self::chunkText($text, $chunkHeader);
            foreach ($chunks as $chunkIdx => $chunkText) {
                $keywords           = self::extractKeywords($chunkText . ' ' . $fullTitle);
                $chunk              = new \stdClass();
                $chunk->source_id   = $sourceId;
                $chunk->page_id     = $pageId;
                $chunk->page_title  = mb_substr($fullTitle, 0, 500, 'UTF-8');
                $chunk->page_url    = $pageUrl;
                $chunk->content     = $chunkText;
                $chunk->keywords    = $keywords;
                $chunk->chunk_index = $chunkIdx;
                $chunk->token_count = (int) (str_word_count($chunkText) * 1.3);
                $chunk->access      = 0;
                $db->insertObject('#__seaichat_kb_chunks', $chunk);
                $totalChunks++;
            }
        }

        return [
            'scanned' => count($batchIds),
            'cursor'  => (int) max($batchIds),
            'pages'   => $pageCount,
            'chunks'  => $totalChunks,
        ];
    }

    /**
     * Published parent products, the set a VirtueMart source is built from.
     * Shared by the batch reader and the progress total so they always agree.
     */
    private static function vmProductIdQuery($db, array $productCols)
    {
        $query = $db->getQuery(true)
            ->from($db->quoteName('#__virtuemart_products', 'p'));

        if (in_array('published', $productCols, true)) {
            $query->where($db->quoteName('p.published') . ' = 1');
        }
        if (in_array('product_parent_id', $productCols, true)) {
            $query->where('(' . $db->quoteName('p.product_parent_id') . ' = 0 OR '
                . $db->quoteName('p.product_parent_id') . ' IS NULL)');
        }

        return $query;
    }

    // ---------------------------------------------------------------------
    // Batched indexing
    //
    // A large source used to be indexed inside one HTTP request: delete the
    // whole index, load every item, insert chunk by chunk. On a big shop that
    // outlived the gateway timeout and left a half-built index behind.
    //
    // Now a run is split into steps that each finish in a few seconds:
    //   batchStart()   start or recover the requested run
    //   batchRun()     index the next items (repeat until done)
    //   batchFinish()  replace the live index and record the result atomically
    //
    // While a run is in progress its rows are stored under the NEGATIVE source
    // id. Search joins chunks to sources by id, so those rows are invisible and
    // the previous index keeps answering until the new one is complete. An
    // interrupted run therefore never damages the live index.
    // ---------------------------------------------------------------------

    /** Source types that are indexed in batches. */
    public const BATCH_SOURCE_TYPES = ['articles', 'virtuemart'];

    private const BATCH_IDLE_TIMEOUT = 900;

    private static function withSourceIndexLock(int $sourceId, callable $work): array
    {
        if ($sourceId < 1) {
            throw new \InvalidArgumentException('Invalid source ID.');
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $database = (string) Factory::getConfig()->get('db', '');
        $lockName = $db->quote(hash('sha256', 'seaichat_index|' . $database . '|' . $db->getPrefix() . '|' . $sourceId));
        $db->setQuery('SELECT GET_LOCK(' . $lockName . ', 2)');
        if ((int) $db->loadResult() !== 1) {
            throw new \RuntimeException('This source is being indexed. Try again after the current step.');
        }

        try {
            return $work($db);
        } finally {
            try {
                $db->setQuery('SELECT RELEASE_LOCK(' . $lockName . ')');
                $db->loadResult();
            } catch (\Throwable $e) {
                // A disconnected database session has already released its lock.
            }
        }
    }

    private static function withBatchTransaction(int $sourceId, string $runId, callable $work): array
    {
        if ($sourceId < 1 || !preg_match('/\A[0-9a-f]{32}\z/', $runId)) {
            throw new \InvalidArgumentException('Invalid source or indexing run. Reload the Knowledge Base page.');
        }

        return self::withSourceIndexLock($sourceId, static function ($db) use ($sourceId, $work): array {
            $db->transactionStart();
            try {
                $query = $db->getQuery(true)
                    ->select('*')
                    ->from($db->quoteName('#__seaichat_kb_sources'))
                    ->where($db->quoteName('id') . ' = ' . $sourceId);
                $db->setQuery((string) $query . ' FOR UPDATE');
                $source = $db->loadObject();

                if (!$source || !in_array($source->source_type, self::BATCH_SOURCE_TYPES, true)) {
                    throw new \RuntimeException('This source is unavailable for batch indexing.');
                }

                $result = $work($db, $source);
                $db->transactionCommit();

                return $result;
            } catch (\Throwable $e) {
                try {
                    $db->transactionRollback();
                } catch (\Throwable $rollbackError) {
                    // Preserve the original error if the database connection was lost.
                }
                throw $e;
            }
        });
    }

    private static function clearSourceRows($db, int $rowSourceId): void
    {
        foreach (['#__seaichat_kb_chunks', '#__seaichat_kb_pages'] as $table) {
            $db->setQuery('DELETE FROM ' . $db->quoteName($table)
                . ' WHERE ' . $db->quoteName('source_id') . ' = ' . $rowSourceId);
            $db->execute();
        }
    }

    /** Replace the live rows with staged rows inside the caller's transaction. */
    private static function replaceSourceIndexRows($db, int $sourceId): void
    {
        self::clearSourceRows($db, $sourceId);
        foreach (['#__seaichat_kb_pages', '#__seaichat_kb_chunks'] as $table) {
            $column = $db->quoteName('source_id');
            $db->setQuery('UPDATE ' . $db->quoteName($table) . ' SET ' . $column . ' = ' . $sourceId
                . ' WHERE ' . $column . ' = ' . (-$sourceId));
            $db->execute();
        }
    }

    private static function indexSourceSignature(object $source): string
    {
        $fields = ['source_type', 'title', 'url', 'categories', 'params', 'language', 'access', 'published'];
        $config = array_intersect_key(get_object_vars($source), array_flip($fields));

        return hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
    }

    private static function requireBatchRun(object $source, string $runId): array
    {
        $run = json_decode((string) ($source->reindex_run ?? ''), true);
        if (($run['id'] ?? '') !== $runId || ($run['state'] ?? '') === 'aborted') {
            throw new \RuntimeException('This indexing run is no longer active. Start a new run.');
        }
        if ($run['state'] !== 'complete') {
            if ($run['updated'] < time() - self::BATCH_IDLE_TIMEOUT) {
                throw new \RuntimeException('This indexing run expired. Start a new run.');
            }
            if ($run['signature'] !== self::indexSourceSignature($source)) {
                throw new \RuntimeException('Source settings changed during indexing. Start a new run.');
            }
        }

        return $run;
    }

    private static function storeBatchRun($db, int $sourceId, array $run, array $changes = []): void
    {
        $run['updated'] = time();
        $row = (object) ($changes + ['id' => $sourceId, 'reindex_run' => json_encode($run, JSON_THROW_ON_ERROR)]);
        $db->updateObject('#__seaichat_kb_sources', $row, 'id');
    }

    public static function batchStart(int $sourceId, string $runId, string $expectedType = ''): array
    {
        return self::withBatchTransaction($sourceId, $runId, static function ($db, $source) use ($sourceId, $runId, $expectedType): array {
            $type = (string) $source->source_type;
            if ($expectedType !== '' && $type !== $expectedType) {
                throw new \RuntimeException('Unexpected knowledge base source type.');
            }

            $run = json_decode((string) ($source->reindex_run ?? ''), true);
            if (($run['id'] ?? '') === $runId) {
                $run = self::requireBatchRun($source, $runId);

                return ['total' => $run['total'], 'type' => $type];
            }
            $signature = self::indexSourceSignature($source);
            if (in_array($run['state'] ?? '', ['running', 'ready'], true)
                && $run['updated'] >= time() - self::BATCH_IDLE_TIMEOUT && $run['signature'] === $signature) {
                throw new \RuntimeException('An indexing run for this source is already active.');
            }

            if ($type === 'virtuemart') {
                $productCols = array_keys($db->getTableColumns('#__virtuemart_products'));
                $countQuery = self::vmProductIdQuery($db, $productCols)->select('COUNT(*)');
            } else {
                $countQuery = self::articleBaseQuery($db, $source)->select('COUNT(*)');
            }
            $db->setQuery($countQuery);
            $total = (int) $db->loadResult();

            self::clearSourceRows($db, -$sourceId);
            self::storeBatchRun($db, $sourceId, [
                'id' => $runId,
                'state' => 'running',
                'signature' => $signature,
                'total' => $total,
                'cursor' => 0,
                'scanned' => 0,
                'pages' => 0,
                'chunks' => 0,
            ], ['crawl_status' => 'processing', 'crawl_error' => '']);

            return ['total' => $total, 'type' => $type];
        });
    }

    public static function batchRun(int $sourceId, string $runId, int $cursor, float $budgetSeconds = 8.0, int $perQuery = 100): array
    {
        return self::withBatchTransaction($sourceId, $runId, static function ($db, $source) use ($sourceId, $runId, $cursor, $budgetSeconds, $perQuery): array {
            $run = self::requireBatchRun($source, $runId);
            if ($cursor > $run['cursor']) {
                throw new \InvalidArgumentException('The indexing cursor is ahead of the stored progress.');
            }

            if ($run['state'] === 'running' && $cursor === $run['cursor']) {
                $started = microtime(true);
                do {
                    $batch = $source->source_type === 'virtuemart'
                        ? self::vmIndexBatch($db, $source, -$sourceId, $run['cursor'], $perQuery)
                        : self::articleIndexBatch($db, $source, -$sourceId, $run['cursor'], $perQuery);
                    $run['cursor'] = (int) $batch['cursor'];
                    $run['scanned'] += (int) $batch['scanned'];
                    $run['pages'] += (int) $batch['pages'];
                    $run['chunks'] += (int) $batch['chunks'];
                    if ((int) $batch['scanned'] < $perQuery) {
                        $run['state'] = 'ready';
                    }
                } while ($run['state'] === 'running' && microtime(true) - $started < $budgetSeconds);

                self::storeBatchRun($db, $sourceId, $run);
            }

            return ['cursor' => $run['cursor'], 'scanned' => $run['scanned'], 'done' => $run['state'] !== 'running'];
        });
    }

    public static function batchFinish(int $sourceId, string $runId): array
    {
        return self::withBatchTransaction($sourceId, $runId, static function ($db, $source) use ($sourceId, $runId): array {
            $run = self::requireBatchRun($source, $runId);
            if ($run['state'] === 'complete') {
                return ['done' => true, 'pages' => $run['pages'], 'chunks' => $run['chunks']];
            }
            if ($run['state'] !== 'ready') {
                throw new \RuntimeException('The new index is still being prepared.');
            }

            foreach (['pages', 'chunks'] as $kind) {
                $table = $db->quoteName('#__seaichat_kb_' . $kind);
                $db->setQuery('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $db->quoteName('source_id') . ' = ' . (-$sourceId));
                if ((int) $db->loadResult() !== $run[$kind]) {
                    throw new \RuntimeException('The staged index is incomplete. Start a new run.');
                }
            }

            self::replaceSourceIndexRows($db, $sourceId);
            $run['state'] = 'complete';
            self::storeBatchRun($db, $sourceId, $run, [
                'crawl_status' => 'complete',
                'last_crawled' => Factory::getDate()->toSql(),
                'page_count' => $run['pages'],
                'chunk_count' => $run['chunks'],
                'crawl_error' => '',
            ]);

            return ['done' => true, 'pages' => $run['pages'], 'chunks' => $run['chunks']];
        });
    }

    public static function batchAbort(int $sourceId, string $runId, string $message): void
    {
        self::withBatchTransaction($sourceId, $runId, static function ($db, $source) use ($sourceId, $runId, $message): array {
            $run = json_decode((string) ($source->reindex_run ?? ''), true);
            if (($run['id'] ?? '') === $runId && in_array($run['state'], ['running', 'ready'], true)) {
                self::clearSourceRows($db, -$sourceId);
                $run['state'] = 'aborted';
                self::storeBatchRun($db, $sourceId, $run, [
                    'crawl_status' => 'error',
                    'crawl_error' => mb_substr($message !== '' ? $message : 'Indexing was interrupted.', 0, 500, 'UTF-8'),
                ]);
            }

            return [];
        });
    }

    /** Shared by cron, CLI and the one-request administrator buttons. */
    private static function runBatchedFull(int $sourceId, string $expectedType): array
    {
        $runId = bin2hex(random_bytes(16));
        self::batchStart($sourceId, $runId, $expectedType);

        try {
            $cursor = 0;
            do {
                $progress = self::batchRun($sourceId, $runId, $cursor);
                $cursor = $progress['cursor'];
            } while (!$progress['done']);

            $result = self::batchFinish($sourceId, $runId);

            return ['pages' => $result['pages'], 'chunks' => $result['chunks']];
        } catch (\Throwable $e) {
            try {
                self::batchAbort($sourceId, $runId, $e->getMessage());
            } catch (\Throwable $abortError) {
                LogHelper::add('Could not discard staged index: ' . $abortError->getMessage());
            }
            throw $e;
        }
    }


    // ---------------------------------------------------------------------
    // Query analysis and ranking helpers for searchKnowledge()
    // ---------------------------------------------------------------------

    /**
     * Words that only wrap a request ("can you read the article X?", "peux-tu
     * lire l'article X ?"). They are dropped whenever the message also holds
     * a real topic word, but kept when they are all there is, so a search for
     * just "article" or "lire" still works. Without this, every such word was
     * counted as a missing term and pushed a correct page below the coverage
     * threshold, so "Mentions légales" worked but "Peux-tu lire l'article
     * Mentions légales ?" did not.
     */
    private static function searchFillerWords(): array
    {
        static $words = null;

        if ($words === null) {
            $list = [
                // English
                'read please could would can tell explain describe article articles page pages section text',
                // French
                'peux peut peuvent pouvez pouvons pourrais pourriez pourrait lire lis lisez ouvre ouvrir ouvrez'
                . ' dis dites donne donnez montre montrez explique expliquez afficher affiche parle parler'
                . ' article articles page pages texte contenu rubrique voudrais voudrions souhaite souhaiterais'
                . ' cherche chercher trouve trouver savoir sais savez connais connaissez',
                // German
                'kannst können könntest könnt lesen lies lest sag sagen erkläre erklär zeig zeige artikel seite seiten',
                // Spanish
                'puedes puede pueden podrías podría leer lee lea dime dinos explica muestra muéstrame artículo articulo artículos página pagina',
                // Italian
                'puoi può potresti potrebbe leggere leggi dimmi spiega mostra articolo articoli pagina',
                // Dutch
                'kun kunt kan lezen lees vertel uitleg toon artikel pagina',
                // Portuguese
                'pode podes poderia ler leia diga explique mostre artigo artigos página pagina',
            ];

            $words = [];
            foreach ($list as $chunk) {
                foreach (explode(' ', $chunk) as $w) {
                    if ($w !== '') {
                        $words[self::foldText($w)] = true;
                    }
                }
            }
        }

        return $words;
    }

    /**
     * Function words that carry no topic. Only a first filter — the ranking
     * also weights every term by how rare it is in the knowledge base, so a
     * common word in a language not listed here is discounted automatically.
     */
    private static function searchStopWords(): array
    {
        static $words = null;

        if ($words === null) {
            $lists = [
                // English
                'the a an is are was were be been being have has had do does did will would could should'
                . ' may might can shall to of in for on with at by from as into through during before after above'
                . ' below between and but or nor not so yet both either neither each every all any few more most'
                . ' other some such no only own same than too very just because if when where how what which who'
                . ' this that these those it its they them their we us our you your he she him her his'
                . ' me my about up out then also over tell know get got like want need find show'
                . ' give make made let see say said ask asked think use used much many well way look thing'
                . ' here there why please thanks thank hello hey',
                // Polish
                'jest są był była było były być będzie mam masz ma mamy macie mają czy jak jaki jaka jakie jakiego'
                . ' jakiej jakich jakim który która które których którym kto co gdzie kiedy dlaczego czemu ile'
                . ' ten tego tej tych tym tę tą to te tam tu tutaj nie tak oraz lub albo ale więc też także'
                . ' dla bez nad pod przed przez przy się sie jego jej ich mój moja moje nasz nasza nasze wasz wasza'
                . ' wasze pan pani państwo mnie mi nam was wam można mogę możesz może chcę chciałbym chciałabym'
                . ' proszę prosze dziękuję dzięki cześć witam bardzo tylko jeszcze już jeśli jeżeli'
                . ' gdy żeby aby coś ktoś jakiś jakaś jakieś wszystko wszystkie powiedz podaj pokaż potrzebuję szukam',
                // The lists below deliberately leave out words that mean something
                // in English (hat, van, war, heel, plus, son …) — a shop may sell them.
                // German
                'der das den dem des ein eine einen einem einer eines und oder aber nicht ist sind waren'
                . ' sein haben hatte wird werden kann können ich sie wir ihr mich mir dich dir uns euch'
                . ' mein dein unser wer wie wann warum welche welcher welches für mit von bei nach aus auf'
                . ' über unter auch noch nur sehr bitte danke hallo gibt',
                // French
                'les une des mais pas est sont était être avoir ont elle nous'
                . ' vous ils elles mon notre votre leur que qui quoi quel quelle quels quelles quand'
                . ' comment pourquoi avec sans sur sous dans cette ces aussi très bonjour merci',
                // Spanish
                'los las una unos unas del pero ser estar tiene tienen ella'
                . ' nosotros ustedes ellos nuestro que qué quién cuál cuáles dónde cuándo cómo por para'
                . ' con sobre este esta estos estas también muy más hola gracias',
                // Italian
                'gli uno una del della dei delle non sono essere avere hanno'
                . ' lui lei noi voi loro mio tuo suo nostro vostro che chi cosa quale quali quando'
                . ' perché per con senza questo questa questi queste anche molto più ciao grazie',
                // Dutch
                'het een maar niet zijn waren hebben heeft jij hij zij wij jullie mijn'
                . ' jouw onze wat wie waar wanneer waarom welke voor bij naar uit onder'
                . ' ook nog alleen graag bedankt hallo',
                // Portuguese
                'uma uns umas dos das mas não são ser estar tem têm ele ela'
                . ' nós vocês eles meu teu seu nosso que quem qual quais onde quando como porque por para com sem'
                . ' sobre em este esta estes estas também muito mais olá obrigado obrigada',
            ];

            $words = [];
            foreach ($lists as $list) {
                foreach (explode(' ', $list) as $w) {
                    if ($w !== '') {
                        $words[self::foldText($w)] = true;
                    }
                }
            }
        }

        return $words;
    }

    /**
     * Lower-case and strip Latin diacritics, so "platnosc" typed without Polish
     * characters still matches "płatność" (and the same for ä/é/ñ …). Other
     * scripts (Cyrillic, Greek, Arabic, CJK) pass through unchanged.
     */
    private static function foldText(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        if (!preg_match('/[^\x00-\x7F]/', $text)) {
            return $text;
        }

        static $map = null;
        if ($map === null) {
            $map = [
                'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
                'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a',
                'ç' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
                'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ě' => 'e', 'ē' => 'e', 'ė' => 'e',
                'ğ' => 'g', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'ı' => 'i',
                'ľ' => 'l', 'ĺ' => 'l', 'ñ' => 'n', 'ň' => 'n',
                'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ő' => 'o',
                'ř' => 'r', 'ŕ' => 'r', 'š' => 's', 'ş' => 's', 'ș' => 's', 'ß' => 'ss',
                'ť' => 't', 'ţ' => 't', 'ț' => 't',
                'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ů' => 'u', 'ű' => 'u', 'ū' => 'u',
                'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z', 'æ' => 'ae', 'œ' => 'oe',
            ];
        }

        return strtr($text, $map);
    }

    /**
     * Crude, language-neutral stem: drop the inflected ending of longer words
     * so "godzinach" finds "godziny" and "deliveries" finds "delivery". The
     * stem is only ever matched at the start of a word, and an exact match of
     * the full word always scores higher.
     */
    private static function stemTerm(string $word): string
    {
        $len = mb_strlen($word, 'UTF-8');

        if ($len >= 8) {
            $cut = 3;
        } elseif ($len >= 6) {
            $cut = 2;
        } elseif ($len === 5) {
            $cut = 1;
        } else {
            $cut = 0;
        }

        return $cut > 0 ? mb_substr($word, 0, $len - $cut, 'UTF-8') : $word;
    }

    /**
     * Break a visitor message into search terms.
     *
     * @return array<string, array{exact: string, stem: string, type: string, weight: float}>
     *               keyed by the folded term. type: word | id | num | cjk
     */
    private static function buildSearchTerms(string $text, float $weight): array
    {
        $terms = [];
        $text  = self::foldText(strip_tags($text));
        if (trim($text) === '') {
            return $terms;
        }

        $stop   = self::searchStopWords();
        $filler = self::searchFillerWords();
        $held   = []; // filler words, used only if nothing else is left
        $cjk  = '\x{4E00}-\x{9FFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}';

        // CJK has no spaces: use overlapping 2- and 3-character grams.
        if (preg_match_all('/[' . $cjk . ']+/u', $text, $runs)) {
            foreach ($runs[0] as $run) {
                $len = mb_strlen($run, 'UTF-8');
                if ($len === 1) {
                    $terms[$run] = ['exact' => $run, 'stem' => $run, 'type' => 'cjk', 'weight' => $weight];
                    continue;
                }
                for ($n = 3; $n >= 2; $n--) {
                    for ($p = 0; $p + $n <= $len; $p++) {
                        $gram = mb_substr($run, $p, $n, 'UTF-8');
                        if (!isset($terms[$gram])) {
                            $terms[$gram] = ['exact' => $gram, 'stem' => $gram, 'type' => 'cjk', 'weight' => $weight];
                        }
                    }
                }
            }
            $text = (string) preg_replace('/[' . $cjk . ']+/u', ' ', $text);
        }

        // Tokens keep inner - _ . / so product codes ("ab-123", "m8x1.25") stay whole.
        if (!preg_match_all('/[\p{L}\p{N}]+(?:[-_.\/][\p{L}\p{N}]+)*/u', $text, $m)) {
            return $terms;
        }

        foreach ($m[0] as $token) {
            $hasDigit = (bool) preg_match('/\d/', $token);

            if ($hasDigit) {
                if (mb_strlen($token, 'UTF-8') < 2 || isset($terms[$token])) {
                    continue;
                }
                $isNumber      = (bool) preg_match('/^\d+(?:[.,]\d+)?$/', $token);
                $terms[$token] = [
                    'exact'  => $token,
                    'stem'   => $token,
                    'type'   => $isNumber ? 'num' : 'id',
                    'weight' => $weight,
                ];
                continue;
            }

            $parts = preg_split('/[-_.\/]+/u', $token) ?: [];

            // "wi-fi", "e-mail": the parts are too short to search on their own,
            // so keep the compound as a single term. Not for "peux-tu",
            // "dis-moi", "est-ce": a stop/filler word plus a pronoun is not a
            // topic.
            if (count($parts) > 1 && !isset($terms[$token])) {
                $hasFunctionWord = false;
                foreach ($parts as $part) {
                    if (isset($stop[$part]) || isset($filler[$part])) {
                        $hasFunctionWord = true;
                        break;
                    }
                }
                if (!$hasFunctionWord) {
                    foreach ($parts as $part) {
                        if (mb_strlen($part, 'UTF-8') < 3) {
                            $terms[$token] = ['exact' => $token, 'stem' => $token, 'type' => 'id', 'weight' => $weight];
                            break;
                        }
                    }
                }
            }

            foreach ($parts as $word) {
                if (mb_strlen($word, 'UTF-8') < 3 || isset($stop[$word]) || isset($terms[$word])) {
                    continue;
                }
                if (isset($filler[$word])) {
                    $held[$word] = [
                        'exact'  => $word,
                        'stem'   => self::stemTerm($word),
                        'type'   => 'word',
                        'weight' => $weight,
                    ];
                    continue;
                }
                $terms[$word] = [
                    'exact'  => $word,
                    'stem'   => self::stemTerm($word),
                    'type'   => 'word',
                    'weight' => $weight,
                ];
            }
        }

        // Only filler words in the message ("read the article"): search on them.
        if (empty($terms)) {
            $terms = $held;
        }

        return $terms;
    }

    /**
     * How well one term matches a chunk: [quality 0..1, occurrences].
     * 1.0 whole word · 0.75 same word stem · 0.4 inside a longer word.
     */
    private static function matchTerm(array $term, string $haystack): array
    {
        $exact = preg_quote($term['exact'], '/');
        $edge  = '[\p{L}\p{N}]';

        if ($term['type'] === 'cjk') {
            $n = mb_substr_count($haystack, $term['exact'], 'UTF-8');

            return [$n > 0 ? 1.0 : 0.0, $n];
        }

        $n = (int) preg_match_all('/(?<!' . $edge . ')' . $exact . '(?!' . $edge . ')/u', $haystack);
        if ($n > 0) {
            return [1.0, $n];
        }

        // "24" must not match inside "2024".
        if ($term['type'] === 'num') {
            return [0.0, 0];
        }

        $stem = preg_quote($term['stem'], '/');
        $n    = (int) preg_match_all('/(?<!' . $edge . ')' . $stem . '/u', $haystack);
        if ($n > 0) {
            return [0.75, $n];
        }

        $n = mb_substr_count($haystack, $term['stem'], 'UTF-8');

        return [$n > 0 ? 0.4 : 0.0, $n];
    }
}
