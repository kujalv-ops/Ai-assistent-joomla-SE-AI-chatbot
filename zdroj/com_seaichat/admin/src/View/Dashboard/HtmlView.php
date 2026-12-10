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

namespace SolarEclipse\Component\SeAiChat\Administrator\View\Dashboard;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    protected $stats;
    protected $recentChats;
    protected $diagnostics;

    public function display($tpl = null): void
    {

        $this->stats = $this->get('Stats');
        $this->recentChats = $this->get('RecentChats');
        $this->diagnostics = $this->get('Diagnostics');

        ToolbarHelper::title('SE AI Chatbot: Dashboard', 'comments');
        ToolbarHelper::preferences('com_seaichat');

        parent::display($tpl);
    }
}
