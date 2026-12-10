<?php

/**
 * System Plugin — SE AI Chatbot Reindex Cron
 *
 * "Pseudo-cron" for hosts without a real cron: on a page load (site and/or
 * admin), checks whether the configured reindex interval has elapsed and, if
 * so, reindexes every published knowledge base source.
 *
 * v3.8.0: the reindex now runs AFTER the page has been sent (onAfterRespond),
 * and the connection is closed first where PHP allows it (PHP-FPM, LiteSpeed),
 * so the visitor who happens to trigger it no longer waits for the whole
 * rebuild. Previously it ran inside onAfterRoute, before the page was built.
 *
 * @package     com_seaichat
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Component\ComponentHelper;

class PlgSystemSeaichat_cron extends CMSPlugin
{
    /**
     * Runs once the response has been sent to the browser.
     */
    public function onAfterRespond(): void
    {
        if (!$this->params->get('enabled', 1)) {
            return;
        }

        try {
            $app = Factory::getApplication();

            // Only web page loads — never the console app or API.
            if (!$app->isClient('site') && !$app->isClient('administrator')) {
                return;
            }

            $triggerOn = $this->params->get('trigger_on', 'both');
            if ($triggerOn === 'admin' && !$app->isClient('administrator')) return;
            if ($triggerOn === 'site' && !$app->isClient('site')) return;

            if (!ComponentHelper::isEnabled('com_seaichat')) return;

            $helperClass = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\ReindexHelper';
            if (!class_exists($helperClass)) return;


            // Read SE AI Chatbot component params fresh from the database
            $db = Factory::getContainer()->get('DatabaseDriver');
            $q  = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($q);
            $rawParams = (string) $db->loadResult();
            $seParams  = \json_decode($rawParams !== '' ? $rawParams : '{}', true) ?: [];

            if (($seParams['aichat_pseudocron_enabled'] ?? '0') !== '1') {
                return;
            }

            $intervalSeconds = \max(1, (int) ($seParams['aichat_pseudocron_interval'] ?? 24)) * 3600;
            $lastRun         = (int) ($seParams['aichat_pseudocron_last_run'] ?? 0);
            $now             = \time();

            if (($now - $lastRun) < $intervalSeconds) {
                return; // not due yet
            }

            // Claim this run (compare-and-swap): the UPDATE only matches while
            // the params row is exactly what we read, so of several
            // simultaneous page loads exactly one proceeds.
            $claimCondition = $db->quoteName('params') . ' = ' . $db->quote($rawParams);

            $seParams['aichat_pseudocron_last_run'] = (string) $now;
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = ' . $db->quote(\json_encode($seParams)))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                    ->where($claimCondition)
            );
            $db->execute();
            if ($db->getAffectedRows() < 1) {
                return;
            }

            try {
                Factory::getCache('_system', 'callback')->clean();
            } catch (\Throwable $e) {
            }

            // Let the visitor go before doing the heavy work.
            $this->finishRequest();

            $helperClass::runAll([
                'logger' => static function (string $message, string $level): void {
                    \SolarEclipse\Component\SeAiChat\Administrator\Helper\LogHelper::add(
                        $message,
                        $level === 'warning' ? \Joomla\CMS\Log\Log::WARNING : \Joomla\CMS\Log\Log::INFO,
                        'com_seaichat'
                    );
                },
            ]);
        } catch (\Throwable $e) {
            // Never let cron errors break anything
            try {
                \SolarEclipse\Component\SeAiChat\Administrator\Helper\LogHelper::add('SE AI Chatbot pseudo-cron error: ' . $e->getMessage(), \Joomla\CMS\Log\Log::ERROR, 'com_seaichat');
            } catch (\Throwable $logEx) {
            }
        }
    }

    /**
     * Close the connection to the browser so the rest runs in the background.
     */
    private function finishRequest(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('session_write_close')) {
            @session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        } else {
            @flush();
        }
    }
}
