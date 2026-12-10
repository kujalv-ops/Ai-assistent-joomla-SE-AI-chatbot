<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace SolarEclipse\Component\SeAiChat\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;

class KbsourceTable extends Table
{
    /**
     * Per-source options arrive from the form as an array; store as JSON.
     */
    protected $_jsonEncode = ['params'];

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__seaichat_kb_sources', 'id', $db);
    }

    /**
     * Options that are set from the Knowledge Base list (not the edit form)
     * and must survive when the edit form saves its own params array.
     */
    private const LIST_OPTIONS = ['vm_net_prices'];

    public function bind($src, $ignore = [])
    {
        // The edit form replaces the whole params value. Carry over the
        // options it doesn't know about from the row that was just loaded.
        if (is_array($src) && isset($src['params']) && is_array($src['params']) && is_string($this->params ?? null)) {
            $current = json_decode($this->params, true);
            if (is_array($current)) {
                foreach (self::LIST_OPTIONS as $key) {
                    if (array_key_exists($key, $current) && !array_key_exists($key, $src['params'])) {
                        $src['params'][$key] = $current[$key];
                    }
                }
            }
        }

        return parent::bind($src, $ignore);
    }

    public function check(): bool
    {
        if (empty($this->title)) {
            $this->setError('Title is required.');
            return false;
        }

        if (empty($this->source_type)) {
            $this->source_type = 'url';
        }

        if ($this->source_type === 'url') {
            if (empty($this->url)) {
                $this->setError('URL is required for website sources.');
                return false;
            }
            // Ensure URL has protocol
            if (!preg_match('#^https?://#i', $this->url)) {
                $this->url = 'https://' . $this->url;
            }
        }

        if ($this->source_type === 'gdocs') {
            $params = $this->params;
            if (is_string($params)) {
                $params = json_decode($params, true) ?: [];
            }
            $params = (array) $params;

            $links = \SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsHelper::parseUrlList((string) ($params['gdocs_urls'] ?? ''));
            if (empty($links['valid'])) {
                $this->setError(
                    empty($links['invalid'])
                        ? 'Add at least one Google Docs, Sheets or Drive link.'
                        : 'None of the links are Google Docs, Sheets or Drive links: ' . htmlspecialchars(implode(', ', array_slice($links['invalid'], 0, 3)), ENT_QUOTES, 'UTF-8')
                );
                return false;
            }
        }

        return true;
    }
}
