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

use Joomla\CMS\Log\Log;

/**
 * v3.9.1: the extension's own log file.
 *
 * Joomla only writes a log entry when a logger is registered for its
 * category. Nothing registered one for "com_seaichat", so every warning and
 * error the extension logged was discarded unless the site happened to have
 * "Log Almost Everything" switched on.
 *
 * All logging now goes through add(), which registers a file logger the first
 * time something is actually logged — so it works from every entry point
 * (site, admin, cron, command line) and costs nothing on requests that log
 * nothing. Entries go to com_seaichat.php in the site's log folder
 * (Global Configuration → Logging → Path to Log Folder).
 */
class LogHelper
{
    public const CATEGORY = 'com_seaichat';

    public const FILE = 'com_seaichat.php';

    private static bool $registered = false;

    /**
     * Log a message. Same arguments as Joomla's Log::add(), so call sites
     * read the same; the category is always the extension's own.
     *
     * Never throws: a log folder that cannot be written must not break a
     * chat reply or a reindex.
     *
     * @param   string  $message   What happened.
     * @param   int     $level     A Joomla\CMS\Log\Log level constant.
     * @param   string  $category  Ignored; kept for signature compatibility.
     */
    public static function add(string $message, int $level = Log::WARNING, string $category = self::CATEGORY): void
    {
        try {
            if (!self::$registered) {
                self::$registered = true;
                Log::addLogger(['text_file' => self::FILE], Log::ALL, [self::CATEGORY]);
            }

            Log::add($message, $level, self::CATEGORY);
        } catch (\Throwable $e) {
        }
    }
}
