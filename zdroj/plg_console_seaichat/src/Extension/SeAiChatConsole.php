<?php

/**
 * @package     Joomla
 * @subpackage  plg_console_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace SolarEclipse\Plugin\Console\SeAiChat\Extension;

\defined('_JEXEC') or die;

use Joomla\Application\ApplicationEvents;
use Joomla\Application\Event\ApplicationEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;
use SolarEclipse\Plugin\Console\SeAiChat\Command\ReindexCommand;

/**
 * Registers the seaichat:reindex console command.
 */
final class SeAiChatConsole extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ApplicationEvents::BEFORE_EXECUTE => 'registerCommands',
        ];
    }

    public function registerCommands(ApplicationEvent $event): void
    {
        $app = $event->getApplication();

        if (method_exists($app, 'addCommand')) {
            $app->addCommand(new ReindexCommand());
        }
    }
}
