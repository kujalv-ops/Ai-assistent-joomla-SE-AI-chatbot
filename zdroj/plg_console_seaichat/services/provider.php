<?php

/**
 * @package     Joomla
 * @subpackage  plg_console_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use SolarEclipse\Plugin\Console\SeAiChat\Extension\SeAiChatConsole;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $config = (array) PluginHelper::getPlugin('console', 'seaichat');

                // Joomla 5.4+ / 6 take the config only; 5.0–5.3 also need the dispatcher.
                $plugin = version_compare(JVERSION, '5.4', '>=')
                    ? new SeAiChatConsole($config)
                    : new SeAiChatConsole($container->get(DispatcherInterface::class), $config);

                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
