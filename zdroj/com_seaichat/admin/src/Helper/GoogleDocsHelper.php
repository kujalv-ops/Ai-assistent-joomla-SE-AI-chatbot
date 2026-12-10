<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace SolarEclipse\Component\SeAiChat\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Google Docs / Sheets / Drive access for the "Google Docs & Sheets" knowledge
 * base source (v3.8.0).
 *
 * Two access methods:
 *
 *  - public   Documents shared as "Anyone with the link can view". Fetched
 *             through Google's public export URLs — no API keys, no Cloud
 *             project. Docs export as Markdown (plain-text fallback), Sheets
 *             as CSV, one tab per link.
 *
 *  - service  A Google Cloud service account (JSON key stored in the
 *             component settings). The admin shares documents or folders with
 *             the service account's email address. Uses the Drive API v3 and
 *             Sheets API v4 with a self-signed JWT (openssl, no Google SDK).
 *             Supports private documents, whole folders (recursive), every
 *             tab of a spreadsheet, Slides, and uploaded files (PDF, Word,
 *             Excel, ...) via DocumentTextExtractor.
 *
 * Everything that can fail in a way the admin can fix throws
 * GoogleDocsException with a message written for the admin.
 */
final class GoogleDocsHelper
{
    public const MIME_DOC      = 'application/vnd.google-apps.document';
    public const MIME_SHEET    = 'application/vnd.google-apps.spreadsheet';
    public const MIME_SLIDES   = 'application/vnd.google-apps.presentation';
    public const MIME_FOLDER   = 'application/vnd.google-apps.folder';
    public const MIME_SHORTCUT = 'application/vnd.google-apps.shortcut';

    /** OAuth scopes requested for the service account (read-only). */
    public const SCOPES = 'https://www.googleapis.com/auth/drive.readonly https://www.googleapis.com/auth/spreadsheets.readonly';

    /**
     * Version of the chunking/extraction format. Part of every document's
     * change signature, so bumping it makes the next reindex rebuild all
     * Google documents even if they are unchanged in Google.
     */
    public const INDEX_VERSION = 1;

    /** Component param that holds the service account JSON key. */
    public const PARAM_SA_JSON = 'aichat_google_sa_json';

    /** Hard limits so one source can never run away with the server. */
    public const MAX_FOLDER_DEPTH  = 5;
    public const MAX_FILES         = 1000;
    public const MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;
    public const MAX_SHEET_ROWS    = 50000;
    public const MAX_CELL_CHARS    = 2000;

    /** File extensions DocumentTextExtractor can read (uploaded Drive files). */
    public const EXTRACTABLE_EXTENSIONS = [
        'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'doc', 'rtf',
        'txt', 'md', 'markdown', 'csv', 'tsv', 'html', 'htm', 'xml', 'json',
    ];

    /**
     * Base URLs. Only ever changed by the test suite (see setEndpointsForTesting),
     * which points them at a local mock server.
     */
    private static array $endpoints = [
        'docs'   => 'https://docs.google.com',
        'drive'  => 'https://www.googleapis.com/drive/v3',
        'sheets' => 'https://sheets.googleapis.com/v4',
        'token'  => 'https://oauth2.googleapis.com/token',
    ];

    /** Allow plain http (test suite only). */
    private static bool $allowHttp = false;

    /** Access token cache: ['token' => string, 'expires' => int, 'email' => string] */
    private static ?array $tokenCache = null;

    /**
     * @internal Test suite only.
     */
    public static function setEndpointsForTesting(array $endpoints, bool $allowHttp = true): void
    {
        self::$endpoints  = array_merge(self::$endpoints, $endpoints);
        self::$allowHttp  = $allowHttp;
        self::$tokenCache = null;
    }

    // ---------------------------------------------------------------------
    // URL parsing
    // ---------------------------------------------------------------------

    /**
     * Parse a Google Docs / Sheets / Slides / Drive link.
     *
     * @return array|null  ['kind' => doc|sheet|slides|folder|file, 'id' => string, 'gid' => ?int]
     */
    public static function parseUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $gid = null;
        if (preg_match('/[#?&]gid=(\d+)/', $url, $g)) {
            $gid = (int) $g[1];
        }

        $patterns = [
            'doc'    => '#^https?://docs\.google\.com/document/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,})#i',
            'sheet'  => '#^https?://docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,})#i',
            'slides' => '#^https?://docs\.google\.com/presentation/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,})#i',
            'folder' => '#^https?://drive\.google\.com/(?:drive/)?(?:u/\d+/)?folders/([A-Za-z0-9_-]{10,})#i',
            'file'   => '#^https?://drive\.google\.com/(?:u/\d+/)?file/d/([A-Za-z0-9_-]{10,})#i',
        ];

        foreach ($patterns as $kind => $re) {
            if (preg_match($re, $url, $m)) {
                // "Publish to web" links (/d/e/2PACX-...) cannot be exported by id.
                if ($m[1] === 'e') {
                    return null;
                }
                return ['kind' => $kind, 'id' => $m[1], 'gid' => $kind === 'sheet' ? $gid : null];
            }
        }

        // drive.google.com/open?id=... and drive.google.com/drive/.../folders?id=...
        if (preg_match('#^https?://drive\.google\.com/.*[?&]id=([A-Za-z0-9_-]{10,})#i', $url, $m)) {
            return ['kind' => 'file', 'id' => $m[1], 'gid' => null];
        }

        return null;
    }

    /**
     * Parse the admin's list of links (one per line; commas and spaces also
     * accepted). Duplicates are removed.
     *
     * @return array ['valid' => array<array>, 'invalid' => string[]]
     */
    public static function parseUrlList(string $text): array
    {
        $valid   = [];
        $invalid = [];
        $seen    = [];

        $tokens = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $rawLine) {
            $rawLine = trim($rawLine);
            if ($rawLine === '' || $rawLine[0] === '#') {
                continue; // blank line or comment
            }
            foreach (preg_split('/[\s,]+/', $rawLine) ?: [] as $tok) {
                $tokens[] = $tok;
            }
        }

        foreach ($tokens as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parsed = self::parseUrl($line);
            if ($parsed === null) {
                $invalid[] = $line;
                continue;
            }
            $key = $parsed['id'] . '#' . ($parsed['gid'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key]      = true;
            $parsed['url']   = $line;
            $valid[]         = $parsed;
        }

        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * Link shown to chat visitors for a document.
     */
    public static function viewUrl(string $kind, string $id, ?int $gid = null): string
    {
        switch ($kind) {
            case 'doc':
                return 'https://docs.google.com/document/d/' . $id . '/edit';
            case 'sheet':
                return 'https://docs.google.com/spreadsheets/d/' . $id . '/edit' . ($gid !== null ? '#gid=' . $gid : '');
            case 'slides':
                return 'https://docs.google.com/presentation/d/' . $id . '/edit';
            default:
                return 'https://drive.google.com/file/d/' . $id . '/view';
        }
    }

    // ---------------------------------------------------------------------
    // Public-link access
    // ---------------------------------------------------------------------

    /**
     * Fetch a Google Doc shared as "Anyone with the link".
     *
     * @return array ['title' => string, 'text' => string]
     */
    public static function fetchPublicDoc(string $id): array
    {
        $base = self::$endpoints['docs'] . '/document/d/' . rawurlencode($id) . '/export?format=';

        $res = self::httpRequest('GET', $base . 'md');
        if ($res['status'] !== 200 || self::isHtmlResponse($res)) {
            // Older exports / edge cases: fall back to plain text before
            // deciding the document is inaccessible.
            $txt = self::httpRequest('GET', $base . 'txt');
            if ($txt['status'] === 200 && !self::isHtmlResponse($txt)) {
                $res = $txt;
            }
        }

        self::assertPublicResponse($res, 'document');

        $title = self::filenameFromDisposition($res['headers']['content-disposition'] ?? '') ?? '';
        $title = preg_replace('/\.(md|txt)$/i', '', $title);

        return [
            'title' => $title !== '' ? $title : 'Google Doc ' . substr($id, 0, 8),
            'text'  => self::cleanMarkdown(self::toUtf8($res['body'])),
        ];
    }

    /**
     * Fetch one tab of a Google Sheet shared as "Anyone with the link".
     *
     * @return array ['title' => string, 'rows' => array<array<string>>]
     */
    public static function fetchPublicSheet(string $id, ?int $gid): array
    {
        $url = self::$endpoints['docs'] . '/spreadsheets/d/' . rawurlencode($id) . '/export?format=csv';
        if ($gid !== null) {
            $url .= '&gid=' . $gid;
        }

        $res = self::httpRequest('GET', $url);
        self::assertPublicResponse($res, 'spreadsheet');

        $title = self::filenameFromDisposition($res['headers']['content-disposition'] ?? '') ?? '';
        $title = preg_replace('/\.csv$/i', '', $title);

        return [
            'title' => $title !== '' ? $title : 'Google Sheet ' . substr($id, 0, 8),
            'rows'  => self::parseCsv(self::toUtf8($res['body'])),
        ];
    }

    private static function assertPublicResponse(array $res, string $what): void
    {
        $status = $res['status'];
        $final  = strtolower($res['effective_url'] ?? '');

        if ($status === 0) {
            throw new GoogleDocsException('Could not connect to Google: ' . ($res['error'] ?: 'no response') . '. Check the server can make outgoing HTTPS requests.');
        }
        if ($status === 404) {
            throw new GoogleDocsException('Google says this ' . $what . ' does not exist. Check the link is correct.');
        }
        if ($status === 401 || $status === 403
            || strpos($final, 'accounts.google.com') !== false
            || strpos($final, 'servicelogin') !== false
            || ($status === 200 && self::isHtmlResponse($res))) {
            throw new GoogleDocsException(
                'This ' . $what . ' is not shared publicly. In Google, click Share and set General access to '
                . '"Anyone with the link" (Viewer), or switch this source to the service account access method.'
            );
        }
        if ($status === 429) {
            throw new GoogleDocsException('Google is rate-limiting requests (HTTP 429). Try again in a few minutes.');
        }
        if ($status !== 200) {
            throw new GoogleDocsException('Google returned HTTP ' . $status . ' for this ' . $what . '.');
        }
    }

    private static function isHtmlResponse(array $res): bool
    {
        return stripos($res['headers']['content-type'] ?? '', 'text/html') !== false;
    }

    // ---------------------------------------------------------------------
    // Service account
    // ---------------------------------------------------------------------

    /**
     * Validate a service account JSON key.
     *
     * @return array  The decoded key (only the fields we use).
     */
    public static function parseServiceAccountJson(string $json): array
    {
        $data = json_decode(trim($json), true);

        if (!is_array($data)) {
            throw new GoogleDocsException('That is not valid JSON. Paste the whole contents of the key file you downloaded from Google Cloud.');
        }
        if (($data['type'] ?? '') !== 'service_account') {
            throw new GoogleDocsException('This JSON is not a service account key (its "type" is not "service_account"). In Google Cloud, create a key under IAM & Admin → Service Accounts → Keys.');
        }
        if (empty($data['client_email']) || !filter_var($data['client_email'], FILTER_VALIDATE_EMAIL)) {
            throw new GoogleDocsException('The key has no valid "client_email".');
        }
        if (empty($data['private_key']) || strpos((string) $data['private_key'], 'PRIVATE KEY') === false) {
            throw new GoogleDocsException('The key has no "private_key".');
        }
        if (!function_exists('openssl_pkey_get_private')) {
            throw new GoogleDocsException('The PHP OpenSSL extension is required for service account access. Ask your host to enable it.');
        }
        if (openssl_pkey_get_private((string) $data['private_key']) === false) {
            throw new GoogleDocsException('The private key in this JSON could not be read. Download a fresh key from Google Cloud.');
        }

        return [
            'type'           => 'service_account',
            'project_id'     => (string) ($data['project_id'] ?? ''),
            'private_key_id' => (string) ($data['private_key_id'] ?? ''),
            'private_key'    => (string) $data['private_key'],
            'client_email'   => (string) $data['client_email'],
            'client_id'      => (string) ($data['client_id'] ?? ''),
        ];
    }

    /**
     * The service account key stored in the component settings, or null.
     */
    public static function getStoredServiceAccount(): ?array
    {
        try {
            $db = \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
            $q  = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($q);
            $params = json_decode((string) $db->loadResult(), true) ?: [];
        } catch (\Throwable $e) {
            return null;
        }

        $json = trim((string) ($params[self::PARAM_SA_JSON] ?? ''));
        if ($json === '') {
            return null;
        }

        try {
            return self::parseServiceAccountJson($json);
        } catch (GoogleDocsException $e) {
            return null;
        }
    }

    /**
     * Build the signed JWT used to request an access token.
     */
    public static function buildJwt(array $sa, int $now): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        if (!empty($sa['private_key_id'])) {
            $header['kid'] = $sa['private_key_id'];
        }
        $claims = [
            'iss'   => $sa['client_email'],
            'scope' => self::SCOPES,
            'aud'   => self::$endpoints['token'],
            'iat'   => $now,
            'exp'   => $now + 3600,
        ];

        $input = self::b64url((string) json_encode($header)) . '.' . self::b64url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

        $key = openssl_pkey_get_private($sa['private_key']);
        if ($key === false || !openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GoogleDocsException('Could not sign the Google login request with the service account key.');
        }

        return $input . '.' . self::b64url($signature);
    }

    /**
     * Exchange the JWT for an OAuth access token (cached for the request).
     */
    public static function getAccessToken(array $sa): string
    {
        if (self::$tokenCache !== null
            && self::$tokenCache['email'] === $sa['client_email']
            && self::$tokenCache['expires'] > time() + 60) {
            return self::$tokenCache['token'];
        }

        $res = self::httpRequest('POST', self::$endpoints['token'], [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => self::buildJwt($sa, time()),
        ]));

        if ($res['status'] === 0) {
            throw new GoogleDocsException('Could not connect to Google: ' . ($res['error'] ?: 'no response') . '. Check the server can make outgoing HTTPS requests.');
        }

        $data = json_decode($res['body'], true) ?: [];

        if ($res['status'] !== 200 || empty($data['access_token'])) {
            $err  = (string) ($data['error'] ?? '');
            $desc = (string) ($data['error_description'] ?? '');
            if ($err === 'invalid_grant' && stripos($desc, 'signature') !== false) {
                $msg = 'Google rejected the service account key (invalid signature). The key may have been deleted in Google Cloud — create a new key and paste it into Settings.';
            } elseif ($err === 'invalid_grant' && (stripos($desc, 'time') !== false || stripos($desc, 'iat') !== false || stripos($desc, 'exp') !== false)) {
                $msg = 'Google rejected the login because this server\'s clock is wrong. Ask your host to sync the server time (NTP).';
            } elseif ($err === 'invalid_grant' || $err === 'invalid_client' || $err === 'unauthorized_client') {
                $msg = 'Google rejected the service account key (' . ($desc ?: $err) . '). Check the key has not been deleted or disabled in Google Cloud.';
            } else {
                $msg = 'Google login failed (HTTP ' . $res['status'] . ($desc || $err ? ': ' . ($desc ?: $err) : '') . ').';
            }
            throw new GoogleDocsException($msg);
        }

        self::$tokenCache = [
            'token'   => (string) $data['access_token'],
            'expires' => time() + (int) ($data['expires_in'] ?? 3600),
            'email'   => $sa['client_email'],
        ];

        return self::$tokenCache['token'];
    }

    /**
     * Drive API: file metadata.
     */
    public static function apiGetFile(string $token, string $id, array $sa): array
    {
        $url = self::$endpoints['drive'] . '/files/' . rawurlencode($id) . '?' . http_build_query([
            'fields'            => 'id,name,mimeType,modifiedTime,size,webViewLink,trashed,shortcutDetails',
            'supportsAllDrives' => 'true',
        ]);

        $file = self::apiJson($url, $token, $sa, 'file');

        if (($file['mimeType'] ?? '') === self::MIME_SHORTCUT && !empty($file['shortcutDetails']['targetId'])) {
            return self::apiGetFile($token, (string) $file['shortcutDetails']['targetId'], $sa);
        }

        return $file;
    }

    /**
     * Drive API: every file inside a folder, recursing into subfolders.
     * Shortcuts are resolved to their targets. Folders themselves are not returned.
     */
    public static function apiListFolder(string $token, string $folderId, array $sa, int $depth = 0, array &$seenFolders = []): array
    {
        if ($depth > self::MAX_FOLDER_DEPTH || isset($seenFolders[$folderId])) {
            return [];
        }
        $seenFolders[$folderId] = true;

        $files     = [];
        $pageToken = null;

        do {
            $query = [
                'q'                         => "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $folderId) . "' in parents and trashed = false",
                'fields'                    => 'nextPageToken,files(id,name,mimeType,modifiedTime,size,webViewLink,shortcutDetails)',
                'pageSize'                  => 1000,
                'supportsAllDrives'         => 'true',
                'includeItemsFromAllDrives' => 'true',
            ];
            if ($pageToken) {
                $query['pageToken'] = $pageToken;
            }

            $data      = self::apiJson(self::$endpoints['drive'] . '/files?' . http_build_query($query), $token, $sa, 'folder');
            $pageToken = $data['nextPageToken'] ?? null;

            foreach ($data['files'] ?? [] as $f) {
                if (($f['mimeType'] ?? '') === self::MIME_SHORTCUT) {
                    $targetId = (string) ($f['shortcutDetails']['targetId'] ?? '');
                    if ($targetId === '') {
                        continue;
                    }
                    try {
                        $f = self::apiGetFile($token, $targetId, $sa);
                    } catch (GoogleDocsException $e) {
                        continue; // shortcut to something the account can't see
                    }
                }

                if (($f['mimeType'] ?? '') === self::MIME_FOLDER) {
                    $files = array_merge($files, self::apiListFolder($token, (string) $f['id'], $sa, $depth + 1, $seenFolders));
                } else {
                    $files[] = $f;
                }

                if (count($files) >= self::MAX_FILES) {
                    return array_slice($files, 0, self::MAX_FILES);
                }
            }
        } while ($pageToken);

        return $files;
    }

    /**
     * Drive API: export a Google Docs/Slides file to a text format.
     */
    public static function apiExport(string $token, string $id, string $mime, array $sa): string
    {
        $url = self::$endpoints['drive'] . '/files/' . rawurlencode($id) . '/export?' . http_build_query(['mimeType' => $mime]);
        $res = self::httpRequest('GET', $url, ['Authorization: Bearer ' . $token]);
        self::assertApiResponse($res, $sa, 'file');

        return self::toUtf8($res['body']);
    }

    /**
     * Drive API: download an uploaded (non-Google) file.
     */
    public static function apiDownload(string $token, string $id, array $sa): string
    {
        $url = self::$endpoints['drive'] . '/files/' . rawurlencode($id) . '?' . http_build_query([
            'alt'               => 'media',
            'supportsAllDrives' => 'true',
        ]);
        $res = self::httpRequest('GET', $url, ['Authorization: Bearer ' . $token]);
        self::assertApiResponse($res, $sa, 'file');

        return $res['body'];
    }

    /**
     * Sheets API: every visible grid tab with formatted cell values.
     *
     * @return array ['title' => string, 'tabs' => array<['id' => int, 'title' => string, 'rows' => array]>]
     */
    public static function apiSheetValues(string $token, string $id, array $sa): array
    {
        $metaUrl = self::$endpoints['sheets'] . '/spreadsheets/' . rawurlencode($id) . '?' . http_build_query([
            'fields' => 'properties.title,sheets.properties(sheetId,title,hidden,sheetType)',
        ]);
        $meta = self::apiJson($metaUrl, $token, $sa, 'spreadsheet', 'Sheets');

        $tabs = [];
        foreach ($meta['sheets'] ?? [] as $sheet) {
            $p = $sheet['properties'] ?? [];
            if (!empty($p['hidden']) || (($p['sheetType'] ?? 'GRID') !== 'GRID')) {
                continue;
            }
            $tabs[] = ['id' => (int) ($p['sheetId'] ?? 0), 'title' => (string) ($p['title'] ?? 'Sheet')];
        }

        if (!empty($tabs)) {
            $query = 'valueRenderOption=FORMATTED_VALUE&majorDimension=ROWS';
            foreach ($tabs as $t) {
                $query .= '&ranges=' . rawurlencode("'" . str_replace("'", "''", $t['title']) . "'");
            }
            $values = self::apiJson(
                self::$endpoints['sheets'] . '/spreadsheets/' . rawurlencode($id) . '/values:batchGet?' . $query,
                $token,
                $sa,
                'spreadsheet',
                'Sheets'
            );

            foreach ($values['valueRanges'] ?? [] as $i => $vr) {
                if (!isset($tabs[$i])) {
                    break;
                }
                $rows = [];
                foreach ($vr['values'] ?? [] as $row) {
                    $rows[] = array_map(static fn($c) => is_scalar($c) ? (string) $c : '', (array) $row);
                    if (count($rows) >= self::MAX_SHEET_ROWS) {
                        break;
                    }
                }
                $tabs[$i]['rows'] = $rows;
            }
        }

        foreach ($tabs as $i => $t) {
            $tabs[$i]['rows'] = $t['rows'] ?? [];
        }

        return ['title' => (string) ($meta['properties']['title'] ?? ''), 'tabs' => $tabs];
    }

    private static function apiJson(string $url, string $token, array $sa, string $what, string $api = 'Drive'): array
    {
        $res = self::httpRequest('GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json']);
        self::assertApiResponse($res, $sa, $what, $api);

        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new GoogleDocsException('Google returned an unreadable response for this ' . $what . '.');
        }

        return $data;
    }

    private static function assertApiResponse(array $res, array $sa, string $what, string $api = 'Drive'): void
    {
        $status = $res['status'];
        if ($status === 200) {
            return;
        }
        if ($status === 0) {
            throw new GoogleDocsException('Could not connect to Google: ' . ($res['error'] ?: 'no response') . '. Check the server can make outgoing HTTPS requests.');
        }

        $data    = json_decode($res['body'], true) ?: [];
        $err     = $data['error'] ?? [];
        $message = is_array($err) ? (string) ($err['message'] ?? '') : (string) $err;
        $reasons = [];
        if (is_array($err)) {
            foreach ($err['errors'] ?? [] as $e) {
                $reasons[] = (string) ($e['reason'] ?? '');
            }
            foreach ($err['details'] ?? [] as $d) {
                $reasons[] = (string) ($d['reason'] ?? '');
            }
            $reasons[] = (string) ($err['status'] ?? '');
        }
        $reasonStr = strtolower(implode(' ', $reasons) . ' ' . $message);
        $email     = $sa['client_email'] ?? 'the service account';

        if (strpos($reasonStr, 'accessnotconfigured') !== false || strpos($reasonStr, 'service_disabled') !== false
            || strpos($reasonStr, 'has not been used in project') !== false) {
            throw new GoogleDocsException(
                'The Google ' . $api . ' API is not enabled for your Google Cloud project. In Google Cloud, open APIs & Services → Library, '
                . 'enable the "Google ' . $api . ' API", wait a few minutes and try again.'
            );
        }
        if (strpos($reasonStr, 'exportsizelimitexceeded') !== false) {
            throw new GoogleDocsException('This ' . $what . ' is too large for Google to export (over 10 MB). Split it into smaller documents.');
        }
        if ($status === 404 || strpos($reasonStr, 'notfound') !== false) {
            throw new GoogleDocsException('Google can\'t find this ' . $what . ', or it is not shared with ' . $email . '. Share it with that address (Viewer is enough).');
        }
        if ($status === 403 && (strpos($reasonStr, 'insufficientfilepermissions') !== false || strpos($reasonStr, 'permission') !== false || strpos($reasonStr, 'forbidden') !== false)) {
            throw new GoogleDocsException('This ' . $what . ' is not shared with ' . $email . '. Share it with that address (Viewer is enough).');
        }
        if ($status === 401) {
            self::$tokenCache = null;
            throw new GoogleDocsException('Google rejected the service account login. Re-save the service account key in Settings and try again.');
        }
        if ($status === 429 || strpos($reasonStr, 'ratelimit') !== false || strpos($reasonStr, 'quota') !== false) {
            throw new GoogleDocsException('Google is rate-limiting requests. Try again in a few minutes.');
        }

        throw new GoogleDocsException('Google ' . $api . ' API error (HTTP ' . $status . ($message !== '' ? ': ' . $message : '') . ').');
    }

    // ---------------------------------------------------------------------
    // Text utilities
    // ---------------------------------------------------------------------

    /**
     * Google's Markdown export embeds images as base64 data URIs, which can be
     * megabytes of noise. Strip them, and tidy the whitespace.
     */
    public static function cleanMarkdown(string $md): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", $md);

        // Reference-style image definitions: [image1]: <data:image/png;base64,...>
        $md = (string) preg_replace('/^\s*\[[^\]\n]*\]:\s*<?data:[^\n]*$/mi', '', $md);
        // Inline images: ![alt](data:...) and ![alt](https://...)
        $md = (string) preg_replace('/!\[[^\]\n]*\]\((?:[^()\s]|\([^()\s]*\))*\)/', '', $md);
        // Reference image uses: ![][image1]
        $md = (string) preg_replace('/!\[[^\]\n]*\]\[[^\]\n]*\]/', '', $md);
        // Any stray data URI
        $md = (string) preg_replace('#data:[a-z]+/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]+#i', '', $md);
        // Google escapes lots of punctuation in its Markdown (\-, \., \#...)
        $md = (string) preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!|>~])/', '$1', $md);

        $md = (string) preg_replace("/[ \t]+\n/", "\n", $md);
        $md = (string) preg_replace("/\n{3,}/", "\n\n", $md);

        return trim($md);
    }

    /**
     * Parse CSV text into rows of strings. Handles quoted fields, embedded
     * newlines and a UTF-8 BOM.
     */
    public static function parseCsv(string $csv): array
    {
        if (strncmp($csv, "\xEF\xBB\xBF", 3) === 0) {
            $csv = substr($csv, 3);
        }

        $rows = [];
        $fh   = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);

        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($row === [null]) {
                $rows[] = [];
                continue;
            }
            $rows[] = array_map(static fn($c) => (string) $c, $row);
            if (count($rows) >= self::MAX_SHEET_ROWS) {
                break;
            }
        }
        fclose($fh);

        return $rows;
    }

    /**
     * Turn spreadsheet rows into search-friendly text chunks.
     *
     * The first non-empty row is taken as the column headers. Each data row is
     * written as "Header: value; Header: value" (empty cells skipped) so every
     * chunk is self-describing — the AI sees which column a number belongs to,
     * and full-text search can match a question to a row by its labels. Rows
     * are grouped into chunks of roughly $maxWords words; each chunk starts
     * with the tab name and column list.
     *
     * @return string[]
     */
    public static function rowsToChunks(array $rows, string $tabTitle, int $maxWords = 600): array
    {
        // Find the header row (first row with any content)
        $headers  = null;
        $dataRows = [];
        foreach ($rows as $row) {
            $row = array_map(static fn($c) => self::cleanCell((string) $c), (array) $row);
            if (implode('', $row) === '') {
                continue;
            }
            if ($headers === null) {
                $headers = $row;
                continue;
            }
            $dataRows[] = $row;
        }

        if ($headers === null) {
            return [];
        }

        // A single-row sheet: the "header" row is the only content
        if (empty($dataRows)) {
            return [trim($tabTitle . ': ' . implode('; ', array_filter($headers, static fn($h) => $h !== '')))];
        }

        $width = max(count($headers), ...array_map('count', $dataRows));
        for ($i = 0; $i < $width; $i++) {
            if (!isset($headers[$i]) || $headers[$i] === '') {
                $headers[$i] = 'Column ' . self::columnLetter($i);
            }
        }

        $preamble      = 'Sheet: ' . $tabTitle . '. Columns: ' . implode(', ', array_slice($headers, 0, $width)) . '.';
        $preambleWords = self::wordCount($preamble);

        $chunks  = [];
        $current = [];
        $words   = $preambleWords;

        foreach ($dataRows as $row) {
            $parts = [];
            foreach ($row as $i => $value) {
                if ($value === '') {
                    continue;
                }
                $parts[] = $headers[$i] . ': ' . $value;
            }
            if (empty($parts)) {
                continue;
            }
            $line      = implode('; ', $parts);
            $lineWords = self::wordCount($line);

            if (!empty($current) && $words + $lineWords > $maxWords) {
                $chunks[] = $preamble . "\n" . implode("\n", $current);
                $current  = [];
                $words    = $preambleWords;
            }
            $current[] = $line;
            $words    += $lineWords;
        }

        if (!empty($current)) {
            $chunks[] = $preamble . "\n" . implode("\n", $current);
        }

        return $chunks;
    }

    private static function cleanCell(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value, 'UTF-8') > self::MAX_CELL_CHARS) {
            $value = mb_substr($value, 0, self::MAX_CELL_CHARS, 'UTF-8') . '…';
        }
        return $value;
    }

    private static function columnLetter(int $index): string
    {
        $letters = '';
        $index++;
        while ($index > 0) {
            $mod     = ($index - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $index   = intdiv($index - 1, 26);
        }
        return $letters;
    }

    private static function wordCount(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * Title from a Content-Disposition header (RFC 5987 filename* preferred).
     */
    public static function filenameFromDisposition(string $header): ?string
    {
        if ($header === '') {
            return null;
        }
        if (preg_match("/filename\\*\\s*=\\s*([^']*)'[^']*'([^;]+)/i", $header, $m)) {
            $name = rawurldecode(trim($m[2], " \t\""));
            $enc  = strtoupper(trim($m[1]));
            if ($enc !== '' && $enc !== 'UTF-8' && function_exists('mb_convert_encoding')) {
                $name = (string) mb_convert_encoding($name, 'UTF-8', $enc);
            }
            return trim($name) !== '' ? trim($name) : null;
        }
        if (preg_match('/filename\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/i', $header, $m)
            || preg_match('/filename\s*=\s*([^;]+)/i', $header, $m)) {
            $name = trim(stripcslashes($m[1]));
            return $name !== '' ? $name : null;
        }
        return null;
    }

    /**
     * Convert an RFC 3339 time (Drive modifiedTime) to SQL datetime (UTC).
     */
    public static function toSqlDate(?string $rfc3339): ?string
    {
        if (empty($rfc3339)) {
            return null;
        }
        $ts = strtotime($rfc3339);
        return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    private static function toUtf8(string $text): string
    {
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        return $text;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    // ---------------------------------------------------------------------
    // HTTP
    // ---------------------------------------------------------------------

    /**
     * Minimal cURL wrapper: follows redirects (HTTPS only), caps the body size.
     *
     * @return array ['status' => int, 'body' => string, 'headers' => array<lowercase => string>,
     *                'effective_url' => string, 'error' => string]
     */
    private static function httpRequest(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (!function_exists('curl_init')) {
            throw new GoogleDocsException('The PHP cURL extension is required. Ask your host to enable it.');
        }

        $respHeaders = [];
        $respBody    = '';
        $tooBig      = false;

        $ch = curl_init($url);
        $protocols = self::$allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS;

        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_HTTPHEADER     => array_merge(['User-Agent: SE-AI-Chatbot/3.8 (+Joomla)'], $headers),
            CURLOPT_ENCODING       => '',
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$respHeaders) {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+\d+#', $line)) {
                    $respHeaders = []; // new response after a redirect
                } elseif (strpos($line, ':') !== false) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION  => static function ($ch, $chunk) use (&$respBody, &$tooBig) {
                if (strlen($respBody) + strlen($chunk) > self::MAX_DOWNLOAD_BYTES) {
                    $tooBig = true;
                    return 0; // abort transfer
                }
                $respBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR]       = self::$allowHttp ? 'https,http' : 'https';
            $opts[CURLOPT_REDIR_PROTOCOLS_STR] = self::$allowHttp ? 'https,http' : 'https';
        } else {
            $opts[CURLOPT_PROTOCOLS]       = $protocols;
            $opts[CURLOPT_REDIR_PROTOCOLS] = $protocols;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);

        curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effUrl   = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error    = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($tooBig) {
            throw new GoogleDocsException('This file is larger than ' . (int) (self::MAX_DOWNLOAD_BYTES / 1048576) . ' MB and was skipped.');
        }

        return [
            'status'        => $status,
            'body'          => $respBody,
            'headers'       => $respHeaders,
            'effective_url' => $effUrl,
            'error'         => $error,
        ];
    }
}
