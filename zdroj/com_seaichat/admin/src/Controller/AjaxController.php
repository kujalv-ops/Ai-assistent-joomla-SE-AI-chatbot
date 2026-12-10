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

namespace SolarEclipse\Component\SeAiChat\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\PluginHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsException;
use Joomla\Database\ParameterType;

/**
 * Dedicated AJAX controller for settings operations.
 * Extends BaseController (not AdminController) to avoid list-management overhead.
 */
class AjaxController extends BaseController
{
    /**
     * Test an API key.
     */
    public function testdirect(): void
    {
        if (!$this->validateToken()) return;

        try {
            $app = Factory::getApplication();
            $apiKey = trim($app->getInput()->post->getRaw('api_key', ''));
            $provider = trim($app->getInput()->post->getString('provider', 'anthropic'));
            $model = trim($app->getInput()->post->getString('model', ''));
            $endpoint = trim($app->getInput()->post->getRaw('endpoint', ''));
            if ($provider === 'openai_compatible' && !$app->getIdentity()->authorise('core.admin')) {
                $this->sendJson(['success' => false, 'error' => 'You are not authorised to test a custom AI endpoint.']);
                return;
            }


            if (empty($apiKey)) {
                $this->sendJson(['success' => false, 'error' => 'No API key provided.']);
                return;
            }

            if ($model === '' && $provider !== 'openai_compatible') {
                $model = $this->getDefaultModel($provider);
            }

            $result = AiChatHelper::testConnection($provider, $apiKey, $model, $endpoint);

            if (!empty($result['error'])) {
                $this->sendJson(['success' => false, 'error' => $result['error']]);
            } else {
                $this->sendJson(['success' => true, 'model' => $model, 'provider' => ucfirst($provider), 'response' => $result['content']]);
            }
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Exception: ' . $e->getMessage()]);
        }
    }

    /**
     * Save an API key.
     */
    public function savekey(): void
    {
        if (!$this->validateToken() || !$this->requirePermission('core.admin')) return;

        try {
            $app = Factory::getApplication();
            $apiKey = trim($app->getInput()->post->getRaw('api_key', ''));
            $provider = $app->getInput()->post->getCmd('provider', '');

            if (empty($apiKey)) {
                $this->sendJson(['success' => false, 'error' => 'No API key provided.']);
                return;
            }

            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsArray = json_decode($db->loadResult(), true) ?: [];
            if ($provider === 'openai_compatible') {
                $endpoint = trim($app->getInput()->post->getRaw('endpoint', ''));
                if (!AiChatHelper::isCompatibleEndpoint($endpoint) || $endpoint !== ($paramsArray['aichat_compatible_endpoint'] ?? '')) {
                    $this->sendJson(['success' => false, 'error' => 'Save the custom endpoint in Save All Settings before saving its API key.']);
                    return;
                }
                $paramsArray['aichat_compatible_key_endpoint'] = $endpoint;
            }
            $paramsArray[AiChatHelper::apiKeyName($provider)] = $apiKey;

            $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($paramsArray)))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();

            // Clear component params cache
            $this->clearParamsCache();

            $this->sendJson(['success' => true]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Save all settings.
     */
    public function savesettings(): void
    {
        if (!$this->validateToken() || !$this->requirePermission('core.options')) return;

        try {
            $settingsJson = Factory::getApplication()->getInput()->post->getRaw('settings', '');
            $settings = json_decode($settingsJson, true);

            if (empty($settings) || !is_array($settings)) {
                $this->sendJson(['success' => false, 'error' => 'No settings received.']);
                return;
            }

            $allowed = [
                'aichat_enabled', 'aichat_menu_items', 'aichat_provider',
                'aichat_compatible_endpoint', 'aichat_compatible_model',
                'aichat_model', 'aichat_model_openai', 'aichat_model_openai_id', 'aichat_model_gemini', 'aichat_model_deepseek',
                'aichat_gemini_thinking',
                'aichat_max_messages', 'aichat_max_tokens', 'aichat_system_prompt', 'aichat_welcome_message',
                'aichat_stay_on_topic', 'aichat_scope_description', 'aichat_max_message_chars', 'aichat_rate_limit_per_hour', 'aichat_vm_live_prices',
                'aichat_suggested_prompts', 'aichat_prompts_persist', 'aichat_ai_suggestions_enabled', 'aichat_prompts_enabled', 'aichat_recent_prompts_enabled', 'aichat_followup_suggestions_enabled',
                'aichat_placeholder_text',
                'aichat_widget_position', 'aichat_primary_color', 'aichat_auto_open',
                'aichat_header_title', 'aichat_avatar',
                'aichat_contact_url', 'aichat_contact_text', 'aichat_contact_target',
                'aichat_guest_max_messages', 'aichat_guest_contact_url', 'aichat_guest_contact_text', 'aichat_guest_system_prompt_suffix', 'aichat_members_tag',
                'aichat_fullpage_enabled', 'aichat_fullpage_url', 'aichat_fullpage_text',
                'aichat_cron_token',
                'aichat_pseudocron_enabled', 'aichat_pseudocron_interval',
                'aichat_gdpr_enabled', 'aichat_gdpr_text', 'aichat_gdpr_privacy_url',
                'aichat_cta_enabled', 'aichat_sources_enabled',
                'aichat_cta_max', 'aichat_sources_max',
                'aichat_cta_bg_color', 'aichat_cta_text_color',
                'aichat_user_bubble_bg', 'aichat_user_bubble_text', 'aichat_bot_bubble_bg', 'aichat_bot_bubble_text',
                'aichat_str_status_online', 'aichat_str_chat_with_ai', 'aichat_str_new_conversation',
                'aichat_str_close', 'aichat_str_send', 'aichat_str_gdpr_title',
                'aichat_str_gdpr_accept', 'aichat_str_gdpr_decline',
                'aichat_str_gdpr_unavailable_title', 'aichat_str_gdpr_unavailable_msg',
                'aichat_str_error_prefix', 'aichat_str_error_generic',
                'aichat_str_sources_label', 'aichat_str_external_sources_label',
                'aichat_str_suggested_label', 'aichat_str_followup_label',
                'aichat_str_recent_label', 'aichat_str_finding_suggestions',
            ];

            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsArray = json_decode($db->loadResult(), true) ?: [];

            if (array_key_exists('aichat_model_openai_id', $settings)) {
                $modelId = is_string($settings['aichat_model_openai_id']) ? trim($settings['aichat_model_openai_id']) : '';
                if ($modelId !== '' && !AiChatHelper::isCompatibleModel($modelId)) {
                    $this->sendJson(['success' => false, 'error' => 'Enter a valid OpenAI model ID or leave it blank.']);
                    return;
                }
                $settings['aichat_model_openai_id'] = $modelId;
            }

            $connectionKeys = ['aichat_compatible_endpoint', 'aichat_compatible_model'];
            $provider = $settings['aichat_provider'] ?? ($paramsArray['aichat_provider'] ?? 'anthropic');
            $oldProvider = $paramsArray['aichat_provider'] ?? 'anthropic';
            $admin = Factory::getApplication()->getIdentity()->authorise('core.admin');
            $customChanged = $provider !== $oldProvider && in_array('openai_compatible', [$provider, $oldProvider], true);
            foreach ($connectionKeys as $key) {
                if (array_key_exists($key, $settings)) {
                    $settings[$key] = is_string($settings[$key]) ? trim($settings[$key]) : '';
                    $customChanged = $customChanged || $settings[$key] !== ($paramsArray[$key] ?? '');
                }
            }

            if ($customChanged && !$admin) {
                $this->sendJson(['success' => false, 'error' => 'You are not authorised to change the custom AI connection.']);
                return;
            }
            if ($provider === 'openai_compatible') {
                $endpoint = $settings['aichat_compatible_endpoint'] ?? ($paramsArray['aichat_compatible_endpoint'] ?? '');
                $model = $settings['aichat_compatible_model'] ?? ($paramsArray['aichat_compatible_model'] ?? '');
                if (!AiChatHelper::isCompatibleEndpoint($endpoint) || !AiChatHelper::isCompatibleModel($model)) {
                    $this->sendJson(['success' => false, 'error' => 'Enter a full HTTPS URL ending in /chat/completions and a valid model identifier.']);
                    return;
                }
            }

            // Colours are written into page styles, so only a #rrggbb value or
            // blank (= default) is ever stored.
            $colourKeys = ['aichat_user_bubble_bg', 'aichat_user_bubble_text', 'aichat_bot_bubble_bg', 'aichat_bot_bubble_text'];

            // v3.9.0: text saved for one language. Stored in its own
            // table; saved first so a failure is reported before anything
            // else changes.
            $langHelper = \SolarEclipse\Component\SeAiChat\Administrator\Helper\LanguageHelper::class;
            if (array_key_exists($langHelper::I18N_KEY, $settings)) {
                try {
                    $langHelper::saveI18n($settings[$langHelper::I18N_KEY]);
                } catch (\Throwable $e) {
                    $this->sendJson(['success' => false, 'error' => 'The per-language text could not be saved: ' . $e->getMessage()]);
                    return;
                }
            }

            foreach ($settings as $key => $value) {
                if (in_array($key, $allowed)) {
                    if (in_array($key, $colourKeys, true)) {
                        $value = trim((string) $value);
                        $value = preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : '';
                    }
                    $paramsArray[$key] = $value;
                }
            }

            $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($paramsArray)))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();

            $this->clearParamsCache();

            $this->sendJson(['success' => true]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Repair the system plugin.
     */
    public function repairplugin(): void
    {
        if (!$this->validateToken()) return;

        try {
            $result = PluginHelper::ensurePluginInstalled();
            $this->sendJson($result);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Upload a custom avatar image.
     */
    public function uploadavatar(): void
    {
        if (!$this->validateToken()) return;

        try {
            $app = Factory::getApplication();
            $file = $app->getInput()->files->get('avatar_file', null, 'raw');

            if (empty($file) || empty($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
                $this->sendJson(['success' => false, 'error' => 'No file uploaded or upload error.']);
                return;
            }

            // Validate file type
            $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml'];
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($file['tmp_name']);

            if (!in_array($mimeType, $allowedTypes)) {
                $this->sendJson(['success' => false, 'error' => 'Invalid file type. Allowed: JPG, PNG, GIF, WebP, SVG.']);
                return;
            }

            // Validate file size (max 2MB)
            if ($file['size'] > 2 * 1024 * 1024) {
                $this->sendJson(['success' => false, 'error' => 'File too large. Maximum size is 2MB.']);
                return;
            }

            // Determine extension from mime type
            $extMap = [
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
                'image/webp' => 'webp', 'image/svg+xml' => 'svg',
            ];
            $ext = $extMap[$mimeType] ?? 'png';

            // Save to media/com_seaichat/images/
            $destDir = JPATH_ROOT . '/media/com_seaichat/images';
            if (!is_dir($destDir)) {
                mkdir($destDir, 0755, true);
            }

            $filename = 'avatar.' . $ext;
            $destPath = $destDir . '/' . $filename;

            // Remove any existing avatar files
            foreach (glob($destDir . '/avatar.*') as $oldFile) {
                if (is_file($oldFile)) {
                    unlink($oldFile);
                }
            }

            if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                $this->sendJson(['success' => false, 'error' => 'Failed to save the file.']);
                return;
            }

            // Save the avatar path in component params
            $avatarUrl = 'media/com_seaichat/images/' . $filename;

            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsArray = json_decode($db->loadResult(), true) ?: [];
            $paramsArray['aichat_avatar'] = $avatarUrl;

            $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($paramsArray)))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();
            $this->clearParamsCache();

            $this->sendJson(['success' => true, 'avatar_url' => $avatarUrl]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the custom avatar image (revert to default robot icon).
     */
    public function removeavatar(): void
    {
        if (!$this->validateToken()) return;

        try {
            $destDir = JPATH_ROOT . '/media/com_seaichat/images';
            foreach (glob($destDir . '/avatar.*') as $oldFile) {
                if (is_file($oldFile)) {
                    unlink($oldFile);
                }
            }

            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsArray = json_decode($db->loadResult(), true) ?: [];
            unset($paramsArray['aichat_avatar']);

            $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($paramsArray)))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();
            $this->clearParamsCache();

            $this->sendJson(['success' => true]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Error: ' . $e->getMessage()]);
        }
    }

    /**
     * Export chat logs as CSV.
     */
    public function exportcsv(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }
        if (!$this->requirePermission('core.admin')) return;

        try {
            $app = Factory::getApplication();

            /** @var \SolarEclipse\Component\SeAiChat\Administrator\Model\ChatlogsModel $model */
            $model = $app->bootComponent('com_seaichat')
                ->getMVCFactory()
                ->createModel('Chatlogs', 'Administrator', ['ignore_request' => false]);

            $items = $model->getExportItems();

            // Build CSV in memory
            $fp = fopen('php://temp', 'r+');

            // Header row — one row per message for full visibility
            fputcsv($fp, [
                'Session ID',
                'User Name',
                'User Email',
                'Status',
                'Started',
                'Last Activity',
                'Message #',
                'Role',
                'Message',
            ]);

            foreach ($items as $item) {
                $messages = json_decode($item->messages, true) ?: [];
                $msgNum = 0;

                if (empty($messages)) {
                    // Still output a row so the session appears in the export
                    fputcsv($fp, [
                        $item->session_key,
                        self::csvText($item->user_name ?: 'Guest'),
                        self::csvText($item->user_email ?: ''),
                        ucfirst($item->status),
                        $item->created,
                        $item->modified,
                        0,
                        '',
                        '(no messages)',
                    ]);
                    continue;
                }

                foreach ($messages as $m) {
                    $msgNum++;
                    $role = ($m['role'] ?? 'user') === 'assistant' ? 'AI' : 'User';
                    $content = trim($m['content'] ?? '');
                    // Normalise line breaks within the message
                    $content = str_replace(["\r\n", "\r"], "\n", $content);

                    fputcsv($fp, [
                        $item->session_key,
                        self::csvText($item->user_name ?: 'Guest'),
                        self::csvText($item->user_email ?: ''),
                        ucfirst($item->status),
                        $item->created,
                        $item->modified,
                        $msgNum,
                        $role,
                        self::csvText($content),
                    ]);
                }
            }

            // Read back the CSV content
            rewind($fp);
            $csv = stream_get_contents($fp);
            fclose($fp);

            // Send as download
            while (ob_get_level()) {
                ob_end_clean();
            }

            $filename = 'chat-logs-' . Factory::getDate()->format('Y-m-d') . '.csv';

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($csv));
            header('Cache-Control: no-cache, no-store, must-revalidate');
            // BOM for Excel UTF-8 compatibility
            echo "\xEF\xBB\xBF";
            echo $csv;
            die;
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => 'Export failed: ' . $e->getMessage()]);
        }
    }

    /**
     * AJAX: Delete a single chat log session.
     * POST params: session_id
     */
    public function deletesession(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }
        if (!$this->requirePermission('core.delete')) return;

        try {
            $app       = Factory::getApplication();
            $sessionId = (int) $app->getInput()->post->get('session_id', 0, 'int');

            if ($sessionId < 1) {
                $this->sendJson(['success' => false, 'error' => 'Invalid session ID.']);
                return;
            }

            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->delete($db->quoteName('#__seaichat_chat_sessions'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $sessionId, ParameterType::INTEGER);
            $db->setQuery($query);
            $db->execute();

            $this->sendJson(['success' => true, 'deleted' => (int) $db->getAffectedRows()]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Delete all chat log sessions.
     */
    public function deleteallsessions(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }
        if (!$this->requirePermission('core.delete')) return;

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__seaichat_chat_sessions')));
            $db->execute();

            $this->sendJson(['success' => true, 'deleted' => (int) $db->getAffectedRows()]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    private function requirePermission(string $action): bool
    {
        $user = Factory::getApplication()->getIdentity();
        if ($user->authorise('core.admin') || $user->authorise($action, 'com_seaichat')) {
            return true;
        }
        $this->sendJson(['success' => false, 'error' => 'You are not authorised to perform this action.']);
        return false;
    }

    private static function csvText(string $value): string
    {
        return preg_match('/\A(?:[\x00-\x20]*[=+@-]|[\t\r\n])/u', $value) ? "'" . $value : $value;
    }

    /**
     * Validate CSRF token manually — returns false and sends error JSON if invalid.
     */
    private function validateToken(): bool
    {
        if (Session::checkToken('post')) {
            return true;
        }
        // Also check GET for compatibility
        if (Session::checkToken('get')) {
            return true;
        }
        $this->sendJson(['success' => false, 'error' => 'Invalid security token. Please reload the page and try again.']);
        return false;
    }

    private function getDefaultModel(string $provider): string
    {
        return ['anthropic' => 'claude-sonnet-5', 'openai' => 'gpt-5.4-mini', 'gemini' => 'gemini-3.5-flash', 'deepseek' => 'deepseek-v4-flash'][$provider] ?? 'claude-sonnet-5';
    }

    // ---------------------------------------------------------------------
    // Google Docs & Sheets — service account (v3.8.0, Pro)
    // ---------------------------------------------------------------------

    /**
     * Save (validate, then store) a Google service account JSON key.
     */
    public function savegooglekey(): void
    {
        if (!$this->validateToken() || !$this->requirePermission('core.admin')) return;

        $json = trim((string) Factory::getApplication()->getInput()->post->getRaw('sa_json', ''));
        if ($json === '') {
            $this->sendJson(['success' => false, 'error' => 'Paste the contents of the JSON key file first.']);
            return;
        }

        try {
            $sa = GoogleDocsHelper::parseServiceAccountJson($json);
        } catch (GoogleDocsException $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
            return;
        }

        try {
            $this->writeParams([GoogleDocsHelper::PARAM_SA_JSON => json_encode($sa, JSON_UNESCAPED_SLASHES)]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Could not save: ' . $e->getMessage()]);
            return;
        }

        $this->sendJson([
            'success'      => true,
            'client_email' => $sa['client_email'],
            'project_id'   => $sa['project_id'],
        ]);
    }

    /**
     * Remove the stored Google service account key.
     */
    public function removegooglekey(): void
    {
        if (!$this->validateToken() || !$this->requirePermission('core.admin')) return;

        try {
            $this->writeParams([GoogleDocsHelper::PARAM_SA_JSON => '']);
            $this->sendJson(['success' => true]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Could not remove: ' . $e->getMessage()]);
        }
    }

    /**
     * Test the stored service account: log in to Google and, if a link is
     * given, check the account can open it.
     */
    public function testgoogle(): void
    {
        if (!$this->validateToken()) return;

        $sa = GoogleDocsHelper::getStoredServiceAccount();
        if ($sa === null) {
            $this->sendJson(['success' => false, 'error' => 'No service account key saved yet.']);
            return;
        }

        try {
            $token = GoogleDocsHelper::getAccessToken($sa);
        } catch (GoogleDocsException $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
            return;
        }

        $url = trim((string) Factory::getApplication()->getInput()->post->getString('test_url', ''));
        if ($url === '') {
            $this->sendJson(['success' => true, 'message' => 'Connected to Google as ' . $sa['client_email'] . '.']);
            return;
        }

        $parsed = GoogleDocsHelper::parseUrl($url);
        if ($parsed === null) {
            $this->sendJson(['success' => false, 'error' => 'Login works, but that is not a Google Docs, Sheets or Drive link.']);
            return;
        }

        try {
            $file = GoogleDocsHelper::apiGetFile($token, $parsed['id'], $sa);
            $what = [
                GoogleDocsHelper::MIME_DOC    => 'Google Doc',
                GoogleDocsHelper::MIME_SHEET  => 'Google Sheet',
                GoogleDocsHelper::MIME_SLIDES => 'Google Slides',
                GoogleDocsHelper::MIME_FOLDER => 'folder',
            ][$file['mimeType'] ?? ''] ?? 'file';

            // A spreadsheet also needs the Sheets API — check it now rather
            // than at the first reindex.
            if (($file['mimeType'] ?? '') === GoogleDocsHelper::MIME_SHEET) {
                GoogleDocsHelper::apiSheetValues($token, (string) $file['id'], $sa);
            }

            $this->sendJson([
                'success' => true,
                'message' => 'Connected — the service account can read the ' . $what . ' "' . ($file['name'] ?? '') . '".',
            ]);
        } catch (GoogleDocsException $e) {
            $this->sendJson(['success' => false, 'error' => 'Login works, but: ' . $e->getMessage()]);
        }
    }


    /**
     * Merge values into the component params row.
     */
    private function writeParams(array $values): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $params = json_decode((string) $db->loadResult(), true) ?: [];

        foreach ($values as $k => $v) {
            $params[$k] = $v;
        }

        $query = $db->getQuery(true)->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $db->execute();

        $this->clearParamsCache();
    }

    private function clearParamsCache(): void
    {
        try {
            $refClass = new \ReflectionClass(\Joomla\CMS\Component\ComponentHelper::class);
            $refProp = $refClass->getProperty('components');
            $refProp->setAccessible(true);
            $components = $refProp->getValue();
            if (isset($components['com_seaichat'])) {
                unset($components['com_seaichat']);
                $refProp->setValue(null, $components);
            }
        } catch (\Exception $e) {}
    }

    /**
     * AJAX: Index all published Joomla articles into the knowledge base.
     */
    public function processallarticles(): void
    {
        if (!$this->validateToken()) return;

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');

            // Check if an "All Articles" auto-created source already exists
            $query = $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('source_type') . ' = ' . $db->quote('articles'))
                ->where($db->quoteName('url') . ' = ' . $db->quote('auto://all-articles'));
            $db->setQuery($query);
            $existingId = (int) $db->loadResult();

            if ($existingId > 0) {
                $sourceId = $existingId;
            } else {
                $now = Factory::getDate()->toSql();
                $source = new \stdClass();
                $source->title = 'All Joomla Articles';
                $source->source_type = 'articles';
                $source->url = 'auto://all-articles';
                $source->content = '';
                $source->categories = '';
                $source->published = 1;
                $source->crawl_status = 'pending';
                $source->created = $now;
                $source->ordering = 0;
                $db->insertObject('#__seaichat_kb_sources', $source, 'id');
                $sourceId = (int) $source->id;
            }

            $result = \SolarEclipse\Component\SeAiChat\Administrator\Helper\KbCrawlerHelper::processArticleSource($sourceId);

            $this->sendJson([
                'success' => true,
                'pages'   => $result['pages'] ?? 0,
                'chunks'  => $result['chunks'] ?? 0,
            ]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: index a source in small steps, so no single request runs long
     * enough to hit a gateway timeout. The browser drives the steps:
     *
     * Each request carries the same run_id, including retries.
     *   step=start   id | all_articles=1  -> { id, total }
     *   step=run     id, cursor           -> { cursor, scanned, done }
     *   step=finish  id                   -> { done, pages, chunks }
     *   step=abort   id, message          -> {}
     *
     * The previous index stays live until "finish" completes.
     */
    public function indexbatch(): void
    {
        if (!$this->validateToken() || !$this->requirePermission('core.edit')) return;

        $input  = Factory::getApplication()->getInput();
        $step   = (string) $input->post->getCmd('step', '');
        $id     = (int) $input->post->getInt('id', 0);
        $runId  = $input->post->getRaw('run_id', '');
        $helper = \SolarEclipse\Component\SeAiChat\Administrator\Helper\KbCrawlerHelper::class;

        if (!is_string($runId) || !preg_match('/\A[0-9a-f]{32}\z/', $runId)) {
            $this->sendJson(['success' => false, 'error' => 'Invalid indexing run ID. Reload the page and try again.']);
            return;
        }

        try {
            if ($step === 'start' && $id <= 0 && (int) $input->post->getInt('all_articles', 0) === 1) {
                $id = $this->ensureAllArticlesSource();
                if ($id === null) return;
            }

            if ($id <= 0) {
                $this->sendJson(['success' => false, 'error' => 'Invalid source ID.']);
                return;
            }

            switch ($step) {
                case 'start':
                    $r = $helper::batchStart($id, $runId);
                    $this->sendJson(['success' => true, 'id' => $id, 'total' => (int) $r['total'], 'type' => $r['type']]);
                    return;

                case 'run':
                    $r = $helper::batchRun($id, $runId, max(0, (int) $input->post->getInt('cursor', 0)));
                    $this->sendJson([
                        'success' => true,
                        'cursor'  => (int) $r['cursor'],
                        'scanned' => (int) $r['scanned'],
                        'done'    => (bool) $r['done'],
                    ]);
                    return;

                case 'finish':
                    $r = $helper::batchFinish($id, $runId);
                    $this->sendJson([
                        'success' => true,
                        'done'    => (bool) $r['done'],
                        'pages'   => (int) $r['pages'],
                        'chunks'  => (int) $r['chunks'],
                    ]);
                    return;

                case 'abort':
                    $message = mb_substr(trim((string) $input->post->getString('message', '')), 0, 500, 'UTF-8');
                    $helper::batchAbort($id, $runId, $message);
                    $this->sendJson(['success' => true]);
                    return;

                default:
                    $this->sendJson(['success' => false, 'error' => 'Unknown step.']);
                    return;
            }
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: save one per-source option set from the Knowledge Base list.
     * POST params: id, key, value. Only whitelisted keys are accepted.
     */
    public function savesourceoption(): void
    {
        if (!$this->validateToken()) return;

        // key => source type it applies to
        $allowed = ['vm_net_prices' => 'virtuemart'];

        try {
            $input = Factory::getApplication()->getInput();
            $id    = (int) $input->post->getInt('id', 0);
            $key   = (string) $input->post->getCmd('key', '');
            $value = (int) $input->post->getInt('value', 0) === 1 ? '1' : '0';

            if ($id <= 0 || !isset($allowed[$key])) {
                $this->sendJson(['success' => false, 'error' => 'Invalid option.']);
                return;
            }

            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName(['source_type', 'params']))
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('id') . ' = ' . $id);
            $db->setQuery($query);
            $row = $db->loadObject();

            if (!$row || (string) $row->source_type !== $allowed[$key]) {
                $this->sendJson(['success' => false, 'error' => 'This option does not apply to that source.']);
                return;
            }

            $params = json_decode((string) ($row->params ?? ''), true);
            if (!is_array($params)) {
                $params = [];
            }
            $params[$key] = $value;

            $update         = new \stdClass();
            $update->id     = $id;
            $update->params = json_encode($params);
            $db->updateObject('#__seaichat_kb_sources', $update, 'id');

            $this->sendJson(['success' => true, 'value' => $value]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Id of the auto-created "All Joomla Articles" source, creating it if needed.
     */
    private function ensureAllArticlesSource(): ?int
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('source_type') . ' = ' . $db->quote('articles'))
            ->where($db->quoteName('url') . ' = ' . $db->quote('auto://all-articles'));
        $db->setQuery($query);
        $existingId = (int) $db->loadResult();

        if ($existingId > 0) {
            return $existingId;
        }
        if (!$this->requirePermission('core.create')) return null;

        $source = new \stdClass();
        $source->title        = 'All Joomla Articles';
        $source->source_type  = 'articles';
        $source->url          = 'auto://all-articles';
        $source->content      = '';
        $source->categories   = '';
        $source->published    = 1;
        $source->crawl_status = 'pending';
        $source->created      = Factory::getDate()->toSql();
        $source->ordering     = 0;
        $db->insertObject('#__seaichat_kb_sources', $source, 'id');

        return (int) $source->id;
    }

    /**
     * AJAX: Save edited content for a single chunk.
     * POST params: chunk_id, content
     */
    public function savechunk(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }

        try {
            $app     = Factory::getApplication();
            $input   = $app->getInput();
            $chunkId = (int) $input->post->get('chunk_id', 0, 'int');
            $content = trim($input->post->get('content', '', 'raw'));

            if ($chunkId < 1) {
                $this->sendJson(['success' => false, 'error' => 'Invalid chunk ID.']);
                return;
            }
            if ($content === '') {
                $this->sendJson(['success' => false, 'error' => 'Content cannot be empty.']);
                return;
            }

            $db = Factory::getContainer()->get('DatabaseDriver');

            // Verify chunk exists
            $check = $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__seaichat_kb_chunks'))
                ->where($db->quoteName('id') . ' = ' . $chunkId);
            $db->setQuery($check);
            if (!$db->loadResult()) {
                $this->sendJson(['success' => false, 'error' => 'Chunk not found.']);
                return;
            }

            $update = new \stdClass();
            $update->id          = $chunkId;
            $update->content     = $content;
            $update->token_count = (int) (\str_word_count($content) * 1.3);
            $db->updateObject('#__seaichat_kb_chunks', $update, 'id');

            $this->sendJson(['success' => true, 'token_count' => $update->token_count]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Delete a single chunk.
     * POST params: chunk_id
     */
    public function deletechunk(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }

        try {
            $app     = Factory::getApplication();
            $chunkId = (int) $app->getInput()->post->get('chunk_id', 0, 'int');

            if ($chunkId < 1) {
                $this->sendJson(['success' => false, 'error' => 'Invalid chunk ID.']);
                return;
            }

            $db = Factory::getContainer()->get('DatabaseDriver');
            $db->setQuery('DELETE FROM ' . $db->quoteName('#__seaichat_kb_chunks')
                . ' WHERE ' . $db->quoteName('id') . ' = ' . $chunkId);
            $db->execute();

            $this->sendJson(['success' => true]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * AJAX: Return paginated chunks for a KB source.
     * GET params: source_id, page (1-based), search (optional text filter)
     */
    public function getchunks(): void
    {
        if (!Session::checkToken('get')) {
            $this->sendJson(['success' => false, 'error' => 'Invalid security token.']);
            return;
        }

        try {
            $app      = Factory::getApplication();
            $input    = $app->getInput();
            $sourceId = (int) $input->get('source_id', 0, 'int');
            $page     = max(1, (int) $input->get('page', 1, 'int'));
            $search   = trim($input->get('search', '', 'string'));
            $perPage  = 10;
            $offset   = ($page - 1) * $perPage;

            if ($sourceId < 1) {
                $this->sendJson(['success' => false, 'error' => 'Invalid source ID.']);
                return;
            }

            $db = Factory::getContainer()->get('DatabaseDriver');

            // Base query
            $baseQuery = $db->getQuery(true)
                ->from($db->quoteName('#__seaichat_kb_chunks', 'c'))
                ->where($db->quoteName('c.source_id') . ' = ' . $sourceId);

            if ($search !== '') {
                // quote() already escapes; escaping first doubled the backslash in
                // terms containing an apostrophe (l'article), breaking the filter.
                $like = '%' . $search . '%';
                $baseQuery->where(
                    '(' . $db->quoteName('c.content') . ' LIKE ' . $db->quote($like)
                    . ' OR ' . $db->quoteName('c.page_title') . ' LIKE ' . $db->quote($like) . ')'
                );
            }

            // Total count
            $countQuery = clone $baseQuery;
            $countQuery->select('COUNT(*)');
            $db->setQuery($countQuery);
            $total = (int) $db->loadResult();

            // Paginated rows
            $rowQuery = clone $baseQuery;
            $rowQuery->select([
                $db->quoteName('c.id'),
                $db->quoteName('c.chunk_index'),
                $db->quoteName('c.page_title'),
                $db->quoteName('c.page_url'),
                $db->quoteName('c.content'),
                $db->quoteName('c.token_count'),
                $db->quoteName('c.access'),
            ])->order($db->quoteName('c.page_id') . ' ASC, ' . $db->quoteName('c.chunk_index') . ' ASC');
            $db->setQuery($rowQuery, $offset, $perPage);
            $chunks = $db->loadAssocList() ?: [];

            $this->sendJson([
                'success'  => true,
                'chunks'   => $chunks,
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'pages'    => (int) ceil($total / $perPage),
            ]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    private function sendJson(array $data): void
    {
        @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        die;
    }
}
