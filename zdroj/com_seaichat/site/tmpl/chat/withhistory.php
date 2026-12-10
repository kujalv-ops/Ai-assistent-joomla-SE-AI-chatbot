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

use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Factory;

$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.chat', 'com_seaichat/chat-widget.css');

$user = Factory::getApplication()->getIdentity();
$isGuest = $user->guest;

// Read params directly from DB (same as default.php)
$db = Factory::getContainer()->get('DatabaseDriver');
$query = $db->getQuery(true)
    ->select($db->quoteName('params'))
    ->from($db->quoteName('#__extensions'))
    ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
    ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
$db->setQuery($query);
$p = json_decode($db->loadResult(), true) ?: [];

// v3.9.0: settings as they apply in this page's language — values saved
// for the language, else for all languages, else the translated default.
$seLangHelper = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\LanguageHelper';
if (!class_exists($seLangHelper) && is_file(JPATH_ADMINISTRATOR . '/components/com_seaichat/src/Helper/LanguageHelper.php')) {
    require_once JPATH_ADMINISTRATOR . '/components/com_seaichat/src/Helper/LanguageHelper.php';
}
$seLangTag = '';
if (class_exists($seLangHelper)) {
    $p = $seLangHelper::localiseParams($p);
    $seLangTag = $seLangHelper::currentTag();
}

$providerNames = [
    'anthropic' => 'Anthropic Claude',
    'openai'    => 'OpenAI GPT',
    'openai_compatible' => 'OpenAI-compatible AI provider',
    'gemini'    => 'Google Gemini',
    'deepseek'  => 'DeepSeek',
];
$currentProvider     = $p['aichat_provider'] ?? 'anthropic';
$providerDisplayName = $providerNames[$currentProvider] ?? $currentProvider;

$gdprEnabled = !empty($p['aichat_gdpr_enabled']);
$gdprText    = $p['aichat_gdpr_text'] ?? 'This chatbot stores messages and conversation history and sends them to {ai_provider} to respond to you. Please do not share personal information. See our privacy policy for details.';
$gdprText    = str_replace('{ai_provider}', $providerDisplayName, $gdprText);

$lang = Factory::getApplication()->getLanguage();
$lang->load('com_seaichat', JPATH_SITE);
$lang->load('com_seaichat', JPATH_SITE . '/components/com_seaichat');

$_stringKeys = [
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
];
$_fallbacks = [
    'status_online' => 'Online', 'chat_with_ai' => 'Chat with AI',
    'new_conversation' => 'New conversation', 'close' => 'Close', 'send' => 'Send',
    'gdpr_title' => 'Data Privacy Notice', 'gdpr_accept' => 'Accept', 'gdpr_decline' => 'Decline',
    'gdpr_unavailable_title' => 'Chat Unavailable',
    'gdpr_unavailable_msg'   => 'You have declined the data privacy notice. The chat is not available without your consent. You can refresh the chat above to try again.',
    'error_prefix'   => 'Sorry:', 'error_generic' => 'Sorry, something went wrong.',
];
$_strings = [];
foreach ($_stringKeys as $jsKey => $langKey) {
    $overrideParam = 'aichat_str_' . $jsKey;
    $override      = trim($p[$overrideParam] ?? '');
    if (!empty($override)) {
        $_strings[$jsKey] = $override;
    } else {
        $translated       = $lang->_($langKey);
        $_strings[$jsKey] = ($translated !== $langKey) ? $translated : $_fallbacks[$jsKey];
    }
}

$config = [
    'enabled'          => true,
    'welcome_message'  => $p['aichat_welcome_message'] ?? 'Hi! How can I help you today?',
    'position'         => $p['aichat_widget_position'] ?? 'bottom-right',
    'color'            => $p['aichat_primary_color'] ?? '#2E486B',
    // v3.7.0 message bubble colours; blank = default. Validated again in the widget.
    'bubbles'         => [
        'user_bg'   => (string) ($p['aichat_user_bubble_bg'] ?? ''),
        'user_text' => (string) ($p['aichat_user_bubble_text'] ?? ''),
        'bot_bg'    => (string) ($p['aichat_bot_bubble_bg'] ?? ''),
        'bot_text'  => (string) ($p['aichat_bot_bubble_text'] ?? ''),
    ],
    'max_messages'     => (int) ($p['aichat_max_messages'] ?? 10),
    'header_title'     => $p['aichat_header_title'] ?? 'AI Assistant',
    'placeholder_text' => $p['aichat_placeholder_text'] ?? 'Type your question...',
    'contact_url'      => $p['aichat_contact_url'] ?? '',
    'contact_text'     => $p['aichat_contact_text'] ?? 'Contact Support',
    'contact_target'   => $p['aichat_contact_target'] ?? '_blank',
    'gdpr_enabled'     => $gdprEnabled,
    'gdpr_text'        => $gdprText,
    'gdpr_privacy_url' => $p['aichat_gdpr_privacy_url'] ?? '',
    'avatar_url'       => !empty($p['aichat_avatar']) ? rtrim(Uri::root(), '/') . '/' . $p['aichat_avatar'] : '',
    'strings'          => $_strings,
    'token'            => Session::getFormToken(),
    'logged_in'        => !$isGuest,
    'base_url'         => rtrim(Uri::root(true), '/') . '/',
    'inline'           => true,
    'lang'             => $seLangTag,
    // Pro gate for suggested prompts
    'suggested_prompts'      => ($p['aichat_prompts_enabled'] ?? '1') === '1' ? (json_decode($p['aichat_suggested_prompts'] ?? '[]', true) ?: []) : [],
    'prompts_persist'        => ($p['aichat_prompts_persist'] ?? '0') === '1',
    'ai_suggestions_enabled' => ($p['aichat_ai_suggestions_enabled'] ?? '0') === '1',
    'recent_prompts_enabled' => ($p['aichat_recent_prompts_enabled'] ?? '1') === '1',
];

$color = preg_match('/\A#[0-9a-f]{6}\z/i', (string) ($config['color'])) ? $config['color'] : '#2E486B';
$contactUrl = class_exists($seLangHelper) ? $seLangHelper::safeLink($config['contact_url'] ?? '') : '';
$token   = Session::getFormToken();
$baseUrl = rtrim(Uri::root(), '/') . '/';

// v3.9.0: history panel text comes from the language files.
$seHistoryText = [
    'title'          => ['COM_SEAICHAT_HISTORY_TITLE', 'Chat History'],
    'login'          => ['COM_SEAICHAT_HISTORY_LOGIN', 'Log in to see your previous chat sessions.'],
    'search'         => ['COM_SEAICHAT_HISTORY_SEARCH', 'Search conversations…'],
    'loading'        => ['COM_SEAICHAT_HISTORY_LOADING', 'Loading…'],
    'load_error'     => ['COM_SEAICHAT_HISTORY_LOAD_ERROR', 'Could not load history.'],
    'empty'          => ['COM_SEAICHAT_HISTORY_EMPTY', 'No chat history yet.'],
    'session'        => ['COM_SEAICHAT_HISTORY_SESSION', 'Chat session'],
    'sessions_one'   => ['COM_SEAICHAT_HISTORY_SESSIONS_ONE', '1 session'],
    'sessions_many'  => ['COM_SEAICHAT_HISTORY_SESSIONS_MANY', '%d sessions'],
    'messages_one'   => ['COM_SEAICHAT_HISTORY_MESSAGES_ONE', '1 message'],
    'messages_many'  => ['COM_SEAICHAT_HISTORY_MESSAGES_MANY', '%d messages'],
    'no_messages'    => ['COM_SEAICHAT_HISTORY_NO_MESSAGES', 'No messages.'],
    'empty_session'  => ['COM_SEAICHAT_HISTORY_EMPTY_SESSION', 'Empty'],
    'resume'         => ['COM_SEAICHAT_HISTORY_RESUME', 'Resume'],
    'delete'         => ['COM_SEAICHAT_HISTORY_DELETE', 'Delete'],
    'delete_confirm' => ['COM_SEAICHAT_HISTORY_DELETE_CONFIRM', 'Delete this chat session?'],
    'you'            => ['COM_SEAICHAT_HISTORY_ROLE_YOU', 'You'],
    'ai'             => ['COM_SEAICHAT_HISTORY_ROLE_AI', 'AI'],
    'today'          => ['COM_SEAICHAT_HISTORY_TODAY', 'Today'],
    'yesterday'      => ['COM_SEAICHAT_HISTORY_YESTERDAY', 'Yesterday'],
    'unknown_date'   => ['COM_SEAICHAT_HISTORY_UNKNOWN_DATE', 'Unknown'],
];
$seT = [];
foreach ($seHistoryText as $seKey => [$seLangKey, $seFallback]) {
    $seT[$seKey] = class_exists($seLangHelper) ? $seLangHelper::text($seLangKey, $seFallback, $seLangTag) : $seFallback;
}
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<?php if ($color !== '#2E486B') : ?>
<style>:root { --se-chat-color: <?php echo htmlspecialchars($color); ?>; }</style>
<?php endif; ?>

<!-- ===== TWO-COLUMN LAYOUT ===== -->
<div class="se-history-layout">

    <!-- LEFT: Chat panel (identical to default.php) -->
    <div class="se-history-chat-col">
        <div id="se-chat-inline" class="se-chat-inline-container" style="max-width:none">
            <div id="se-chat-panel-inline" class="se-chat-panel-inline">
                <div id="se-chat-header">
                    <div class="se-chat-header-info">
                        <div class="se-chat-avatar">
                            <?php if (!empty($p['aichat_avatar'])) : ?>
                                <img src="<?php echo rtrim(Uri::root(), '/') . '/' . htmlspecialchars($p['aichat_avatar']); ?>" alt="Avatar" class="se-chat-avatar-img" />
                            <?php else : ?>
                                <i class="fa-solid fa-robot"></i>
                            <?php endif; ?>
                        </div>
                        <div>
                            <div class="se-chat-header-title"><?php echo htmlspecialchars($config['header_title']); ?></div>
                            <div class="se-chat-header-status"><span class="se-chat-status-dot"></span> <?php echo htmlspecialchars($_strings['status_online']); ?></div>
                        </div>
                    </div>
                    <button id="se-chat-reset" title="<?php echo htmlspecialchars($_strings['new_conversation']); ?>" style="background:rgba(255,255,255,0.15);border:none;color:#fff;width:32px;height:32px;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:14px;transition:background 0.2s">
                        <i class="fa-solid fa-rotate-right"></i>
                    </button>
                </div>
                <div id="se-chat-messages"></div>
                <div id="se-chat-input-area">
                    <div class="se-chat-input-wrap">
                        <textarea id="se-chat-input" placeholder="<?php echo htmlspecialchars($config['placeholder_text']); ?>" rows="1"></textarea>
                        <button id="se-chat-send" title="<?php echo htmlspecialchars($_strings['send']); ?>"><i class="fa-solid fa-paper-plane"></i></button>
                    </div>
                    <?php if ($contactUrl !== '') : ?>
                        <div class="se-chat-footer">
                            <a href="<?php echo htmlspecialchars($contactUrl); ?>" target="<?php echo ($config['contact_target'] ?? '') === '_self' ? '_self' : '_blank'; ?>" rel="noopener noreferrer" class="se-chat-footer-link">
                                <i class="fa-solid fa-headset"></i> <?php echo htmlspecialchars($config['contact_text']); ?>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- RIGHT: Chat history panel -->
    <div class="se-history-sidebar-col">
        <div class="se-history-panel">

            <div class="se-history-panel-header">
                <h3><i class="fa-solid fa-clock-rotate-left"></i> <?php echo htmlspecialchars($seT['title']); ?></h3>
                <?php if (!$isGuest) : ?>
                    <span id="se-history-session-count" class="se-history-count"></span>
                <?php endif; ?>
            </div>

            <?php if ($isGuest) : ?>
                <!-- Guest: prompt to log in -->
                <div class="se-history-guest">
                    <i class="fa-solid fa-user-lock"></i>
                    <p><?php echo htmlspecialchars($seT['login']); ?></p>
                </div>

            <?php else : ?>
                <!-- Logged-in user: session list -->
                <div class="se-history-search-wrap">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="se-history-search" placeholder="<?php echo htmlspecialchars($seT['search']); ?>" autocomplete="off">
                </div>

                <div id="se-history-list">
                    <div class="se-history-loading">
                        <i class="fa-solid fa-spinner fa-spin"></i> <?php echo htmlspecialchars($seT['loading']); ?>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>

</div><!-- /.se-history-layout -->

<!-- ===== STYLES ===== -->
<style>
/* Layout */
.se-history-layout {
    display: flex;
    gap: 20px;
    align-items: flex-start;
    font-family: 'DM Sans', -apple-system, BlinkMacSystemFont, sans-serif;
}
.se-history-chat-col {
    flex: 1 1 0;
    min-width: 0;
}
.se-history-sidebar-col {
    width: 340px;
    flex-shrink: 0;
}
@media (max-width: 860px) {
    .se-history-layout { flex-direction: column; }
    .se-history-sidebar-col { width: 100%; }
}

/* Chat panel (mirror default.php) */
.se-chat-panel-inline {
    width: 100%; min-height: 560px; height: 600px;
    background: #fff; border-radius: 16px;
    box-shadow: 0 12px 48px rgba(0,0,0,0.1), 0 0 0 1px rgba(0,0,0,0.05);
    display: flex; flex-direction: column; overflow: hidden;
}
.se-chat-panel-inline #se-chat-messages { flex: 1; overflow-y: auto; }
.se-chat-panel-inline #se-chat-input-area { display: block !important; }
<?php if ($gdprEnabled) : ?>
.se-chat-panel-inline #se-chat-input-area { display: none !important; }
.se-chat-panel-inline #se-chat-input-area.se-gdpr-passed { display: block !important; }
<?php endif; ?>

/* History panel shell */
.se-history-panel {
    background: #fff;
    border-radius: 16px;
    box-shadow: 0 12px 48px rgba(0,0,0,0.1), 0 0 0 1px rgba(0,0,0,0.05);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    height: 600px;
    min-height: 560px;
}
.se-history-panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 16px 18px 12px;
    border-bottom: 1px solid #f0f0f0;
    flex-shrink: 0;
}
.se-history-panel-header h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 700;
    color: #1e293b;
    display: flex;
    align-items: center;
    gap: 8px;
}
.se-history-panel-header h3 i {
    color: var(--se-chat-color, #2E486B);
}
.se-history-count {
    font-size: 12px;
    background: #f1f5f9;
    color: #64748b;
    padding: 2px 8px;
    border-radius: 12px;
    font-weight: 600;
}

/* Search */
.se-history-search-wrap {
    position: relative;
    padding: 12px 14px;
    border-bottom: 1px solid #f0f0f0;
    flex-shrink: 0;
}
.se-history-search-wrap i {
    position: absolute;
    left: 24px;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 13px;
}
#se-history-search {
    width: 100%;
    padding: 8px 12px 8px 30px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    font-size: 13px;
    outline: none;
    box-sizing: border-box;
    transition: border-color 0.2s;
}
#se-history-search:focus { border-color: var(--se-chat-color, #2E486B); }

/* Session list */
#se-history-list {
    flex: 1;
    overflow-y: auto;
    padding: 8px 0;
}
.se-history-loading,
.se-history-empty {
    padding: 40px 20px;
    text-align: center;
    color: #94a3b8;
    font-size: 13px;
}
.se-history-loading i,
.se-history-empty i {
    display: block;
    font-size: 28px;
    margin-bottom: 10px;
    color: #cbd5e1;
}

/* Guest state */
.se-history-guest {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 40px 24px;
    text-align: center;
    color: #94a3b8;
}
.se-history-guest i {
    font-size: 36px;
    margin-bottom: 14px;
    color: #cbd5e1;
}
.se-history-guest p {
    margin: 0;
    font-size: 14px;
    line-height: 1.6;
}

/* Date group label */
.se-history-date-group {
    padding: 8px 16px 4px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: #94a3b8;
}

/* Session item */
.se-history-session {
    border-bottom: 1px solid #f8fafc;
    transition: background 0.15s;
}
.se-history-session:last-child { border-bottom: none; }

.se-history-session-header {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px 16px;
    cursor: pointer;
    user-select: none;
}
.se-history-session-header:hover { background: #f8fafc; }

.se-history-session-icon {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: #f1f5f9;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 13px;
    color: var(--se-chat-color, #2E486B);
    margin-top: 1px;
}
.se-history-session-meta { flex: 1; min-width: 0; }
.se-history-session-title {
    font-size: 13px;
    font-weight: 600;
    color: #1e293b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    margin-bottom: 2px;
}
.se-history-session-preview {
    font-size: 12px;
    color: #64748b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.se-history-session-time {
    font-size: 11px;
    color: #94a3b8;
    white-space: nowrap;
    flex-shrink: 0;
    padding-top: 2px;
}
.se-history-session-toggle {
    font-size: 11px;
    color: #94a3b8;
    flex-shrink: 0;
    padding-top: 4px;
    transition: transform 0.2s;
}
.se-history-session.is-open .se-history-session-toggle { transform: rotate(180deg); }

/* Expanded transcript */
.se-history-transcript {
    display: none;
    padding: 0 14px 12px;
    background: #f8fafc;
    border-top: 1px solid #f0f0f0;
}
.se-history-session.is-open .se-history-transcript { display: block; }
.se-history-transcript-inner {
    max-height: 280px;
    overflow-y: auto;
    padding: 10px 0;
}
.se-history-msg {
    margin-bottom: 8px;
    display: flex;
    gap: 8px;
}
.se-history-msg-role {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    flex-shrink: 0;
    padding-top: 2px;
    width: 28px;
}
.se-history-msg-role.user { color: var(--se-chat-color, #2E486B); }
.se-history-msg-role.ai   { color: #10b981; }
.se-history-msg-text {
    font-size: 12px;
    color: #374151;
    line-height: 1.55;
    white-space: pre-wrap;
    word-break: break-word;
}
.se-history-actions {
    display: flex;
    gap: 8px;
    padding-top: 10px;
    border-top: 1px solid #e2e8f0;
    margin-top: 4px;
}
.se-history-btn {
    flex: 1;
    padding: 7px 0;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    border: none;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    transition: opacity 0.15s;
}
.se-history-btn:hover { opacity: 0.85; }
.se-history-btn-resume {
    background: var(--se-chat-color, #2E486B);
    color: #fff;
}
.se-history-btn-delete {
    background: #fee2e2;
    color: #dc2626;
}
</style>

<!-- ===== JS CONFIG ===== -->
<script>window.SE_CHAT_CONFIG = <?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script src="<?php echo Uri::root(); ?>media/com_seaichat/js/chat-widget.js?v=3.9.2.3" defer></script>

<!-- ===== HISTORY JS ===== -->
<script>
(function () {
    'use strict';

    var TOKEN    = '<?php echo $token; ?>';
    var BASE_URL = '<?php echo $baseUrl; ?>';
    var IS_GUEST = <?php echo $isGuest ? 'true' : 'false'; ?>;
    // v3.9.0: translated text, and the page language for requests and dates.
    var T        = <?php echo json_encode($seT, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var LANG     = <?php echo json_encode((string) $seLangTag); ?>;
    var LANG_QS  = LANG ? '&se_lang=' + encodeURIComponent(LANG) : '';
    var LOCALE   = LANG || [];
    function countText(n, one, many) { return n === 1 ? one : String(many).replace('%d', n); }

    if (IS_GUEST) return;  // Nothing to do for guests

    var historyList    = document.getElementById('se-history-list');
    var historySearch  = document.getElementById('se-history-search');
    var sessionCountEl = document.getElementById('se-history-session-count');
    var allSessions    = [];
    var searchTimer    = null;

    // ---- Load sessions from server ----
    function loadHistory() {
        historyList.innerHTML = '<div class="se-history-loading"><i class="fa-solid fa-spinner fa-spin"></i> ' + escHtml(T.loading) + '</div>';

        var fd = new FormData();
        fd.append(TOKEN, '1');

        fetch(BASE_URL + 'index.php?option=com_seaichat&task=chat.history&format=raw' + LANG_QS, {
            method: 'POST', body: fd, credentials: 'same-origin'
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) {
                historyList.innerHTML = '<div class="se-history-empty"><i class="fa-solid fa-circle-exclamation"></i>' + escHtml(data.error || T.load_error) + '</div>';
                return;
            }
            allSessions = data.sessions || [];
            renderSessions(allSessions);
        })
        .catch(function () {
            historyList.innerHTML = '<div class="se-history-empty"><i class="fa-solid fa-circle-exclamation"></i>' + escHtml(T.load_error) + '</div>';
        });
    }

    // ---- Render session list ----
    function renderSessions(sessions) {
        if (sessionCountEl) {
            sessionCountEl.textContent = countText(sessions.length, T.sessions_one, T.sessions_many);
        }

        if (!sessions.length) {
            historyList.innerHTML = '<div class="se-history-empty"><i class="fa-solid fa-comments"></i>' + escHtml(T.empty) + '</div>';
            return;
        }

        // Group by calendar day
        var groups = {};
        var groupOrder = [];
        sessions.forEach(function (s) {
            var label = formatDateGroup(s.modified);
            if (!groups[label]) { groups[label] = []; groupOrder.push(label); }
            groups[label].push(s);
        });

        var html = '';
        groupOrder.forEach(function (label) {
            html += '<div class="se-history-date-group">' + escHtml(label) + '</div>';
            groups[label].forEach(function (s) {
                html += renderSessionHtml(s);
            });
        });

        historyList.innerHTML = html;
        attachSessionHandlers();
    }

    function renderSessionHtml(s) {
        var messages = [];
        try { messages = JSON.parse(s.messages) || []; } catch (e) {}

        // First user message as title, fallback to timestamp
        var firstUser = '';
        for (var i = 0; i < messages.length; i++) {
            if (messages[i].role === 'user') { firstUser = messages[i].content || ''; break; }
        }
        var title   = firstUser ? truncate(firstUser, 48) : T.session;
        var preview = messages.length ? countText(messages.length, T.messages_one, T.messages_many) : T.empty_session;
        var timeStr = formatTime(s.modified);

        return '<div class="se-history-session" data-session-key="' + escAttr(s.session_key) + '" data-messages="' + escAttr(s.messages) + '">'
            + '<div class="se-history-session-header">'
            + '  <div class="se-history-session-icon"><i class="fa-solid fa-comment-dots"></i></div>'
            + '  <div class="se-history-session-meta">'
            + '    <div class="se-history-session-title">' + escHtml(title) + '</div>'
            + '    <div class="se-history-session-preview">' + escHtml(preview) + '</div>'
            + '  </div>'
            + '  <div class="se-history-session-time">' + escHtml(timeStr) + '</div>'
            + '  <div class="se-history-session-toggle"><i class="fa-solid fa-chevron-down"></i></div>'
            + '</div>'
            + '<div class="se-history-transcript">'
            + '  <div class="se-history-transcript-inner">' + renderMessages(messages) + '</div>'
            + '  <div class="se-history-actions">'
            + '    <button class="se-history-btn se-history-btn-resume" data-action="resume"><i class="fa-solid fa-rotate-left"></i> ' + escHtml(T.resume) + '</button>'
            + '    <button class="se-history-btn se-history-btn-delete" data-action="delete"><i class="fa-solid fa-trash"></i> ' + escHtml(T['delete']) + '</button>'
            + '  </div>'
            + '</div>'
            + '</div>';
    }

    function renderMessages(messages) {
        if (!messages.length) return '<div style="color:#94a3b8;font-size:12px;padding:8px 0">' + escHtml(T.no_messages) + '</div>';
        return messages.map(function (m) {
            var role     = m.role === 'user' ? 'user' : 'ai';
            var roleLabel = escHtml(m.role === 'user' ? T.you : T.ai);
            return '<div class="se-history-msg">'
                + '<span class="se-history-msg-role ' + role + '">' + roleLabel + '</span>'
                + '<span class="se-history-msg-text">' + escHtml(m.content || '') + '</span>'
                + '</div>';
        }).join('');
    }

    // ---- Attach event handlers to rendered sessions ----
    function attachSessionHandlers() {
        var sessions = historyList.querySelectorAll('.se-history-session');
        sessions.forEach(function (el) {
            // Toggle expand/collapse on header click
            var header = el.querySelector('.se-history-session-header');
            header.addEventListener('click', function (e) {
                // Don't collapse if a button inside was clicked
                if (e.target.closest('[data-action]')) return;
                el.classList.toggle('is-open');
            });

            // Resume button
            var resumeBtn = el.querySelector('[data-action="resume"]');
            if (resumeBtn) {
                resumeBtn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    resumeSession(el.dataset.sessionKey, el.dataset.messages);
                });
            }

            // Delete button
            var deleteBtn = el.querySelector('[data-action="delete"]');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    deleteSession(el, el.dataset.sessionKey);
                });
            }
        });
    }

    // ---- Resume: inject session key + messages into the live chat widget ----
    function resumeSession(sessionKey, messagesJson) {
        var messages = [];
        try { messages = JSON.parse(messagesJson) || []; } catch (e) {}

        // Wait for chat widget to be ready (it initialises on DOMContentLoaded via defer)
        var widget = window.SEChat;
        if (!widget) {
            setTimeout(function () { resumeSession(sessionKey, messagesJson); }, 200);
            return;
        }

        // Update the widget's session key so subsequent messages continue this session
        widget.key = sessionKey;

        // Replay messages into the message area
        var msgContainer = document.getElementById('se-chat-messages');
        if (msgContainer) {
            msgContainer.innerHTML = '';
        }
        messages.forEach(function (m) {
            if (m.role === 'user' || m.role === 'assistant') {
                widget.msg(m.role === 'user' ? 'user' : 'assistant', m.content);
            }
        });

        // Scroll chat to bottom
        if (msgContainer) msgContainer.scrollTop = msgContainer.scrollHeight;

        // Focus input
        var input = document.getElementById('se-chat-input');
        if (input) input.focus();

        // Visual feedback: briefly highlight the chat panel
        var panel = document.getElementById('se-chat-panel-inline');
        if (panel) {
            panel.style.transition = 'box-shadow 0.3s';
            panel.style.boxShadow = '0 0 0 3px var(--se-chat-color, #2E486B)44';
            setTimeout(function () { panel.style.boxShadow = ''; }, 800);
        }
    }

    // ---- Delete session ----
    function deleteSession(el, sessionKey) {
        if (!confirm(T.delete_confirm)) return;

        var fd = new FormData();
        fd.append(TOKEN, '1');
        fd.append('session_key', sessionKey);

        fetch(BASE_URL + 'index.php?option=com_seaichat&task=chat.deletesession&format=raw' + LANG_QS, {
            method: 'POST', body: fd, credentials: 'same-origin'
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.success) {
                // Remove from local array and re-render
                allSessions = allSessions.filter(function (s) { return s.session_key !== sessionKey; });
                // Animate out
                el.style.transition = 'opacity 0.25s, max-height 0.3s';
                el.style.overflow   = 'hidden';
                el.style.maxHeight  = el.offsetHeight + 'px';
                requestAnimationFrame(function () {
                    el.style.opacity   = '0';
                    el.style.maxHeight = '0';
                    el.style.padding   = '0';
                });
                setTimeout(function () {
                    el.remove();
                    // Update count
                    if (sessionCountEl) {
                        sessionCountEl.textContent = countText(allSessions.length, T.sessions_one, T.sessions_many);
                    }
                    if (!allSessions.length) {
                        historyList.innerHTML = '<div class="se-history-empty"><i class="fa-solid fa-comments"></i>' + escHtml(T.empty) + '</div>';
                    }
                }, 350);
            }
        })
        .catch(function () {});
    }

    // ---- Search ----
    if (historySearch) {
        historySearch.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                var term = historySearch.value.toLowerCase().trim();
                if (!term) {
                    renderSessions(allSessions);
                    return;
                }
                var filtered = allSessions.filter(function (s) {
                    var text = s.messages || '';
                    return text.toLowerCase().indexOf(term) !== -1;
                });
                renderSessions(filtered);
            }, 300);
        });
    }

    // ---- Utility functions ----
    function escHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function escAttr(str) {
        return escHtml(str).replace(/'/g, '&#39;');
    }
    function truncate(str, len) {
        return str.length > len ? str.substring(0, len) + '…' : str;
    }
    function formatTime(dateStr) {
        if (!dateStr) return '';
        var d = new Date(dateStr.replace(' ', 'T'));
        if (isNaN(d)) return dateStr;
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }
    function formatDateGroup(dateStr) {
        if (!dateStr) return T.unknown_date;
        var d     = new Date(dateStr.replace(' ', 'T'));
        if (isNaN(d)) return dateStr;
        var now   = new Date();
        var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        var day   = new Date(d.getFullYear(), d.getMonth(), d.getDate());
        var diff  = today - day;
        if (diff === 0) return T.today;
        if (diff === 86400000) return T.yesterday;
        if (diff < 7 * 86400000) return d.toLocaleDateString(LOCALE, { weekday: 'long' });
        return d.toLocaleDateString(LOCALE, { day: 'numeric', month: 'long', year: 'numeric' });
    }

    // Boot
    document.addEventListener('DOMContentLoaded', loadHistory);

    // Re-load after a new chat is reset so new sessions appear
    document.addEventListener('se-chat-reset', loadHistory);

}());
</script>
