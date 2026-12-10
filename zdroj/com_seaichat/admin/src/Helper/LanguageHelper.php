<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace SolarEclipse\Component\SeAiChat\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;

/**
 * v3.9.0: everything the chatbot needs to know about languages, in one place.
 *
 * - Which language a request is in. The widget's AJAX calls go to a bare
 *   index.php URL, where Joomla cannot tell which language the visitor's page
 *   was in, so the widget sends the page's language tag with every request
 *   and requestTag() validates it.
 * - Translated strings for that language (text()).
 * - Per-language settings (localiseParams()): text an admin types — welcome
 *   message, GDPR notice, suggested prompts, system prompt … — can be set
 *   once for all languages and overridden per content language.
 *
 * The plugin, the module, both chat pages and the chat helper all go through
 * this class, so the rules cannot drift between them.
 */
class LanguageHelper
{
    public static function safeLink($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $url = trim($value);
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) {
            return '';
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === '') {
            return str_starts_with($url, '//') ? '' : $url;
        }
        if (in_array($scheme, ['http', 'https'], true)) {
            return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
        }
        return in_array($scheme, ['mailto', 'tel'], true) ? $url : '';
    }

    /**
     * Key under which the settings screen posts the per-language values. They
     * are stored in their own table (#__seaichat_i18n), not in the component
     * params: several languages of system prompt and GDPR text would not fit
     * in the 64 KB the params column holds, and overflowing it would lose
     * every setting.
     */
    public const I18N_KEY = 'aichat_i18n';

    /** Request variable the widget uses to send the page's language tag. */
    public const REQUEST_VAR = 'se_lang';

    /** Settings that can hold a different value per language. */
    public const TEXT_KEYS = [
        'aichat_welcome_message', 'aichat_header_title', 'aichat_placeholder_text',
        'aichat_contact_url', 'aichat_contact_text',
        'aichat_guest_contact_url', 'aichat_guest_contact_text',
        'aichat_fullpage_url', 'aichat_fullpage_text',
        'aichat_gdpr_text', 'aichat_gdpr_privacy_url',
        'aichat_suggested_prompts',
        'aichat_system_prompt', 'aichat_scope_description', 'aichat_guest_system_prompt_suffix',
        'aichat_str_status_online', 'aichat_str_chat_with_ai', 'aichat_str_new_conversation',
        'aichat_str_close', 'aichat_str_send', 'aichat_str_gdpr_title',
        'aichat_str_gdpr_accept', 'aichat_str_gdpr_decline',
        'aichat_str_gdpr_unavailable_title', 'aichat_str_gdpr_unavailable_msg',
        'aichat_str_error_prefix', 'aichat_str_error_generic',
        'aichat_str_sources_label', 'aichat_str_external_sources_label',
        'aichat_str_suggested_label', 'aichat_str_followup_label',
        'aichat_str_recent_label', 'aichat_str_finding_suggestions',
    ];

    /**
     * Settings whose default comes from the language files.
     *
     * setting => [language key, English defaults shipped by any version].
     * A stored value that is blank, or is still one of the shipped English
     * defaults, counts as "not customised" and is shown translated; anything
     * the admin actually typed is left alone.
     */
    private const TRANSLATED_DEFAULTS = [
        'aichat_welcome_message' => ['COM_SEAICHAT_DEFAULT_WELCOME', [
            "Hi! I'm your AI assistant. Ask me anything!",
            "Hi! I'm your AI assistant. Ask me anything — I've read all the documentation!",
            'Hi! How can I help you today?',
        ]],
        'aichat_header_title'     => ['COM_SEAICHAT_DEFAULT_HEADER_TITLE', ['AI Assistant']],
        'aichat_placeholder_text' => ['COM_SEAICHAT_DEFAULT_PLACEHOLDER', ['Type your question...']],
        'aichat_contact_text'     => ['COM_SEAICHAT_DEFAULT_CONTACT_TEXT', ['Contact Support']],
        'aichat_fullpage_text'    => ['COM_SEAICHAT_DEFAULT_FULLPAGE_TEXT', ['Open full page']],
        'aichat_gdpr_text'        => ['COM_SEAICHAT_DEFAULT_GDPR_TEXT', [
            'This chatbot uses {ai_provider} to process your requests. Your inputs and conversation history are transmitted to and processed by {ai_provider}. No personal data is stored. Data is transmitted on the basis of your consent (Art. 6 (1) (a) GDPR). You may withdraw your consent at any time by closing the chat. For further information, please refer to our privacy policy.',
            'Tento chatbot zpracovává vaše požadavky prostřednictvím služby {ai_provider}. Vaše dotazy a historie konverzace se této službě předávají ke zpracování. Osobní údaje se neukládají. Údaje se předávají na základě vašeho souhlasu (čl. 6 odst. 1 písm. a) GDPR). Souhlas můžete kdykoli odvolat zavřením chatu. Další informace najdete v zásadách ochrany osobních údajů.',
        ]],
    ];

    /** @var array<string, object>|null */
    private static ?array $contentLanguages = null;

    /** @var array<string, object> */
    private static array $languages = [];


    // ---------------------------------------------------------------------
    // Site languages
    // ---------------------------------------------------------------------

    /**
     * Published content languages, keyed by tag, in Joomla's own order.
     *
     * @return array<string, object>  Rows with lang_code, title, title_native, sef.
     */
    public static function contentLanguages(): array
    {
        if (self::$contentLanguages !== null) {
            return self::$contentLanguages;
        }

        self::$contentLanguages = [];

        try {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName(['lang_code', 'title', 'title_native', 'sef']))
                ->from($db->quoteName('#__languages'))
                ->where($db->quoteName('published') . ' = 1')
                ->order($db->quoteName('ordering') . ' ASC');
            $db->setQuery($query);

            foreach ($db->loadObjectList() ?: [] as $row) {
                self::$contentLanguages[(string) $row->lang_code] = $row;
            }
        } catch (\Throwable $e) {
            self::$contentLanguages = [];
        }

        return self::$contentLanguages;
    }

    /** More than one published content language. */
    public static function isMultilingual(): bool
    {
        return count(self::contentLanguages()) > 1;
    }

    /**
     * The multilingual features (per-language settings, language-aware
     * knowledge base and CTAs, reply-language instruction) are available in
     * every edition (v3.9.2), and switch on when the site has more than one
     * content language.
     */
    public static function isEnabled(): bool
    {
        return self::isMultilingual();
    }

    /** The site's default language tag. */
    public static function defaultTag(): string
    {
        try {
            return (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        } catch (\Throwable $e) {
            return 'en-GB';
        }
    }

    /**
     * A language tag the site actually has, or '' — never trust the raw value
     * from the browser.
     */
    public static function normaliseTag(string $tag): string
    {
        $tag = trim($tag);

        if (!preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $tag)) {
            return '';
        }

        if (isset(self::contentLanguages()[$tag]) || is_dir(JPATH_SITE . '/language/' . $tag)) {
            return $tag;
        }

        return '';
    }

    /** Language of the page being rendered. */
    public static function currentTag(): string
    {
        try {
            return (string) Factory::getApplication()->getLanguage()->getTag();
        } catch (\Throwable $e) {
            return self::defaultTag();
        }
    }

    /**
     * Language of an AJAX request: the tag the widget sent, when it is a
     * language this site has; otherwise whatever Joomla settled on.
     */
    public static function requestTag(): string
    {
        try {
            $raw = (string) Factory::getApplication()->getInput()->getString(self::REQUEST_VAR, '');
        } catch (\Throwable $e) {
            $raw = '';
        }

        $tag = self::normaliseTag($raw);

        return $tag !== '' ? $tag : self::currentTag();
    }

    /**
     * English name of a language for use in an AI prompt, e.g. "French (fr-FR)".
     */
    public static function languageName(string $tag): string
    {
        $row = self::contentLanguages()[$tag] ?? null;

        if ($row && trim((string) $row->title) !== '') {
            $title = trim((string) $row->title);

            return strpos($title, $tag) !== false ? $title : $title . ' (' . $tag . ')';
        }

        return $tag;
    }

    // ---------------------------------------------------------------------
    // Translated strings
    // ---------------------------------------------------------------------

    /**
     * Language object for a tag with the component's site strings loaded
     * (Joomla's language overrides included).
     */
    private static function language(string $tag): object
    {
        if (isset(self::$languages[$tag])) {
            return self::$languages[$tag];
        }

        $app     = Factory::getApplication();
        $current = $app->getLanguage();
        $lang    = $current;

        if ($tag !== '' && $tag !== $current->getTag()) {
            try {
                $lang = Factory::getContainer()
                    ->get(LanguageFactoryInterface::class)
                    ->createLanguage($tag, (bool) $app->get('debug_lang', false));
            } catch (\Throwable $e) {
                $lang = $current;
            }
        }

        $lang->load('com_seaichat', JPATH_SITE);
        $lang->load('com_seaichat', JPATH_SITE . '/components/com_seaichat');

        return self::$languages[$tag] = $lang;
    }

    /**
     * A site string in the given language (default: the request's language),
     * or $fallback when the key does not exist.
     */
    public static function text(string $key, string $fallback = '', ?string $tag = null): string
    {
        try {
            $lang = self::language($tag ?? self::requestTag());

            if (!$lang->hasKey($key)) {
                return $fallback;
            }

            $text = (string) $lang->_($key);
        } catch (\Throwable $e) {
            return $fallback;
        }

        return $text === '' ? $fallback : $text;
    }

    // ---------------------------------------------------------------------
    // Per-language settings
    // ---------------------------------------------------------------------

    /**
     * Per-language values reduced to what may be stored:
     * [tag => [setting => value]], known settings only, no empty values.
     *
     * @param   mixed  $raw  Array (or JSON string) as posted by the settings screen.
     */
    public static function cleanI18n($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (!is_array($raw)) {
            return [];
        }

        $clean = [];

        foreach ($raw as $tag => $values) {
            if (!is_string($tag) || !preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $tag) || !is_array($values)) {
                continue;
            }

            foreach ($values as $key => $value) {
                if (!in_array($key, self::TEXT_KEYS, true) || !is_string($value)) {
                    continue;
                }

                $value = trim($value);

                // An empty prompt list is "nothing set", like an empty string.
                if ($value === '' || ($key === 'aichat_suggested_prompts' && in_array($value, ['[]', 'null'], true))) {
                    continue;
                }

                $clean[$tag][$key] = $value;
            }
        }

        return $clean;
    }

    /** @var array<string, array<string, string>>|null */
    private static ?array $i18n = null;

    /**
     * Every stored per-language value: [tag => [setting => value]].
     * Empty when nothing is stored or the table is not there yet.
     */
    public static function allI18n(): array
    {
        if (self::$i18n !== null) {
            return self::$i18n;
        }

        self::$i18n = [];

        try {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName(['language', 'setting', 'value']))
                ->from($db->quoteName('#__seaichat_i18n'));
            $db->setQuery($query);

            $raw = [];
            foreach ($db->loadObjectList() ?: [] as $row) {
                $raw[(string) $row->language][(string) $row->setting] = (string) $row->value;
            }

            self::$i18n = self::cleanI18n($raw);
        } catch (\Throwable $e) {
            self::$i18n = [];
        }

        return self::$i18n;
    }

    /**
     * Replace the stored per-language values with the given set.
     *
     * @throws \Throwable when the table cannot be written, so the settings
     *                    screen can say the save failed.
     */
    public static function saveI18n($raw): void
    {
        $clean = self::cleanI18n($raw);
        $db    = Factory::getContainer()->get('DatabaseDriver');
        $table = $db->quoteName('#__seaichat_i18n');

        $db->transactionStart();

        try {
            $db->setQuery('DELETE FROM ' . $table);
            $db->execute();

            foreach ($clean as $tag => $values) {
                foreach ($values as $key => $value) {
                    $row           = new \stdClass();
                    $row->language = $tag;
                    $row->setting  = $key;
                    $row->value    = $value;
                    $db->insertObject('#__seaichat_i18n', $row);
                }
            }

            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        self::$i18n = $clean;
    }

    /**
     * Component settings as they apply in one language.
     *
     * For each text setting, the first of these that has a value wins:
     *   1. the value saved for this language            (multilingual sites)
     *   2. the value saved for all languages
     *   3. the default from the language files          (where one exists)
     *
     * Callers keep reading $p['aichat_…'] exactly as before.
     *
     * @param   array        $p    Decoded component params.
     * @param   string|null  $tag  Language tag; default is the page's language.
     */
    public static function localiseParams(array $p, ?string $tag = null): array
    {
        $tag = self::normaliseTag((string) ($tag ?? '')) ?: self::currentTag();
        $set = [];

        if (self::isEnabled()) {
            foreach (self::allI18n()[$tag] ?? [] as $key => $value) {
                $p[$key]   = $value;
                $set[$key] = true;
            }
        }

        foreach (self::TRANSLATED_DEFAULTS as $key => [$langKey, $shipped]) {
            if (isset($set[$key])) {
                continue;
            }

            $value = trim((string) ($p[$key] ?? ''));

            if ($value === '' || in_array($value, $shipped, true)) {
                $translated = self::text($langKey, '', $tag);

                if ($translated !== '') {
                    $p[$key] = $translated;
                }
            }
        }

        return $p;
    }

    /**
     * SQL condition matching rows written for a language or for all languages.
     *
     * @param   object  $db      Database driver.
     * @param   string  $column  Already-quoted column or expression.
     * @param   string  $tag     A normalised language tag.
     */
    public static function sqlIn($db, string $column, string $tag): string
    {
        return $column . ' IN (' . $db->quote($tag) . ', ' . $db->quote('*') . ')';
    }
}
