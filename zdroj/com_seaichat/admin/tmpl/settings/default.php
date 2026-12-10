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

use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.admin', 'com_seaichat/admin.css', ['version' => 'auto']);

$db = \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
$query = $db->getQuery(true)
    ->select($db->quoteName('params'))
    ->from($db->quoteName('#__extensions'))
    ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
    ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
$db->setQuery($query);
$p = json_decode($db->loadResult(), true) ?: [];

$provider = $p['aichat_provider'] ?? 'anthropic';
$apiKey = trim($p['aichat_api_key'] ?? '');
$compatible = $provider === 'openai_compatible';
$token = Session::getFormToken();

// Load published frontend menu items
$menuQuery = $db->getQuery(true)
    ->select('m.id, m.title, m.alias, m.level, m.menutype, mt.title AS menu_title')
    ->from($db->quoteName('#__menu', 'm'))
    ->join('LEFT', $db->quoteName('#__menu_types', 'mt') . ' ON mt.menutype = m.menutype')
    ->where($db->quoteName('m.client_id') . ' = 0')
    ->where($db->quoteName('m.published') . ' = 1')
    ->where($db->quoteName('m.level') . ' > 0')
    ->order('m.menutype ASC, m.lft ASC');
$db->setQuery($menuQuery);
$menuItems = $db->loadObjectList() ?: [];

$selectedMenuItems = $p['aichat_menu_items'] ?? '';
$selectedIds = array_filter(array_map('intval', explode(',', (string) $selectedMenuItems)));

$providerKeyUrls = [
    'anthropic' => ['url' => 'https://console.anthropic.com/settings/keys', 'label' => 'Anthropic Console'],
    'openai'    => ['url' => 'https://platform.openai.com/api-keys', 'label' => 'OpenAI Platform'],
    'gemini'    => ['url' => 'https://aistudio.google.com/apikey', 'label' => 'Google AI Studio'],
    'deepseek'  => ['url' => 'https://platform.deepseek.com/api_keys', 'label' => 'DeepSeek Platform'],
];

$models = [
    'anthropic' => ['claude-fable-5' => 'Claude Fable 5 (Top Tier)', 'claude-opus-4-8' => 'Claude Opus 4.8', 'claude-sonnet-5' => 'Claude Sonnet 5', 'claude-sonnet-4-6' => 'Claude Sonnet 4.6', 'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5'],
    'openai' => [
        'gpt-6-luna' => 'GPT-6 Luna', 'gpt-6.1-terra' => 'GPT-6.1 Terra',
        'gpt-6.2-sol' => 'GPT-6.2 Sol', 'gpt-6.2-astra' => 'GPT-6.2 Astra',
        'gpt-5.6-sol' => 'GPT-5.6 Sol', 'gpt-5.6-terra' => 'GPT-5.6 Terra', 'gpt-5.6-luna' => 'GPT-5.6 Luna',
        'gpt-5.5' => 'GPT-5.5', 'gpt-5.4' => 'GPT-5.4', 'gpt-5.4-mini' => 'GPT-5.4 Mini', 'gpt-5.4-nano' => 'GPT-5.4 Nano',
    ],
    'gemini' => ['gemini-3.1-pro-preview' => 'Gemini 3.1 Pro (Preview)', 'gemini-3.6-flash' => 'Gemini 3.6 Flash', 'gemini-3.5-flash' => 'Gemini 3.5 Flash', 'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash-Lite', 'gemini-3.1-flash-lite' => 'Gemini 3.1 Flash Lite'],
    'deepseek' => ['deepseek-v4-flash' => 'DeepSeek V4 Flash', 'deepseek-v4-pro' => 'DeepSeek V4 Pro'],
];

$dropdownParams = $p;
unset($dropdownParams['aichat_model_openai_id']);


// v3.9.0: per-language text. Offered when the site has more than one content
// language.
$seLang         = \SolarEclipse\Component\SeAiChat\Administrator\Helper\LanguageHelper::class;
$seLanguages    = $seLang::contentLanguages();
$seMultilingual = count($seLanguages) > 1;
$seI18nOn       = $seMultilingual;
$seI18n         = $seI18nOn ? $seLang::allI18n() : [];
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<style>
.se-settings-grid { display:grid; grid-template-columns:1fr 1fr; gap:24px; max-width:1000px; }
.se-settings-full { grid-column: 1 / -1; }
.se-tab-panel { display:none; }
.se-tab-panel.active { display:contents; }
.se-settings-full { grid-column:1/-1; }
@media(max-width:768px) { .se-settings-grid { grid-template-columns:1fr; } }
.se-field { margin-bottom:16px; }
.se-field label { display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:5px; text-transform:uppercase; letter-spacing:0.03em; }
.se-field label i { margin-right:4px; color:#6b7280; }
.se-field .se-hint { font-size:11px; color:#9ca3af; margin-top:4px; }
.se-field input[type=text], .se-field input[type=number], .se-field select, .se-field textarea {
    width:100%; padding:9px 12px; border:1px solid #d1d5db; border-radius:8px; font-size:13px; font-family:inherit; box-sizing:border-box; background:#fff; color:#1a1d26; color-scheme:light;
}
.se-field textarea { resize:vertical; line-height:1.6; }
.se-toggle-group { display:flex; gap:0; border-radius:8px; overflow:hidden; border:1px solid #d1d5db; }
.se-toggle-group button { flex:1; padding:8px 16px; font-size:13px; font-weight:600; font-family:inherit; border:none; cursor:pointer; transition:all 0.15s; background:#f9fafb; color:#6b7280; }
.se-toggle-group button.active { background:#2E486B; color:#fff; }
.se-toggle-group button:hover:not(.active) { background:#f3f4f6; }
.se-menu-picker { max-height:280px; overflow-y:auto; border:1px solid #d1d5db; border-radius:8px; background:#fff; }
.se-menu-group-title { font-size:11px; font-weight:700; color:#6b7280; text-transform:uppercase; letter-spacing:0.05em; padding:10px 14px 4px; background:#f9fafb; border-bottom:1px solid #f0f1f5; position:sticky; top:28px; z-index:1; }
.se-menu-item { display:flex; align-items:center; gap:8px; padding:7px 14px; cursor:pointer; transition:background 0.1s; font-size:13px; color:#374151; border-bottom:1px solid #f9fafb; }
.se-menu-item:hover { background:#f3f4f6; }
.se-menu-item input[type=checkbox] { accent-color:#2E486B; width:16px; height:16px; flex-shrink:0; cursor:pointer; }
.se-menu-toolbar { display:flex; gap:8px; padding:8px 14px; background:#f9fafb; border-bottom:1px solid #e5e7eb; position:sticky; top:0; z-index:2; }
.se-menu-toolbar button { background:none; border:none; color:#2E486B; font-size:12px; font-weight:600; font-family:inherit; cursor:pointer; padding:2px 6px; border-radius:4px; }
.se-menu-toolbar button:hover { background:#e8edf3; }
.se-menu-count { font-size:11px; color:#9ca3af; margin-left:auto; }
.se-avatar-upload-area { display:flex; align-items:center; gap:16px; }
.se-avatar-preview { width:64px; height:64px; border-radius:50%; background:#2E486B; color:#fff; display:flex; align-items:center; justify-content:center; font-size:28px; flex-shrink:0; overflow:hidden; border:2px solid #e5e7eb; }
.se-avatar-preview img { width:100%; height:100%; object-fit:cover; }
.se-avatar-controls { display:flex; gap:8px; flex-wrap:wrap; }
.se-avatar-upload-btn:hover { background:#e8edf3 !important; }
</style>

<div class="se-settings-grid">

    <style>
.se-tabs { display:flex; gap:2px; margin-bottom:0; border-bottom:2px solid #e5e7eb; }
.se-tab-btn {
    padding:10px 18px; font-size:13px; font-weight:600; color:#64748b;
    background:none; border:none; border-bottom:2px solid transparent;
    margin-bottom:-2px; cursor:pointer; transition:all 0.15s; white-space:nowrap;
    font-family:inherit;
}
.se-tab-btn:hover { color:#374151; }
.se-tab-btn.active { color:#2E486B; border-bottom-color:#2E486B; }
.se-tab-panel { display:none; }
.se-tab-panel.active { display:contents; }
</style>

    <?php if ($seMultilingual) : ?>
    <!-- v3.9.0: language being edited -->
    <style>
    .se-i18n-bar { display:flex; align-items:center; flex-wrap:wrap; gap:10px 14px; padding:12px 16px; background:#f0f9ff; border:1px solid #bae6fd; border-radius:10px; font-size:13px; color:#0c4a6e; }
    .se-i18n-bar strong { white-space:nowrap; }
    .se-i18n-langs { display:flex; flex-wrap:wrap; gap:6px; }
    .se-i18n-lang { padding:6px 12px; font-size:12px; font-weight:600; font-family:inherit; color:#0369a1; background:#fff; border:1px solid #bae6fd; border-radius:999px; cursor:pointer; }
    .se-i18n-lang.active { background:#0369a1; border-color:#0369a1; color:#fff; }
    .se-i18n-lang .se-i18n-dot { display:inline-block; width:6px; height:6px; border-radius:50%; background:#f59e0b; margin-left:6px; vertical-align:middle; }
    .se-i18n-note { flex-basis:100%; font-size:12px; color:#0369a1; }
    .se-i18n-badge { display:inline-block; margin-left:6px; font-size:10px; font-weight:700; padding:1px 6px; border-radius:4px; background:#e0f2fe; color:#0369a1; vertical-align:middle; }
    .se-i18n-editing .se-i18n-field { border-color:#38bdf8 !important; box-shadow:0 0 0 2px rgba(56,189,248,0.15); }
    </style>
    <div class="se-settings-full" style="padding-bottom:0">
        <div class="se-i18n-bar" id="se-i18n-bar">
            <strong><i class="fa-solid fa-language" style="margin-right:6px"></i>Text language</strong>
            <div class="se-i18n-langs">
                <button type="button" class="se-i18n-lang active" data-lang="">All languages</button>
                <?php foreach ($seLanguages as $seTag => $seRow) : ?>
                    <button type="button" class="se-i18n-lang" data-lang="<?php echo htmlspecialchars($seTag); ?>"><?php echo htmlspecialchars((string) $seRow->title); ?></button>
                <?php endforeach; ?>
            </div>
            <div class="se-i18n-note" id="se-i18n-note">
                Fields marked <span class="se-i18n-badge" style="margin-left:0"><i class="fa-solid fa-language"></i></span> can have their own text in each language. Pick a language to enter it; a field left empty there uses the <strong>All languages</strong> text.
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tab navigation -->
    <div class="se-settings-full" style="padding-bottom:0;margin-bottom:-8px">
        <div class="se-tabs">
            <button type="button" class="se-tab-btn active" data-tab="general"><i class="fa-solid fa-sliders" style="margin-right:6px"></i>General</button>
            <button type="button" class="se-tab-btn" data-tab="ai"><i class="fa-solid fa-brain" style="margin-right:6px"></i>AI Provider</button>
            <button type="button" class="se-tab-btn" data-tab="prompts"><i class="fa-solid fa-lightbulb" style="margin-right:6px"></i>Prompts</button>
            <button type="button" class="se-tab-btn" data-tab="gdpr"><i class="fa-solid fa-shield-halved" style="margin-right:6px"></i>GDPR</button>
            <button type="button" class="se-tab-btn" data-tab="advanced"><i class="fa-solid fa-gears" style="margin-right:6px"></i>Advanced</button>
        </div>
    </div>

    <!-- General tab -->
    <div class="se-tab-panel active" id="se-tab-general" data-tab-content="general">
    <!-- Chat Widget -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-comments"></i> Chat Widget</h3></div>
        <div class="se-card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-toggle-on"></i> Enable AI Chat</label>
                        <div class="se-toggle-group" data-param="aichat_enabled">
                            <button type="button" data-val="1" class="<?php echo !empty($p['aichat_enabled']) ? 'active' : ''; ?>">Yes</button>
                            <button type="button" data-val="0" class="<?php echo empty($p['aichat_enabled']) ? 'active' : ''; ?>">No</button>
                        </div>
                        <div class="se-hint">Master switch for the AI chatbot.</div>
                    </div>
                </div>
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-bars-staggered"></i> Show Widget on These Pages</label>
                        <div class="se-menu-picker" id="se-menu-picker">
                            <div class="se-menu-toolbar">
                                <button type="button" id="se-menu-all">Select All</button>
                                <button type="button" id="se-menu-none">Select None</button>
                                <span class="se-menu-count"><span id="se-menu-count-num">0</span> selected</span>
                            </div>
                            <?php
                            $currentMenuType = '';
                            foreach ($menuItems as $item) :
                                if ($item->menutype !== $currentMenuType) :
                                    $currentMenuType = $item->menutype;
                            ?>
                                <div class="se-menu-group-title"><?php echo htmlspecialchars($item->menu_title ?: $item->menutype); ?></div>
                            <?php endif;
                                $indent = str_repeat('&nbsp;&nbsp;&nbsp;', max(0, (int)$item->level - 1));
                                $dash = ((int)$item->level > 1) ? '&#x2514; ' : '';
                                $checked = in_array((int)$item->id, $selectedIds) ? 'checked' : '';
                            ?>
                                <label class="se-menu-item">
                                    <input type="checkbox" class="se-menu-cb" value="<?php echo (int)$item->id; ?>" <?php echo $checked; ?> />
                                    <span class="se-menu-label"><span class="se-menu-indent"><?php echo $indent . $dash; ?></span><?php echo htmlspecialchars($item->title); ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (empty($menuItems)) : ?>
                                <div style="padding:20px;text-align:center;color:#9ca3af;font-size:13px">No published menu items found.</div>
                            <?php endif; ?>
                        </div>
                        <input type="hidden" id="se-menu-items-val" data-param="aichat_menu_items" value="<?php echo htmlspecialchars($selectedMenuItems); ?>" />
                        <div class="se-hint">Tick the pages where the floating chat bubble should appear. If none are selected, the widget will not appear on any page.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Appearance -->
    <div class="se-card">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-palette"></i> Appearance</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-image"></i> Bot Avatar</label>
                <div class="se-avatar-upload-area">
                    <div class="se-avatar-preview" id="se-avatar-preview">
                        <?php if (!empty($p['aichat_avatar'])) : ?>
                            <img src="<?php echo rtrim(\Joomla\CMS\Uri\Uri::root(), '/') . '/' . htmlspecialchars($p['aichat_avatar']); ?>" alt="Avatar" id="se-avatar-img" />
                        <?php else : ?>
                            <i class="fa-solid fa-robot" id="se-avatar-icon"></i>
                        <?php endif; ?>
                    </div>
                    <div class="se-avatar-controls">
                        <label class="se-btn se-btn-secondary se-avatar-upload-btn" style="padding:7px 14px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-size:12px">
                            <i class="fa-solid fa-upload"></i> Upload Image
                            <input type="file" id="se-avatar-file" accept="image/jpeg,image/png,image/gif,image/webp,image/svg+xml" style="display:none" />
                        </label>
                        <button type="button" id="se-avatar-remove" class="se-btn se-btn-secondary" style="padding:7px 14px;font-size:12px;color:#dc2626;<?php echo empty($p['aichat_avatar']) ? 'display:none' : ''; ?>"><i class="fa-solid fa-trash"></i> Remove</button>
                    </div>
                </div>
                <div id="se-avatar-result" style="display:none;margin-top:6px;padding:8px 12px;border-radius:6px;font-size:12px"></div>
                <div class="se-hint">Upload a custom avatar image (JPG, PNG, GIF, WebP, SVG — max 2 MB). The default robot icon is used when no avatar is set.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-location-dot"></i> Widget Position</label>
                <select data-param="aichat_widget_position">
                    <option value="bottom-right"  <?php echo ($p['aichat_widget_position'] ?? 'bottom-right') === 'bottom-right'  ? 'selected' : ''; ?>>Bottom Right</option>
                    <option value="bottom-left"   <?php echo ($p['aichat_widget_position'] ?? '') === 'bottom-left'   ? 'selected' : ''; ?>>Bottom Left</option>
                    <option value="bottom-center" <?php echo ($p['aichat_widget_position'] ?? '') === 'bottom-center' ? 'selected' : ''; ?>>Bottom Centre</option>
                    <option value="top-right"     <?php echo ($p['aichat_widget_position'] ?? '') === 'top-right'     ? 'selected' : ''; ?>>Top Right</option>
                    <option value="top-left"      <?php echo ($p['aichat_widget_position'] ?? '') === 'top-left'      ? 'selected' : ''; ?>>Top Left</option>
                    <option value="top-center"    <?php echo ($p['aichat_widget_position'] ?? '') === 'top-center'    ? 'selected' : ''; ?>>Top Centre</option>
                    <option value="middle-right"  <?php echo ($p['aichat_widget_position'] ?? '') === 'middle-right'  ? 'selected' : ''; ?>>Middle Right</option>
                    <option value="middle-left"   <?php echo ($p['aichat_widget_position'] ?? '') === 'middle-left'   ? 'selected' : ''; ?>>Middle Left</option>
                </select>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-door-open"></i> Auto-open on Page Load</label>
                <div class="se-toggle-group" data-param="aichat_auto_open">
                    <button type="button" data-val="1" class="<?php echo ($p['aichat_auto_open'] ?? '0') === '1' ? 'active' : ''; ?>">Yes</button>
                    <button type="button" data-val="0" class="<?php echo ($p['aichat_auto_open'] ?? '0') !== '1' ? 'active' : ''; ?>">No</button>
                </div>
                <div class="se-hint">When enabled, the chat panel opens automatically when the page loads. Default: No (user clicks the bubble to open).</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-droplet"></i> Widget Colour</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" id="se-color-picker" value="<?php echo htmlspecialchars($p['aichat_primary_color'] ?? '#2E486B'); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                    <input type="text" data-param="aichat_primary_color" value="<?php echo htmlspecialchars($p['aichat_primary_color'] ?? '#2E486B'); ?>" maxlength="7" style="width:100px;font-family:monospace" />
                </div>
                <div class="se-hint">Used for the chat launcher, header, buttons and links.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-comment"></i> Visitor Message Bubble</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" class="se-bubble-picker" data-for="aichat_user_bubble_bg" data-default="<?php echo htmlspecialchars(($p['aichat_primary_color'] ?? '#2E486B')); ?>" value="<?php echo htmlspecialchars(($p['aichat_user_bubble_bg'] ?? '') !== '' ? $p['aichat_user_bubble_bg'] : ($p['aichat_primary_color'] ?? '#2E486B')); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                    <input type="text" data-param="aichat_user_bubble_bg" class="se-bubble-text" value="<?php echo htmlspecialchars($p['aichat_user_bubble_bg'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="Default" />
                    <button type="button" class="se-btn se-btn-ghost se-bubble-reset" data-for="aichat_user_bubble_bg" style="padding:6px 10px;font-size:12px">Reset</button>
                </div>
                <div class="se-hint">Background of the visitor’s own messages. Leave blank to use the Widget Colour.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-font"></i> Visitor Message Text</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" class="se-bubble-picker" data-for="aichat_user_bubble_text" data-default="<?php echo htmlspecialchars('#ffffff'); ?>" value="<?php echo htmlspecialchars(($p['aichat_user_bubble_text'] ?? '') !== '' ? $p['aichat_user_bubble_text'] : '#ffffff'); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                    <input type="text" data-param="aichat_user_bubble_text" class="se-bubble-text" value="<?php echo htmlspecialchars($p['aichat_user_bubble_text'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="Default" />
                    <button type="button" class="se-btn se-btn-ghost se-bubble-reset" data-for="aichat_user_bubble_text" style="padding:6px 10px;font-size:12px">Reset</button>
                </div>
                <div class="se-hint">Text colour in the visitor’s messages. Default: white.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-robot"></i> Chatbot Message Bubble</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" class="se-bubble-picker" data-for="aichat_bot_bubble_bg" data-default="<?php echo htmlspecialchars('#ffffff'); ?>" value="<?php echo htmlspecialchars(($p['aichat_bot_bubble_bg'] ?? '') !== '' ? $p['aichat_bot_bubble_bg'] : '#ffffff'); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                    <input type="text" data-param="aichat_bot_bubble_bg" class="se-bubble-text" value="<?php echo htmlspecialchars($p['aichat_bot_bubble_bg'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="Default" />
                    <button type="button" class="se-btn se-btn-ghost se-bubble-reset" data-for="aichat_bot_bubble_bg" style="padding:6px 10px;font-size:12px">Reset</button>
                </div>
                <div class="se-hint">Background of the chatbot’s replies. Default: white.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-font"></i> Chatbot Message Text</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="color" class="se-bubble-picker" data-for="aichat_bot_bubble_text" data-default="<?php echo htmlspecialchars('#1a1d26'); ?>" value="<?php echo htmlspecialchars(($p['aichat_bot_bubble_text'] ?? '') !== '' ? $p['aichat_bot_bubble_text'] : '#1a1d26'); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                    <input type="text" data-param="aichat_bot_bubble_text" class="se-bubble-text" value="<?php echo htmlspecialchars($p['aichat_bot_bubble_text'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="Default" />
                    <button type="button" class="se-btn se-btn-ghost se-bubble-reset" data-for="aichat_bot_bubble_text" style="padding:6px 10px;font-size:12px">Reset</button>
                </div>
                <div class="se-hint">Text colour in the chatbot’s replies. Default: near-black. Keep enough contrast with the bubble so replies stay readable.</div>
            </div>
        </div>
    </div>

    <!-- Behaviour -->
    <div class="se-card">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-sliders"></i> Behaviour</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-arrow-right-to-bracket"></i> Max Messages per Conversation</label>
                <input type="number" data-param="aichat_max_messages" value="<?php echo (int)($p['aichat_max_messages'] ?? 10); ?>" min="2" max="50" style="width:100px" />
                <div class="se-hint">The last allowed message suggests starting a new conversation; after that, further messages in the same conversation are not answered.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-bullseye"></i> Stay on Topic</label>
                <select data-param="aichat_stay_on_topic" style="width:260px">
                    <option value="1" <?php echo (string)($p['aichat_stay_on_topic'] ?? '1') !== '0' ? 'selected' : ''; ?>>On — only help with this website</option>
                    <option value="0" <?php echo (string)($p['aichat_stay_on_topic'] ?? '1') === '0' ? 'selected' : ''; ?>>Off — answer anything</option>
                </select>
                <div class="se-hint">When on, the chatbot politely declines requests unrelated to your website (essays, code, homework, general knowledge) instead of answering them at your API cost.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-store"></i> What Your Website Is About</label>
                <textarea data-param="aichat_scope_description" rows="3" maxlength="600" style="width:100%" placeholder="e.g. An online shop selling garden tools and outdoor furniture, with delivery across Poland."><?php echo htmlspecialchars((string)($p['aichat_scope_description'] ?? '')); ?></textarea>
                <div class="se-hint">Optional. One or two sentences that help the chatbot judge what counts as on topic. Used only when Stay on Topic is on.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-tags"></i> Live VirtueMart Prices</label>
                <select data-param="aichat_vm_live_prices" style="width:260px">
                    <option value="1" <?php echo (string)($p['aichat_vm_live_prices'] ?? '1') !== '0' ? 'selected' : ''; ?>>On — price as shown in the shop</option>
                    <option value="0" <?php echo (string)($p['aichat_vm_live_prices'] ?? '1') === '0' ? 'selected' : ''; ?>>Off — indexed net price</option>
                </select>
                <div class="se-hint">When on, the chatbot asks VirtueMart for the current price of each product it mentions, so it quotes what the visitor would see on the product page (tax, discounts and shopper group included). VirtueMart keeps only net base prices in its database, so the indexed price alone is without tax.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-text-width"></i> Max Message Length (characters)</label>
                <input type="number" data-param="aichat_max_message_chars" value="<?php echo (int)($p['aichat_max_message_chars'] ?? 1000); ?>" min="0" max="20000" style="width:100px" />
                <div class="se-hint">Longer visitor messages are refused without calling the AI. Default: 1000. Set to 0 for no limit.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-gauge-high"></i> Messages per Hour per Visitor</label>
                <input type="number" data-param="aichat_rate_limit_per_hour" value="<?php echo (int)($p['aichat_rate_limit_per_hour'] ?? 60); ?>" min="0" max="10000" style="width:100px" />
                <div class="se-hint">Counted per logged-in user, or per IP address for guests. Default: 60. Set to 0 for no limit. If your site is behind a proxy or CDN, turn on “Behind Load Balancer” in Joomla’s Global Configuration so visitors are counted separately.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-align-left"></i> Max Response Length (tokens)</label>
                <input type="number" data-param="aichat_max_tokens" value="<?php echo (int)($p['aichat_max_tokens'] ?? 2000); ?>" min="256" max="8000" style="width:100px" />
                <div class="se-hint">Controls how long AI responses can be. ~750 words = 1000 tokens. Default: 2000 (~1500 words). Increase for detailed answers, decrease to save API costs. Max: 8000.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-id-badge"></i> Chat Header Title</label>
                <input type="text" data-param="aichat_header_title" value="<?php echo htmlspecialchars($p['aichat_header_title'] ?? 'AI Assistant'); ?>" placeholder="AI Assistant" />
                <div class="se-hint">The name shown in the chat widget header.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-hand-wave"></i> Welcome Message</label>
                <input type="text" data-param="aichat_welcome_message" value="<?php echo htmlspecialchars($p['aichat_welcome_message'] ?? "Hi! I'm your AI assistant. Ask me anything!"); ?>" />
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-keyboard"></i> Input Placeholder Text</label>
                <input type="text" data-param="aichat_placeholder_text" value="<?php echo htmlspecialchars($p['aichat_placeholder_text'] ?? 'Type your question...'); ?>" placeholder="Type your question..." />
                <div class="se-hint">The placeholder text shown in the chat input box before the user starts typing.</div>
            </div>
        </div>
    </div>

    <!-- Contact Link -->
    <div class="se-card">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-headset"></i> Contact Link</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-link"></i> Contact URL</label>
                <input type="text" data-param="aichat_contact_url" value="<?php echo htmlspecialchars($p['aichat_contact_url'] ?? ''); ?>" placeholder="https://yoursite.com/contact-us" />
                <div class="se-hint">URL where users can reach a human. Leave empty to hide the link.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-pen"></i> Link Text</label>
                <input type="text" data-param="aichat_contact_text" value="<?php echo htmlspecialchars($p['aichat_contact_text'] ?? 'Contact Support'); ?>" placeholder="Contact Support" />
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-arrow-up-right-from-square"></i> Open In</label>
                <select data-param="aichat_contact_target">
                    <option value="_blank" <?php echo ($p['aichat_contact_target'] ?? '_blank') === '_blank' ? 'selected' : ''; ?>>New Window</option>
                    <option value="_self" <?php echo ($p['aichat_contact_target'] ?? '') === '_self' ? 'selected' : ''; ?>>Same Window</option>
                </select>
            </div>
        </div>
    </div>

    <!-- Full Page Button -->
    <div class="se-card">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-up-right-and-down-left-from-center"></i> Full Page Button</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-toggle-on"></i> Show Full Page Button</label>
                <div class="se-toggle-group" data-param="aichat_fullpage_enabled">
                    <button type="button" data-val="1" class="<?php echo !empty($p['aichat_fullpage_enabled']) ? 'active' : ''; ?>">Yes</button>
                    <button type="button" data-val="0" class="<?php echo empty($p['aichat_fullpage_enabled']) ? 'active' : ''; ?>">No</button>
                </div>
                <div class="se-hint">When enabled, a button appears at the bottom of the floating chat panel letting users open the chatbot as a full page.</div>
            </div>
            <div class="se-field" id="se-fullpage-url-field" style="<?php echo empty($p['aichat_fullpage_enabled']) ? 'display:none' : ''; ?>">
                <label><i class="fa-solid fa-link"></i> Full Page URL</label>
                <input type="text" data-param="aichat_fullpage_url" value="<?php echo htmlspecialchars($p['aichat_fullpage_url'] ?? ''); ?>" placeholder="/chatbot-with-history" />
                <div class="se-hint">
                    The URL of your full-page chatbot. To set this up:
                    <ol style="margin:6px 0 0 16px;padding:0;line-height:1.8">
                        <li>Go to <strong>Menus → Your Menu → Add New Menu Item</strong></li>
                        <li>Click <strong>Select</strong> next to Menu Item Type</li>
                        <li>Choose <strong>SE AI Chatbot → AI Chatbot with History</strong> (or <em>AI Chatbot</em> for the standard page)</li>
                        <li>Give it a title, set an alias (e.g. <code>chatbot</code>), and save</li>
                        <li>Copy the page URL (e.g. <code>/chatbot</code>) and paste it in the box above</li>
                    </ol>
                    The full-page view shows the chat alongside the user's previous session history (logged-in users only).
                </div>
            </div>
            <div class="se-field" id="se-fullpage-text-field" style="<?php echo empty($p['aichat_fullpage_enabled']) ? 'display:none' : ''; ?>">
                <label><i class="fa-solid fa-pen"></i> Button Label</label>
                <input type="text" data-param="aichat_fullpage_text" value="<?php echo htmlspecialchars($p['aichat_fullpage_text'] ?? 'Open full page'); ?>" placeholder="Open full page" />
                <div class="se-hint">The text shown on the button. Default: Open full page.</div>
            </div>
        </div>
    </div>

    <!-- Guest User Settings -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-user"></i> Guest User Settings</h3></div>
        <div class="se-card-body">
            <p style="margin:0 0 14px;color:#4b5563;font-size:13px;line-height:1.6">Control how the chatbot behaves for non-logged-in (guest) users. Knowledge base sources can be set to Public or Members Only individually.</p>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-comment-slash"></i> Max Messages (Guests)</label>
                        <input type="number" data-param="aichat_guest_max_messages" value="<?php echo (int)($p['aichat_guest_max_messages'] ?? 5); ?>" min="1" max="50" style="width:80px" />
                        <div class="se-hint">Max questions a guest can ask per session. Default: 5. Main max messages applies to logged-in users.</div>
                    </div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-headset"></i> Guest Contact URL</label>
                        <input type="text" data-param="aichat_guest_contact_url" value="<?php echo htmlspecialchars($p['aichat_guest_contact_url'] ?? ''); ?>" placeholder="Leave empty to use default contact URL" />
                    </div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-tag"></i> Members-Only Tag (DOCman)</label>
                        <input type="text" data-param="aichat_members_tag"
                            value="<?php echo htmlspecialchars($p['aichat_members_tag'] ?? 'members-only'); ?>"
                            placeholder="members-only" style="max-width:220px" />
                        <div class="se-hint">
                            DOCman documents tagged with this tag will only be shown to logged-in users. Default: <code>members-only</code>.<br>
                            After changing this, re-index your DOCman KB sources for it to take effect.
                        </div>
                    </div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-tag"></i> Guest Contact Label</label>
                        <input type="text" data-param="aichat_guest_contact_text" value="<?php echo htmlspecialchars($p['aichat_guest_contact_text'] ?? ''); ?>" placeholder="e.g. Log in for full access" />
                        <div class="se-hint">Shown to guests instead of the default contact link text.</div>
                    </div>
                </div>
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-terminal"></i> Guest System Prompt Suffix</label>
                        <textarea data-param="aichat_guest_system_prompt_suffix" rows="6" style="width:100%;font-size:13px;padding:8px;border:1px solid #d1d5db;border-radius:8px;resize:vertical" placeholder="e.g. You are speaking with a guest user. Keep responses concise and encourage them to log in for more detailed help."><?php echo htmlspecialchars($p['aichat_guest_system_prompt_suffix'] ?? ''); ?></textarea>
                        <div class="se-hint">Appended to the system prompt only for guests. Use to adjust tone, brevity, or prompt login.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- Save All -->
    <div class="se-settings-full" style="text-align:right;padding-top:4px">
        <button type="button" class="se-save-btn se-btn se-btn-primary" style="padding:12px 32px;font-size:14px">
            <i class="fa-solid fa-floppy-disk se-save-icon"></i> Save All Settings
        </button>
        <div class="se-save-result" style="display:none;margin-top:10px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5;text-align:left"></div>
    </div>

    </div>

    <!-- AI Provider tab -->
    <div class="se-tab-panel" id="se-tab-ai" data-tab-content="ai">
    <!-- Provider & Model -->
    <div class="se-card">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-brain"></i> AI Provider</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-server"></i> Provider</label>
                <select id="se-provider" data-param="aichat_provider">
                    <option value="anthropic" <?php echo $provider === 'anthropic' ? 'selected' : ''; ?>>Anthropic (Claude)</option>
                    <option value="openai" <?php echo $provider === 'openai' ? 'selected' : ''; ?>>OpenAI (GPT)</option>
                    <option value="openai_compatible" <?php echo $compatible ? 'selected' : ''; ?>>OpenAI-compatible</option>
                    <option value="gemini" <?php echo $provider === 'gemini' ? 'selected' : ''; ?>>Google (Gemini)</option>
                    <option value="deepseek" <?php echo $provider === 'deepseek' ? 'selected' : ''; ?>>DeepSeek</option>
                </select>
            </div>
            <div class="se-field se-standard-model" <?php echo $compatible ? 'hidden' : ''; ?>>
                <label><i class="fa-solid fa-microchip"></i> Model</label>
                <?php foreach ($models as $prov => $modList) : ?>
                    <?php $currentModel = \SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper::getModelForProviderStatic($prov, $dropdownParams); ?>
                    <select id="se-model-<?php echo $prov; ?>" data-param="aichat_model_<?php echo $prov === 'anthropic' ? '' : $prov; ?>" class="se-model-select" style="<?php echo $prov !== $provider ? 'display:none' : ''; ?>" data-provider="<?php echo $prov; ?>">
                        <?php foreach ($modList as $val => $label) : ?>
                            <option value="<?php echo $val; ?>"
                                <?php echo $currentModel === $val ? 'selected' : ''; ?>>
                                <?php echo $label; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endforeach; ?>
            </div>
            <div class="se-field se-openai-only" <?php echo $provider === 'openai' ? '' : 'hidden'; ?>>
                <label for="se-openai-model-id">OpenAI model ID</label>
                <input type="text" id="se-openai-model-id" data-param="aichat_model_openai_id" maxlength="200"
                    value="<?php echo htmlspecialchars($p['aichat_model_openai_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" />
                <div class="se-hint">Optional. Leave blank to use the model selected above.</div>
            </div>
            <div class="se-field se-compatible-only" <?php echo $compatible ? '' : 'hidden'; ?>>
                <label for="se-compatible-endpoint">Chat Completions URL</label>
                <input type="url" id="se-compatible-endpoint" data-param="aichat_compatible_endpoint" maxlength="2048"
                    placeholder="https://api.example.com/v1/chat/completions"
                    value="<?php echo htmlspecialchars($p['aichat_compatible_endpoint'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" />
            </div>
            <div class="se-field se-compatible-only" <?php echo $compatible ? '' : 'hidden'; ?>>
                <label for="se-compatible-model">Model ID</label>
                <input type="text" id="se-compatible-model" data-param="aichat_compatible_model" maxlength="200"
                    value="<?php echo htmlspecialchars($p['aichat_compatible_model'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" />
            </div>
            <div class="se-field se-gemini-only" style="<?php echo $provider !== 'gemini' ? 'display:none' : ''; ?>">
                <label><i class="fa-solid fa-gauge-high"></i> Gemini Response Speed</label>
                <select data-param="aichat_gemini_thinking">
                    <?php $gt = $p['aichat_gemini_thinking'] ?? 'low'; ?>
                    <option value="minimal" <?php echo $gt === 'minimal' ? 'selected' : ''; ?>>Fastest (minimal reasoning)</option>
                    <option value="low" <?php echo $gt === 'low' ? 'selected' : ''; ?>>Fast (low reasoning) — recommended</option>
                    <option value="medium" <?php echo $gt === 'medium' ? 'selected' : ''; ?>>Balanced (medium reasoning)</option>
                    <option value="high" <?php echo $gt === 'high' ? 'selected' : ''; ?>>Slowest (deep reasoning)</option>
                </select>
                <div class="se-hint">Gemini 3 models "think" before replying, which by default can add 20-40 seconds per answer. Fast (low) is recommended for knowledge-base chatbots. Note: minimal is not supported by Gemini 3.1 Pro.</div>
            </div>
        </div>
    </div>

    <!-- API Key -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-key"></i> API Key</h3></div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-key"></i> API Key</label>
                <div style="display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap">
                    <input type="password" id="se-api-key" autocomplete="off" aria-label="Provider API key"
                        placeholder="Paste your API key here..." value="<?php echo htmlspecialchars($apiKey); ?>"
                        style="flex:1;min-width:300px;<?php echo $compatible ? 'display:none;' : ''; ?>" />
                    <input type="password" id="se-compatible-key" autocomplete="new-password" aria-label="OpenAI-compatible API key"
                        placeholder="<?php echo !empty($p['aichat_compatible_api_key']) && ($p['aichat_compatible_key_endpoint'] ?? null) === ($p['aichat_compatible_endpoint'] ?? '') ? 'Saved key. Paste it again to test or enter a replacement.' : 'Paste the key issued for this endpoint.'; ?>"
                        style="flex:1;min-width:300px;<?php echo $compatible ? '' : 'display:none;'; ?>" />
                    <button type="button" id="se-test-btn" class="se-btn se-btn-primary" style="padding:9px 18px;white-space:nowrap"><i class="fa-solid fa-vial" id="se-test-icon"></i> Test</button>
                    <button type="button" id="se-save-btn" class="se-btn se-btn-primary" style="padding:9px 18px;white-space:nowrap;background:#10b981"><i class="fa-solid fa-floppy-disk" id="se-save-icon"></i> Save Key</button>
                </div>
                <?php $keyLink = $providerKeyUrls[$provider] ?? $providerKeyUrls['openai']; ?>
                <div class="se-hint" id="se-key-link" <?php echo $compatible ? 'hidden' : ''; ?>>Get your key from
                    <a href="<?php echo $keyLink['url']; ?>" target="_blank" rel="noopener" id="se-key-link-a"><?php echo $keyLink['label']; ?></a>
                </div>
                <div class="se-hint">Use Save All Settings to save the provider and model. Then use Save Key to store the API key.</div>
            </div>
            <div id="se-result" style="display:none;margin-top:4px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5"></div>
        </div>
    </div>


    <!-- Save All -->
    <div class="se-settings-full" style="text-align:right;padding-top:4px">
        <button type="button" class="se-save-btn se-btn se-btn-primary" style="padding:12px 32px;font-size:14px">
            <i class="fa-solid fa-floppy-disk se-save-icon"></i> Save All Settings
        </button>
        <div class="se-save-result" style="display:none;margin-top:10px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5;text-align:left"></div>
    </div>

    </div>

    <!-- Prompts & Behaviour tab -->
    <div class="se-tab-panel" id="se-tab-prompts" data-tab-content="prompts">
    <!-- Suggested Prompts -->
    <div class="se-card se-settings-full">
        <div class="se-card-header">
            <h3 class="se-card-title">
                <i class="fa-solid fa-lightbulb"></i> Suggested Prompts
            </h3>
        </div>
        <div class="se-card-body">
            <p style="margin:0 0 14px;color:#4b5563;font-size:13px;line-height:1.6">
                Suggested prompts appear as clickable chips above the chat input. They help users know what to ask and increase engagement.
            </p>

            <div class="se-field">
                <label><i class="fa-solid fa-toggle-on"></i> Suggested Prompts</label>
                <div class="se-toggle-group" data-param="aichat_prompts_enabled">
                    <button type="button" data-val="1" class="<?php echo ($p['aichat_prompts_enabled'] ?? '1') === '1' ? 'active' : ''; ?>">Enabled</button>
                    <button type="button" data-val="0" class="<?php echo ($p['aichat_prompts_enabled'] ?? '1') !== '1' ? 'active' : ''; ?>">Disabled</button>
                </div>
            </div>

            <div id="se-prompts-content" style="<?php echo ($p['aichat_prompts_enabled'] ?? '1') !== '1' ? 'display:none' : ''; ?>">

            <!-- Hidden input holds the JSON array — gets collected by save mechanism -->
            <input type="hidden" id="se-prompts-value" data-param="aichat_suggested_prompts"
                value="<?php echo htmlspecialchars($p['aichat_suggested_prompts'] ?? '[]'); ?>" />

            <div id="se-prompts-list" style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px">
                <?php
                $existingPrompts = json_decode($p['aichat_suggested_prompts'] ?? '[]', true) ?: [];
                if (empty($existingPrompts)) $existingPrompts = [''];
                foreach ($existingPrompts as $idx => $prompt) :
                ?>
                <div class="se-prompt-row" style="display:flex;gap:8px;align-items:center">
                    <input type="text" class="se-prompt-input"
                        value="<?php echo htmlspecialchars($prompt); ?>"
                        placeholder="e.g. How do I contact support?"
                        style="flex:1;padding:9px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:13px" />
                    <button type="button" class="se-prompt-delete"
                        onclick="sePromptDelete(this)"
                        title="Remove"
                        style="background:#fee2e2;border:1px solid #fecaca;border-radius:6px;padding:7px 10px;cursor:pointer;color:#dc2626;font-size:13px;flex-shrink:0">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                </div>
                <?php endforeach; ?>
            </div>

            <button type="button" id="se-prompt-add" onclick="sePromptAdd()"
                style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:#f1f5f9;border:1px solid #e2e8f0;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;color:#374151">
                <i class="fa-solid fa-plus"></i> Add another prompt
            </button>

            <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f0f0f0">
                <div class="se-field" style="margin-bottom:0">
                    <label><i class="fa-solid fa-repeat"></i> Keep prompts visible after first message</label>
                    <div class="se-toggle-group" data-param="aichat_prompts_persist">
                        <button type="button" data-val="1" class="<?php echo ($p['aichat_prompts_persist'] ?? '0') === '1' ? 'active' : ''; ?>">Yes — always visible</button>
                        <button type="button" data-val="0" class="<?php echo ($p['aichat_prompts_persist'] ?? '0') !== '1' ? 'active' : ''; ?>">No — hide after first message</button>
                    </div>
                    <div class="se-hint" style="margin-top:6px">
                        <strong>Yes</strong> — chips stay visible throughout the conversation so users can quickly switch topics at any time.<br>
                        <strong>No</strong> — chips disappear after the first message is sent, keeping the interface clean.
                    </div>
                </div>
            </div>

            </div><!-- /se-prompts-content -->

            <!-- Follow-up suggestions after each AI response -->
            <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f0f0f0">
                <div class="se-field" style="margin-bottom:0">
                    <label>
                        <i class="fa-solid fa-reply-all"></i> In-conversation Follow-up Suggestions
                    </label>
                    <div class="se-toggle-group" data-param="aichat_followup_suggestions_enabled">
                        <button type="button" data-val="1" class="<?php echo ($p['aichat_followup_suggestions_enabled'] ?? '0') === '1' ? 'active' : ''; ?>">Enabled</button>
                        <button type="button" data-val="0" class="<?php echo ($p['aichat_followup_suggestions_enabled'] ?? '0') !== '1' ? 'active' : ''; ?>">Disabled</button>
                    </div>
                    <div class="se-hint" style="margin-top:6px">After each AI response, 3 short follow-up question chips appear below the answer, tailored to what was just discussed. Clicking one sends it instantly. No extra API call — suggestions are generated as part of the same response.</div>
                </div>
            </div>

            <!-- Continue where you left off -->
            <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f0f0f0">
                <div class="se-field" style="margin-bottom:0">
                    <label><i class="fa-solid fa-clock-rotate-left"></i> "Continue where you left off" chips</label>
                    <div class="se-toggle-group" data-param="aichat_recent_prompts_enabled">
                        <button type="button" data-val="1" class="<?php echo ($p['aichat_recent_prompts_enabled'] ?? '1') === '1' ? 'active' : ''; ?>">Enabled</button>
                        <button type="button" data-val="0" class="<?php echo ($p['aichat_recent_prompts_enabled'] ?? '1') !== '1' ? 'active' : ''; ?>">Disabled</button>
                    </div>
                    <div class="se-hint" style="margin-top:6px">When enabled, logged-in users see chips showing their last questions when they open the chat. Only shown when AI suggestions is disabled — AI suggestions takes priority when both are on.</div>
                </div>
            </div>

            <!-- AI-generated suggestions from history — always visible regardless of prompts enabled state -->
            <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f0f0f0">
                <div class="se-field" style="margin-bottom:0">
                    <label>
                        <i class="fa-solid fa-brain"></i> AI-Suggested Prompts from Chat History
                    </label>

                    <div class="se-toggle-group" data-param="aichat_ai_suggestions_enabled">
                        <button type="button" data-val="1" class="<?php echo ($p['aichat_ai_suggestions_enabled'] ?? '0') === '1' ? 'active' : ''; ?>">Enabled</button>
                        <button type="button" data-val="0" class="<?php echo ($p['aichat_ai_suggestions_enabled'] ?? '0') !== '1' ? 'active' : ''; ?>">Disabled</button>
                    </div>

                    <!-- Disclaimer -->
                    <div style="margin-top:10px;padding:12px 14px;background:#fef9c3;border:1px solid #fde68a;border-radius:8px;font-size:12px;color:#92400e;line-height:1.7">
                        <div style="font-weight:700;margin-bottom:4px"><i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:5px"></i>Before enabling — please read</div>
                        <ul style="margin:0 0 0 16px;padding:0">
                            <li><strong>API cost:</strong> This makes an extra AI API call for every logged-in user who opens the chat widget, charged to your API key. On a busy site with many logged-in users this can add up significantly.</li>
                            <li><strong>Latency:</strong> Chips appear 1–3 seconds after the widget opens while the AI processes the request. The chat is usable immediately — chips arrive asynchronously.</li>
                            <li><strong>Minimum history:</strong> Only fires if the user has at least 1 previous session. New users with no history see nothing.</li>
                            <li><strong>Token usage:</strong> Sends a short summary of the user's last 3 sessions (first question + last AI reply per session) — approximately 300–600 tokens per call.</li>
                            <li><strong>Caching:</strong> Results are cached in the user's browser session (sessionStorage) so it only calls the API once per browser session, not on every page load.</li>
                            <li><strong>Privacy:</strong> Previous chat content is sent to your configured AI provider (<?php echo htmlspecialchars($p['aichat_provider'] ?? 'Anthropic'); ?>) for analysis. Ensure this is reflected in your privacy policy.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- System Prompt -->
    <div class="se-card se-settings-full">
        <div class="se-card-header">
            <h3 class="se-card-title">
                <i class="fa-solid fa-terminal"></i> System Prompt
            </h3>
        </div>
        <div class="se-card-body">
            <div class="se-field">
                <label><i class="fa-solid fa-robot"></i> AI Instructions</label>
                <textarea data-param="aichat_system_prompt" rows="5"
                ><?php echo htmlspecialchars($p['aichat_system_prompt'] ?? 'You are a helpful AI assistant. Answer questions based on the provided documentation. If you cannot find the answer, say so honestly. Be concise, friendly and professional. Do not make up information. When referencing pages or links, always use the full URL including https:// and format them as Markdown links: [Link text](https://example.com).'); ?></textarea>
                <div class="se-hint">Instructions given to the AI. Customise its personality and behaviour.</div>
                <div class="se-hint" style="margin-top:6px;padding:10px 12px;background:#f0f4f9;border:1px solid #d6e0ec;border-radius:8px;color:#374151">
                    <i class="fa-solid fa-lightbulb" style="color:#2E486B;margin-right:4px"></i>
                    <strong>Not sure what to write?</strong> Ask your AI (ChatGPT, Gemini, Claude) to draft a system prompt for your site: tell it what your site is, who your visitors are and what the chatbot should and shouldn't do. Or start from our example and adapt it.
                    Each knowledge base result is given to the AI with its page's full web address, so you can ask it to link to the pages it mentions.
                    <div style="margin-top:8px">
                        <button type="button" id="se-sp-example" class="se-btn se-btn-secondary" style="padding:6px 12px;font-size:12px"><i class="fa-solid fa-wand-magic-sparkles"></i> Insert example prompt</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Call to Actions -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-bullhorn"></i> Call to Actions</h3></div>
        <div class="se-card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-toggle-on"></i> Enable CTA Buttons</label>
                        <div class="se-toggle-group" data-param="aichat_cta_enabled">
                            <button type="button" data-val="1" class="<?php echo ($p['aichat_cta_enabled'] ?? '1') === '1' ? 'active' : ''; ?>">Yes</button>
                            <button type="button" data-val="0" class="<?php echo ($p['aichat_cta_enabled'] ?? '1') === '0' ? 'active' : ''; ?>">No</button>
                        </div>
                        <div class="se-hint">Show keyword-triggered CTA buttons in chat responses. <a href="<?php echo \Joomla\CMS\Router\Route::_('index.php?option=com_seaichat&view=calltoactions'); ?>" style="color:#2E486B;font-weight:600">Manage CTAs <i class="fa-solid fa-external-link" style="font-size:9px"></i></a></div>
                    </div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-toggle-on"></i> Enable Source Links</label>
                        <div class="se-toggle-group" data-param="aichat_sources_enabled">
                            <button type="button" data-val="1" class="<?php echo ($p['aichat_sources_enabled'] ?? '1') === '1' ? 'active' : ''; ?>">Yes</button>
                            <button type="button" data-val="0" class="<?php echo ($p['aichat_sources_enabled'] ?? '1') === '0' ? 'active' : ''; ?>">No</button>
                        </div>
                        <div class="se-hint">Show "Read more" links to the documentation pages the AI used to answer.</div>
                    </div>
                    <div style="display:flex;gap:16px">
                        <div class="se-field" style="flex:1">
                            <label><i class="fa-solid fa-hashtag"></i> Max CTA Buttons</label>
                            <input type="number" data-param="aichat_cta_max" value="<?php echo (int)($p['aichat_cta_max'] ?? 3); ?>" min="1" max="10" style="width:80px" />
                            <div class="se-hint">Per response.</div>
                        </div>
                        <div class="se-field" style="flex:1">
                            <label><i class="fa-solid fa-hashtag"></i> Max Source Links</label>
                            <input type="number" data-param="aichat_sources_max" value="<?php echo (int)($p['aichat_sources_max'] ?? 3); ?>" min="1" max="10" style="width:80px" />
                            <div class="se-hint">Per response.</div>
                        </div>
                    </div>
                </div>
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-fill-drip"></i> Button Background</label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="color" id="se-cta-bg-picker" value="<?php echo htmlspecialchars($p['aichat_cta_bg_color'] ?? ($p['aichat_primary_color'] ?? '#2E486B')); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                            <input type="text" data-param="aichat_cta_bg_color" id="se-cta-bg-text" value="<?php echo htmlspecialchars($p['aichat_cta_bg_color'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="<?php echo htmlspecialchars($p['aichat_primary_color'] ?? '#2E486B'); ?>" />
                        </div>
                        <div class="se-hint">Leave empty to use the widget colour.</div>
                    </div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-font"></i> Button Text Colour</label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="color" id="se-cta-text-picker" value="<?php echo htmlspecialchars($p['aichat_cta_text_color'] ?? '#ffffff'); ?>" style="width:40px;height:36px;border:1px solid #d1d5db;border-radius:6px;padding:2px;cursor:pointer" />
                            <input type="text" data-param="aichat_cta_text_color" id="se-cta-text-text" value="<?php echo htmlspecialchars($p['aichat_cta_text_color'] ?? ''); ?>" maxlength="7" style="width:100px;font-family:monospace" placeholder="#ffffff" />
                        </div>
                        <div class="se-hint">Colour of the text and icon on CTA buttons.</div>
                    </div>
                    <div style="margin-top:16px">
                        <div style="font-size:11px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:0.03em;margin-bottom:8px">Preview</div>
                        <div style="background:#f9fafb;border-radius:8px;padding:12px">
                            <a href="#" id="se-cta-preview-btn" onclick="return false" style="display:inline-flex;align-items:center;gap:5px;padding:7px 14px;background:<?php echo htmlspecialchars($p['aichat_cta_bg_color'] ?? ($p['aichat_primary_color'] ?? '#2E486B')); ?>;color:<?php echo htmlspecialchars($p['aichat_cta_text_color'] ?? '#ffffff'); ?>;border-radius:8px;font-size:12px;font-weight:600;text-decoration:none;cursor:default">
                                <i class="fa-solid fa-ticket"></i> Open a Ticket
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>


    <!-- Save All -->
    <div class="se-settings-full" style="text-align:right;padding-top:4px">
        <button type="button" class="se-save-btn se-btn se-btn-primary" style="padding:12px 32px;font-size:14px">
            <i class="fa-solid fa-floppy-disk se-save-icon"></i> Save All Settings
        </button>
        <div class="se-save-result" style="display:none;margin-top:10px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5;text-align:left"></div>
    </div>

    </div>

    <!-- GDPR tab -->
    <div class="se-tab-panel" id="se-tab-gdpr" data-tab-content="gdpr">
    <!-- GDPR Compliance -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-shield-halved"></i> GDPR Compliance</h3></div>
        <div class="se-card-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-toggle-on"></i> Enable GDPR Consent</label>
                        <div class="se-toggle-group" data-param="aichat_gdpr_enabled">
                            <button type="button" data-val="1" class="<?php echo !empty($p['aichat_gdpr_enabled']) ? 'active' : ''; ?>">Yes</button>
                            <button type="button" data-val="0" class="<?php echo empty($p['aichat_gdpr_enabled']) ? 'active' : ''; ?>">No</button>
                        </div>
                        <div class="se-hint">When enabled, users must accept a GDPR consent notice before using the chat. The notice will automatically display the name of the AI provider you have configured.</div>
                    </div>
                </div>
                <div>
                    <div class="se-field">
                        <label><i class="fa-solid fa-link"></i> Privacy Policy URL</label>
                        <input type="text" data-param="aichat_gdpr_privacy_url" value="<?php echo htmlspecialchars($p['aichat_gdpr_privacy_url'] ?? ''); ?>" placeholder="https://yoursite.com/privacy-policy" />
                        <div class="se-hint">Linked from the consent text via the <code>{privacy_link}</code> placeholder (or the English words "privacy policy"). Leave empty to show plain text.</div>
                    </div>
                </div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-file-lines"></i> GDPR Consent Text</label>
                <textarea data-param="aichat_gdpr_text" rows="4"><?php echo htmlspecialchars($p['aichat_gdpr_text'] ?? 'This chatbot stores messages and conversation history and sends them to {ai_provider} to respond to you. Please do not share personal information. See our privacy policy for details.'); ?></textarea>
                <div class="se-hint">Placeholders: <code>{ai_provider}</code> is replaced with the name of your configured AI provider (e.g. Anthropic Claude, OpenAI GPT). <code>{privacy_link}</code> inserts a link to your Privacy Policy URL — use <code>{privacy_link:Datenschutzerkl&auml;rung}</code> to set the link text in any language. Simple HTML links (<code>&lt;a href="https://..."&gt;text&lt;/a&gt;</code>) are also allowed.</div>
            </div>
        </div>
    </div>


    <!-- Save All -->
    <div class="se-settings-full" style="text-align:right;padding-top:4px">
        <button type="button" class="se-save-btn se-btn se-btn-primary" style="padding:12px 32px;font-size:14px">
            <i class="fa-solid fa-floppy-disk se-save-icon"></i> Save All Settings
        </button>
        <div class="se-save-result" style="display:none;margin-top:10px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5;text-align:left"></div>
    </div>

    </div>

    <!-- Advanced tab -->
    <div class="se-tab-panel" id="se-tab-advanced" data-tab-content="advanced">
    <!-- Google Docs & Sheets (v3.8.0) -->
    <?php
    $gSa = \SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsHelper::getStoredServiceAccount();
    ?>
    <div class="se-card se-settings-full" id="se-google-card">
        <div class="se-card-header">
            <h3 class="se-card-title">
                <i class="fa-brands fa-google"></i> Google Docs &amp; Sheets
            </h3>
        </div>
        <div class="se-card-body">
            <p style="margin:0 0 14px;color:#4b5563;font-size:13px;line-height:1.6">
                Documents shared as <strong>"Anyone with the link"</strong> need no setup here — just add their links to a
                <em>Google Docs &amp; Sheets</em> knowledge base source. For <strong>private documents and whole Drive folders</strong>,
                connect a Google Cloud service account below and share the documents with its email address.
            </p>

            <div id="se-g-status" style="margin-bottom:14px;padding:10px 14px;border-radius:8px;font-size:13px;<?php echo $gSa ? 'background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46' : 'background:#f8fafc;border:1px solid #e2e8f0;color:#64748b'; ?>">
                <?php if ($gSa): ?>
                    <i class="fa-solid fa-circle-check" style="margin-right:6px"></i>
                    Service account connected: <code id="se-g-email" style="user-select:all"><?php echo htmlspecialchars($gSa['client_email']); ?></code>
                    <?php if ($gSa['project_id'] !== ''): ?> <span style="color:#6b7280">(project <?php echo htmlspecialchars($gSa['project_id']); ?>)</span><?php endif; ?>
                    <div style="margin-top:6px;font-size:12px">Share each document or folder with this address (Viewer).</div>
                <?php else: ?>
                    <i class="fa-solid fa-circle-info" style="margin-right:6px"></i> No service account connected.
                <?php endif; ?>
            </div>

            <details <?php echo $gSa ? '' : 'open'; ?> style="margin-bottom:14px;font-size:13px;color:#374151">
                <summary style="cursor:pointer;font-weight:600">How to create a service account (about 5 minutes)</summary>
                <ol style="margin:10px 0 0 18px;line-height:1.8">
                    <li>Go to <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">console.cloud.google.com</a> and create a project (any name).</li>
                    <li>Open <strong>APIs &amp; Services → Library</strong> and enable both the <strong>Google Drive API</strong> and the <strong>Google Sheets API</strong>.</li>
                    <li>Open <strong>IAM &amp; Admin → Service Accounts</strong>, click <strong>Create service account</strong>, give it a name and click <strong>Done</strong> (no roles needed).</li>
                    <li>Open the new account, go to <strong>Keys → Add key → Create new key → JSON</strong>. A <code>.json</code> file downloads.</li>
                    <li>Open that file in a text editor, copy everything, paste it below and click <strong>Save key</strong>.</li>
                    <li>In Google Drive, share your documents or folders with the service account's email address as <strong>Viewer</strong>.</li>
                </ol>
                <div style="margin-top:8px;font-size:12px;color:#92400e;background:#fef9c3;border:1px solid #fde68a;border-radius:6px;padding:8px 12px">
                    <i class="fa-solid fa-triangle-exclamation" style="margin-right:4px"></i>
                    If your organisation blocks service account key creation (Google Workspace policy <em>iam.disableServiceAccountKeyCreation</em>), ask your Workspace admin, or use public links instead.
                </div>
            </details>

            <div class="se-field">
                <label><i class="fa-solid fa-key"></i> <?php echo $gSa ? 'Replace service account key' : 'Service account JSON key'; ?></label>
                <textarea id="se-g-json" rows="5" spellcheck="false" autocomplete="off" style="font-family:monospace;font-size:11px" placeholder='{ "type": "service_account", "project_id": "…", "private_key": "-----BEGIN PRIVATE KEY-----…", "client_email": "…@….iam.gserviceaccount.com", … }'></textarea>
                <div class="se-hint">The key is stored in this site's database and never shown again. It only needs read access.</div>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <button type="button" id="se-g-save" style="padding:8px 16px;background:#2E486B;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600">
                    <i class="fa-solid fa-floppy-disk"></i> Save key
                </button>
                <?php if ($gSa): ?>
                <input type="text" id="se-g-test-url" placeholder="Optional: a Doc, Sheet or folder link to test" style="flex:1;min-width:220px;padding:7px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:12px" />
                <button type="button" id="se-g-test" style="padding:8px 16px;background:#10b981;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600">
                    <i class="fa-solid fa-plug-circle-check"></i> Test connection
                </button>
                <button type="button" id="se-g-remove" style="padding:8px 16px;background:#fff;color:#b91c1c;border:1px solid #fecaca;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600">
                    <i class="fa-solid fa-trash"></i> Remove key
                </button>
                <?php endif; ?>
            </div>
            <div id="se-g-result" style="display:none;margin-top:10px;padding:10px 14px;border-radius:8px;font-size:13px"></div>

            <script>
            (function () {
                var gToken = '<?php echo $token; ?>';
                var base   = 'index.php?option=com_seaichat&format=raw&task=ajax.';
                var out    = document.getElementById('se-g-result');

                function show(ok, html) {
                    out.style.display = '';
                    out.style.background = ok ? '#ecfdf5' : '#fef2f2';
                    out.style.border = '1px solid ' + (ok ? '#a7f3d0' : '#fecaca');
                    out.style.color = ok ? '#065f46' : '#991b1b';
                    out.innerHTML = html;
                }
                function esc(s) { var d = document.createElement('div'); d.textContent = String(s || ''); return d.innerHTML; }
                function call(task, fields, btn) {
                    var fd = new FormData();
                    Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
                    fd.append(gToken, '1');
                    if (btn) btn.disabled = true;
                    return fetch(base + task, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.text(); })
                        .then(function (t) {
                            if (btn) btn.disabled = false;
                            try { return JSON.parse(t); } catch (e) { return { success: false, error: 'Unexpected server response.' }; }
                        })
                        .catch(function (e) { if (btn) btn.disabled = false; return { success: false, error: e.message }; });
                }

                var save = document.getElementById('se-g-save');
                if (save) save.addEventListener('click', function () {
                    var json = document.getElementById('se-g-json').value.trim();
                    if (!json) { show(false, 'Paste the JSON key first.'); return; }
                    call('savegooglekey', { sa_json: json }, save).then(function (d) {
                        if (d.success) {
                            document.getElementById('se-g-json').value = '';
                            show(true, '<i class="fa-solid fa-circle-check" style="margin-right:6px"></i><strong>Key saved.</strong> Share your documents with <code>' + esc(d.client_email) + '</code>. Reloading…');
                            setTimeout(function () { location.reload(); }, 1800);
                        } else {
                            show(false, '<i class="fa-solid fa-circle-xmark" style="margin-right:6px"></i>' + esc(d.error || 'Could not save the key.'));
                        }
                    });
                });

                var test = document.getElementById('se-g-test');
                if (test) test.addEventListener('click', function () {
                    show(true, '<i class="fa-solid fa-spinner fa-spin" style="margin-right:6px"></i>Testing…');
                    call('testgoogle', { test_url: (document.getElementById('se-g-test-url') || {}).value || '' }, test).then(function (d) {
                        show(!!d.success, (d.success ? '<i class="fa-solid fa-circle-check" style="margin-right:6px"></i>' : '<i class="fa-solid fa-circle-xmark" style="margin-right:6px"></i>') + esc(d.success ? d.message : d.error));
                    });
                });

                var remove = document.getElementById('se-g-remove');
                if (remove) remove.addEventListener('click', function () {
                    if (!confirm('Remove the Google service account key? Sources using it will stop updating.')) return;
                    call('removegooglekey', {}, remove).then(function (d) {
                        if (d.success) { location.reload(); } else { show(false, esc(d.error || 'Could not remove the key.')); }
                    });
                });
            })();
            </script>
        </div>
    </div>

    <!-- Cron / Auto-Reindex -->
    <div class="se-card se-settings-full">
        <div class="se-card-header">
            <h3 class="se-card-title">
                <i class="fa-solid fa-clock-rotate-left"></i> Automatic Reindex (Cron)
            </h3>
        </div>
        <div class="se-card-body">
            <p style="margin:0 0 16px;color:#4b5563;font-size:13px;line-height:1.6">
                Set up a scheduled task to automatically reindex all your knowledge base sources on a regular schedule — keeping the chatbot's knowledge up to date without manual intervention.
            </p>

            <!-- Token -->
            <div class="se-field">
                <label><i class="fa-solid fa-key"></i> Cron Secret Token</label>
                <div style="display:flex;gap:8px;align-items:center">
                    <input type="text" id="se-cron-token-input" data-param="aichat_cron_token"
                        value="<?php echo htmlspecialchars($p['aichat_cron_token'] ?? ''); ?>"
                        placeholder="Click Generate to create a token"
                        style="flex:1;font-family:monospace;font-size:12px" />
                    <button type="button" id="se-cron-generate" style="padding:8px 14px;background:#6366f1;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600;white-space:nowrap">
                        <i class="fa-solid fa-wand-magic-sparkles"></i> Generate
                    </button>
                </div>
                <div class="se-hint">A long random secret that authenticates cron requests. Keep this private. Click Generate to create one, then save settings.</div>
            </div>

            <!-- Option 3: Page-load trigger - always visible -->
            <div style="margin-top:16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px">
                <div style="font-size:13px;font-weight:700;color:#1e293b;margin-bottom:8px">
                    <i class="fa-solid fa-user-clock" style="color:#f59e0b;margin-right:6px"></i>Option 3 &mdash; Page-load trigger <span style="font-weight:400;color:#64748b">(zero setup &mdash; works everywhere)</span>
                </div>
                <p style="font-size:12px;color:#64748b;margin:0 0 12px;line-height:1.6">
                    When the interval has passed, the next page load on your site or admin starts the reindex &mdash; after the page has been sent, so visitors don't wait for it. No server cron, no SSH, no external service needed. For large knowledge bases a real cron (Option 1 or 2) is more reliable, because some hosts stop long-running page requests.
                </p>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">
                    <div>
                        <div class="se-field" style="margin-bottom:0">
                            <label><i class="fa-solid fa-toggle-on"></i> Enable Page-load Reindex</label>
                            <div class="se-toggle-group" data-param="aichat_pseudocron_enabled">
                                <button type="button" data-val="1" class="<?php echo ($p['aichat_pseudocron_enabled'] ?? '0') === '1' ? 'active' : ''; ?>">Yes</button>
                                <button type="button" data-val="0" class="<?php echo ($p['aichat_pseudocron_enabled'] ?? '0') !== '1' ? 'active' : ''; ?>">No</button>
                            </div>
                        </div>
                    </div>
                    <div id="se-pseudocron-interval-field" style="<?php echo ($p['aichat_pseudocron_enabled'] ?? '0') !== '1' ? 'display:none' : ''; ?>">
                        <div class="se-field" style="margin-bottom:0">
                            <label><i class="fa-solid fa-hourglass-half"></i> Reindex every (hours)</label>
                            <input type="number" data-param="aichat_pseudocron_interval"
                                value="<?php echo (int) ($p['aichat_pseudocron_interval'] ?? 24); ?>"
                                min="1" max="168" style="width:80px" />
                            <div class="se-hint" style="margin-top:4px">Min: 1h &nbsp;|&nbsp; Max: 168h (1 week). Recommended: 24h.</div>
                        </div>
                    </div>
                </div>
                <?php if (!empty($p['aichat_pseudocron_last_run']) && (int)$p['aichat_pseudocron_last_run'] > 0) : ?>
                <div style="margin-top:12px;font-size:12px;color:#64748b">
                    <i class="fa-solid fa-circle-check" style="color:#10b981;margin-right:4px"></i>
                    Last reindex: <strong><?php echo \date('D j M Y, H:i', (int)$p['aichat_pseudocron_last_run']); ?></strong>
                    &nbsp;|&nbsp; Next due: <strong><?php
                        $interval = \max(1, (int)($p['aichat_pseudocron_interval'] ?? 24)) * 3600;
                        $next = (int)$p['aichat_pseudocron_last_run'] + $interval;
                        echo $next > \time() ? \date('D j M Y, H:i', $next) : 'On next page load';
                    ?></strong>
                </div>
                <?php endif; ?>
                <div style="margin-top:10px;padding:8px 12px;background:#fef9c3;border:1px solid #fde68a;border-radius:6px;font-size:11px;color:#92400e">
                    <i class="fa-solid fa-triangle-exclamation" style="margin-right:4px"></i>
                    <strong>Note:</strong> Only use <em>one</em> cron method. If you have a real server cron (Options 1 or 2) set up, leave this disabled.
                </div>
            </div>

            <div style="margin-top:20px;padding-top:16px;border-top:1px solid #e5e7eb">
                <div style="font-size:13px;font-weight:600;color:#374151;margin-bottom:12px">
                    <i class="fa-solid fa-terminal" style="color:#6366f1;margin-right:6px"></i>Option 1 &mdash; PHP CLI &nbsp;&nbsp;&nbsp;
                    <i class="fa-solid fa-globe" style="color:#10b981;margin-right:6px"></i>Option 2 &mdash; URL
                    <span style="font-size:11px;font-weight:400;color:#94a3b8;margin-left:6px">(generate a token above first)</span>
                </div>

                <div id="se-cron-instructions" style="<?php echo empty($p['aichat_cron_token']) ? 'display:none' : ''; ?>">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">

                        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px">
                            <div style="font-size:13px;font-weight:700;color:#1e293b;margin-bottom:8px">
                                <i class="fa-solid fa-terminal" style="color:#6366f1;margin-right:6px"></i>Option 1 &mdash; PHP CLI (recommended)
                            </div>
                            <p style="font-size:12px;color:#64748b;margin:0 0 10px;line-height:1.6">Best for servers with SSH or cPanel Cron Jobs. Uses Joomla's own command-line tool; if your host needs a specific PHP binary (e.g. <code>/usr/local/bin/php</code>), use that instead of <code>php</code>. The command doesn't need the cron token.</p>
                            <div style="font-size:11px;font-weight:600;color:#64748b;margin-bottom:4px">Cron command:</div>
                            <div style="position:relative">
                                <code id="se-cron-cli-cmd" style="display:block;background:#1e293b;color:#a5f3fc;padding:10px 12px;border-radius:6px;font-size:11px;word-break:break-all;padding-right:36px">php <?php echo JPATH_ROOT; ?>/cli/joomla.php seaichat:reindex</code>
                                <button type="button" onclick="seCopyCron('se-cron-cli-cmd', this)" style="position:absolute;top:6px;right:6px;background:rgba(255,255,255,0.1);border:none;color:#94a3b8;border-radius:4px;padding:3px 6px;cursor:pointer;font-size:10px" title="Copy"><i class="fa-solid fa-copy"></i></button>
                            </div>
                            <div style="font-size:11px;font-weight:600;color:#64748b;margin:10px 0 4px">With schedule (every night at 2am):</div>
                            <div style="position:relative">
                                <code id="se-cron-cli-schedule" style="display:block;background:#1e293b;color:#a5f3fc;padding:10px 12px;border-radius:6px;font-size:11px;word-break:break-all;padding-right:36px">0 2 * * * php <?php echo JPATH_ROOT; ?>/cli/joomla.php seaichat:reindex --no-interaction &gt;/dev/null 2&gt;&amp;1</code>
                                <button type="button" onclick="seCopyCron('se-cron-cli-schedule', this)" style="position:absolute;top:6px;right:6px;background:rgba(255,255,255,0.1);border:none;color:#94a3b8;border-radius:4px;padding:3px 6px;cursor:pointer;font-size:10px" title="Copy"><i class="fa-solid fa-copy"></i></button>
                            </div>
                        </div>

                        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px">
                            <div style="font-size:13px;font-weight:700;color:#1e293b;margin-bottom:8px">
                                <i class="fa-solid fa-globe" style="color:#10b981;margin-right:6px"></i>Option 2 &mdash; URL (shared hosting)
                            </div>
                            <p style="font-size:12px;color:#64748b;margin:0 0 10px;line-height:1.6">Use when your host only supports URL-based cron triggers (cPanel, UptimeRobot, etc.).</p>
                            <div style="font-size:11px;font-weight:600;color:#64748b;margin-bottom:4px">Cron URL:</div>
                            <div style="position:relative">
                                <code id="se-cron-url" style="display:block;background:#1e293b;color:#a5f3fc;padding:10px 12px;border-radius:6px;font-size:11px;word-break:break-all;padding-right:36px"><?php echo htmlspecialchars(\Joomla\CMS\Uri\Uri::root()); ?>index.php?option=com_seaichat&amp;task=knowledgebases.cronreindex&amp;cron_token=<?php echo htmlspecialchars($p['aichat_cron_token'] ?? 'SAVE_SETTINGS_FIRST'); ?>&amp;format=raw</code>
                                <button type="button" onclick="seCopyCron('se-cron-url', this)" style="position:absolute;top:6px;right:6px;background:rgba(255,255,255,0.1);border:none;color:#94a3b8;border-radius:4px;padding:3px 6px;cursor:pointer;font-size:10px" title="Copy"><i class="fa-solid fa-copy"></i></button>
                            </div>
                            <div style="font-size:11px;color:#94a3b8;margin-top:8px">
                                <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i> Keep this URL private &mdash; it contains your secret token.
                            </div>
                        </div>

                    </div>
                    <div style="margin-top:12px;padding:10px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:12px;color:#1e40af">
                        <strong><i class="fa-solid fa-lightbulb" style="margin-right:5px"></i>Schedules:</strong>
                        <code style="margin:0 12px 0 8px">0 2 * * *</code> Daily 2am &nbsp;&nbsp;
                        <code style="margin-right:8px">0 */6 * * *</code> Every 6h &nbsp;&nbsp;
                        <code style="margin-right:8px">0 2 * * 1</code> Weekly Mon 2am
                    </div>
                </div>

                <?php if (empty($p['aichat_cron_token'])) : ?>
                <div style="padding:12px 14px;background:#f8fafc;border:2px dashed #cbd5e1;border-radius:8px;font-size:12px;color:#94a3b8;text-align:center">
                    <i class="fa-solid fa-key" style="margin-right:6px"></i>Generate a secret token above to reveal CLI and URL cron instructions.
                </div>
                <?php endif; ?>
            </div>

    <!-- Widget Text Overrides -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-language"></i> Widget Text Overrides</h3></div>
        <div class="se-card-body">
            <div class="se-hint" style="margin-bottom:16px;padding:10px 14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;color:#0369a1">
                <i class="fa-solid fa-circle-info" style="margin-right:4px"></i>
                All widget text is automatically translated via Joomla language files (EN, AR, DA, DE, ES, FR, IT, NL, PT, SL, TR). Use the fields below only if you want to <strong>override</strong> a specific string. Leave blank to use the default translation.<?php if ($seI18nOn) : ?> Under <strong>All languages</strong> an override replaces the translation in every language; to change the wording in one language only, pick that language at the top of the page first.<?php endif; ?>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px 24px">
                <div class="se-field">
                    <label><i class="fa-solid fa-circle-dot"></i> Status Text</label>
                    <input type="text" data-param="aichat_str_status_online" value="<?php echo htmlspecialchars($p['aichat_str_status_online'] ?? ''); ?>" placeholder="Online" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-comments"></i> Bubble Tooltip</label>
                    <input type="text" data-param="aichat_str_chat_with_ai" value="<?php echo htmlspecialchars($p['aichat_str_chat_with_ai'] ?? ''); ?>" placeholder="Chat with AI" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-rotate-right"></i> New Conversation</label>
                    <input type="text" data-param="aichat_str_new_conversation" value="<?php echo htmlspecialchars($p['aichat_str_new_conversation'] ?? ''); ?>" placeholder="New conversation" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-xmark"></i> Close</label>
                    <input type="text" data-param="aichat_str_close" value="<?php echo htmlspecialchars($p['aichat_str_close'] ?? ''); ?>" placeholder="Close" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-paper-plane"></i> Send</label>
                    <input type="text" data-param="aichat_str_send" value="<?php echo htmlspecialchars($p['aichat_str_send'] ?? ''); ?>" placeholder="Send" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-shield-halved"></i> GDPR Title</label>
                    <input type="text" data-param="aichat_str_gdpr_title" value="<?php echo htmlspecialchars($p['aichat_str_gdpr_title'] ?? ''); ?>" placeholder="Data Privacy Notice" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-check"></i> GDPR Accept Button</label>
                    <input type="text" data-param="aichat_str_gdpr_accept" value="<?php echo htmlspecialchars($p['aichat_str_gdpr_accept'] ?? ''); ?>" placeholder="Accept" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-xmark"></i> GDPR Decline Button</label>
                    <input type="text" data-param="aichat_str_gdpr_decline" value="<?php echo htmlspecialchars($p['aichat_str_gdpr_decline'] ?? ''); ?>" placeholder="Decline" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-ban"></i> Chat Unavailable Title</label>
                    <input type="text" data-param="aichat_str_gdpr_unavailable_title" value="<?php echo htmlspecialchars($p['aichat_str_gdpr_unavailable_title'] ?? ''); ?>" placeholder="Chat Unavailable" />
                </div>
                <div class="se-field">
                    <label><i class="fa-solid fa-triangle-exclamation"></i> Error Prefix</label>
                    <input type="text" data-param="aichat_str_error_prefix" value="<?php echo htmlspecialchars($p['aichat_str_error_prefix'] ?? ''); ?>" placeholder="Sorry:" />
                </div>
            </div>
            <div class="se-field" style="margin-top:8px">
                <label><i class="fa-solid fa-ban"></i> Chat Unavailable Message</label>
                <textarea data-param="aichat_str_gdpr_unavailable_msg" rows="2" placeholder="You have declined the data privacy notice. The chat is not available without your consent. You can refresh the chat above to try again."><?php echo htmlspecialchars($p['aichat_str_gdpr_unavailable_msg'] ?? ''); ?></textarea>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-triangle-exclamation"></i> Generic Error Message</label>
                <input type="text" data-param="aichat_str_error_generic" value="<?php echo htmlspecialchars($p['aichat_str_error_generic'] ?? ''); ?>" placeholder="Sorry, something went wrong." />
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-book-open"></i> Internal Sources Label</label>
                <input type="text" data-param="aichat_str_sources_label" value="<?php echo htmlspecialchars($p['aichat_str_sources_label'] ?? ''); ?>" placeholder="Read more" />
                <div class="se-hint">Label shown above internal KB sources (articles, DOCman, etc.).</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-arrow-up-right-from-square"></i> External Sources Label</label>
                <input type="text" data-param="aichat_str_external_sources_label" value="<?php echo htmlspecialchars($p['aichat_str_external_sources_label'] ?? ''); ?>" placeholder="External resources you may find useful" />
                <div class="se-hint">Label shown above external URL sources (web crawl results).</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-lightbulb"></i> Suggested Prompts Label</label>
                <input type="text" data-param="aichat_str_suggested_label" value="<?php echo htmlspecialchars($p['aichat_str_suggested_label'] ?? ''); ?>" placeholder="Suggested" />
                <div class="se-hint">Heading shown above the suggested prompt chips.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-brain"></i> Follow-up Suggestions Label</label>
                <input type="text" data-param="aichat_str_followup_label" value="<?php echo htmlspecialchars($p['aichat_str_followup_label'] ?? ''); ?>" placeholder="You might want to ask" />
                <div class="se-hint">Heading shown above AI follow-up suggestion chips.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-clock-rotate-left"></i> Recent Prompts Label</label>
                <input type="text" data-param="aichat_str_recent_label" value="<?php echo htmlspecialchars($p['aichat_str_recent_label'] ?? ''); ?>" placeholder="Continue where you left off" />
                <div class="se-hint">Heading shown above recent prompt chips.</div>
            </div>
            <div class="se-field">
                <label><i class="fa-solid fa-spinner"></i> Finding Suggestions Message</label>
                <input type="text" data-param="aichat_str_finding_suggestions" value="<?php echo htmlspecialchars($p['aichat_str_finding_suggestions'] ?? ''); ?>" placeholder="Finding suggestions for you…" />
                <div class="se-hint">Loading text shown while AI suggestions are being fetched.</div>
            </div>
        </div>
    </div>


    <!-- Save All -->
    <div class="se-settings-full" style="text-align:right;padding-top:4px">
        <button type="button" class="se-save-btn se-btn se-btn-primary" style="padding:12px 32px;font-size:14px">
            <i class="fa-solid fa-floppy-disk se-save-icon"></i> Save All Settings
        </button>
        <div class="se-save-result" style="display:none;margin-top:10px;padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.5;text-align:left"></div>
    </div>

    </div>



        <!-- Quick Links -->
    <div class="se-card se-settings-full">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-link"></i> Quick Links</h3></div>
        <div class="se-card-body">
            <div style="display:flex;gap:12px;flex-wrap:wrap">
                <a href="<?php echo Route::_('index.php?option=com_seaichat&view=knowledgebases'); ?>" class="se-btn se-btn-secondary" style="padding:10px 18px"><i class="fa-solid fa-book-open"></i> Knowledge Base</a>
                <a href="<?php echo Route::_('index.php?option=com_seaichat&view=chatlogs'); ?>" class="se-btn se-btn-secondary" style="padding:10px 18px"><i class="fa-solid fa-comments"></i> Chat Logs</a>
                <a href="<?php echo Route::_('index.php?option=com_seaichat&view=dashboard'); ?>" class="se-btn se-btn-secondary" style="padding:10px 18px"><i class="fa-solid fa-gauge"></i> Dashboard</a>
            </div>
        </div>
    </div>
</div>
<script>
// v3.9.0: per-language text. `values` holds each language's own text,
// `base` the "All languages" text while a language is being edited.
var seI18n = {
    on: <?php echo $seI18nOn ? 'true' : 'false'; ?>,
    keys: <?php echo json_encode($seLang::TEXT_KEYS); ?>,
    saveKey: <?php echo json_encode($seLang::I18N_KEY); ?>,
    values: <?php echo json_encode((object) $seI18n, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    base: {},
    current: ''
};
document.addEventListener('DOMContentLoaded', function() {

    // ---- Tab switching ----
    var tabBtns   = document.querySelectorAll('.se-tab-btn');
    var tabPanels = document.querySelectorAll('.se-tab-panel');

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function() {
            var target = this.dataset.tab;

            tabBtns.forEach(function(b) { b.classList.remove('active'); });
            tabPanels.forEach(function(p) {
                p.classList.remove('active');
                p.style.display = 'none';
            });

            this.classList.add('active');
            var panel = document.getElementById('se-tab-' + target);
            if (panel) {
                panel.classList.add('active');
                panel.style.display = 'contents';
            }

            // Persist active tab in sessionStorage
            try { sessionStorage.setItem('se_settings_tab', target); } catch(e) {}
        });
    });

    // Restore last active tab
    try {
        var lastTab = sessionStorage.getItem('se_settings_tab');
        if (lastTab) {
            var btn = document.querySelector('.se-tab-btn[data-tab="' + lastTab + '"]');
            if (btn) btn.click();
        }
    } catch(e) {}

    // Initialise first panel display
    tabPanels.forEach(function(p) {
        p.style.display = p.classList.contains('active') ? 'contents' : 'none';
    });
    var token = '<?php echo $token; ?>';
    var result = document.getElementById('se-result');
    var keyUrls = <?php echo json_encode($providerKeyUrls); ?>;

    function showResult(el, success, html) {
        el.style.display = 'block';
        el.style.background = success ? '#ecfdf5' : '#fef2f2';
        el.style.border = '1px solid ' + (success ? '#a7f3d0' : '#fecaca');
        el.style.color = success ? '#065f46' : '#991b1b';
        el.innerHTML = html;
    }

    function escapeResultText(value) {
        var element = document.createElement('span');
        element.textContent = value;
        return element.innerHTML;
    }

    // Safe JSON parse — handles HTML error responses
    function safeJson(response) {
        return response.text().then(function(text) {
            try {
                return JSON.parse(text);
            } catch(e) {
                // Response was not JSON (probably an HTML error page)
                var msg = text.substring(0, 300).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                return { success: false, error: 'Server returned non-JSON response: ' + (msg || 'Empty response') };
            }
        });
    }

    // Toggle groups
    document.querySelectorAll('.se-toggle-group').forEach(function(group) {
        group.querySelectorAll('button').forEach(function(btn) {
            btn.addEventListener('click', function() {
                group.querySelectorAll('button').forEach(function(b) { b.classList.remove('active'); });
                btn.classList.add('active');
                // Show/hide fullpage dependent fields
                if (group.dataset.param === 'aichat_fullpage_enabled') {
                    var show = btn.dataset.val === '1';
                    document.getElementById('se-fullpage-url-field').style.display  = show ? '' : 'none';
                    document.getElementById('se-fullpage-text-field').style.display = show ? '' : 'none';
                }
                // Show/hide pseudo-cron interval field
                if (group.dataset.param === 'aichat_pseudocron_enabled') {
                    var showInterval = btn.dataset.val === '1';
                    var intervalField = document.getElementById('se-pseudocron-interval-field');
                    if (intervalField) intervalField.style.display = showInterval ? '' : 'none';
                }
                // Show/hide suggested prompts content
                if (group.dataset.param === 'aichat_prompts_enabled') {
                    var content = document.getElementById('se-prompts-content');
                    if (content) content.style.display = btn.dataset.val === '1' ? '' : 'none';
                }
            });
        });
    });

    // Menu item picker
    var menuHidden = document.getElementById('se-menu-items-val');
    var menuCheckboxes = document.querySelectorAll('.se-menu-cb');
    var menuCountEl = document.getElementById('se-menu-count-num');
    function updateMenuValue() {
        var ids = [];
        menuCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
        menuHidden.value = ids.join(',');
        menuCountEl.textContent = ids.length ? ids.length : 'None (widget hidden)';
    }
    menuCheckboxes.forEach(function(cb) { cb.addEventListener('change', updateMenuValue); });
    document.getElementById('se-menu-all').addEventListener('click', function() { menuCheckboxes.forEach(function(cb) { cb.checked = true; }); updateMenuValue(); });
    document.getElementById('se-menu-none').addEventListener('click', function() { menuCheckboxes.forEach(function(cb) { cb.checked = false; }); updateMenuValue(); });
    updateMenuValue();

    // Provider change
    document.getElementById('se-provider').addEventListener('change', function() {
        var prov = this.value;
        var compatible = prov === 'openai_compatible';
        document.querySelectorAll('.se-model-select').forEach(function(s) { s.style.display = s.getAttribute('data-provider') === prov ? '' : 'none'; });
        document.querySelectorAll('.se-gemini-only').forEach(function(el) { el.style.display = prov === 'gemini' ? '' : 'none'; });
        document.querySelector('.se-standard-model').hidden = compatible;
        document.querySelectorAll('.se-compatible-only').forEach(function(el) { el.hidden = !compatible; });
        document.querySelector('.se-openai-only').hidden = prov !== 'openai';
        document.getElementById('se-key-link').hidden = compatible;
        document.getElementById('se-api-key').style.display = compatible ? 'none' : '';
        document.getElementById('se-compatible-key').style.display = compatible ? '' : 'none';
        var linkA = document.getElementById('se-key-link-a');
        if (keyUrls[prov]) { linkA.href = keyUrls[prov].url; linkA.textContent = keyUrls[prov].label + ' '; }
    });

    // Colour picker sync
    var colorPicker = document.getElementById('se-color-picker');
    var colorText = document.querySelector('[data-param="aichat_primary_color"]');
    colorPicker.addEventListener('input', function() { colorText.value = this.value; });
    colorText.addEventListener('input', function() { if (/^#[0-9a-fA-F]{6}$/.test(this.value)) colorPicker.value = this.value; });

    // System prompt example (v3.7.0)
    var spBtn = document.getElementById('se-sp-example');
    if (spBtn) spBtn.addEventListener('click', function() {
        var ta = document.querySelector('[data-param="aichat_system_prompt"]');
        if (!ta) return;
        if (ta.value.trim() !== '' && !confirm('Replace your current system prompt with the example? Remember to save afterwards.')) return;
        ta.value = "You are the friendly assistant for this website. Answer visitors' questions using only the documentation provided to you. If the answer isn't in the documentation, say so honestly and suggest how they can get help; never make things up. Keep answers concise, friendly and professional. When you mention a page, listing or document, link to it using the full web address given with that source, formatted as a Markdown link, e.g. [Page title](https://example.com/page). Only use addresses that appear in the documentation; never invent or guess a link.";
        ta.dispatchEvent(new Event('input', { bubbles: true }));
        ta.focus();
    });

    // Message bubble colours (v3.7.0): blank = default look.
    document.querySelectorAll('.se-bubble-picker').forEach(function(picker) {
        var text  = document.querySelector('.se-bubble-text[data-param="' + picker.dataset.for + '"]');
        var reset = document.querySelector('.se-bubble-reset[data-for="' + picker.dataset.for + '"]');
        picker.addEventListener('input', function() { text.value = this.value; text.dispatchEvent(new Event('change', { bubbles: true })); });
        text.addEventListener('input', function() { if (/^#[0-9a-fA-F]{6}$/.test(this.value)) picker.value = this.value; });
        if (reset) reset.addEventListener('click', function() {
            text.value = '';
            picker.value = picker.dataset.for === 'aichat_user_bubble_bg' ? (colorText.value || '#2E486B') : picker.dataset.default;
            text.dispatchEvent(new Event('input', { bubbles: true }));
            text.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    // CTA colour pickers sync + live preview
    var ctaBgPicker = document.getElementById('se-cta-bg-picker');
    var ctaBgText = document.getElementById('se-cta-bg-text');
    var ctaTextPicker = document.getElementById('se-cta-text-picker');
    var ctaTextText = document.getElementById('se-cta-text-text');
    var ctaPreview = document.getElementById('se-cta-preview-btn');
    function updateCtaPreview() {
        var bg = ctaBgText.value || colorText.value || '#2E486B';
        var fg = ctaTextText.value || '#ffffff';
        ctaPreview.style.background = bg;
        ctaPreview.style.color = fg;
    }
    ctaBgPicker.addEventListener('input', function() { ctaBgText.value = this.value; updateCtaPreview(); });
    ctaBgText.addEventListener('input', function() { if (/^#[0-9a-fA-F]{6}$/.test(this.value)) ctaBgPicker.value = this.value; updateCtaPreview(); });
    ctaTextPicker.addEventListener('input', function() { ctaTextText.value = this.value; updateCtaPreview(); });
    ctaTextText.addEventListener('input', function() { if (/^#[0-9a-fA-F]{6}$/.test(this.value)) ctaTextPicker.value = this.value; updateCtaPreview(); });

    // Test API Key
    document.getElementById('se-test-btn').addEventListener('click', function() {
        var btn = this, icon = document.getElementById('se-test-icon');
        var prov = document.getElementById('se-provider').value;
        var compatible = prov === 'openai_compatible';
        var key = document.getElementById(compatible ? 'se-compatible-key' : 'se-api-key').value.trim();
        if (!key) { showResult(result, false, '<i class="fa-solid fa-circle-xmark" style="margin-right:6px"></i>Please paste an API key first.'); return; }
        btn.disabled = true; icon.className = 'fa-solid fa-spinner fa-spin'; result.style.display = 'none';
        var model = compatible ? document.getElementById('se-compatible-model') : document.querySelector('.se-model-select[data-provider="' + prov + '"]');
        var openaiModelId = prov === 'openai' ? document.getElementById('se-openai-model-id').value.trim() : '';
        var fd = new FormData();
        fd.append('api_key', key);
        fd.append('provider', prov);
        fd.append('model', openaiModelId || (model ? model.value : ''));
        if (compatible) fd.append('endpoint', document.getElementById('se-compatible-endpoint').value);
        fd.append(token, '1');
        fetch('index.php?option=com_seaichat&task=ajax.testdirect&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
        .then(safeJson).then(function(d) {
            btn.disabled = false; icon.className = 'fa-solid fa-vial';
            showResult(result, d.success, d.success ? '<strong>Connection successful.</strong> ' + escapeResultText(d.model || '') : '<strong>Connection failed.</strong> ' + escapeResultText(d.error || 'Unknown error'));
        }).catch(function(e) { btn.disabled=false; icon.className='fa-solid fa-vial'; showResult(result,false,escapeResultText(e.message)); });
    });

    // Save Key
    document.getElementById('se-save-btn').addEventListener('click', function() {
        var btn = this, icon = document.getElementById('se-save-icon');
        var prov = document.getElementById('se-provider').value;
        var compatible = prov === 'openai_compatible';
        var key = document.getElementById(compatible ? 'se-compatible-key' : 'se-api-key').value.trim();
        if (!key) { showResult(result, false, 'Please paste an API key first.'); return; }
        btn.disabled = true; icon.className = 'fa-solid fa-spinner fa-spin';
        var fd = new FormData();
        fd.append('api_key', key);
        fd.append('provider', prov);
        if (compatible) fd.append('endpoint', document.getElementById('se-compatible-endpoint').value);
        fd.append(token, '1');
        fetch('index.php?option=com_seaichat&task=ajax.savekey&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
        .then(safeJson).then(function(d) {
            btn.disabled = false; icon.className = 'fa-solid fa-floppy-disk';
            showResult(result, d.success, escapeResultText(d.success ? 'API key saved.' : (d.error || 'Failed to save')));
        }).catch(function(e) { btn.disabled=false; icon.className='fa-solid fa-floppy-disk'; showResult(result,false,escapeResultText(e.message)); });
    });

    // Save All Settings
    // ---- Save All (wired to every tab's save button) ----
    function doSave(btn, resultEl) {
        var icon = btn.querySelector('.se-save-icon');
        btn.disabled = true;
        if (icon) icon.className = 'fa-solid fa-spinner fa-spin se-save-icon';
        var settings = {};
        document.querySelectorAll('[data-param]').forEach(function(el) {
            var key = el.getAttribute('data-param');
            if (el.classList.contains('se-model-select') && el.style.display === 'none') return;
            if (key === 'aichat_model_') key = 'aichat_model';
            settings[key] = el.value;
        });
        document.querySelectorAll('.se-toggle-group').forEach(function(group) {
            var key = group.getAttribute('data-param');
            var active = group.querySelector('button.active');
            if (active) settings[key] = active.getAttribute('data-val');
        });
        // v3.9.0: while a language is being edited the translatable fields
        // show that language's text, so the "All languages" values come from
        // what was put aside, and every language's text is sent alongside.
        if (seI18n.on) {
            seI18n.stash();
            seI18n.keys.forEach(function(key) {
                if (Object.prototype.hasOwnProperty.call(seI18n.base, key)) settings[key] = seI18n.base[key];
            });
            settings[seI18n.saveKey] = seI18n.values;
        }
        var fd = new FormData();
        fd.append('settings', JSON.stringify(settings));
        fd.append(token, '1');
        fetch('index.php?option=com_seaichat&task=ajax.savesettings&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
        .then(safeJson).then(function(d) {
            btn.disabled = false;
            if (icon) icon.className = 'fa-solid fa-floppy-disk se-save-icon';
            if (resultEl) {
                showResult(resultEl, d.success, d.success
                    ? '<i class="fa-solid fa-circle-check" style="margin-right:6px"></i><strong>All settings saved!</strong>'
                    : '<i class="fa-solid fa-circle-xmark" style="margin-right:6px"></i>' + (d.error || 'Failed to save'));
            }
            // Also update any other result els to clear stale messages
            document.querySelectorAll('.se-save-result').forEach(function(el) {
                if (el !== resultEl) el.style.display = 'none';
            });
        }).catch(function(e) {
            btn.disabled = false;
            if (icon) icon.className = 'fa-solid fa-floppy-disk se-save-icon';
            if (resultEl) showResult(resultEl, false, 'Request error: ' + e.message);
        });
    }

    document.querySelectorAll('.se-save-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var resultEl = this.closest('.se-settings-full').querySelector('.se-save-result');
            doSave(this, resultEl);
        });
    });

    // Avatar Upload
    var avatarResult = document.getElementById('se-avatar-result');
    document.getElementById('se-avatar-file').addEventListener('change', function() {
        var file = this.files[0];
        if (!file) return;
        if (file.size > 2 * 1024 * 1024) { showResult(avatarResult, false, 'File too large. Maximum size is 2 MB.'); return; }
        var fd = new FormData(); fd.append('avatar_file', file); fd.append(token, '1');
        showResult(avatarResult, true, '<i class="fa-solid fa-spinner fa-spin" style="margin-right:4px"></i> Uploading...');
        fetch('index.php?option=com_seaichat&task=ajax.uploadavatar&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
        .then(safeJson).then(function(d) {
            if (d.success) {
                showResult(avatarResult, true, '<i class="fa-solid fa-circle-check" style="margin-right:4px"></i> Avatar uploaded!');
                var preview = document.getElementById('se-avatar-preview');
                var baseUrl = '<?php echo rtrim(\Joomla\CMS\Uri\Uri::root(), '/'); ?>/';
                preview.innerHTML = '<img src="' + baseUrl + d.avatar_url + '?t=' + Date.now() + '" alt="Avatar" id="se-avatar-img" />';
                document.getElementById('se-avatar-remove').style.display = '';
            } else {
                showResult(avatarResult, false, '<i class="fa-solid fa-circle-xmark" style="margin-right:4px"></i> ' + (d.error || 'Upload failed'));
            }
        }).catch(function(e) { showResult(avatarResult, false, 'Request error: ' + e.message); });
        this.value = '';
    });

    // Avatar Remove
    document.getElementById('se-avatar-remove').addEventListener('click', function() {
        if (!confirm('Remove the custom avatar and revert to the default robot icon?')) return;
        var fd = new FormData(); fd.append(token, '1');
        fetch('index.php?option=com_seaichat&task=ajax.removeavatar&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
        .then(safeJson).then(function(d) {
            if (d.success) {
                showResult(avatarResult, true, '<i class="fa-solid fa-circle-check" style="margin-right:4px"></i> Avatar removed.');
                document.getElementById('se-avatar-preview').innerHTML = '<i class="fa-solid fa-robot" id="se-avatar-icon"></i>';
                document.getElementById('se-avatar-remove').style.display = 'none';
            } else {
                showResult(avatarResult, false, '<i class="fa-solid fa-circle-xmark" style="margin-right:4px"></i> ' + (d.error || 'Failed'));
            }
        }).catch(function(e) { showResult(avatarResult, false, 'Request error: ' + e.message); });
    });

    // ---- Cron token generator ----
    var cronTokenInput   = document.getElementById('se-cron-token-input');
    var cronInstructions = document.getElementById('se-cron-instructions');
    var cronUrlEl        = document.getElementById('se-cron-url');

    document.getElementById('se-cron-generate').addEventListener('click', function() {
        // Generate a 40-char hex token
        var arr = new Uint8Array(20);
        crypto.getRandomValues(arr);
        var token = Array.from(arr, function(b) { return b.toString(16).padStart(2,'0'); }).join('');
        cronTokenInput.value = token;
        // Trigger the data-param save mechanism
        cronTokenInput.dispatchEvent(new Event('input'));
        // Update the URL display live
        updateCronUrl(token);
        cronInstructions.style.display = '';
    });

    // Update URL when token is manually edited
    if (cronTokenInput) {
        cronTokenInput.addEventListener('input', function() {
            updateCronUrl(this.value.trim());
            cronInstructions.style.display = this.value.trim() ? '' : 'none';
        });
    }

    function updateCronUrl(token) {
        if (!cronUrlEl) return;
        var base = cronUrlEl.textContent.replace(/cron_token=[^&]*/, 'cron_token=' + token);
        cronUrlEl.textContent = base;
    }

    // ---- Suggested Prompts ----
    function sePromptSync() {
        var inputs = document.querySelectorAll('.se-prompt-input');
        var values = [];
        inputs.forEach(function(inp) {
            var v = inp.value.trim();
            if (v) values.push(v);
        });
        document.getElementById('se-prompts-value').value = JSON.stringify(values);
    }

    window.sePromptAdd = function() {
        var list = document.getElementById('se-prompts-list');
        var row = document.createElement('div');
        row.className = 'se-prompt-row';
        row.style.cssText = 'display:flex;gap:8px;align-items:center';
        row.innerHTML = '<input type="text" class="se-prompt-input" placeholder="e.g. What are your opening hours?" style="flex:1;padding:9px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:13px" />'
            + '<button type="button" class="se-prompt-delete" onclick="sePromptDelete(this)" title="Remove" style="background:#fee2e2;border:1px solid #fecaca;border-radius:6px;padding:7px 10px;cursor:pointer;color:#dc2626;font-size:13px;flex-shrink:0"><i class="fa-solid fa-trash"></i></button>';
        list.appendChild(row);
        row.querySelector('input').addEventListener('input', sePromptSync);
        row.querySelector('input').focus();
    };

    window.sePromptDelete = function(btn) {
        var rows = document.querySelectorAll('.se-prompt-row');
        if (rows.length <= 1) {
            btn.closest('.se-prompt-row').querySelector('input').value = '';
        } else {
            btn.closest('.se-prompt-row').remove();
        }
        sePromptSync();
    };

    // Attach sync listeners to existing rows on page load
    document.querySelectorAll('.se-prompt-input').forEach(function(inp) {
        inp.addEventListener('input', sePromptSync);
    });
    sePromptSync();

    // Rebuild the prompt rows from a JSON array string (used when the
    // language being edited changes).
    function sePromptRender(json) {
        var list = document.getElementById('se-prompts-list');
        if (!list) return;
        var values = [];
        try { values = JSON.parse(json || '[]') || []; } catch (e) { values = []; }
        if (!Array.isArray(values) || !values.length) values = [''];
        list.innerHTML = '';
        values.forEach(function(v) {
            window.sePromptAdd();
            var inputs = list.querySelectorAll('.se-prompt-input');
            inputs[inputs.length - 1].value = typeof v === 'string' ? v : '';
        });
        if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
        sePromptSync();
    }

    // ---- v3.9.0: per-language text ----
    seI18n.fields = function() {
        var out = [];
        document.querySelectorAll('[data-param]').forEach(function(el) {
            if (seI18n.keys.indexOf(el.getAttribute('data-param')) !== -1 && typeof el.value === 'string') out.push(el);
        });
        return out;
    };

    // Put the fields' current text aside under the language being edited.
    seI18n.stash = function() {
        sePromptSync();
        var target = seI18n.current === '' ? seI18n.base : (seI18n.values[seI18n.current] = seI18n.values[seI18n.current] || {});
        seI18n.fields().forEach(function(el) {
            target[el.getAttribute('data-param')] = el.value;
        });
        seI18n.mark();
    };

    seI18n.hasText = function(tag) {
        var v = seI18n.values[tag] || {};
        return Object.keys(v).some(function(k) { return typeof v[k] === 'string' && v[k].trim() !== '' && v[k].trim() !== '[]'; });
    };

    // Dot on each language that has text of its own.
    seI18n.mark = function() {
        document.querySelectorAll('.se-i18n-lang').forEach(function(btn) {
            var tag = btn.getAttribute('data-lang');
            var dot = btn.querySelector('.se-i18n-dot');
            if (tag && seI18n.hasText(tag)) {
                if (!dot) { dot = document.createElement('span'); dot.className = 'se-i18n-dot'; dot.title = 'Has its own text'; btn.appendChild(dot); }
            } else if (dot) {
                dot.remove();
            }
        });
    };

    seI18n.show = function(tag) {
        seI18n.stash();
        seI18n.current = tag;
        var own = tag === '' ? seI18n.base : (seI18n.values[tag] || {});
        seI18n.fields().forEach(function(el) {
            var key = el.getAttribute('data-param');
            if (!el.hasAttribute('data-i18n-ph')) el.setAttribute('data-i18n-ph', el.getAttribute('placeholder') || '');
            el.value = typeof own[key] === 'string' ? own[key] : '';
            // In a language, an empty field shows what it falls back to.
            var fallback = (seI18n.base[key] || '').replace(/\s+/g, ' ').trim();
            el.setAttribute('placeholder', tag !== '' && fallback !== '' && key !== 'aichat_suggested_prompts'
                ? 'All languages: ' + fallback.substring(0, 160)
                : el.getAttribute('data-i18n-ph'));
            if (key === 'aichat_suggested_prompts') sePromptRender(el.value);
        });
        document.querySelectorAll('.se-i18n-lang').forEach(function(btn) {
            btn.classList.toggle('active', btn.getAttribute('data-lang') === tag);
        });
        var grid = document.querySelector('.se-settings-grid');
        if (grid) grid.classList.toggle('se-i18n-editing', tag !== '');
    };

    if (seI18n.on) {
        seI18n.fields().forEach(function(el) {
            el.classList.add('se-i18n-field');
            seI18n.base[el.getAttribute('data-param')] = el.value;
            var holder = el.closest('.se-field');
            var label  = holder ? holder.querySelector('label') : null;
            if (el.id === 'se-prompts-value') label = null;
            if (label && !label.querySelector('.se-i18n-badge')) {
                var badge = document.createElement('span');
                badge.className = 'se-i18n-badge';
                badge.title = 'Can be different in each language';
                badge.innerHTML = '<i class="fa-solid fa-language"></i>';
                label.appendChild(badge);
            }
        });
        var promptList = document.getElementById('se-prompts-list');
        if (promptList) {
            var promptNote = document.createElement('div');
            promptNote.className = 'se-hint';
            promptNote.style.marginBottom = '10px';
            promptNote.innerHTML = '<span class="se-i18n-badge" style="margin-left:0"><i class="fa-solid fa-language"></i></span> The prompts can be different in each language.';
            promptList.parentNode.insertBefore(promptNote, promptList);
        }
        document.querySelectorAll('.se-i18n-lang').forEach(function(btn) {
            btn.addEventListener('click', function() { seI18n.show(this.getAttribute('data-lang')); });
        });
        seI18n.mark();
    }
});

function seCopyCron(elId, btn) {
    var el = document.getElementById(elId);
    if (!el) return;
    var text = el.textContent.replace(/&amp;/g, '&');
    navigator.clipboard.writeText(text).then(function() {
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i>';
        btn.style.color = '#4ade80';
        setTimeout(function() { btn.innerHTML = orig; btn.style.color = ''; }, 1500);
    }).catch(function() {
        // Fallback
        var range = document.createRange();
        range.selectNode(el);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        document.execCommand('copy');
        window.getSelection().removeAllRanges();
    });
}
</script>
