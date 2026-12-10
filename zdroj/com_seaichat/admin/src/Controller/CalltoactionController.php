<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace SolarEclipse\Component\SeAiChat\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;

class CalltoactionController extends FormController
{
    protected $text_prefix = 'COM_SEAICHAT_CTA';
    protected $view_list   = 'calltoactions';
    protected $view_item   = 'calltoaction';

    protected function getRedirectToListRoute($append = '')
    {
        return Route::_('index.php?option=com_seaichat&view=calltoactions' . $append, false);
    }

    protected function getRedirectToItemRoute($append = '')
    {
        return Route::_('index.php?option=com_seaichat&view=calltoaction&layout=edit' . $append, false);
    }
}
