<?php
// Modified 2026-12-03 for SE AI Chatbot Local 3.9.2.3.


/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace SolarEclipse\Component\SeAiChat\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Component\ComponentHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\LanguageHelper;

class ChatController extends BaseController
{
    /**
     * Handle an incoming chat message via AJAX.
     */
    public function send(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        if (!$this->hasConsent()) {
            $this->sendJson(['code' => 'consent_required', 'error' => LanguageHelper::text('COM_SEAICHAT_CONSENT_REQUIRED', 'Accept the chat privacy notice to continue.')]);
            return;
        }

        $app = Factory::getApplication();
        $user = $app->getIdentity();

        $input = $app->getInput()->post;
        $rawMessage = $input->getRaw('message', '');
        $message = is_string($rawMessage) ? trim($rawMessage) : '';
        $sessionKey = $input->getString('session_key', '');

        if (empty($message)) {
            $this->sendJson(['error' => LanguageHelper::text('COM_SEAICHAT_ERROR_MESSAGE_REQUIRED', 'Message is required.')]);
            return;
        }

        if ($sessionKey === '') {
            $sessionKey = bin2hex(random_bytes(16));
        }

        $userId = $user->guest ? 0 : (int) $user->id;
        $storageKey = $this->storageKey($sessionKey, $userId);
        if ($storageKey === '') {
            $this->sendJson(['error' => LanguageHelper::text('COM_SEAICHAT_ERROR_SESSION_UNAVAILABLE', 'Start a new conversation to continue.')]);
            return;
        }

        $topicContext = $input->getString('topic', '');
        $result = AiChatHelper::chat($storageKey, $message, $userId, $topicContext, LanguageHelper::requestTag());
        if (isset($result['session_key'])) {
            $result['session_key'] = $sessionKey;
        }

        $this->sendJson($result);
    }

    /**
     * Get widget configuration (public, no auth required).
     */
    public function config(): void
    {
        $config = AiChatHelper::getWidgetConfig();
        $config['token'] = \Joomla\CMS\Session\Session::getFormToken();

        $user = Factory::getApplication()->getIdentity();
        $config['logged_in'] = !$user->guest;
        $config['consent_accepted'] = $this->hasConsent();

        $this->sendJson($config);
    }

    public function consent(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app = Factory::getApplication();
        $accepted = $app->getInput()->post->getInt('accepted', 0) === 1;
        $app->getSession()->set('seaichat.consent', $accepted);
        $this->sendJson(['success' => true, 'accepted' => $accepted]);
    }

    private function hasConsent(): bool
    {
        return !(bool) ComponentHelper::getParams('com_seaichat')->get('aichat_gdpr_enabled', 0)
            || Factory::getApplication()->getSession()->get('seaichat.consent', false) === true;
    }

    private function storageKey(string $key, int $userId): string
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $key)) {
            return '';
        }
        if ($userId > 0) {
            return $key;
        }

        // A guest's tab identifier alone cannot retrieve any stored conversation.
        $session = Factory::getApplication()->getSession();
        $secret = $session->get('seaichat.guest_secret');
        if (!is_string($secret) || $secret === '') {
            $secret = bin2hex(random_bytes(32));
            $session->set('seaichat.guest_secret', $secret);
        }
        return hash_hmac('sha256', $key, $secret);
    }

    /**
     * Reset the chat session (start new conversation).
     */
    public function reset(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app = Factory::getApplication();
        $userId = (int) $app->getIdentity()->id;
        $sessionKey = $this->storageKey($app->getInput()->post->getString('session_key', ''), $userId);
        $app->getSession()->set('seaichat.consent', false);

        if ($sessionKey !== '') {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__seaichat_chat_sessions'))
                ->set($db->quoteName('status') . ' = ' . $db->quote('closed'))
                ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                ->where($db->quoteName('session_key') . ' = ' . $db->quote($sessionKey))
                ->where($db->quoteName('user_id') . ' = ' . $userId)
                ->where($db->quoteName('status') . ' = ' . $db->quote('active'));
            $db->setQuery($query);
            try { $db->execute(); } catch (\Exception $e) {}
        }

        $this->sendJson(['success' => true, 'new_session_key' => bin2hex(random_bytes(16))]);
    }

    /**
     * Return the saved message history for a session so the widget can
     * visually restore an in-progress conversation when the same
     * session_key (held in the browser's sessionStorage for this tab)
     * already exists from an earlier page load — e.g. the visitor sent a
     * message, then navigated to another page.
     *
     * Guests only see conversations created in their own Joomla session.
     */
    public function getsession(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app        = Factory::getApplication();
        $userId = (int) $app->getIdentity()->id;
        $sessionKey = $this->storageKey($app->getInput()->post->getString('session_key', ''), $userId);

        if ($sessionKey === '' || !$this->hasConsent()) {
            $this->sendJson(['success' => true, 'messages' => []]);
            return;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select(['messages', 'status'])
                ->from($db->quoteName('#__seaichat_chat_sessions'))
                ->where($db->quoteName('session_key') . ' = ' . $db->quote($sessionKey))
                ->where($db->quoteName('user_id') . ' = ' . $userId);
            $db->setQuery($query);
            $session = $db->loadObject();

            if (!$session || ($session->status ?? '') === 'deleted') {
                $this->sendJson(['success' => true, 'messages' => []]);
                return;
            }

            $messages = json_decode($session->messages ?? '[]', true) ?: [];

            // Only role + content are stored per message and needed for replay.
            $clean = [];
            foreach ($messages as $m) {
                $role = $m['role'] ?? '';
                if ($role === 'user' || $role === 'assistant') {
                    $clean[] = ['role' => $role, 'content' => (string) ($m['content'] ?? '')];
                }
            }

            $this->sendJson(['success' => true, 'messages' => $clean]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => true, 'messages' => []]);
        }
    }

    /**
     * Generate AI-suggested prompts based on the user's previous chat sessions.
     * Makes an extra AI API call — results are cached client-side in sessionStorage.
     */
    public function aisuggestions(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        if ($user->guest || !$this->hasConsent()
            || !(bool) ComponentHelper::getParams('com_seaichat')->get('aichat_ai_suggestions_enabled', 0)) {
            $this->sendJson(['success' => true, 'prompts' => []]);
            return;
        }

        try {
            $db     = Factory::getContainer()->get('DatabaseDriver');
            $userId = (int) $user->id;

            // Load last 10 sessions to find 3 with enough content
            $query = $db->getQuery(true)
                ->select(['messages'])
                ->from($db->quoteName('#__seaichat_chat_sessions'))
                ->where($db->quoteName('user_id') . ' = ' . $userId)
                ->where($db->quoteName('status') . ' != ' . $db->quote('deleted'))
                ->order($db->quoteName('modified') . ' DESC');
            $db->setQuery($query, 0, 10);
            $sessions = $db->loadColumn() ?: [];

            // Build full conversation transcripts for the last 3 qualifying sessions.
            // We send the full thread so the AI can understand what was explored,
            // what was resolved, and what natural follow-up questions would be.
            $summaries = [];
            foreach ($sessions as $msgJson) {
                $msgs = json_decode($msgJson, true) ?: [];
                // Need at least one user message and one AI reply
                $userCount = 0;
                $aiCount   = 0;
                foreach ($msgs as $msg) {
                    if (($msg['role'] ?? '') === 'user')      $userCount++;
                    if (($msg['role'] ?? '') === 'assistant') $aiCount++;
                }
                if ($userCount < 1 || $aiCount < 1) continue;

                // Build full transcript, truncating each turn to avoid token bloat
                $turns = [];
                foreach ($msgs as $msg) {
                    $role    = ($msg['role'] ?? '') === 'user' ? 'User' : 'Assistant';
                    $text    = mb_substr(trim($msg['content'] ?? ''), 0, 300, 'UTF-8');
                    if (!empty($text)) {
                        $turns[] = "{$role}: {$text}";
                    }
                }

                if (!empty($turns)) {
                    $summaries[] = implode("\n", $turns);
                }

                if (count($summaries) >= 3) break;
            }

            if (count($summaries) < 1) {
                $this->sendJson(['success' => true, 'prompts' => []]);
                return;
            }

            $sessionText = implode("\n\n--- New conversation ---\n\n", $summaries);

            // v3.9.0 (multilingual sites): suggestions in the page's language.
            $languageRule = '';
            if (LanguageHelper::isEnabled()) {
                $languageRule = "\n\nWrite the questions in " . LanguageHelper::languageName(LanguageHelper::requestTag()) . '.';
            }

            $aiPrompt = <<<PROMPT
You are analysing a user's previous chatbot conversations to predict what they would most benefit from asking next.

Read the conversations carefully and think about:
- What topics did they explore but not fully resolve?
- What natural follow-up questions arise from the answers they received?
- What related topics would be genuinely useful to them based on what they've already asked about?
- What might they be trying to achieve overall?

Do NOT suggest questions they already asked. Do NOT suggest generic questions. Suggest specific, relevant questions that show you understood their actual needs.

Previous conversations:
{$sessionText}

Respond with ONLY a JSON array of exactly 4 short question strings (under 80 characters each). No explanation, no markdown, no extra text.
Example format: ["Question one?","Question two?","Question three?","Question four?"]{$languageRule}
PROMPT;

            $result = \SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper::generateSuggestions($aiPrompt);

            $this->sendJson(['success' => true, 'prompts' => $result ?: []]);

        } catch (\Exception $e) {
            $this->sendJson(['success' => true, 'prompts' => []]);
        }
    }

    /**
     * Return the first user message from each of the user's recent sessions.
     * Used to populate "resume" suggested prompt chips on the front end.
     * Only returns data for logged-in users — guests get an empty array silently.
     */
    public function recentprompts(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        // Guests: return empty silently — no error, chips just won't show
        if ($user->guest) {
            $this->sendJson(['success' => true, 'prompts' => []]);
            return;
        }

        try {
            $db     = Factory::getContainer()->get('DatabaseDriver');
            $userId = (int) $user->id;

            $query = $db->getQuery(true)
                ->select(['session_key', 'messages', 'modified'])
                ->from($db->quoteName('#__seaichat_chat_sessions'))
                ->where($db->quoteName('user_id') . ' = ' . $userId)
                ->where($db->quoteName('status') . ' != ' . $db->quote('deleted'))
                ->order($db->quoteName('modified') . ' DESC');
            $db->setQuery($query, 0, 10); // Look at last 10 sessions max
            $sessions = $db->loadAssocList() ?: [];

            $prompts = [];
            $seen    = []; // Deduplicate by normalised text

            foreach ($sessions as $session) {
                $msgs = json_decode($session['messages'] ?? '[]', true);
                if (!is_array($msgs)) continue;

                // Find the first user message
                $firstUser = '';
                foreach ($msgs as $msg) {
                    if (($msg['role'] ?? '') === 'user' && !empty($msg['content'])) {
                        $firstUser = trim($msg['content']);
                        break;
                    }
                }

                if (empty($firstUser)) continue;

                // Truncate to a sensible chip length
                $label = mb_strlen($firstUser, 'UTF-8') > 60
                    ? mb_substr($firstUser, 0, 57, 'UTF-8') . '…'
                    : $firstUser;

                // Deduplicate (case-insensitive)
                $key = mb_strtolower(trim($label), 'UTF-8');
                if (isset($seen[$key])) continue;
                $seen[$key] = true;

                $prompts[] = [
                    'label'       => $label,
                    'session_key' => $session['session_key'],
                    'modified'    => $session['modified'],
                ];

                if (count($prompts) >= 5) break; // Max 5 chips
            }

            $this->sendJson(['success' => true, 'prompts' => $prompts]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => true, 'prompts' => []]); // Fail silently
        }
    }

    /**
     * Return the current user's chat session history (logged-in users only).
     */
    public function history(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        if ($user->guest) {
            $this->sendJson(['success' => false, 'error' => LanguageHelper::text('COM_SEAICHAT_ERROR_LOGIN_HISTORY', 'You must be logged in to view chat history.')]);
            return;
        }

        try {
            $db      = Factory::getContainer()->get('DatabaseDriver');
            $userId  = (int) $user->id;

            $query = $db->getQuery(true)
                ->select(['session_key', 'messages', 'status', 'created', 'modified'])
                ->from($db->quoteName('#__seaichat_chat_sessions'))
                ->where($db->quoteName('user_id') . ' = ' . $userId)
                ->where($db->quoteName('status') . ' != ' . $db->quote('deleted'))
                ->order($db->quoteName('modified') . ' DESC');
            $db->setQuery($query);
            $sessions = $db->loadAssocList() ?: [];

            // Only return sessions that have at least one message
            $sessions = array_values(array_filter($sessions, function ($s) {
                $msgs = json_decode($s['messages'] ?? '[]', true);
                return is_array($msgs) && count($msgs) > 0;
            }));

            $this->sendJson(['success' => true, 'sessions' => $sessions]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Soft-delete a specific chat session (current user only).
     */
    public function deletesession(): void
    {
        if (!$this->verifyAjaxToken()) {
            return;
        }

        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        if ($user->guest) {
            $this->sendJson(['success' => false, 'error' => LanguageHelper::text('COM_SEAICHAT_ERROR_NOT_AUTHORISED', 'Not authorised.')]);
            return;
        }

        $sessionKey = $app->getInput()->post->getString('session_key', '');
        if (empty($sessionKey)) {
            $this->sendJson(['success' => false, 'error' => LanguageHelper::text('COM_SEAICHAT_ERROR_NO_SESSION_KEY', 'No session key provided.')]);
            return;
        }

        try {
            $db     = Factory::getContainer()->get('DatabaseDriver');
            $userId = (int) $user->id;

            // Only allow deleting sessions that belong to this user
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__seaichat_chat_sessions'))
                ->set($db->quoteName('status') . ' = ' . $db->quote('deleted'))
                ->set($db->quoteName('modified') . ' = ' . $db->quote(Factory::getDate()->toSql()))
                ->where($db->quoteName('session_key') . ' = ' . $db->quote($sessionKey))
                ->where($db->quoteName('user_id') . ' = ' . $userId);
            $db->setQuery($query);
            $db->execute();

            $this->sendJson(['success' => true]);
        } catch (\Exception $e) {
            $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * CSRF check for AJAX endpoints.
     *
     * Joomla's default checkToken() responds to a failed check with a
     * redirect/HTML message, which breaks a fetch() call expecting JSON —
     * the widget then just shows a generic error. This responds with clean
     * JSON carrying a distinguishable code instead, so the widget can
     * silently refresh its token (via the token-less config() endpoint)
     * and retry, rather than surfacing an error to the visitor.
     *
     * A stale token most commonly happens when the page itself was served
     * from a full-page cache: the token embedded in that cached HTML
     * belongs to whichever session first generated the cached copy, not
     * to the current visitor's session.
     */
    private function verifyAjaxToken(): bool
    {
        if (!\Joomla\CMS\Session\Session::checkToken('post')) {
            $this->sendJson([
                'success' => false,
                'code'    => 'token_expired',
                'error'   => LanguageHelper::text('COM_SEAICHAT_ERROR_SESSION_EXPIRED', 'Your session has expired, please try again.'),
            ]);
            return false;
        }

        return true;
    }

    private function sendJson(array $data): void
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo json_encode($data);
        jexit();
    }
}
