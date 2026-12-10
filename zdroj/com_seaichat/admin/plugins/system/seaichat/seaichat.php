<?php


/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Session\Session;

class PlgSystemSeaichat extends CMSPlugin
{
    /**
     * Prevent Joomla's global Options dialog (com_config) from wiping the
     * chatbot's settings.
     *
     * The component's real settings UI saves ~dozens of aichat_* keys into
     * the extension's params JSON, but admin/config.xml (which builds the
     * Options form) only declares a small subset. com_config saves by
     * REPLACING the whole params JSON with just the form's fields — so
     * clicking Options → Save deleted every undeclared setting (system
     * prompt customisations, suggested prompts, GDPR text, widget strings…).
     *
     * This handler runs before that save and merges back any key present in
     * the currently stored params but missing from the incoming ones.
     * Fields the Options form *does* declare still save normally — the
     * form's value wins for those; only absent keys are restored.
     */
    public function onExtensionBeforeSave($context, $table, $isNew = false): void
    {
        if ($context !== 'com_config.component') {
            return;
        }

        $element = (string) ($table->element ?? ($table->name ?? ''));
        if ($element !== 'com_seaichat') {
            return;
        }

        try {
            $incoming = json_decode((string) ($table->params ?? ''), true);
            if (!is_array($incoming)) {
                return;
            }

            $db = Factory::getContainer()->get('DatabaseDriver');
            $q  = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($q);
            $existing = json_decode((string) $db->loadResult(), true);
            if (!is_array($existing)) {
                return;
            }

            $restored = false;
            foreach ($existing as $key => $value) {
                if (!array_key_exists($key, $incoming)) {
                    $incoming[$key] = $value;
                    $restored = true;
                }
            }

            if ($restored) {
                $table->params = json_encode($incoming);
            }
        } catch (\Throwable $e) {
            // Never block the save — worst case is the pre-fix behaviour.
        }
    }

    /**
     * Inject the chat widget on frontend pages.
     */
    public function onAfterRender(): void
    {
        $app = Factory::getApplication();

        if (!$app->isClient('site')) return;
        if ($app->getInput()->getCmd('format', 'html') !== 'html') return;
        if (!ComponentHelper::isEnabled('com_seaichat')) return;
        if ($app->getInput()->getCmd('option', '') === 'com_seaichat') return;

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $paramsArray = json_decode($db->loadResult(), true) ?: [];

        if (empty($paramsArray['aichat_enabled'])) return;

        $apiKey = \SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper::configuredApiKey($paramsArray);
        if (empty($apiKey)) return;

        // Menu item filtering — only show on ticked pages
        $allowedMenuItems = trim($paramsArray['aichat_menu_items'] ?? '');
        $allowedIds = !empty($allowedMenuItems) ? array_filter(array_map('intval', explode(',', $allowedMenuItems))) : [];

        if (empty($allowedIds)) {
            // Nothing ticked — hide widget everywhere
            return;
        }

        $activeMenu = $app->getMenu()->getActive();
        $activeId = $activeMenu ? (int) $activeMenu->id : 0;
        if (!in_array($activeId, $allowedIds)) {
            return;
        }

        // v3.9.0: settings as they apply in this page's language — values saved
        // for the language, else for all languages, else the translated default.
        $seLangHelper = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\LanguageHelper';
        if (!class_exists($seLangHelper) && is_file(JPATH_ADMINISTRATOR . '/components/com_seaichat/src/Helper/LanguageHelper.php')) {
            require_once JPATH_ADMINISTRATOR . '/components/com_seaichat/src/Helper/LanguageHelper.php';
        }
        $seLangTag = '';
        if (class_exists($seLangHelper)) {
            $paramsArray = $seLangHelper::localiseParams($paramsArray);
            $seLangTag = $seLangHelper::currentTag();
        }

        $providerNames = [
            'anthropic' => 'Anthropic Claude',
            'openai'    => 'OpenAI GPT',
            'openai_compatible' => 'OpenAI-compatible AI provider',
            'gemini'    => 'Google Gemini',
            'deepseek'  => 'DeepSeek',
        ];

        $currentProvider = $paramsArray['aichat_provider'] ?? 'anthropic';
        $providerDisplayName = $providerNames[$currentProvider] ?? $currentProvider;

        $gdprEnabled = !empty($paramsArray['aichat_gdpr_enabled']);
        $gdprText = $paramsArray['aichat_gdpr_text'] ?? 'This chatbot stores messages and conversation history and sends them to {ai_provider} to respond to you. Please do not share personal information. See our privacy policy for details.';
        $gdprText = str_replace('{ai_provider}', $providerDisplayName, $gdprText);

        $user = $app->getIdentity();

        // Load frontend language strings (with admin overrides taking priority)
        $lang = $app->getLanguage();
        $lang->load('com_seaichat', JPATH_SITE);
        $lang->load('com_seaichat', JPATH_SITE . '/components/com_seaichat');
        $stringKeys = [
            'status_online'          => 'COM_SEAICHAT_STATUS_ONLINE',
            'chat_with_ai'           => 'COM_SEAICHAT_CHAT_WITH_AI',
            'new_conversation'       => 'COM_SEAICHAT_NEW_CONVERSATION',
            'close'                  => 'COM_SEAICHAT_CLOSE',
            'send'                   => 'COM_SEAICHAT_SEND',
            'gdpr_title'             => 'COM_SEAICHAT_GDPR_TITLE',
            'privacy_policy'         => 'COM_SEAICHAT_PRIVACY_POLICY',
            'gdpr_accept'            => 'COM_SEAICHAT_GDPR_ACCEPT',
            'gdpr_decline'           => 'COM_SEAICHAT_GDPR_DECLINE',
            'gdpr_unavailable_title' => 'COM_SEAICHAT_GDPR_UNAVAILABLE_TITLE',
            'gdpr_unavailable_msg'   => 'COM_SEAICHAT_GDPR_UNAVAILABLE_MSG',
            'error_prefix'           => 'COM_SEAICHAT_ERROR_PREFIX',
            'error_generic'          => 'COM_SEAICHAT_ERROR_GENERIC',
            'sources_label'          => 'COM_SEAICHAT_SOURCES_LABEL',
            'external_sources_label' => 'COM_SEAICHAT_EXTERNAL_SOURCES_LABEL',
            'suggested_label'        => 'COM_SEAICHAT_SUGGESTED_LABEL',
            'followup_label'         => 'COM_SEAICHAT_FOLLOWUP_LABEL',
            'recent_label'           => 'COM_SEAICHAT_RECENT_LABEL',
            'finding_suggestions'    => 'COM_SEAICHAT_FINDING_SUGGESTIONS',
        ];
        // Hardcoded fallbacks in case language file fails to load
        $fallbacks = [
            'status_online' => 'Online', 'chat_with_ai' => 'Chat with AI',
            'new_conversation' => 'New conversation', 'close' => 'Close', 'send' => 'Send',
            'gdpr_title' => 'Data Privacy Notice', 'gdpr_accept' => 'Accept', 'gdpr_decline' => 'Decline',
            'gdpr_unavailable_title' => 'Chat Unavailable',
            'gdpr_unavailable_msg' => 'You have declined the data privacy notice. The chat is not available without your consent. You can refresh the chat above to try again.',
            'error_prefix' => 'Sorry:', 'error_generic' => 'Sorry, something went wrong.',
            'sources_label' => 'Read more',
            'external_sources_label' => 'External resources you may find useful',
            'suggested_label' => 'Suggested',
            'followup_label' => 'You might want to ask',
            'recent_label' => 'Continue where you left off',
            'finding_suggestions' => 'Finding suggestions for you…',
        ];
        $strings = [];
        foreach ($stringKeys as $jsKey => $langKey) {
            $overrideParam = 'aichat_str_' . $jsKey;
            $override = trim($paramsArray[$overrideParam] ?? '');
            if (!empty($override)) {
                $strings[$jsKey] = $override;
            } else {
                $translated = $lang->_($langKey);
                // If Joomla returned the raw key, use the hardcoded fallback
                $strings[$jsKey] = ($translated !== $langKey) ? $translated : $fallbacks[$jsKey];
            }
        }

        $config = [
            'enabled'         => true,
            'welcome_message' => $paramsArray['aichat_welcome_message'] ?? 'Hi! How can I help you today?',
            'position'        => $paramsArray['aichat_widget_position'] ?? 'bottom-right',
            'auto_open'       => ($paramsArray['aichat_auto_open'] ?? '0') === '1',
            'color'           => $paramsArray['aichat_primary_color'] ?? '#2E486B',
            // v3.7.0 message bubble colours; blank = default. Validated again in the widget.
            'bubbles'         => [
                'user_bg'   => (string) ($paramsArray['aichat_user_bubble_bg'] ?? ''),
                'user_text' => (string) ($paramsArray['aichat_user_bubble_text'] ?? ''),
                'bot_bg'    => (string) ($paramsArray['aichat_bot_bubble_bg'] ?? ''),
                'bot_text'  => (string) ($paramsArray['aichat_bot_bubble_text'] ?? ''),
            ],
            'max_messages'    => (int) ($paramsArray['aichat_max_messages'] ?? 10),
            'header_title'    => $paramsArray['aichat_header_title'] ?? 'AI Assistant',
            'placeholder_text'=> $paramsArray['aichat_placeholder_text'] ?? 'Type your question...',
            'contact_url'     => (!$user->guest || empty($paramsArray['aichat_guest_contact_url'])) ? ($paramsArray['aichat_contact_url'] ?? '') : ($paramsArray['aichat_guest_contact_url'] ?? ''),
            'contact_text'    => (!$user->guest || empty($paramsArray['aichat_guest_contact_text'])) ? ($paramsArray['aichat_contact_text'] ?? 'Contact Support') : ($paramsArray['aichat_guest_contact_text'] ?? 'Contact Support'),
            'contact_target'  => $paramsArray['aichat_contact_target'] ?? '_blank',
            'fullpage_enabled'=> ($paramsArray['aichat_fullpage_enabled'] ?? '0') === '1',
            'fullpage_url'    => $paramsArray['aichat_fullpage_url'] ?? '',
            'fullpage_text'   => $paramsArray['aichat_fullpage_text'] ?? 'Open full page',
            'suggested_prompts'      => (($paramsArray['aichat_prompts_enabled'] ?? '1') === '1') ? (json_decode($paramsArray['aichat_suggested_prompts'] ?? '[]', true) ?: []) : [],
            'prompts_persist'        => ($paramsArray['aichat_prompts_persist'] ?? '0') === '1',
            'ai_suggestions_enabled' => ($paramsArray['aichat_ai_suggestions_enabled'] ?? '0') === '1',
            'recent_prompts_enabled' => ($paramsArray['aichat_recent_prompts_enabled'] ?? '1') === '1',
            'gdpr_enabled'    => $gdprEnabled,
            'gdpr_text'       => $gdprText,
            'gdpr_privacy_url'=> $paramsArray['aichat_gdpr_privacy_url'] ?? '',
            'avatar_url'      => !empty($paramsArray['aichat_avatar']) ? rtrim(Uri::root(), '/') . '/' . $paramsArray['aichat_avatar'] : '',
            'strings'         => $strings,
            'token'           => Session::getFormToken(),
            'logged_in'       => !$user->guest,
            'base_url'        => rtrim(Uri::root(true), '/') . '/',
            'lang'            => $seLangTag,
        ];

        $mediaUrl = Uri::root() . 'media/com_seaichat';
        $color = preg_match('/\A#[0-9a-f]{6}\z/i', (string) $config['color']) ? $config['color'] : '#2E486B';
        $colorCss = ($color !== '#2E486B') ? '<style>:root { --se-chat-color: ' . $color . '; }</style>' : '';
        $cacheBust = '?v=3.9.2.3';

        $inject = "\n<!-- SE AI Chatbot Widget -->\n"
            . '<script>if(window.SE_CHAT_MODULE_ACTIVE){window.SE_CHAT_SKIP_PLUGIN=true;}</script>' . "\n"
            . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />' . "\n"
            . '<link rel="stylesheet" href="' . $mediaUrl . '/css/chat-widget.css' . $cacheBust . '" />' . "\n"
            . $colorCss . "\n"
            . '<script>if(!window.SE_CHAT_MODULE_ACTIVE){window.SE_CHAT_CONFIG = ' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';}</script>' . "\n"
            . '<script src="' . $mediaUrl . '/js/chat-widget.js' . $cacheBust . '" defer></script>' . "\n";

        $body = $app->getBody();
        $body = str_replace('</body>', $inject . '</body>', $body);
        $app->setBody($body);
    }

    /**
     * Auto-reprocess KB sources when content is saved.
     * Handles Joomla articles, SP Page Builder pages, HikaShop products, and VirtueMart products.
     */
    public function onContentAfterSave($context, $article, $isNew): void
    {
        $isArticle    = ($context === 'com_content.article' || $context === 'com_content.form');
        $isSppb       = ($context === 'com_sppagebuilder.page' || $context === 'com_sppagebuilder.form'
                         || strpos($context, 'sppb') !== false);
        $isHikashop   = (strpos($context, 'com_hikashop') !== false);
        $isVirtuemart = (strpos($context, 'com_virtuemart') !== false);

        if (!$isArticle && !$isSppb && !$isHikashop && !$isVirtuemart) {
            return;
        }

        if (!ComponentHelper::isEnabled('com_seaichat')) {
            return;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');

            $sourceTypes = [];
            if ($isArticle)    $sourceTypes[] = 'articles';
            if ($isSppb)       $sourceTypes[] = 'sppb';
            if ($isHikashop)   $sourceTypes[] = 'hikashop';
            if ($isVirtuemart) $sourceTypes[] = 'virtuemart';

            $itemCatId = (int) ($article->catid ?? 0);

            foreach ($sourceTypes as $sourceType) {
                $query = $db->getQuery(true)
                    ->select('id, categories')
                    ->from($db->quoteName('#__seaichat_kb_sources'))
                    ->where($db->quoteName('source_type') . ' = ' . $db->quote($sourceType))
                    ->where($db->quoteName('published') . ' = 1');
                $db->setQuery($query);
                $sources = $db->loadObjectList() ?: [];

                foreach ($sources as $source) {
                    // For category-filtered sources check membership
                    $selectedCats = trim($source->categories ?? '');
                    $shouldProcess = false;

                    if (in_array($sourceType, ['hikashop', 'virtuemart'])) {
                        // Product saves always trigger a full reindex of the source
                        $shouldProcess = true;
                    } elseif (empty($selectedCats) || $selectedCats === '0') {
                        $shouldProcess = true;
                    } else {
                        $catIds = array_filter(array_map('intval', explode(',', $selectedCats)));
                        if (in_array($itemCatId, $catIds)) {
                            $shouldProcess = true;
                        }
                    }

                    if ($shouldProcess) {
                        $helperFile = JPATH_ADMINISTRATOR . '/components/com_seaichat/src/Helper/KbCrawlerHelper.php';
                        if (!class_exists('\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\KbCrawlerHelper') && file_exists($helperFile)) {
                            require_once $helperFile;
                        }

                        if (class_exists('\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\KbCrawlerHelper')) {
                            try {
                                \SolarEclipse\Component\SeAiChat\Administrator\Helper\KbCrawlerHelper::processSource((int) $source->id);
                            } catch (\Exception $e) {
                                Factory::getApplication()->enqueueMessage('SE AI Chatbot: KB auto-update error — ' . $e->getMessage(), 'warning');
                            }
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Never break the save
        }
    }
}
