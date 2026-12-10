<?php


/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;

$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.admin', 'com_seaichat/admin.css', ['version' => 'auto']);

$isNew = empty($this->item->id);
$sourceType = $this->item->source_type ?? 'url';
$isArticles   = ($sourceType === 'articles');
$isSppb       = ($sourceType === 'sppb');
$isText       = ($sourceType === 'text');
$isUrl        = ($sourceType === 'url');
$isDocman     = ($sourceType === 'docman');
$isEdocman    = ($sourceType === 'edocman');
$isRsfiles    = ($sourceType === 'rsfiles');
$isZoo        = ($sourceType === 'zoo');
$isMtree      = ($sourceType === 'mtree');
$isHikashop   = ($sourceType === 'hikashop');
$isVirtuemart = ($sourceType === 'virtuemart');
$isGdocs      = ($sourceType === 'gdocs');


// Load Joomla content categories for the picker
$db = \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
$catQuery = $db->getQuery(true)
    ->select('id, title, level, parent_id')
    ->from($db->quoteName('#__categories'))
    ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
    ->where($db->quoteName('published') . ' = 1')
    ->where($db->quoteName('level') . ' > 0')
    ->order('lft ASC');
$db->setQuery($catQuery);
$joomlaCategories = $db->loadObjectList() ?: [];

$selectedCats = array_filter(array_map('intval', explode(',', $this->item->categories ?? '')));

// Load DOCman (Joomlatools) categories if available
$docmanCategories = [];
try {
    $tables = $db->getTableList();
    $prefix = $db->getPrefix();

    if (in_array($prefix . 'docman_categories', $tables)) {
        // DOCman uses #__docman_categories (PK: docman_category_id, enabled flag, no lft/level)
        // Hierarchy is in #__docman_category_relations (closure table)
        $docCatQuery = $db->getQuery(true)
            ->select(['docman_category_id AS id', 'title'])
            ->from($db->quoteName('#__docman_categories'))
            ->where($db->quoteName('enabled') . ' = 1')
            ->order('title ASC');
        $db->setQuery($docCatQuery);
        $rawCats = $db->loadObjectList() ?: [];

        // Build category paths using closure table if available
        $catNames = [];
        foreach ($rawCats as $rc) { $catNames[(int)$rc->id] = $rc->title; }

        $catPaths = [];
        if (in_array($prefix . 'docman_category_relations', $tables) && !empty($catNames)) {
            $rq = $db->getQuery(true)
                ->select(['r.descendant_id', 'r.ancestor_id', 'r.level'])
                ->from($db->quoteName('#__docman_category_relations', 'r'))
                ->order('r.descendant_id ASC, r.level DESC');
            $db->setQuery($rq);
            $relations = $db->loadObjectList() ?: [];
            $byDesc = [];
            foreach ($relations as $rel) { $byDesc[(int)$rel->descendant_id][] = $rel; }
            foreach ($byDesc as $descId => $rels) {
                usort($rels, function($a, $b) { return (int)$b->level - (int)$a->level; });
                $parts = [];
                foreach ($rels as $rel) {
                    $ancId = (int)$rel->ancestor_id;
                    if ($ancId !== $descId && isset($catNames[$ancId])) $parts[] = $catNames[$ancId];
                }
                if (isset($catNames[$descId])) $parts[] = $catNames[$descId];
                if (!empty($parts)) $catPaths[$descId] = implode(' > ', $parts);
            }
        }

        foreach ($rawCats as $rc) {
            $rc->level = 1; // DOCman has no level column — flat display with path label
            $rc->path  = $catPaths[(int)$rc->id] ?? $rc->title;
            $docmanCategories[] = $rc;
        }
    }
} catch (\Exception $e) {
    $docmanCategories = [];
}

// Load EDocman (JoomDonation) categories if available — flat category_id model.
$edocmanCategories = [];
try {
    $tables = $tables ?? $db->getTableList();
    $prefix = $prefix ?? $db->getPrefix();

    if (in_array($prefix . 'edocman_categories', $tables)) {
        $edCatCols = array_keys($db->getTableColumns('#__edocman_categories'));
        if (in_array('id', $edCatCols, true) && in_array('title', $edCatCols, true)) {
            $edQuery = $db->getQuery(true)
                ->select(['id', 'title'])
                ->from($db->quoteName('#__edocman_categories'));
            if (in_array('published', $edCatCols, true)) {
                $edQuery->where($db->quoteName('published') . ' = 1');
            }
            $edQuery->order('title ASC');
            $db->setQuery($edQuery);
            $edRaw = $db->loadObjectList() ?: [];
            foreach ($edRaw as $rc) {
                $rc->level = 1;
                $rc->path  = $rc->title;
                $edocmanCategories[] = $rc;
            }
        }
    }
} catch (\Exception $e) {
    $edocmanCategories = [];
}

// Load ZOO categories if available.
$zooCategories = [];
try {
    $tables = $tables ?? $db->getTableList();
    $prefix = $prefix ?? $db->getPrefix();

    if (in_array($prefix . 'zoo_category', $tables)) {
        $zCatCols = array_keys($db->getTableColumns('#__zoo_category'));
        if (in_array('id', $zCatCols, true) && in_array('name', $zCatCols, true)) {
            $zSelect = ['id', 'name'];
            $zQuery = $db->getQuery(true)
                ->select($zSelect)
                ->from($db->quoteName('#__zoo_category'));
            if (in_array('published', $zCatCols, true)) {
                $zQuery->where($db->quoteName('published') . ' = 1');
            }
            $zQuery->order('name ASC');
            $db->setQuery($zQuery);
            $zRaw = $db->loadObjectList() ?: [];
            foreach ($zRaw as $rc) {
                $rc->title = $rc->name;
                $rc->level = 1;
                $rc->path  = $rc->name;
                $zooCategories[] = $rc;
            }
        }
    }
} catch (\Exception $e) {
    $zooCategories = [];
}

// Mosets Tree categories (tree order, with depth) and per-source options.
$mtreeCategories = \SolarEclipse\Component\SeAiChat\Administrator\Helper\KbCrawlerHelper::getMtreeCategoryTree();
$itemParams = $this->item->params ?? [];
if (is_string($itemParams)) {
    $itemParams = json_decode($itemParams, true) ?: [];
} elseif (is_object($itemParams)) {
    $itemParams = (array) $itemParams;
}
$mtreeIncludeContact = !empty($itemParams['mtree_include_contact']);
$mtreeIncludeSubcats = !array_key_exists('mtree_include_subcats', $itemParams) || !empty($itemParams['mtree_include_subcats']);

// Google Docs & Sheets options (v3.8.0)
$gdocsAuth      = ($itemParams['gdocs_auth'] ?? 'public') === 'service' ? 'service' : 'public';
$gdocsUrls      = (string) ($itemParams['gdocs_urls'] ?? '');
$gdocsShowLinks = !array_key_exists('gdocs_show_links', $itemParams) || !empty($itemParams['gdocs_show_links']);
$gdocsSa        = \SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsHelper::getStoredServiceAccount();
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<form action="<?php echo Route::_('index.php?option=com_seaichat&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="adminForm" class="se-ticket-form">
    <div class="se-ticket-layout">
        <div class="se-ticket-main">
            <div class="se-card">
                <div class="se-card-header">
                    <h3 class="se-card-title"><i class="fa-solid fa-book-open"></i> Knowledge Base Source</h3>
                </div>
                <div class="se-card-body">
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-heading"></i> Title *</label>
                        <?php echo $this->form->getInput('title'); ?>
                    </div>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-toggle-on"></i> Source Type</label>
                            <?php echo $this->form->getInput('source_type'); ?>


                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            <strong>Website URL</strong> — crawl an external docs site.
                            <strong>Manual Text</strong> — paste content directly.
                            <strong>Joomla Articles</strong> — use your site's own articles as knowledge.
                            <strong>SP Page Builder</strong> — use SP Page Builder pages.
                            <strong>EDocman</strong> — index your EDocman document library.
                            <strong>RSFiles!</strong> — index files from your RSFiles! download manager.
                            <strong>ZOO</strong> — index ZOO (YOOtheme) items and their content.
                            <strong>Mosets Tree</strong> — index Mosets Tree directory listings.
                            <strong>HikaShop / VirtueMart</strong> — index product catalogues including size &amp; colour variants.
                            <strong>Google Docs &amp; Sheets</strong> — index Google Docs, Sheets and Drive folders.
                        </div>
                    </div>

                    <!-- URL source -->
                    <div id="se-source-url" class="se-form-group" style="<?php echo !$isUrl ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-link"></i> Documentation URL</label>
                        <?php echo $this->form->getInput('url'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> Enter the base URL. The crawler will follow internal links to index all pages.
                        </div>
                    </div>

                    <!-- Text source -->
                    <div id="se-source-text" class="se-form-group" style="<?php echo !$isText ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-file-lines"></i> Documentation Content</label>
                        <?php echo $this->form->getInput('content'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> Paste your documentation or FAQ content. Use blank lines to separate sections.
                        </div>
                    </div>

                    <!-- Articles source — category picker -->
                    <div id="se-source-articles" class="se-form-group" style="<?php echo !$isArticles ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-newspaper"></i> Article Categories</label>
                        <div style="margin-bottom:8px">
                            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                <input type="checkbox" id="se-cat-all" <?php echo empty($selectedCats) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                All categories (every published article)
                            </label>
                        </div>
                        <div id="se-cat-picker" style="max-height:240px;overflow-y:auto;border:1px solid #d1d5db;border-radius:8px;padding:6px 0;background:#fff;<?php echo empty($selectedCats) ? 'opacity:0.5;pointer-events:none' : ''; ?>">
                            <?php foreach ($joomlaCategories as $cat) :
                                $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', max(0, (int) $cat->level - 1));
                                $dash = ((int) $cat->level > 1) ? '&#x2514; ' : '';
                                $checked = in_array((int) $cat->id, $selectedCats) ? 'checked' : '';
                            ?>
                                <label style="display:flex;align-items:center;gap:8px;padding:5px 14px;cursor:pointer;font-size:13px;transition:background 0.1s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background=''">
                                    <input type="checkbox" class="se-cat-cb" value="<?php echo (int) $cat->id; ?>" <?php echo $checked; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                    <span><?php echo $indent . $dash . htmlspecialchars($cat->title); ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if (empty($joomlaCategories)) : ?>
                                <div style="padding:16px;text-align:center;color:#9ca3af;font-size:13px">No published article categories found.</div>
                            <?php endif; ?>
                        </div>
                        <input type="hidden" name="jform[categories]" id="se-cat-value" value="<?php echo htmlspecialchars($this->item->categories ?? ''); ?>" />
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> Select which article categories to include, or choose "All" for every published article. Articles are automatically re-indexed when saved.
                        </div>
                    </div>

                    <!-- SP Page Builder source -->
                    <div id="se-source-sppb" class="se-form-group" style="<?php echo !$isSppb ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-layer-group"></i> SP Page Builder Categories</label>
                        <div style="margin-bottom:8px">
                            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                <input type="checkbox" id="se-sppb-cat-all" <?php echo ($isSppb && empty($selectedCats)) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                All pages (every published SP Page Builder page)
                            </label>
                        </div>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> Indexes all published SP Page Builder pages. Category filtering available if SP Page Builder uses categories on your site. Pages are automatically re-indexed when saved.
                        </div>
                    </div>

                    <!-- EDocman source -->
                    <div id="se-source-docman" class="se-form-group" style="<?php echo !$isDocman ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-folder-open"></i> DOCman Categories</label>
                        <?php if (empty($docmanCategories)) : ?>
                            <div style="padding:12px 14px;background:#fef3c7;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                                <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
                                <?php if ($isDocman) : ?>
                                    DOCman category table not found. Make sure DOCman (com_docman) is installed and enabled.
                                <?php else : ?>
                                    DOCman category information will load here once DOCman is installed.
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <div style="margin-bottom:8px">
                                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                    <input type="checkbox" id="se-doc-cat-all" <?php echo ($isDocman && empty($selectedCats)) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                    All categories (every published document)
                                </label>
                            </div>
                            <div id="se-doc-cat-picker" style="max-height:240px;overflow-y:auto;border:1px solid #d1d5db;border-radius:8px;padding:6px 0;background:#fff;<?php echo ($isDocman && empty($selectedCats)) ? 'opacity:0.5;pointer-events:none' : ''; ?>">
                                <?php foreach ($docmanCategories as $dcat) :
                                    $checked = in_array((int) $dcat->id, $selectedCats) ? 'checked' : '';
                                    $label   = htmlspecialchars($dcat->path ?? $dcat->title);
                                ?>
                                    <label style="display:flex;align-items:center;gap:8px;padding:5px 14px;cursor:pointer;font-size:13px;transition:background 0.1s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background=''">
                                        <input type="checkbox" class="se-doc-cat-cb" value="<?php echo (int) $dcat->id; ?>" <?php echo $checked; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                        <span><?php echo $label; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            Indexes document titles, descriptions, tags, and full document text from your DOCman library. Select specific categories or index everything.
                        </div>
                    </div>

                    <div id="se-source-edocman" class="se-form-group" style="<?php echo !$isEdocman ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-folder-tree"></i> EDocman Categories</label>
                        <?php if (empty($edocmanCategories)) : ?>
                            <div style="padding:12px 14px;background:#fef3c7;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                                <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
                                <?php if ($isEdocman) : ?>
                                    EDocman category table not found. Make sure EDocman (com_edocman) is installed and enabled.
                                <?php else : ?>
                                    EDocman category information will load here once EDocman is installed.
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <div style="margin-bottom:8px">
                                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                    <input type="checkbox" id="se-edoc-cat-all" <?php echo ($isEdocman && empty($selectedCats)) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                    All categories (every published document)
                                </label>
                            </div>
                            <div id="se-edoc-cat-picker" style="max-height:240px;overflow-y:auto;border:1px solid #d1d5db;border-radius:8px;padding:6px 0;background:#fff;<?php echo ($isEdocman && empty($selectedCats)) ? 'opacity:0.5;pointer-events:none' : ''; ?>">
                                <?php foreach ($edocmanCategories as $ecat) :
                                    $checked = in_array((int) $ecat->id, $selectedCats) ? 'checked' : '';
                                    $label   = htmlspecialchars($ecat->path ?? $ecat->title);
                                ?>
                                    <label style="display:flex;align-items:center;gap:8px;padding:5px 14px;cursor:pointer;font-size:13px;transition:background 0.1s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background=''">
                                        <input type="checkbox" class="se-edoc-cat-cb" value="<?php echo (int) $ecat->id; ?>" <?php echo $checked; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                        <span><?php echo $label; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            Indexes document titles, descriptions and full document text from your EDocman library. Select specific categories or index everything.
                        </div>
                    </div>

                    <div id="se-source-rsfiles" class="se-form-group" style="<?php echo !$isRsfiles ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-folder-tree"></i> RSFiles! Library</label>
                        <div style="padding:12px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:13px;color:#1e40af">
                            <i class="fa-solid fa-circle-info" style="margin-right:6px"></i>
                            All published files in your RSFiles! download manager will be indexed. Full text is extracted from each file (PDF, Word, Excel, PowerPoint, text and more); folders are skipped automatically.
                        </div>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            Requires RSFiles! (com_rsfiles) installed and enabled, with its download folder configured under RSFiles! → Settings → Files.
                        </div>
                    </div>

                    <div id="se-source-zoo" class="se-form-group" style="<?php echo !$isZoo ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-cubes"></i> ZOO Categories</label>
                        <?php if (empty($zooCategories)) : ?>
                            <div style="padding:12px 14px;background:#fef3c7;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                                <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
                                <?php if ($isZoo) : ?>
                                    ZOO category table not found. Make sure ZOO (com_zoo) is installed and enabled.
                                <?php else : ?>
                                    ZOO category information will load here once ZOO is installed.
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <div style="margin-bottom:8px">
                                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                    <input type="checkbox" id="se-zoo-cat-all" <?php echo ($isZoo && empty($selectedCats)) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                    All categories (every published item)
                                </label>
                            </div>
                            <div id="se-zoo-cat-picker" style="max-height:240px;overflow-y:auto;border:1px solid #d1d5db;border-radius:8px;padding:6px 0;background:#fff;<?php echo ($isZoo && empty($selectedCats)) ? 'opacity:0.5;pointer-events:none' : ''; ?>">
                                <?php foreach ($zooCategories as $zcat) :
                                    $checked = in_array((int) $zcat->id, $selectedCats) ? 'checked' : '';
                                    $label   = htmlspecialchars($zcat->path ?? $zcat->title);
                                ?>
                                    <label style="display:flex;align-items:center;gap:8px;padding:5px 14px;cursor:pointer;font-size:13px;transition:background 0.1s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background=''">
                                        <input type="checkbox" class="se-zoo-cat-cb" value="<?php echo (int) $zcat->id; ?>" <?php echo $checked; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                        <span><?php echo $label; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            Indexes ZOO item names, element content and SEO metadata. Select specific categories or index every published item.
                        </div>
                    </div>

                    <div id="se-source-mtree" class="se-form-group" style="<?php echo !$isMtree ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-solid fa-sitemap"></i> Mosets Tree Categories</label>
                        <?php if (empty($mtreeCategories)) : ?>
                            <div style="padding:12px 14px;background:#fef3c7;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                                <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
                                <?php if ($isMtree) : ?>
                                    Mosets Tree category table not found. Make sure Mosets Tree (com_mtree) is installed and enabled.
                                <?php else : ?>
                                    Mosets Tree category information will load here once Mosets Tree is installed.
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <div style="margin-bottom:8px">
                                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:500;cursor:pointer;padding:6px 0">
                                    <input type="checkbox" id="se-mtree-cat-all" <?php echo ($isMtree && empty($selectedCats)) ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                    All categories (every published listing)
                                </label>
                            </div>
                            <div id="se-mtree-cat-picker" style="max-height:240px;overflow-y:auto;border:1px solid #d1d5db;border-radius:8px;padding:6px 0;background:#fff;<?php echo ($isMtree && empty($selectedCats)) ? 'opacity:0.5;pointer-events:none' : ''; ?>">
                                <?php foreach ($mtreeCategories as $mcat) :
                                    $indent  = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', max(0, (int) $mcat->level - 1));
                                    $dash    = ((int) $mcat->level > 1) ? '&#x2514; ' : '';
                                    $checked = ($isMtree && in_array((int) $mcat->id, $selectedCats)) ? 'checked' : '';
                                ?>
                                    <label style="display:flex;align-items:center;gap:8px;padding:5px 14px;cursor:pointer;font-size:13px;transition:background 0.1s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background=''">
                                        <input type="checkbox" class="se-mtree-cat-cb" value="<?php echo (int) $mcat->id; ?>" <?php echo $checked; ?> style="accent-color:#2E486B;width:16px;height:16px" />
                                        <span><?php echo $indent . $dash . htmlspecialchars($mcat->title); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div style="margin-top:12px;display:flex;flex-direction:column;gap:8px">
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;cursor:pointer">
                                <input type="hidden" name="jform[params][mtree_include_subcats]" value="0" />
                                <input type="checkbox" name="jform[params][mtree_include_subcats]" value="1" <?php echo $mtreeIncludeSubcats ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px;margin-top:1px" />
                                <span><strong>Include subcategories</strong> — listings in child categories of the ones selected are indexed too.</span>
                            </label>
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;cursor:pointer">
                                <input type="hidden" name="jform[params][mtree_include_contact]" value="0" />
                                <input type="checkbox" name="jform[params][mtree_include_contact]" value="1" <?php echo $mtreeIncludeContact ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px;margin-top:1px" />
                                <span><strong>Include contact details</strong> — address, phone, fax and email. Anything indexed can be given out by the chatbot when asked, so only enable this if the listings' contact details are meant to be public.</span>
                            </label>
                        </div>

                        <div class="form-text text-muted" style="margin-top:8px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            Indexes published, approved listings (name, category, description, custom field values and SEO metadata) plus each public category's description and SEO metadata. Fields marked hidden or unpublished in Mosets Tree are skipped, as are file and image fields. Re-index after changing these options.
                        </div>
                    </div>
                    <!-- Google Docs & Sheets source (v3.8.0) -->
                    <div id="se-source-gdocs" class="se-form-group" style="<?php echo !$isGdocs ? 'display:none' : ''; ?>">
                        <label class="se-form-label"><i class="fa-brands fa-google-drive"></i> Access method</label>
                        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px">
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;cursor:pointer">
                                <input type="radio" name="jform[params][gdocs_auth]" value="public" <?php echo $gdocsAuth === 'public' ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px;margin-top:1px" />
                                <span><strong>Public links</strong> — no setup. Each document must be shared as <em>"Anyone with the link" (Viewer)</em>. Google Docs and Google Sheets only; add one link per spreadsheet tab.</span>
                            </label>
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;cursor:pointer">
                                <input type="radio" name="jform[params][gdocs_auth]" value="service" <?php echo $gdocsAuth === 'service' ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px;margin-top:1px" />
                                <span><strong>Service account</strong> — private documents, whole Drive folders (including subfolders), every tab of a spreadsheet, Google Slides, and PDF / Word / Excel files stored in Drive.
                                    <?php if ($gdocsSa) : ?>
                                        Share them with <code style="user-select:all"><?php echo htmlspecialchars($gdocsSa['client_email']); ?></code>.
                                    <?php else : ?>
                                        <span style="color:#b45309">Not set up yet — add a key under <a href="<?php echo Route::_('index.php?option=com_seaichat&view=settings'); ?>">Settings → Advanced → Google Docs &amp; Sheets</a>.</span>
                                    <?php endif; ?>
                                </span>
                            </label>
                        </div>

                        <label class="se-form-label" for="se-gdocs-urls"><i class="fa-solid fa-link"></i> Google links</label>
                        <textarea id="se-gdocs-urls" name="jform[params][gdocs_urls]" rows="7" class="form-control" spellcheck="false" style="font-family:monospace;font-size:12px" placeholder="https://docs.google.com/document/d/…/edit&#10;https://docs.google.com/spreadsheets/d/…/edit#gid=0&#10;https://drive.google.com/drive/folders/…"><?php echo htmlspecialchars($gdocsUrls); ?></textarea>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i>
                            One link per line — copy it from the browser's address bar. Docs, Sheets<span id="se-gdocs-service-only"<?php echo $gdocsAuth === 'service' ? '' : ' style="display:none"'; ?>>, Slides, Drive files and folders</span> are supported.
                            With public links, each spreadsheet link indexes the tab it points to.
                        </div>

                        <div style="margin-top:12px">
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:13px;cursor:pointer">
                                <input type="hidden" name="jform[params][gdocs_show_links]" value="0" />
                                <input type="checkbox" name="jform[params][gdocs_show_links]" value="1" <?php echo $gdocsShowLinks ? 'checked' : ''; ?> style="accent-color:#2E486B;width:16px;height:16px;margin-top:1px" />
                                <span><strong>Link to the Google document in chat answers</strong> — turn this off for private documents, since visitors can't open them.</span>
                            </label>
                        </div>

                        <div style="margin-top:10px;padding:10px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:12px;color:#1e40af">
                            <i class="fa-solid fa-circle-info" style="margin-right:6px"></i>
                            Spreadsheets are indexed row by row with their column headings, so the chatbot can answer questions like "what does X cost?". Images and charts are ignored.
                            Changes in Google appear in the chatbot after the next reindex — use <strong>Re-index</strong> below, or automatic reindexing (Settings → Advanced).
                            Unchanged documents are skipped on reindex.
                        </div>
                    </div>

                </div>
            </div>

            <?php if (!$isNew) : ?>
                <div class="se-card">
                    <div class="se-card-header">
                        <?php
                        $procIcon = $isUrl ? 'spider' : ($isArticles ? 'newspaper' : ($isSppb ? 'layer-group' : ($isEdocman ? 'folder-open' : ($isMtree ? 'sitemap' : ($isGdocs ? 'cloud-arrow-down' : 'gears')))));
                        ?>
                        <h3 class="se-card-title"><i class="fa-solid fa-<?php echo $procIcon; ?>"></i> <?php echo $isUrl ? 'Crawl Information' : 'Processing Information'; ?></h3>
                    </div>
                    <div class="se-card-body">
                        <div class="se-info-list">
                            <div class="se-info-item">
                                <span class="se-info-label"><i class="fa-solid fa-signal"></i> Status</span>
                                <span class="se-info-value">
                                    <?php
                                    $statusColors = ['pending' => '#6b7280', 'crawling' => '#f59e0b', 'processing' => '#f59e0b', 'complete' => '#10b981', 'error' => '#ef4444'];
                                    $color = $statusColors[$this->item->crawl_status] ?? '#6b7280';
                                    ?>
                                    <span class="se-badge" style="background:<?php echo $color; ?>;color:#fff"><?php echo ucfirst($this->escape($this->item->crawl_status)); ?></span>
                                </span>
                            </div>
                            <div class="se-info-item">
                                <?php
                                $countLabel = $isArticles ? 'Articles Indexed' : ($isSppb ? 'Pages Indexed' : ($isEdocman ? 'Documents Indexed' : ($isMtree ? 'Listings & Categories' : ($isGdocs ? 'Documents & Tabs' : ($isUrl ? 'Pages Indexed' : 'Sections')))));
                                ?>
                                <span class="se-info-label"><i class="fa-solid fa-file-lines"></i> <?php echo $countLabel; ?></span>
                                <span class="se-info-value"><?php echo (int) $this->item->page_count; ?></span>
                            </div>
                            <div class="se-info-item">
                                <span class="se-info-label"><i class="fa-solid fa-puzzle-piece"></i> Content Chunks</span>
                                <span class="se-info-value"><?php echo (int) $this->item->chunk_count; ?></span>
                            </div>
                            <?php if (!empty($this->item->last_crawled)) : ?>
                                <div class="se-info-item">
                                    <span class="se-info-label"><i class="fa-solid fa-clock"></i> Last Processed</span>
                                    <span class="se-info-value"><?php echo HTMLHelper::_('date', $this->item->last_crawled, 'M j, Y g:ia'); ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ($isGdocs && $this->item->crawl_status === 'complete' && !empty($this->item->crawl_error)) : ?>
                                <div class="se-info-item" style="align-items:flex-start">
                                    <span class="se-info-label"><i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i> Skipped</span>
                                    <span class="se-info-value" style="color:#92400e;white-space:pre-line;text-align:left;font-size:12px"><?php echo $this->escape($this->item->crawl_error); ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ($this->item->crawl_status === 'error' && !empty($this->item->crawl_error)) : ?>
                                <div class="se-info-item">
                                    <span class="se-info-label"><i class="fa-solid fa-triangle-exclamation"></i> Error</span>
                                    <span class="se-info-value" style="color:#ef4444;white-space:pre-line"><?php echo $this->escape($this->item->crawl_error); ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div style="margin-top:16px">
                            <?php if ($isUrl) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.crawl&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Start crawling?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-spider"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-crawl' : 'Crawl Now'; ?>
                                </a>
                            <?php elseif ($isArticles) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processarticles&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Re-index articles now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Articles' : 'Index Articles Now'; ?>
                                </a>
                                <?php if ($this->item->crawl_status === 'complete') : ?>
                                    <span style="margin-left:10px;font-size:12px;color:#6b7280"><i class="fa-solid fa-info-circle"></i> Articles are also re-indexed automatically when saved.</span>
                                <?php endif; ?>
                            <?php elseif ($isSppb) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processsppb&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Re-index SP Page Builder pages now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Pages' : 'Index Pages Now'; ?>
                                </a>
                                <?php if ($this->item->crawl_status === 'complete') : ?>
                                    <span style="margin-left:10px;font-size:12px;color:#6b7280"><i class="fa-solid fa-info-circle"></i> Pages are also re-indexed automatically when saved.</span>
                                <?php endif; ?>
                            <?php elseif ($isEdocman) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processedocman&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index EDocman documents now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Documents' : 'Index Documents Now'; ?>
                                </a>
                            <?php elseif ($isDocman) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processdocman&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index DOCman documents now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Documents' : 'Index Documents Now'; ?>
                                </a>
                            <?php elseif ($isRsfiles) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processrsfiles&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index RSFiles! documents now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Documents' : 'Index Documents Now'; ?>
                                </a>
                            <?php elseif ($isZoo) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processzoo&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index ZOO items now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Items' : 'Index Items Now'; ?>
                                </a>
                            <?php elseif ($isMtree) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processmtree&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index Mosets Tree listings now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Listings' : 'Index Listings Now'; ?>
                                </a>
                            <?php elseif ($isGdocs) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processgdocs&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index Google documents now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Documents' : 'Index Documents Now'; ?>
                                </a>
                                <span style="margin-left:10px;font-size:12px;color:#6b7280"><i class="fa-solid fa-info-circle"></i> Save first if you changed the links.</span>
                            <?php elseif ($isHikashop) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processhikashop&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index HikaShop products now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Products' : 'Index Products Now'; ?>
                                </a>
                                <?php if ($this->item->crawl_status === 'complete') : ?>
                                    <span style="margin-left:10px;font-size:12px;color:#6b7280"><i class="fa-solid fa-info-circle"></i> Products are also re-indexed automatically when saved.</span>
                                <?php endif; ?>
                            <?php elseif ($isVirtuemart) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processvirtuemart&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Index VirtueMart products now?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-rotate"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-index Products' : 'Index Products Now'; ?>
                                </a>
                                <?php if ($this->item->crawl_status === 'complete') : ?>
                                    <span style="margin-left:10px;font-size:12px;color:#6b7280"><i class="fa-solid fa-info-circle"></i> Products are also re-indexed automatically when saved.</span>
                                <?php endif; ?>
                            <?php else : ?>
                                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processtext&id=' . $this->item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                   class="se-btn se-btn-primary" onclick="return confirm('Process text content?');" style="padding:10px 20px">
                                    <i class="fa-solid fa-gears"></i> <?php echo $this->item->crawl_status === 'complete' ? 'Re-process' : 'Process Now'; ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <div class="se-ticket-sidebar">
            <div class="se-card">
                <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-sliders"></i> Properties</h3></div>
                <div class="se-card-body">
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-eye"></i> Published</label>
                        <?php echo $this->form->getInput('published'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">Unpublished sources won't be used by the AI chat.</div>
                    </div>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-users"></i> Visibility</label>
                        <div style="display:flex;gap:0;border:1px solid #d1d5db;border-radius:8px;overflow:hidden;max-width:320px">
                            <label style="flex:1;display:flex;align-items:center;gap:8px;padding:9px 14px;cursor:pointer;font-size:13px;<?php echo ($this->item->access ?? 0) == 0 ? 'background:#2E486B;color:#fff;font-weight:600' : 'background:#fff;color:#374151'; ?>">
                                <input type="radio" name="jform[access]" value="0" <?php echo ($this->item->access ?? 0) == 0 ? 'checked' : ''; ?> style="accent-color:#fff;width:14px;height:14px" onchange="seUpdateAccessStyle(this)">
                                <i class="fa-solid fa-globe" style="font-size:12px"></i> Public
                            </label>
                            <label style="flex:1;display:flex;align-items:center;gap:8px;padding:9px 14px;cursor:pointer;font-size:13px;border-left:1px solid #d1d5db;<?php echo ($this->item->access ?? 0) == 1 ? 'background:#2E486B;color:#fff;font-weight:600' : 'background:#fff;color:#374151'; ?>">
                                <input type="radio" name="jform[access]" value="1" <?php echo ($this->item->access ?? 0) == 1 ? 'checked' : ''; ?> style="accent-color:#fff;width:14px;height:14px" onchange="seUpdateAccessStyle(this)">
                                <i class="fa-solid fa-lock" style="font-size:12px"></i> Members only
                            </label>
                        </div>
                        <div class="form-text text-muted" style="margin-top:6px;font-size:12px">
                            <strong>Public</strong> — available to all users including guests.<br>
                            <strong>Members only</strong> — only searched when a logged-in user asks a question. Guests won't see content from this source.
                        </div>
                    </div>
                    <?php
                    // v3.9.0: language (sites with more than one content language).
                    $seLang = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\LanguageHelper';
                    if ($seLang::isMultilingual()) :
                    ?>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-language"></i> Language</label>
                        <?php echo $this->form->getInput('language'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px"><strong>All</strong> — used for visitors in every language. Joomla articles and SP Page Builder pages are then matched by each item's own language automatically.<br><strong>One language</strong> — everything in this source counts as that language. Visitors browsing in another language only get it when their own language has nothing on the subject.</div>
                    </div>
                    <?php endif; ?>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-sort"></i> Ordering</label>
                        <?php echo $this->form->getInput('ordering'); ?>
                    </div>
                </div>
            </div>
<script>
function seUpdateAccessStyle(radio) {
    var labels = radio.closest('div').querySelectorAll('label');
    labels.forEach(function(l) {
        var isSelected = l.querySelector('input').checked;
        l.style.background = isSelected ? '#2E486B' : '#fff';
        l.style.color      = isSelected ? '#fff' : '#374151';
        l.style.fontWeight = isSelected ? '600' : '';
    });
}
</script>

            <?php if ($isNew) : ?>
                <div class="se-card">
                    <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-lightbulb"></i> How It Works</h3></div>
                    <div class="se-card-body">
                        <div style="font-size:13px;color:#6b7280;line-height:1.6">
                            <p style="margin:0 0 10px"><strong>Website URL:</strong></p>
                            <p style="margin:0 0 4px">1. Add your docs URL and save</p>
                            <p style="margin:0 0 12px">2. Click "Crawl Now" to index pages</p>
                            <p style="margin:0 0 10px"><strong>Manual Text:</strong></p>
                            <p style="margin:0 0 4px">1. Paste content and save</p>
                            <p style="margin:0 0 12px">2. Click "Process" to chunk and index</p>
                            <p style="margin:0 0 10px"><strong>Joomla Articles:</strong></p>
                            <p style="margin:0 0 4px">1. Pick categories (or all) and save</p>
                            <p style="margin:0 0 4px">2. Click "Index Articles" to process</p>
                            <p style="margin:0">3. Auto-updates when articles are saved</p>
                            <p style="margin:12px 0 10px 0"><strong>SP Page Builder:</strong></p>
                            <p style="margin:0 0 4px">1. Select source type and save</p>
                            <p style="margin:0 0 4px">2. Click "Index Pages" to process</p>
                            <p style="margin:0">3. Auto-updates when pages are saved</p>
                            <p style="margin:12px 0 10px 0"><strong>EDocman:</strong></p>
                            <p style="margin:0 0 4px">1. Select categories (or all) and save</p>
                            <p style="margin:0 0 4px">2. Click "Index Documents" to process</p>
                            <p style="margin:0">3. Indexes titles, descriptions, tags &amp; filenames</p>
                            <p style="margin:12px 0 10px 0"><strong>Mosets Tree:</strong></p>
                            <p style="margin:0 0 4px">1. Pick categories (or all) and save</p>
                            <p style="margin:0 0 4px">2. Click "Index Listings" to process</p>
                            <p style="margin:0">3. Contact details only if you opt in</p>
                            <p style="margin:12px 0 10px 0"><strong>Google Docs &amp; Sheets:</strong></p>
                            <p style="margin:0 0 4px">1. Share the documents, paste their links and save</p>
                            <p style="margin:0 0 4px">2. Click "Index Documents" to process</p>
                            <p style="margin:0">3. Reindex picks up changes made in Google</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <input type="hidden" name="task" value="">
    <?php echo $this->form->getInput('id'); ?>
    <?php echo HTMLHelper::_('form.token'); ?>
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var typeField = document.getElementById('jform_source_type');
    if (!typeField) return;

    function toggleFields() {
        var val = typeField.value;
        document.getElementById('se-source-url').style.display = val === 'url' ? '' : 'none';
        document.getElementById('se-source-text').style.display = val === 'text' ? '' : 'none';
        document.getElementById('se-source-articles').style.display = val === 'articles' ? '' : 'none';
        var sppbEl = document.getElementById('se-source-sppb'); if (sppbEl) sppbEl.style.display = val === 'sppb' ? '' : 'none';
        var docEl  = document.getElementById('se-source-docman'); if (docEl) docEl.style.display = val === 'docman' ? '' : 'none';
        var edocEl = document.getElementById('se-source-edocman'); if (edocEl) edocEl.style.display = val === 'edocman' ? '' : 'none';
        var rsfEl  = document.getElementById('se-source-rsfiles'); if (rsfEl) rsfEl.style.display = val === 'rsfiles' ? '' : 'none';
        var zooEl  = document.getElementById('se-source-zoo'); if (zooEl) zooEl.style.display = val === 'zoo' ? '' : 'none';
        var mtEl   = document.getElementById('se-source-mtree'); if (mtEl) mtEl.style.display = val === 'mtree' ? '' : 'none';
        var hikaEl = document.getElementById('se-source-hikashop'); if (hikaEl) hikaEl.style.display = val === 'hikashop' ? '' : 'none';
        var vmEl   = document.getElementById('se-source-virtuemart'); if (vmEl) vmEl.style.display = val === 'virtuemart' ? '' : 'none';
        var gdEl   = document.getElementById('se-source-gdocs'); if (gdEl) gdEl.style.display = val === 'gdocs' ? '' : 'none';

    }

    typeField.addEventListener('change', toggleFields);
    toggleFields();

    // ---- Google Docs & Sheets: show "Slides, Drive files and folders" only for service accounts ----
    document.querySelectorAll('input[name="jform[params][gdocs_auth]"]').forEach(function(r) {
        r.addEventListener('change', function() {
            var el = document.getElementById('se-gdocs-service-only');
            if (el) el.style.display = this.value === 'service' && this.checked ? '' : 'none';
        });
    });

    // ---- Joomla Articles category picker ----
    var catAll = document.getElementById('se-cat-all');
    var catPicker = document.getElementById('se-cat-picker');
    var catHidden = document.getElementById('se-cat-value');
    var catCheckboxes = document.querySelectorAll('.se-cat-cb');

    function updateCatValue() {
        if (catAll.checked) {
            catHidden.value = '';
            catPicker.style.opacity = '0.5';
            catPicker.style.pointerEvents = 'none';
            catCheckboxes.forEach(function(cb) { cb.checked = false; });
        } else {
            catPicker.style.opacity = '1';
            catPicker.style.pointerEvents = '';
            var ids = [];
            catCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
            catHidden.value = ids.join(',');
        }
    }

    catAll.addEventListener('change', updateCatValue);
    catCheckboxes.forEach(function(cb) {
        cb.addEventListener('change', function() {
            if (this.checked) catAll.checked = false;
            updateCatValue();
        });
    });

    // ---- DOCman category picker ----
    var docAll = document.getElementById('se-doc-cat-all');
    var docPicker = document.getElementById('se-doc-cat-picker');
    var docCheckboxes = document.querySelectorAll('.se-doc-cat-cb');

    if (docAll && docPicker && catHidden) {
        function updateDocCatValue() {
            if (docAll.checked) {
                catHidden.value = '';
                docPicker.style.opacity = '0.5';
                docPicker.style.pointerEvents = 'none';
                docCheckboxes.forEach(function(cb) { cb.checked = false; });
            } else {
                docPicker.style.opacity = '1';
                docPicker.style.pointerEvents = '';
                var ids = [];
                docCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
                catHidden.value = ids.join(',');
            }
        }

        docAll.addEventListener('change', updateDocCatValue);
        docCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', function() {
                if (this.checked) docAll.checked = false;
                updateDocCatValue();
            });
        });
    }

    // ---- EDocman category picker ----
    var edocAll = document.getElementById('se-edoc-cat-all');
    var edocPicker = document.getElementById('se-edoc-cat-picker');
    var edocCheckboxes = document.querySelectorAll('.se-edoc-cat-cb');

    if (edocAll && edocPicker && catHidden) {
        function updateEdocCatValue() {
            if (edocAll.checked) {
                catHidden.value = '';
                edocPicker.style.opacity = '0.5';
                edocPicker.style.pointerEvents = 'none';
                edocCheckboxes.forEach(function(cb) { cb.checked = false; });
            } else {
                edocPicker.style.opacity = '1';
                edocPicker.style.pointerEvents = '';
                var ids = [];
                edocCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
                catHidden.value = ids.join(',');
            }
        }

        edocAll.addEventListener('change', updateEdocCatValue);
        edocCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', function() {
                if (this.checked) edocAll.checked = false;
                updateEdocCatValue();
            });
        });
    }

    // ---- ZOO category picker ----
    var zooAll = document.getElementById('se-zoo-cat-all');
    var zooPicker = document.getElementById('se-zoo-cat-picker');
    var zooCheckboxes = document.querySelectorAll('.se-zoo-cat-cb');

    if (zooAll && zooPicker && catHidden) {
        function updateZooCatValue() {
            if (zooAll.checked) {
                catHidden.value = '';
                zooPicker.style.opacity = '0.5';
                zooPicker.style.pointerEvents = 'none';
                zooCheckboxes.forEach(function(cb) { cb.checked = false; });
            } else {
                zooPicker.style.opacity = '1';
                zooPicker.style.pointerEvents = '';
                var ids = [];
                zooCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
                catHidden.value = ids.join(',');
            }
        }

        zooAll.addEventListener('change', updateZooCatValue);
        zooCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', function() {
                if (this.checked) zooAll.checked = false;
                updateZooCatValue();
            });
        });
    }
    // ---- Mosets Tree category picker ----
    var mtAll = document.getElementById('se-mtree-cat-all');
    var mtPicker = document.getElementById('se-mtree-cat-picker');
    var mtCheckboxes = document.querySelectorAll('.se-mtree-cat-cb');

    if (mtAll && mtPicker && catHidden) {
        function updateMtreeCatValue() {
            if (mtAll.checked) {
                catHidden.value = '';
                mtPicker.style.opacity = '0.5';
                mtPicker.style.pointerEvents = 'none';
                mtCheckboxes.forEach(function(cb) { cb.checked = false; });
            } else {
                mtPicker.style.opacity = '1';
                mtPicker.style.pointerEvents = '';
                var ids = [];
                mtCheckboxes.forEach(function(cb) { if (cb.checked) ids.push(cb.value); });
                catHidden.value = ids.join(',');
            }
        }

        mtAll.addEventListener('change', updateMtreeCatValue);
        mtCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', function() {
                if (this.checked) mtAll.checked = false;
                updateMtreeCatValue();
            });
        });
    }
});
</script>
