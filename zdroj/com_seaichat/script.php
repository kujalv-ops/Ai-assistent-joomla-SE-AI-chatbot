<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * Modified 2026-12-10 to preserve existing settings during upgrades.
 * Modified 2026-12-10 to add persistent reindex progress.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Factory;

class Com_seaichatInstallerScript
{
    public function postflight($type, InstallerAdapter $adapter): void
    {
        // Clear autoloader caches
        $cachePaths = [
            JPATH_CACHE . '/autoload_psr4.php',
            JPATH_ADMINISTRATOR . '/cache/autoload_psr4.php',
            JPATH_ROOT . '/cache/autoload_psr4.php',
        ];
        foreach ($cachePaths as $cacheFile) {
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        if ($type === 'update') {
            $this->removeLegacyLicense();
        }

        // v3.2.6: run on install as well as update. Every statement inside is
        // idempotent (CREATE IF NOT EXISTS / ALTER in try-catch), and skipping
        // it on fresh install meant the kb_sources `access` column migration
        // never ran when install.mysql.sql predated it — guests then hit
        // "1054 Unknown column 's.access'" and the chatbot returned no answer.
        if ($type === 'install' || $type === 'update') {
            $this->createTables();
        }

        $this->installPlugin();
        $this->installCronPlugin();
        $this->fixAdminMenus();
    }

    private function removeLegacyLicense(): void
    {
        $root = JPATH_ADMINISTRATOR . '/components/com_seaichat';
        foreach (['.license_activated', 'helpers/LicenseChecker.php'] as $name) {
            $file = $root . '/' . $name;
            if (is_file($file) && !@unlink($file) && is_file($file)) {
                Factory::getApplication()->enqueueMessage('SE AI Chatbot Local: an old licence file could not be removed.', 'warning');
            }
        }
    }

    public function uninstall(InstallerAdapter $adapter): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Remove the system plugin
        try {
            $query = $db->getQuery(true)
                ->select('extension_id')
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'));
            $db->setQuery($query);
            $pluginId = $db->loadResult();

            if ($pluginId) {
                $query = $db->getQuery(true)
                    ->delete($db->quoteName('#__extensions'))
                    ->where($db->quoteName('extension_id') . ' = ' . (int) $pluginId);
                $db->setQuery($query);
                $db->execute();
            }
        } catch (\Exception $e) {}

        $pluginDir = JPATH_PLUGINS . '/system/seaichat';
        if (is_dir($pluginDir)) {
            $files = glob($pluginDir . '/*');
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($pluginDir);
        }
    }

    /**
     * Ensure the admin submenu items exist in #__menu.
     */
    private function fixAdminMenus(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Find the component's extension_id
        $query = $db->getQuery(true)
            ->select('extension_id')
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $componentId = (int) $db->loadResult();

        if (!$componentId) {
            return;
        }

        // Find the parent menu item (level 1) for this component
        $query = $db->getQuery(true)
            ->select('id')
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 1')
            ->where($db->quoteName('menutype') . ' = ' . $db->quote('main'))
            ->where($db->quoteName('component_id') . ' = ' . $componentId)
            ->where($db->quoteName('level') . ' = 1')
            ->order('id ASC');
        $db->setQuery($query, 0, 1);
        $parentId = (int) $db->loadResult();

        if (!$parentId) {
            return;
        }

        // Define the submenu items
        $submenus = [
            ['title' => 'Dashboard',      'alias' => 'seaichat-dashboard',      'link' => 'index.php?option=com_seaichat&view=dashboard'],
            ['title' => 'Knowledge Base',  'alias' => 'seaichat-knowledgebases', 'link' => 'index.php?option=com_seaichat&view=knowledgebases'],
            ['title' => 'Call to Actions', 'alias' => 'seaichat-calltoactions',  'link' => 'index.php?option=com_seaichat&view=calltoactions'],
            ['title' => 'Chat Logs',       'alias' => 'seaichat-chatlogs',       'link' => 'index.php?option=com_seaichat&view=chatlogs'],
            ['title' => 'Settings',        'alias' => 'seaichat-settings',       'link' => 'index.php?option=com_seaichat&view=settings'],
        ];

        foreach ($submenus as $sub) {
            // Check if already exists
            $query = $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 1')
                ->where($db->quoteName('parent_id') . ' = ' . $parentId)
                ->where($db->quoteName('link') . ' = ' . $db->quote($sub['link']));
            $db->setQuery($query);

            if ($db->loadResult()) {
                continue;
            }

            $menuItem = new \stdClass();
            $menuItem->menutype = 'main';
            $menuItem->title = $sub['title'];
            $menuItem->alias = $sub['alias'];
            $menuItem->path = $sub['alias'];
            $menuItem->link = $sub['link'];
            $menuItem->type = 'component';
            $menuItem->published = 1;
            $menuItem->parent_id = $parentId;
            $menuItem->level = 2;
            $menuItem->component_id = $componentId;
            $menuItem->access = 1;
            $menuItem->img = '';
            $menuItem->template_style_id = 0;
            $menuItem->params = '{}';
            $menuItem->client_id = 1;
            $menuItem->language = '*';

            try {
                $db->insertObject('#__menu', $menuItem, 'id');
            } catch (\Exception $e) {
                // Alias conflict — try unique alias
                $menuItem->alias = $sub['alias'] . '-' . substr(md5((string) time()), 0, 6);
                $menuItem->path = $menuItem->alias;
                try {
                    $db->insertObject('#__menu', $menuItem, 'id');
                } catch (\Exception $e2) {}
            }
        }

        // Rebuild menu tree
        try {
            $table = new \Joomla\CMS\Table\Menu($db);
            $table->rebuild();
        } catch (\Exception $e) {}
    }

    private function installPlugin(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $pluginDir = JPATH_PLUGINS . '/system/seaichat';
        $sourceDir = JPATH_ADMINISTRATOR . '/components/com_seaichat/plugins/system/seaichat';

        if (!is_dir($sourceDir)) {
            return;
        }
        $manifestCache = json_encode(Installer::parseXMLInstallFile($sourceDir . '/seaichat.xml'));

        if (!is_dir($pluginDir)) {
            if (!@mkdir($pluginDir, 0755, true)) {
                \Joomla\CMS\Filesystem\Folder::create($pluginDir);
            }
        }

        $files = glob($sourceDir . '/*');
        foreach ($files as $file) {
            $dest = $pluginDir . '/' . basename($file);
            if (!@copy($file, $dest)) {
                \Joomla\CMS\Filesystem\File::copy($file, $dest);
            }
        }

        // Check if plugin already registered
        $query = $db->getQuery(true)
            ->select('extension_id')
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'));
        $db->setQuery($query);
        $existing = $db->loadObject();

        if ($existing) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('manifest_cache') . ' = ' . $db->quote($manifestCache))
                ->where($db->quoteName('extension_id') . ' = ' . (int) $existing->extension_id);
            $db->setQuery($query);
            $db->execute();
        } else {
            // Dynamically discover columns to avoid NOT NULL constraint errors
            try {
                $columns = $db->getTableColumns('#__extensions', false);
                $colNames = array_keys($columns);
                $values = [];
                foreach ($colNames as $col) {
                    switch ($col) {
                        case 'extension_id': continue 2;
                        case 'name':           $values[$col] = $db->quote('System - SE AI Chatbot Widget'); break;
                        case 'type':           $values[$col] = $db->quote('plugin'); break;
                        case 'element':        $values[$col] = $db->quote('seaichat'); break;
                        case 'folder':         $values[$col] = $db->quote('system'); break;
                        case 'client_id':      $values[$col] = '0'; break;
                        case 'enabled':        $values[$col] = '1'; break;
                        case 'access':         $values[$col] = '1'; break;
                        case 'protected':      $values[$col] = '0'; break;
                        case 'locked':         $values[$col] = '0'; break;
                        case 'manifest_cache': $values[$col] = $db->quote($manifestCache); break;
                        case 'params':         $values[$col] = $db->quote('{}'); break;
                        case 'ordering':       $values[$col] = '0'; break;
                        case 'state':          $values[$col] = '0'; break;
                        case 'package_id':     $values[$col] = '0'; break;
                        case 'custom_data':    $values[$col] = $db->quote(''); break;
                        case 'note':           $values[$col] = $db->quote(''); break;
                        case 'changelogurl':   $values[$col] = $db->quote(''); break;
                        case 'checked_out':    $values[$col] = 'NULL'; break;
                        case 'checked_out_time': $values[$col] = 'NULL'; break;
                        default:
                            $colType = strtolower($columns[$col]->Type ?? '');
                            if (strpos($colType, 'int') !== false) $values[$col] = '0';
                            elseif (strpos($colType, 'datetime') !== false) $values[$col] = 'NULL';
                            else $values[$col] = $db->quote('');
                            break;
                    }
                }

                $sql = 'INSERT INTO ' . $db->quoteName('#__extensions')
                    . ' (' . implode(', ', array_map([$db, 'quoteName'], array_keys($values))) . ')'
                    . ' VALUES (' . implode(', ', $values) . ')';
                $db->setQuery($sql);
                $db->execute();
            } catch (\Exception $e) {
                // Silent fail
            }
        }
    }

    private function installCronPlugin(): void
    {
        $db        = Factory::getContainer()->get('DatabaseDriver');
        $pluginDir = JPATH_PLUGINS . '/system/seaichat_cron';
        $sourceDir = JPATH_ADMINISTRATOR . '/components/com_seaichat/plugins/system/seaichat_cron';

        if (!is_dir($sourceDir)) return;
        $manifestCache = json_encode(Installer::parseXMLInstallFile($sourceDir . '/seaichat_cron.xml'));

        if (!is_dir($pluginDir)) {
            if (!@mkdir($pluginDir, 0755, true)) {
                \Joomla\CMS\Filesystem\Folder::create($pluginDir);
            }
        }

        foreach (glob($sourceDir . '/*') as $file) {
            $dest = $pluginDir . '/' . basename($file);
            if (!@copy($file, $dest)) {
                \Joomla\CMS\Filesystem\File::copy($file, $dest);
            }
        }

        // Check if already registered
        $query = $db->getQuery(true)
            ->select('extension_id')
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('seaichat_cron'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'));
        $db->setQuery($query);
        $existing = $db->loadObject();

        if ($existing) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('manifest_cache') . ' = ' . $db->quote($manifestCache))
                ->where($db->quoteName('extension_id') . ' = ' . (int) $existing->extension_id);
            $db->setQuery($query)->execute();
            return;
        }

        // Register the plugin (disabled by default — user must enable it in Settings)
        try {
            $columns  = $db->getTableColumns('#__extensions', false);
            $colNames = array_keys($columns);
            $values = [];
            foreach ($colNames as $col) {
                switch ($col) {
                    case 'extension_id':     continue 2;
                    case 'name':             $values[$col] = $db->quote('System - SE AI Chatbot Reindex Cron'); break;
                    case 'type':             $values[$col] = $db->quote('plugin'); break;
                    case 'element':          $values[$col] = $db->quote('seaichat_cron'); break;
                    case 'folder':           $values[$col] = $db->quote('system'); break;
                    case 'client_id':        $values[$col] = '0'; break;
                    case 'enabled':          $values[$col] = '0'; break; // disabled by default
                    case 'access':           $values[$col] = '1'; break;
                    case 'protected':        $values[$col] = '0'; break;
                    case 'locked':           $values[$col] = '0'; break;
                    case 'manifest_cache':   $values[$col] = $db->quote($manifestCache); break;
                    case 'params':           $values[$col] = $db->quote('{"enabled":"1","trigger_on":"both"}'); break;
                    case 'ordering':         $values[$col] = '0'; break;
                    case 'state':            $values[$col] = '0'; break;
                    case 'package_id':       $values[$col] = '0'; break;
                    case 'custom_data':      $values[$col] = $db->quote(''); break;
                    case 'note':             $values[$col] = $db->quote(''); break;
                    case 'changelogurl':     $values[$col] = $db->quote(''); break;
                    case 'checked_out':      $values[$col] = 'NULL'; break;
                    case 'checked_out_time': $values[$col] = 'NULL'; break;
                    default:
                        $colType = strtolower($columns[$col]->Type ?? '');
                        if (strpos($colType, 'int') !== false)      $values[$col] = '0';
                        elseif (strpos($colType, 'datetime') !== false) $values[$col] = 'NULL';
                        else $values[$col] = $db->quote('');
                        break;
                }
            }
            $insertQuery = $db->getQuery(true)
                ->insert($db->quoteName('#__extensions'))
                ->columns(array_map([$db, 'quoteName'], array_keys($values)))
                ->values(implode(',', array_values($values)));
            $db->setQuery($insertQuery);
            $db->execute();
        } catch (\Exception $e) {
            // Silently ignore registration errors
        }
    }

        private function createTables(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        $tables = [
            "CREATE TABLE IF NOT EXISTS `#__seaichat_kb_sources` (
                `id` int(11) NOT NULL AUTO_INCREMENT, `title` varchar(255) NOT NULL DEFAULT '',
                `source_type` varchar(10) NOT NULL DEFAULT 'url', `url` varchar(1000) NOT NULL DEFAULT '',
                `content` mediumtext NULL, `published` tinyint(3) NOT NULL DEFAULT 1,
                `last_crawled` datetime NULL DEFAULT NULL, `page_count` int(11) NOT NULL DEFAULT 0,
                `chunk_count` int(11) NOT NULL DEFAULT 0, `crawl_status` varchar(20) NOT NULL DEFAULT 'pending',
                `crawl_error` text NULL, `created` datetime NOT NULL, `ordering` int(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`), KEY `idx_published` (`published`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `#__seaichat_kb_pages` (
                `id` int(11) NOT NULL AUTO_INCREMENT, `source_id` int(11) NOT NULL,
                `url` varchar(1000) NOT NULL DEFAULT '', `title` varchar(500) NOT NULL DEFAULT '',
                `content_hash` varchar(64) NOT NULL DEFAULT '', `crawled` datetime NOT NULL,
                PRIMARY KEY (`id`), KEY `idx_source_id` (`source_id`), KEY `idx_url` (`url`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `#__seaichat_kb_chunks` (
                `id` int(11) NOT NULL AUTO_INCREMENT, `source_id` int(11) NOT NULL,
                `page_id` int(11) NOT NULL, `page_title` varchar(500) NOT NULL DEFAULT '',
                `page_url` varchar(1000) NOT NULL DEFAULT '', `content` mediumtext NOT NULL,
                `keywords` text NOT NULL, `chunk_index` int(11) NOT NULL DEFAULT 0,
                `token_count` int(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`), KEY `idx_source_id` (`source_id`), KEY `idx_page_id` (`page_id`),
                FULLTEXT KEY `ft_content` (`content`, `keywords`, `page_title`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `#__seaichat_chat_sessions` (
                `id` int(11) NOT NULL AUTO_INCREMENT, `session_key` varchar(64) NOT NULL,
                `user_id` int(11) NOT NULL DEFAULT 0, `messages` mediumtext NOT NULL,
                `status` varchar(20) NOT NULL DEFAULT 'active', `created` datetime NOT NULL,
                `modified` datetime NOT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `idx_session_key` (`session_key`),
                KEY `idx_user_id` (`user_id`), KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($tables as $sql) {
            try { $db->setQuery($sql); $db->execute(); } catch (\Exception $e) {}
        }

        // Widen source_type column for SP Page Builder
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_sources` MODIFY `source_type` varchar(20) NOT NULL DEFAULT 'url'");
            $db->execute();
        } catch (\Exception $e) {}

        // Add categories column for article source type (upgrade from earlier versions)
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_sources` ADD COLUMN `categories` varchar(1000) NOT NULL DEFAULT '' AFTER `content`");
            $db->execute();
        } catch (\Exception $e) {}

        // Add params column for per-source options (v3.7.0+, used by the
        // Mosets Tree source). Idempotent: only altered when missing.
        try {
            $db->setQuery("SHOW COLUMNS FROM " . $db->quoteName('#__seaichat_kb_sources') . " LIKE " . $db->quote('params'));
            if (!$db->loadResult()) {
                $db->setQuery("ALTER TABLE `#__seaichat_kb_sources` ADD COLUMN `params` text NULL DEFAULT NULL COMMENT 'JSON per-source options' AFTER `categories`");
                $db->execute();
            }
        } catch (\Exception $e) {}

        // Existing installations keep their current index and gain an empty run state.
        $columns = $db->getTableColumns('#__seaichat_kb_sources');
        if (!isset($columns['reindex_run'])) {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_sources` ADD COLUMN `reindex_run` text NULL DEFAULT NULL");
            $db->execute();
        }

        // Create Call to Actions table (v2.1+)
        // Add access column for KB source visibility control (v2.1.1+)
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_sources` ADD COLUMN `access` tinyint(3) NOT NULL DEFAULT 0 COMMENT '0=public, 1=members only' AFTER `published`");
            $db->execute();
        } catch (\Exception $e) {}

        // Add access column to KB chunks for tag-based document access control (v2.1.2+)
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_chunks` ADD COLUMN `access` tinyint(3) NOT NULL DEFAULT 0 COMMENT '0=public, 1=members only' AFTER `token_count`");
            $db->execute();
        } catch (\Exception $e) {}

        // Add content_date column + index to KB chunks for recency-aware retrieval (v3.6.2+):
        // stores the underlying content's publication date (e.g. Joomla article publish date)
        // so "latest news"-style queries can rank by date rather than text relevance alone.
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_chunks` ADD COLUMN `content_date` datetime NULL DEFAULT NULL COMMENT 'Publication date of the underlying content (e.g. article publish date), for recency-aware retrieval' AFTER `access`");
            $db->execute();
        } catch (\Exception $e) {}
        try {
            $db->setQuery("ALTER TABLE `#__seaichat_kb_chunks` ADD INDEX `idx_content_date` (`content_date`)");
            $db->execute();
        } catch (\Exception $e) {}
        try {
            $db->setQuery("CREATE TABLE IF NOT EXISTS `#__seaichat_ctas` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `title` varchar(255) NOT NULL DEFAULT '',
                `keywords` varchar(1000) NOT NULL DEFAULT '',
                `button_label` varchar(255) NOT NULL DEFAULT '',
                `button_url` varchar(1000) NOT NULL DEFAULT '',
                `button_icon` varchar(100) NOT NULL DEFAULT 'fa-arrow-up-right-from-square',
                `button_target` varchar(10) NOT NULL DEFAULT '_self',
                `published` tinyint(3) NOT NULL DEFAULT 1,
                `ordering` int(11) NOT NULL DEFAULT 0,
                `created` datetime NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_published` (`published`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $db->execute();
        } catch (\Exception $e) {}

        $this->addLanguageColumns($db);
    }

    /**
     * v3.9.0 multilingual support: a language on knowledge base sources and
     * chunks, on CTAs, and on chat sessions (for the chat logs).
     *
     * '*' means "all languages", which is what every existing row gets, so a
     * site behaves exactly as before until languages are assigned. Idempotent:
     * a column is only added when it is missing.
     */
    private function addLanguageColumns($db): void
    {
        // Text settings saved for one language (welcome message, GDPR notice,
        // prompts …). Kept out of the component params, which are too small
        // to hold several languages of long text.
        try {
            $db->setQuery("CREATE TABLE IF NOT EXISTS `#__seaichat_i18n` (
                `language` char(7) NOT NULL COMMENT 'Language tag',
                `setting` varchar(64) NOT NULL COMMENT 'Component setting name',
                `value` mediumtext NOT NULL,
                PRIMARY KEY (`language`, `setting`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $db->execute();
        } catch (\Exception $e) {
        }

        $columns = [
            '#__seaichat_kb_sources'    => "ALTER TABLE `#__seaichat_kb_sources` ADD COLUMN `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language tag, or * for all languages'",
            '#__seaichat_kb_chunks'     => "ALTER TABLE `#__seaichat_kb_chunks` ADD COLUMN `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language of the indexed item, or * for all languages'",
            '#__seaichat_ctas'          => "ALTER TABLE `#__seaichat_ctas` ADD COLUMN `language` char(7) NOT NULL DEFAULT '*' COMMENT 'Language tag, or * for all languages'",
            '#__seaichat_chat_sessions' => "ALTER TABLE `#__seaichat_chat_sessions` ADD COLUMN `language` char(7) NOT NULL DEFAULT '' COMMENT 'Language of the page the conversation was held on'",
        ];

        $chunksAdded = false;

        foreach ($columns as $table => $sql) {
            try {
                $db->setQuery('SHOW COLUMNS FROM ' . $db->quoteName($table) . ' LIKE ' . $db->quote('language'));
                if ($db->loadResult()) {
                    continue;
                }
                $db->setQuery($sql);
                $db->execute();
                if ($table === '#__seaichat_kb_chunks') {
                    $chunksAdded = true;
                }
            } catch (\Exception $e) {
            }
        }

        if (!$chunksAdded) {
            return;
        }

        // Give already-indexed Joomla articles and SP Page Builder pages their
        // own language straight away, so the existing index is language-aware
        // without a reindex. Other source types have no per-item language;
        // they stay on '*' until a language is chosen on the source.
        $backfill = [
            "UPDATE `#__seaichat_kb_chunks` AS c INNER JOIN `#__content` AS a"
            . " ON a.`id` = CAST(SUBSTRING(c.`page_url`, 11) AS UNSIGNED)"
            . " SET c.`language` = a.`language`"
            . " WHERE c.`page_url` LIKE 'article://%' AND a.`language` <> ''",
            "UPDATE `#__seaichat_kb_chunks` AS c INNER JOIN `#__sppagebuilder` AS a"
            . " ON a.`id` = CAST(SUBSTRING(c.`page_url`, 8) AS UNSIGNED)"
            . " SET c.`language` = a.`language`"
            . " WHERE c.`page_url` LIKE 'sppb://%' AND a.`language` <> ''",
        ];

        foreach ($backfill as $sql) {
            // The SP Page Builder table does not exist on most sites, and its
            // older versions have no language column — both are fine.
            try {
                $db->setQuery($sql);
                $db->execute();
            } catch (\Exception $e) {
            }
        }
    }
}
