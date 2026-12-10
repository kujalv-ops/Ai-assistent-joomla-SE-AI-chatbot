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
 * Zero-dependency, pure-PHP plain-text extractor for common document formats.
 * No shell_exec, no exec, no system calls. No Composer packages required.
 *
 * Supported formats
 * -----------------
 * PDF        : Pure-PHP cross-reference + stream parser with FlateDecode (and ASCII85+Flate, v3.8.0)
 * DOCX       : ZIP+XML (Office Open XML) via ZipArchive
 * XLSX       : ZIP+XML shared strings via ZipArchive
 * PPTX       : ZIP+XML slide text via ZipArchive
 * ODT/ODS/ODP: ZIP+XML (OpenDocument) via ZipArchive
 * DOC        : Best-effort printable-run extraction from raw binary
 * RTF        : Pure-PHP control-word stripper
 * TXT/MD/CSV : Direct read
 * HTML/HTM   : strip_tags
 * XML        : strip_tags
 * JSON       : Recursive value concatenation
 * Everything else: returns '' (caller skips or uses metadata only)
 */
class DocumentTextExtractor
{
    /** Maximum bytes read from any single file (16 MB). */
    private const MAX_BYTES = 16 * 1024 * 1024;

    /** Maximum characters returned after extraction. */
    private const MAX_CHARS = 200000;

    /**
     * Extract plain text from a file on disk.
     *
     * @param  string $filePath  Absolute path to the file.
     * @return string            Plain text, or '' if unsupported / unreadable.
     */
    public static function extract(string $filePath): string
    {
        if (!\is_file($filePath) || !\is_readable($filePath)) {
            return '';
        }

        $ext = \strtolower(\ltrim((string)\strrchr(\basename($filePath), '.'), '.'));

        switch ($ext) {
            case 'pdf':
                $text = self::extractPdf($filePath); break;
            case 'docx':
                $text = self::extractOoxml($filePath, 'word/document.xml', ['w:t', 'w:delText']); break;
            case 'xlsx':
                $text = self::extractOoxml($filePath, 'xl/sharedStrings.xml', ['t', 'si']); break;
            case 'pptx':
                $text = self::extractOoxmlGlob($filePath, 'ppt/slides/slide*.xml', ['a:t']); break;
            case 'odt': case 'ods': case 'odp': case 'odg':
                $text = self::extractOpenDocument($filePath); break;
            case 'doc':
                $text = self::extractDoc($filePath); break;
            case 'rtf':
                $text = self::extractRtf($filePath); break;
            case 'txt': case 'md': case 'markdown': case 'csv':
            case 'tsv': case 'log': case 'ini': case 'conf':
                $text = self::readPlain($filePath); break;
            case 'html': case 'htm':
                $text = self::extractHtml($filePath); break;
            case 'xml':
                $text = self::extractXml($filePath); break;
            case 'json':
                $text = self::extractJson($filePath); break;
            default:
                $text = ''; break;
        }

        $text = self::normalise($text);
        return \mb_substr($text, 0, self::MAX_CHARS);
    }

    /**
     * Guarantee valid UTF-8 for text that did NOT come through extract() —
     * e.g. pre-extracted text pulled straight from a third-party
     * component's own database column (DOCman Connect's cloud OCR output,
     * an import tool's cached text, etc.). That text has never passed
     * through our own toUtf8()/normalise() pipeline, so it can still
     * contain malformed or unexpected multi-byte sequences that abort an
     * INSERT into a utf8mb4 column with "Incorrect string value" errors.
     *
     * Safe to call on already-clean text — it's a no-op in that case.
     */
    public static function sanitizeUtf8(string $text): string
    {
        return self::normalise($text);
    }

    // ------------------------------------------------------------------ //
    //  PDF — pure PHP, no CLI
    // ------------------------------------------------------------------ //

    private static function extractPdf(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';

        // Decompress FlateDecode streams first so we have more text to work with
        $raw = self::pdfInflateStreams($raw);

        $texts = [];

        // Extract BT ... ET blocks
        if (\preg_match_all('/BT\s(.*?)ET/s', $raw, $blocks)) {
            foreach ($blocks[1] as $block) {
                // TJ operator: [(string) spacing (string) ...] TJ
                if (\preg_match_all('/\[(.*?)\]\s*TJ/s', $block, $tjMatches)) {
                    foreach ($tjMatches[1] as $tjContent) {
                        $texts[] = self::pdfExtractStringsFromTjArray($tjContent);
                    }
                }
                // Tj, ' and " operators (single string)
                if (\preg_match_all(
                    '/(?:(?:\((?:[^()\\\\]|\\\\.)*\))|(?:<[0-9A-Fa-f]*>))\s*(?:Tj|\'|")/s',
                    $block,
                    $tjSingle
                )) {
                    foreach ($tjSingle[0] as $m) {
                        $texts[] = self::pdfDecodeString(\rtrim($m, " Tj'\""));
                    }
                }
            }
        }

        // Also try to grab any readable text outside BT/ET blocks (tagged PDFs)
        if (empty($texts)) {
            \preg_match_all('/\(([^\)]{4,})\)/', $raw, $parens);
            foreach ($parens[1] as $s) {
                $clean = \preg_replace('/[^\x20-\x7E]/', '', $s);
                if (\strlen(\trim($clean)) > 4) {
                    $texts[] = $clean;
                }
            }
        }

        return \implode(' ', \array_filter($texts));
    }

    private static function pdfInflateStreams(string $raw): string
    {
        if (!\function_exists('gzuncompress')) return $raw;

        $result = $raw;
        $totalAdded = 0;
        $maxPerStream = 5 * 1024 * 1024;   // 5MB decompressed per stream
        $maxTotalAdded = 20 * 1024 * 1024; // 20MB cumulative budget

        // Match FlateDecode streams: "/Filter /FlateDecode", "/Filter [/FlateDecode]"
        // and (v3.8.0) "/Filter [/ASCII85Decode /FlateDecode]" as written by
        // ReportLab and some other generators.
        if (\preg_match_all(
            '/<<[^>]*\/Filter\s*(?:\[\s*)?(\/ASCII85Decode\s*)?\/FlateDecode\s*\]?[^>]*>>\s*stream\r?\n(.*?)endstream/s',
            $raw,
            $m
        )) {
            foreach ($m[2] as $idx => $compressed) {
                if ($totalAdded >= $maxTotalAdded) {
                    break;
                }
                if ($m[1][$idx] !== '') {
                    $compressed = self::ascii85Decode($compressed);
                }
                // Streams this large are almost always embedded images/fonts, not text.
                // Skip them: cheap guard against both memory blowups and decompression bombs.
                if (\strlen($compressed) > 2 * 1024 * 1024) {
                    continue;
                }

                $decompressed = @\gzuncompress($compressed);
                if ($decompressed === false) {
                    $decompressed = @\gzinflate($compressed);
                }
                if ($decompressed !== false && \is_string($decompressed)) {
                    if (\strlen($decompressed) > $maxPerStream) {
                        $decompressed = \substr($decompressed, 0, $maxPerStream);
                    }
                    $result .= "\n" . $decompressed;
                    $totalAdded += \strlen($decompressed);
                }
                unset($decompressed);
            }
        }
        return $result;
    }

    /**
     * Decode PDF ASCII85 (base-85) data, up to the "~>" end marker.
     */
    private static function ascii85Decode(string $data): string
    {
        $end = \strpos($data, '~>');
        if ($end !== false) {
            $data = \substr($data, 0, $end);
        }
        $data = \preg_replace('/\s+/', '', $data);
        if (\strncmp($data, '<~', 2) === 0) {
            $data = \substr($data, 2);
        }

        $out   = '';
        $group = [];
        $len   = \strlen($data);

        for ($i = 0; $i < $len; $i++) {
            $c = $data[$i];
            if ($c === 'z' && empty($group)) {
                $out .= "\0\0\0\0";
                continue;
            }
            $v = \ord($c) - 33;
            if ($v < 0 || $v > 84) {
                continue;
            }
            $group[] = $v;
            if (\count($group) === 5) {
                $n = 0;
                foreach ($group as $g) {
                    $n = $n * 85 + $g;
                }
                $out  .= \pack('N', $n & 0xFFFFFFFF);
                $group = [];
            }
        }

        if (!empty($group)) {
            $pad = 5 - \count($group);
            for ($i = 0; $i < $pad; $i++) {
                $group[] = 84;
            }
            $n = 0;
            foreach ($group as $g) {
                $n = $n * 85 + $g;
            }
            $out .= \substr(\pack('N', $n & 0xFFFFFFFF), 0, 4 - $pad);
        }

        return $out;
    }

    private static function pdfExtractStringsFromTjArray(string $tjContent): string
    {
        $parts = [];
        if (\preg_match_all(
            '/(?:\((?:[^()\\\\]|\\\\.)*\))|(?:<[0-9A-Fa-f]*>)/',
            $tjContent,
            $strings
        )) {
            foreach ($strings[0] as $s) {
                $parts[] = self::pdfDecodeString($s);
            }
        }
        return \implode('', $parts);
    }

    private static function pdfDecodeString(string $s): string
    {
        $s = \trim($s);

        if (\str_starts_with($s, '<') && \str_ends_with($s, '>')) {
            // Hex string
            $hex = \trim($s, '<>');
            if (!\preg_match('/^[0-9A-Fa-f]*$/', $hex)) return '';
            $bin = \pack('H*', $hex);
            // UTF-16BE BOM check
            if (\strlen($bin) >= 2 && \ord($bin[0]) === 0xFE && \ord($bin[1]) === 0xFF) {
                return \mb_convert_encoding(\substr($bin, 2), 'UTF-8', 'UTF-16BE');
            }
            // Non-UTF-16 PDF strings use WinAnsiEncoding (≈ Windows-1252):
            // convert so high bytes like \xDF ("ß") become valid UTF-8
            $bin = (string)\preg_replace('/[^\x20-\x7E\xA0-\xFF]/', ' ', $bin);
            return self::toUtf8($bin);
        }

        if (\str_starts_with($s, '(') && \str_ends_with($s, ')')) {
            $s = \substr($s, 1, -1);
            $s = (string)\preg_replace_callback(
                '/\\\\([0-7]{1,3}|[nrtbf\\\\()])/',
                static function ($m) {
                    switch ($m[1]) {
                        case 'n':  return "\n";
                        case 'r':  return "\r";
                        case 't':  return "\t";
                        case 'b':  return "\x08";
                        case 'f':  return "\x0C";
                        case '\\': return '\\';
                        case '(':  return '(';
                        case ')':  return ')';
                        default:   return \chr(\octdec($m[1]));
                    }
                },
                $s
            );
            if (\strlen($s) >= 2 && \ord($s[0]) === 0xFE && \ord($s[1]) === 0xFF) {
                return \mb_convert_encoding(\substr($s, 2), 'UTF-8', 'UTF-16BE');
            }
            // Literal strings without a UTF-16 BOM are WinAnsi (≈ Windows-1252)
            return self::toUtf8($s);
        }

        return '';
    }

    // ------------------------------------------------------------------ //
    //  Office Open XML (DOCX / XLSX / PPTX) — ZipArchive only
    // ------------------------------------------------------------------ //

    private static function extractOoxml(string $path, string $entry, array $tags): string
    {
        $xml = self::zipReadEntry($path, $entry);
        if ($xml === '') return '';
        return self::xmlCollectText($xml, $tags);
    }

    private static function extractOoxmlGlob(string $path, string $pattern, array $tags): string
    {
        $entries = self::zipListEntries($path, $pattern);
        $parts   = [];
        foreach ($entries as $entry) {
            $xml = self::zipReadEntry($path, $entry);
            if ($xml !== '') {
                $parts[] = self::xmlCollectText($xml, $tags);
            }
        }
        return \implode("\n", $parts);
    }

    // ------------------------------------------------------------------ //
    //  OpenDocument (ODT / ODS / ODP) — ZipArchive + content.xml
    // ------------------------------------------------------------------ //

    private static function extractOpenDocument(string $path): string
    {
        $xml = self::zipReadEntry($path, 'content.xml');
        if ($xml === '') return '';
        $text = (string)\preg_replace('/<text:(?:p|h|span|a|s|tab|line-break)[^>]*>/', ' ', $xml);
        $text = \strip_tags($text);
        return \html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    }

    // ------------------------------------------------------------------ //
    //  Legacy .DOC — pure PHP binary scan (no CLI tools)
    // ------------------------------------------------------------------ //

    private static function extractDoc(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';

        // Extract printable ASCII+Latin-1 runs of 4+ characters from the binary.
        // These runs are single-byte Windows-1252 — convert to UTF-8 so bytes
        // like \xDF ("ß") don't blow up the utf8mb4 DB insert later.
        \preg_match_all('/[\x20-\x7E\xA0-\xFF]{4,}/', $raw, $m);
        $runs = \array_filter($m[0], static function ($s) { return \strlen(\trim($s)) > 4; });
        try {
            return (string)\mb_convert_encoding(\implode(' ', $runs), 'UTF-8', 'Windows-1252');
        } catch (\Throwable $e) {
            return \implode(' ', $runs);
        }
    }

    // ------------------------------------------------------------------ //
    //  RTF — pure PHP control-word stripper
    // ------------------------------------------------------------------ //

    private static function extractRtf(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';

        // Remove ignored destinations: {\* ... }
        $raw = (string)\preg_replace('/\{\\\\\*[^}]*\}/', '', $raw);

        // Decode \uN unicode escapes (must run before the generic control-word
        // strip, which would otherwise eat them). N is a signed 16-bit int;
        // an optional fallback character after it is skipped.
        $raw = (string)\preg_replace_callback(
            '/\\\\u(-?\d+)\s??/',
            static function ($m) {
                $n = (int) $m[1];
                if ($n < 0) $n += 65536;
                $ch = \mb_chr($n, 'UTF-8');
                return $ch !== false ? $ch : '';
            },
            $raw
        );

        // Decode \'xx hex escapes — RTF ANSI bytes are Windows-1252
        // (e.g. ß is written as \'df). Previously these were discarded,
        // leaving junk like "df" and losing the character entirely.
        $raw = (string)\preg_replace_callback(
            '/\\\\\'([0-9A-Fa-f]{2})/',
            static function ($m) {
                try {
                    return (string)\mb_convert_encoding(\chr((int)\hexdec($m[1])), 'UTF-8', 'Windows-1252');
                } catch (\Throwable $e) {
                    return '';
                }
            },
            $raw
        );

        // Remove control words
        $raw = (string)\preg_replace('/\\\\[a-z]+(-?[0-9]+)? ?/', ' ', $raw);
        // Remove escape sequences
        $raw = (string)\preg_replace('/\\\\./', '', $raw);
        // Remove braces
        $raw = (string)\preg_replace('/[{}]/', '', $raw);

        return \html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
    }

    // ------------------------------------------------------------------ //
    //  Plain text / HTML / XML / JSON
    // ------------------------------------------------------------------ //

    private static function readPlain(string $path): string
    {
        return self::readFile($path);
    }

    private static function extractHtml(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';

        // Honour a declared <meta charset> before falling back to byte
        // inspection in normalise()/toUtf8()
        if (\preg_match('/<meta[^>]+charset\s*=\s*["\']?([A-Za-z0-9._\-]+)/i', \substr($raw, 0, 4096), $m)) {
            $charset = \strtoupper($m[1]);
            if (\in_array($charset, ['ISO-8859-1', 'ISO8859-1', 'LATIN1', 'CP1252', 'WINDOWS-1252', 'WIN-1252'], true)) {
                $charset = 'Windows-1252';
            }
            if ($charset !== '' && $charset !== 'UTF-8' && $charset !== 'UTF8') {
                try {
                    $converted = @\mb_convert_encoding($raw, 'UTF-8', $charset);
                    if (\is_string($converted) && $converted !== '') {
                        $raw = $converted;
                    }
                } catch (\Throwable $e) {
                    // toUtf8() in normalise() will handle it
                }
            }
        }

        // Shared converter keeps block/list/table structure instead of gluing
        // neighbouring elements together.
        return KbCrawlerHelper::htmlToText(self::toUtf8($raw));
    }

    private static function extractXml(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';
        return \html_entity_decode(\strip_tags($raw), ENT_QUOTES, 'UTF-8');
    }

    private static function extractJson(string $path): string
    {
        $raw = self::readFile($path);
        if ($raw === '') return '';
        $data = \json_decode($raw, true);
        if (!\is_array($data)) return $raw;
        return self::flattenJsonValues($data);
    }

    private static function flattenJsonValues(array $data): string
    {
        $parts = [];
        \array_walk_recursive($data, static function ($v) use (&$parts) {
            if (\is_string($v) && \strlen(\trim($v)) > 1) {
                $parts[] = \trim($v);
            }
        });
        return \implode(' ', $parts);
    }

    // ------------------------------------------------------------------ //
    //  ZIP helpers — ZipArchive only (no shell unzip)
    // ------------------------------------------------------------------ //

    private static function zipReadEntry(string $zipPath, string $entry): string
    {
        if (!\class_exists('ZipArchive')) return '';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) return '';
        $content = $zip->getFromName($entry);
        $zip->close();

        return ($content !== false) ? $content : '';
    }

    private static function zipListEntries(string $zipPath, string $pattern): array
    {
        if (!\class_exists('ZipArchive')) return [];

        $regex   = '#^' . \str_replace('\*', '.*', \preg_quote($pattern, '#')) . '$#';
        $entries = [];
        $zip     = new \ZipArchive();

        if ($zip->open($zipPath) !== true) return [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false && \preg_match($regex, $name)) {
                $entries[] = $name;
            }
        }
        $zip->close();

        return $entries;
    }

    // ------------------------------------------------------------------ //
    //  XML text collector
    // ------------------------------------------------------------------ //

    private static function xmlCollectText(string $xml, array $tags): string
    {
        $parts = [];
        foreach ($tags as $tag) {
            $tagEsc = \preg_quote($tag, '#');
            if (\preg_match_all(
                '#<' . $tagEsc . '(?:\s[^>]*)?>([^<]*)</' . $tagEsc . '>#',
                $xml,
                $m
            )) {
                foreach ($m[1] as $v) {
                    $v = \html_entity_decode($v, ENT_QUOTES, 'UTF-8');
                    if (\strlen(\trim($v)) > 0) {
                        $parts[] = $v;
                    }
                }
            }
        }
        return \implode(' ', $parts);
    }

    // ------------------------------------------------------------------ //
    //  File reading
    // ------------------------------------------------------------------ //

    private static function readFile(string $path): string
    {
        $fh = \fopen($path, 'rb');
        if (!$fh) return '';
        $content = \fread($fh, self::MAX_BYTES);
        \fclose($fh);
        return ($content === false) ? '' : $content;
    }

    // ------------------------------------------------------------------ //
    //  Text normalisation
    // ------------------------------------------------------------------ //

    private static function normalise(string $text): string
    {
        // Guarantee valid UTF-8 first — extracted text ultimately lands in a
        // utf8mb4 DB column, and raw Latin-1/Windows-1252 bytes (e.g. \xDF for
        // German "ß") would abort the whole indexing run with
        // "Incorrect string value" SQL errors.
        $text = self::toUtf8($text);

        $text = (string)\preg_replace('/\x00/', '', $text);
        $text = (string)\preg_replace('/[ \t]+/', ' ', $text);
        $text = (string)\preg_replace('/(\r\n|\r|\n){2,}/', "\n\n", $text);
        return \trim($text);
    }

    /**
     * Ensure a string is valid UTF-8.
     *
     * If the string contains no multibyte UTF-8 sequences at all, its high
     * bytes are almost certainly single-byte Windows-1252/Latin-1 and the
     * whole string is converted. If it's a mix (mostly-valid UTF-8 with a few
     * stray bytes), invalid sequences are substituted instead — wholesale
     * conversion would mojibake the valid parts.
     */
    private static function toUtf8(string $text): string
    {
        if ($text === '' || \mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        // No plausible UTF-8 multibyte lead+continuation pair anywhere:
        // treat as pure single-byte Windows-1252 (superset of ISO-8859-1)
        if (!\preg_match('/[\xC2-\xF4][\x80-\xBF]/', $text)) {
            try {
                $converted = \mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
                if (\is_string($converted) && $converted !== '') {
                    return $converted;
                }
            } catch (\Throwable $e) {
                // fall through to scrub
            }
        }

        // Mixed/unknown encoding: substitute invalid sequences
        return (string)\mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
