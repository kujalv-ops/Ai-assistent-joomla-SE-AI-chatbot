<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace SolarEclipse\Component\SeAiChat\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\ReindexHelper;

/**
 * Front-end URL cron endpoint (v3.8.0).
 *
 *   index.php?option=com_seaichat&task=knowledgebases.cronreindex&cron_token=TOKEN&format=raw
 *
 * Before 3.8.0 this URL was shown in Settings but only existed in the admin
 * application, so every external cron call failed. No session token — an
 * external cron has no session; it is authorised by the secret cron token.
 */
class KnowledgebasesController extends BaseController
{
    public function cronreindex(): void
    {
        $app   = Factory::getApplication();
        $token = trim($app->getInput()->get('cron_token', '', 'string'));

        $stored = '';
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $q  = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($q);
            $params = json_decode((string) $db->loadResult(), true) ?: [];
            $stored = trim((string) ($params['aichat_cron_token'] ?? ''));
        } catch (\Throwable $e) {
        }

        if ($stored === '' || $token === '' || !hash_equals($stored, $token)) {
            $this->respond(403, ['success' => false, 'error' => 'Invalid or missing cron token.']);
            return;
        }

        $result = ReindexHelper::runAll([
            'logger' => static function (string $message, string $level): void {
                try {
                    \SolarEclipse\Component\SeAiChat\Administrator\Helper\LogHelper::add(
                        $message,
                        $level === 'warning' ? \Joomla\CMS\Log\Log::WARNING : \Joomla\CMS\Log\Log::INFO,
                        'com_seaichat'
                    );
                } catch (\Throwable $e) {
                }
            },
        ]);

        if ($result['locked']) {
            $this->respond(409, ['success' => false, 'error' => 'A reindex is already running.']);
            return;
        }

        $this->respond(200, [
            'success'       => empty($result['errors']),
            'sources_total' => $result['sources_total'],
            'sources_ok'    => $result['sources_ok'],
            'skipped'       => $result['skipped'],
            'pages'         => $result['pages'],
            'chunks'        => $result['chunks'],
            'errors'        => $result['errors'],
            'warnings'      => $result['warnings'],
            'seconds'       => $result['seconds'],
            'timestamp'     => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    private function respond(int $status, array $data): void
    {
        $app = Factory::getApplication();

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
        }

        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $app->close();
    }
}
