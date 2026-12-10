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

use Joomla\CMS\Factory;

/**
 * Background reindex of every published knowledge base source (v3.8.0).
 *
 * One implementation shared by all three automatic methods, so they can't
 * drift apart again:
 *   - the console command   php cli/joomla.php seaichat:reindex
 *   - the URL cron          index.php?option=com_seaichat&task=knowledgebases.cronreindex&cron_token=…
 *   - the page-load trigger (system plugin "SE AI Chatbot Reindex Cron")
 *
 * Takes a database-level lock so two runs never overlap, lifts PHP's time
 * limit where the host allows it.
 */
final class ReindexHelper
{
    private const LOCK_NAME = 'seaichat_kb_reindex';

    /**
     * @param array $options  logger (callable fn(string $msg, string $level)),
     *                        sourceIds (int[]; empty = all published sources),
     *
     * @return array  ['locked' => bool, 'sources_total' => int, 'sources_ok' => int, 'skipped' => int,
     *                 'pages' => int, 'chunks' => int, 'errors' => string[], 'warnings' => string[],
     *                 'seconds' => float]
     */
    public static function runAll(array $options = []): array
    {
        $logger     = $options['logger'] ?? null;
        $sourceIds  = array_values(array_filter(array_map('intval', (array) ($options['sourceIds'] ?? []))));
        $log        = static function (string $msg, string $level = 'info') use ($logger): void {
            if (is_callable($logger)) {
                $logger($msg, $level);
            }
        };

        $result = [
            'locked'        => false,
            'sources_total' => 0,
            'sources_ok'    => 0,
            'skipped'       => 0,
            'pages'         => 0,
            'chunks'        => 0,
            'errors'        => [],
            'warnings'      => [],
            'seconds'       => 0.0,
        ];
        $start = microtime(true);


        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        $db = Factory::getContainer()->get('DatabaseDriver');

        if (!self::acquireLock($db)) {
            $result['locked'] = true;
            $log('SE AI Chatbot: a reindex is already running — skipped.', 'warning');
            return $result;
        }

        try {
            $q = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('published') . ' = 1')
                ->order($db->quoteName('id') . ' ASC');
            if (!empty($sourceIds)) {
                $q->where($db->quoteName('id') . ' IN (' . implode(',', $sourceIds) . ')');
            }
            $db->setQuery($q);
            $sources = $db->loadObjectList() ?: [];

            $result['sources_total'] = count($sources);

            foreach ($sources as $source) {
                $label = $source->title . ' [' . ($source->source_type ?: 'url') . ']';
                try {
                    $r = KbCrawlerHelper::processSource($source);

                    if (!empty($r['skipped'])) {
                        $result['skipped']++;
                        continue;
                    }

                    $result['sources_ok']++;
                    $result['pages']  += (int) ($r['pages'] ?? 0);
                    $result['chunks'] += (int) ($r['chunks'] ?? 0);
                    foreach ((array) ($r['warnings'] ?? []) as $w) {
                        $result['warnings'][] = $source->title . ': ' . $w;
                    }
                    $log(sprintf('SE AI Chatbot: %s — %d pages, %d chunks.', $label, (int) ($r['pages'] ?? 0), (int) ($r['chunks'] ?? 0)));
                } catch (\Throwable $e) {
                    $result['errors'][] = $source->title . ': ' . $e->getMessage();
                    $log('SE AI Chatbot: ' . $label . ' failed — ' . $e->getMessage(), 'warning');
                }
            }
        } finally {
            self::releaseLock($db);
        }

        $result['seconds'] = round(microtime(true) - $start, 1);

        return $result;
    }

    private static function acquireLock($db): bool
    {
        try {
            $db->setQuery('SELECT GET_LOCK(' . $db->quote(self::lockName($db)) . ', 0)');
            return (int) $db->loadResult() === 1;
        } catch (\Throwable $e) {
            return true; // engine without named locks — run unlocked rather than never
        }
    }

    private static function releaseLock($db): void
    {
        try {
            $db->setQuery('SELECT RELEASE_LOCK(' . $db->quote(self::lockName($db)) . ')');
            $db->loadResult();
        } catch (\Throwable $e) {
        }
    }

    /**
     * Named locks are server-wide, so include the database and table prefix —
     * two Joomla sites on one MySQL server must not block each other.
     */
    private static function lockName($db): string
    {
        $name = '';
        try {
            $name = (string) Factory::getApplication()->get('db');
        } catch (\Throwable $e) {
        }

        return substr(self::LOCK_NAME . '_' . md5($name . '|' . $db->getPrefix()), 0, 64);
    }
}
