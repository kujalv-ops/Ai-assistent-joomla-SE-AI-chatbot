<?php

/**
 * @package     Joomla
 * @subpackage  pkg_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\ParameterType;

/**
 * Package install script (v3.8.0).
 *
 * Joomla installs new plugins disabled. The console plugin only adds the
 * seaichat:reindex CLI command, so it is switched on the first time it is
 * installed. If an admin later disables it, updates leave it disabled.
 */
class Pkg_seaichatInstallerScript
{
    private const LEGACY_UPDATE_SITE = 'https://se24media.co.uk/index.php?option=com_subseller&task=api.updatexml&product_id=8';

    private bool $consolePluginExisted = false;

    public function preflight($type, $parent): bool
    {
        $this->consolePluginExisted = $this->consolePluginId() > 0;

        return true;
    }

    public function postflight($type, $parent): void
    {
        if ($type !== 'install' && $type !== 'update' && $type !== 'discover_install') {
            return;
        }

        try {
            $this->disableLegacyUpdateSite();
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage(
                'SE AI Chatbot Local: disable the original SE AI Chatbot Updates entry in Joomla Update Sites.',
                'warning'
            );
        }

        if ($this->consolePluginExisted) {
            return;
        }

        $id = $this->consolePluginId();
        if ($id <= 0) {
            return;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('enabled') . ' = 1')
                    ->where($db->quoteName('extension_id') . ' = ' . $id)
            );
            $db->execute();
        } catch (\Throwable $e) {
            // Not fatal — the admin can enable "Console - SE AI Chatbot" manually.
        }
    }

    private function disableLegacyUpdateSite(): void
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $location = self::LEGACY_UPDATE_SITE;
        $query = $db->getQuery(true)
            ->select($db->quoteName('update_site_id'))
            ->from($db->quoteName('#__update_sites'))
            ->where($db->quoteName('location') . ' = :location')
            ->bind(':location', $location, ParameterType::STRING);
        $db->setQuery($query);
        $siteIds = array_map('intval', $db->loadColumn());
        if ($siteIds === []) {
            return;
        }

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__update_sites'))
            ->set($db->quoteName('enabled') . ' = 0')
            ->set($db->quoteName('extra_query') . ' = ' . $db->quote(''))
            ->whereIn($db->quoteName('update_site_id'), $siteIds, ParameterType::INTEGER);
        $db->setQuery($query)->execute();

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__updates'))
            ->whereIn($db->quoteName('update_site_id'), $siteIds, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    private function consolePluginId(): int
    {
        try {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('extension_id'))
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                    ->where($db->quoteName('folder') . ' = ' . $db->quote('console'))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('seaichat'))
            );
            return (int) $db->loadResult();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
