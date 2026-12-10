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
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Component\ComponentHelper;


$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.admin', 'com_seaichat/admin.css', ['version' => 'auto']);

$statusColors = [
    'pending'    => '#6b7280',
    'crawling'   => '#f59e0b',
    'processing' => '#f59e0b',
    'complete'   => '#10b981',
    'error'      => '#ef4444',
];
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<form action="<?php echo Route::_('index.php?option=com_seaichat&view=knowledgebases'); ?>" method="post" name="adminForm" id="adminForm">
    <div class="se-tickets-list">
        <div class="se-list-toolbar">
            <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        </div>

        <div style="display:flex;justify-content:flex-end;margin-bottom:12px;gap:8px">
            <button type="button" id="btnIndexAllArticles"
               class="se-btn se-btn-primary"
               style="padding:8px 16px;font-size:13px;background:#f59e0b;border-color:#f59e0b;cursor:pointer">
                <i class="fa-solid fa-newspaper"></i> Index All Articles
            </button>
        </div>

        <!-- Index All Articles progress modal -->
        <div id="seIndexModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:10000;align-items:center;justify-content:center">
            <div style="background:#fff;border-radius:12px;padding:32px 36px;max-width:460px;width:90%;box-shadow:0 20px 60px rgba(0,0,0,0.3);text-align:center">
                <div id="seIndexIcon" style="font-size:36px;margin-bottom:16px;color:#f59e0b">
                    <i class="fa-solid fa-newspaper"></i>
                </div>
                <h3 id="seIndexTitle" style="margin:0 0 8px;font-size:18px;font-weight:600">Indexing All Articles</h3>
                <p id="seIndexMsg" style="margin:0 0 20px;color:#6b7280;font-size:14px">Processing all published Joomla articles. This may take a moment…</p>
                <div id="seIndexProgressWrap" style="background:#e5e7eb;border-radius:8px;height:12px;overflow:hidden;margin-bottom:20px">
                    <div id="seIndexProgressBar" style="height:100%;border-radius:8px;background:linear-gradient(90deg,#f59e0b,#f97316);width:0%;transition:width 0.3s ease"></div>
                </div>
                <button type="button" id="seIndexCloseBtn" style="display:none;padding:8px 24px;border-radius:6px;border:1px solid #d1d5db;background:#fff;cursor:pointer;font-size:14px" onclick="document.getElementById('seIndexModal').style.display='none';location.reload();">
                    Close
                </button>
            </div>
        </div>

        <style>
            @keyframes seIndexProgress {
                0% { width: 15%; }
                25% { width: 35%; }
                50% { width: 55%; }
                75% { width: 70%; }
                100% { width: 85%; }
            }
            #seIndexProgressBar.se-animating {
                animation: seIndexProgress 8s ease-out forwards;
            }
            /* Per-source option switch in the Source column */
            .se-source-switch { display:flex; align-items:center; gap:8px; margin:8px 0 0; font-size:12px; color:#374151; cursor:pointer; font-weight:500; }
            .se-source-switch input { position:absolute; opacity:0; width:0; height:0; }
            .se-source-switch-track { position:relative; flex:0 0 auto; width:34px; height:18px; border-radius:9px; background:#d1d5db; transition:background .15s ease; }
            .se-source-switch-knob { position:absolute; top:2px; left:2px; width:14px; height:14px; border-radius:50%; background:#fff; box-shadow:0 1px 2px rgba(0,0,0,.3); transition:left .15s ease; }
            .se-source-switch input:checked + .se-source-switch-track { background:#10b981; }
            .se-source-switch input:checked + .se-source-switch-track .se-source-switch-knob { left:18px; }
            .se-source-switch input:focus-visible + .se-source-switch-track { outline:2px solid #2563eb; outline-offset:2px; }
            .se-source-switch input:disabled + .se-source-switch-track { opacity:.5; }
        </style>

        <script>
        // Batched indexing. Articles and VirtueMart sources are indexed in short
        // steps driven from here, so no single request can run into a gateway
        // timeout, and the bar shows real progress. The previous index stays
        // live until the last step has finished.
        document.addEventListener('DOMContentLoaded', function () {
            var batchUrl  = '<?php echo Route::_("index.php?option=com_seaichat&task=ajax.indexbatch&format=json", false); ?>';
            var tokenName = '<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>';

            var modal    = document.getElementById('seIndexModal');
            var bar      = document.getElementById('seIndexProgressBar');
            var title    = document.getElementById('seIndexTitle');
            var msg      = document.getElementById('seIndexMsg');
            var icon     = document.getElementById('seIndexIcon');
            var closeBtn = document.getElementById('seIndexCloseBtn');
            var running  = false;

            if (!modal || !bar) return;

            window.addEventListener('beforeunload', function (e) {
                if (running) { e.preventDefault(); e.returnValue = ''; }
            });

            function post(params) {
                var fd = new FormData();
                fd.append(tokenName, '1');
                Object.keys(params).forEach(function (k) { fd.append(k, params[k]); });

                return fetch(batchUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) {
                        if (!r.ok) {
                            var httpErr = new Error('The server answered with HTTP ' + r.status + '.');
                            httpErr.transient = (r.status >= 500 || r.status === 429);
                            throw httpErr;
                        }
                        return r.text();
                    })
                    .then(function (text) {
                        var data;
                        try {
                            data = JSON.parse(text);
                        } catch (x) {
                            var parseErr = new Error('The server returned an unexpected response.');
                            parseErr.transient = true;
                            throw parseErr;
                        }
                        if (!data || !data.success) {
                            throw new Error((data && data.error) || 'Unknown error.');
                        }
                        return data;
                    });
            }

            // Timeouts and dropped connections are retried a few times; the
            // server resumes from what it has stored, so a retry is safe.
            function postRetry(params, attempt) {
                attempt = attempt || 1;
                return post(params).catch(function (err) {
                    var transient = err.transient || (err instanceof TypeError);
                    if (!transient || attempt >= 4) throw err;
                    return new Promise(function (resolve) { setTimeout(resolve, 2000 * attempt); })
                        .then(function () { return postRetry(params, attempt + 1); });
                });
            }

            function runIndex(opts) {
                if (running) return;
                running = true;

                var sourceId = opts.id || 0;
                var total    = 0;
                var scanned  = 0;
                var publishing = false;

                bar.classList.remove('se-animating');
                bar.style.transition = 'width 0.3s ease';
                bar.style.background = 'linear-gradient(90deg,#f59e0b,#f97316)';
                bar.style.width = '0%';
                title.textContent = 'Indexing ' + opts.label;
                msg.textContent = 'Starting…';
                icon.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
                icon.style.color = '#f59e0b';
                closeBtn.style.display = 'none';
                modal.style.display = 'flex';

                function step(cursor) {
                    return postRetry({ step: 'run', id: sourceId, cursor: cursor }).then(function (d) {
                        scanned += d.scanned;
                        var shown = total > 0 ? Math.min(scanned, total) : scanned;
                        bar.style.width = (total > 0 ? Math.min(95, Math.round(shown / total * 95)) : 50) + '%';
                        msg.textContent = shown + (total > 0 ? ' of ' + total : '') + ' items processed…';
                        return d.done ? null : step(d.cursor);
                    });
                }

                function finish(chunkBoundary, pageBoundary) {
                    publishing = true;
                    msg.textContent = 'Publishing the new index…';
                    return postRetry({ step: 'finish', id: sourceId, chunk_boundary: chunkBoundary, page_boundary: pageBoundary })
                        .then(function (d) {
                            return d.done ? d : finish(d.chunk_boundary, d.page_boundary);
                        });
                }

                var startParams = { step: 'start' };
                if (opts.allArticles) { startParams.all_articles = 1; } else { startParams.id = sourceId; }

                postRetry(startParams)
                    .then(function (d) {
                        sourceId = d.id;
                        total    = d.total;
                        msg.textContent = '0 of ' + total + ' items processed…';
                        return step(0);
                    })
                    .then(function () { return finish(0, 0); })
                    .then(function (d) {
                        running = false;
                        bar.style.width = '100%';
                        bar.style.background = 'linear-gradient(90deg, #10b981, #059669)';
                        icon.innerHTML = '<i class="fa-solid fa-circle-check"></i>';
                        icon.style.color = '#10b981';
                        title.textContent = 'Indexing Complete';
                        msg.textContent = d.pages + ' item' + (d.pages !== 1 ? 's' : '') + ' indexed, '
                            + d.chunks + ' chunk' + (d.chunks !== 1 ? 's' : '') + ' created.';
                        closeBtn.style.display = 'inline-block';
                    })
                    .catch(function (err) {
                        var text = (err && err.message) || 'Unknown error.';
                        // Best effort: discard the unfinished run and record why.
                        // Not while publishing: by then the new rows are being
                        // made live, and running the index again completes it.
                        if (sourceId && !publishing) {
                            post({ step: 'abort', id: sourceId, message: text }).catch(function () {});
                        }
                        running = false;
                        bar.style.width = '100%';
                        bar.style.background = 'linear-gradient(90deg, #ef4444, #dc2626)';
                        icon.innerHTML = '<i class="fa-solid fa-circle-xmark"></i>';
                        icon.style.color = '#ef4444';
                        title.textContent = 'Indexing Failed';
                        msg.textContent = publishing
                            ? text + ' The new index was only partly published — run the index again to complete it.'
                            : text + ' The previous index was left unchanged.';
                        closeBtn.style.display = 'inline-block';
                    });
            }

            var allBtn = document.getElementById('btnIndexAllArticles');
            if (allBtn) {
                allBtn.addEventListener('click', function () {
                    if (!confirm('This will index ALL published Joomla articles on your site into the knowledge base.\n\nContinue?')) return;
                    runIndex({ allArticles: true, label: 'All Articles' });
                });
            }

            // The per-source buttons are plain links to a one-request task. Take
            // over the two batch-capable types; every other type keeps its link.
            var batchLinks = document.querySelectorAll(
                'a[href*="task=knowledgebases.processarticles"], a[href*="task=knowledgebases.processvirtuemart"]'
            );
            Array.prototype.forEach.call(batchLinks, function (link) {
                link.addEventListener('click', function (e) {
                    // The link's own confirm() ran first; respect a "Cancel".
                    if (e.defaultPrevented) return;
                    var m = /[?&]id=(\d+)/.exec(link.getAttribute('href') || '');
                    if (!m) return;
                    e.preventDefault();
                    var isVm = (link.getAttribute('href') || '').indexOf('processvirtuemart') !== -1;
                    runIndex({ id: parseInt(m[1], 10), label: isVm ? 'VirtueMart Products' : 'Articles' });
                });
            });
        });

        // Per-source option switches (e.g. "Net prices with a comment" on a
        // VirtueMart source). Saved immediately; reverted if saving fails.
        document.addEventListener('DOMContentLoaded', function () {
            var optionUrl = '<?php echo Route::_("index.php?option=com_seaichat&task=ajax.savesourceoption&format=json", false); ?>';
            var tokenName = '<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>';

            Array.prototype.forEach.call(document.querySelectorAll('.se-source-option'), function (box) {
                box.addEventListener('change', function () {
                    var wanted = box.checked;
                    var fd = new FormData();
                    fd.append(tokenName, '1');
                    fd.append('id', box.getAttribute('data-source-id'));
                    fd.append('key', box.getAttribute('data-option'));
                    fd.append('value', wanted ? '1' : '0');
                    box.disabled = true;

                    fetch(optionUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            if (!d || !d.success) { throw new Error((d && d.error) || 'Unknown error.'); }
                            box.disabled = false;
                        })
                        .catch(function (err) {
                            box.checked = !wanted;
                            box.disabled = false;
                            alert('The setting could not be saved: ' + ((err && err.message) || 'Unknown error.'));
                        });
                });
            });
        });
        </script>


        <?php if (empty($this->items)) : ?>
            <div class="se-empty-state">
                <div class="se-empty-icon"><i class="fa-solid fa-book-open"></i></div>
                <h3>No documentation sources</h3>
                <p>Add your documentation website URL so the AI chat assistant can answer customer questions from your docs.</p>
                <a href="<?php echo Route::_('index.php?option=com_seaichat&task=kbsource.add'); ?>" class="se-btn se-btn-primary">
                    <i class="fa-solid fa-plus"></i> Add Documentation Source
                </a>
            </div>
        <?php else : ?>
            <div class="se-card">
                <div class="se-card-body se-card-body--flush">
                    <table class="se-table" id="kbsourceList">
                        <thead>
                            <tr>
                                <td class="w-1 text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                                <th scope="col">Title</th>
                                <th scope="col" style="width:90px">Type</th>
                                <th scope="col">Source</th>
                                <th scope="col" style="width:100px">Status</th>
                                <th scope="col" style="width:80px">Chunks</th>
                                <th scope="col" style="width:90px">Access</th>
                                <th scope="col" style="width:140px">Last Processed</th>
                                <th scope="col" style="width:130px">Actions</th>
                                <th scope="col" class="w-1">ID</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($this->items as $i => $item) :
                                $isText = ($item->source_type ?? 'url') === 'text';
                                $isArticles = ($item->source_type ?? 'url') === 'articles';
                                $isSppb = ($item->source_type ?? 'url') === 'sppb';
                                $isDocman = ($item->source_type ?? 'url') === 'docman';
                                $isEdocman = ($item->source_type ?? 'url') === 'edocman';
                                $isRsfiles = ($item->source_type ?? 'url') === 'rsfiles';
                                $isZoo = ($item->source_type ?? 'url') === 'zoo';
                                $isMtree = ($item->source_type ?? 'url') === 'mtree';
                                $isHikashop = ($item->source_type ?? 'url') === 'hikashop';
                                $isVirtuemart = ($item->source_type ?? 'url') === 'virtuemart';
                                $isGdocs = ($item->source_type ?? 'url') === 'gdocs';
                                $statusColors['processing'] = '#f59e0b';
                            ?>
                                <tr class="row<?php echo $i % 2; ?>">
                                    <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, $item->id); ?></td>
                                    <td>
                                        <a href="<?php echo Route::_('index.php?option=com_seaichat&task=kbsource.edit&id=' . $item->id); ?>" class="se-ticket-subject">
                                            <?php echo $this->escape($item->title); ?>
                                        </a>
                                        <?php if (!in_array((string) ($item->language ?? '*'), ['', '*'], true)) : ?>
                                            <span class="se-badge" style="background:#e0f2fe;color:#075985;margin-left:6px" title="Language"><i class="fa-solid fa-language"></i> <?php echo $this->escape($item->language); ?></span>
                                        <?php endif; ?>
                                        <?php if (!$item->published) : ?>
                                            <span class="se-badge" style="background:#6b7280;color:#fff;margin-left:6px">Unpublished</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isSppb) : ?>
                                            <span class="se-badge" style="background:#e11d48;color:#fff"><i class="fa-solid fa-layer-group"></i> SP PB</span>
                                        <?php elseif ($isArticles) : ?>
                                            <span class="se-badge" style="background:#f59e0b;color:#fff"><i class="fa-solid fa-newspaper"></i> Articles</span>
                                        <?php elseif ($isText) : ?>
                                            <span class="se-badge" style="background:#8b5cf6;color:#fff"><i class="fa-solid fa-file-lines"></i> Text</span>
                                        <?php elseif ($isDocman) : ?>
                                            <span class="se-badge" style="background:#0ea5e9;color:#fff"><i class="fa-solid fa-folder-open"></i> DOCman</span>
                                        <?php elseif ($isEdocman) : ?>
                                            <span class="se-badge" style="background:#06b6d4;color:#fff"><i class="fa-solid fa-folder-tree"></i> EDocman</span>
                                        <?php elseif ($isRsfiles) : ?>
                                            <span class="se-badge" style="background:#0891b2;color:#fff"><i class="fa-solid fa-folder-tree"></i> RSFiles!</span>
                                        <?php elseif ($isZoo) : ?>
                                            <span class="se-badge" style="background:#7c3aed;color:#fff"><i class="fa-solid fa-cubes"></i> ZOO</span>
                                        <?php elseif ($isMtree) : ?>
                                            <span class="se-badge" style="background:#15803d;color:#fff"><i class="fa-solid fa-sitemap"></i> Mosets Tree</span>
                                        <?php elseif ($isHikashop) : ?>
                                            <span class="se-badge" style="background:#1d4ed8;color:#fff"><i class="fa-solid fa-cart-shopping"></i> HikaShop</span>
                                        <?php elseif ($isVirtuemart) : ?>
                                            <span class="se-badge" style="background:#b45309;color:#fff"><i class="fa-solid fa-cart-shopping"></i> VirtueMart</span>
                                        <?php elseif ($isGdocs) : ?>
                                            <span class="se-badge" style="background:#1a73e8;color:#fff"><i class="fa-brands fa-google-drive"></i> Google</span>
                                        <?php else : ?>
                                            <span class="se-badge" style="background:#3b82f6;color:#fff"><i class="fa-solid fa-globe"></i> URL</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isSppb) : ?>
                                            <span class="se-text-muted" style="font-size:13px">SP Page Builder pages</span>
                                        <?php elseif ($isArticles) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                        <?php elseif ($isText) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo number_format(strlen($item->content ?? '')) ?> chars</span>
                                        <?php elseif ($isDocman) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                        <?php elseif ($isEdocman) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                        <?php elseif ($isRsfiles) : ?>
                                            <span class="se-text-muted" style="font-size:13px">All published files</span>
                                        <?php elseif ($isZoo) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                        <?php elseif ($isMtree) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                        <?php elseif ($isGdocs) :
                                            $gParams = json_decode((string) ($item->params ?? ''), true) ?: [];
                                            $gLinks  = \SolarEclipse\Component\SeAiChat\Administrator\Helper\GoogleDocsHelper::parseUrlList((string) ($gParams['gdocs_urls'] ?? ''));
                                            $gCount  = count($gLinks['valid']);
                                        ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo $gCount . ' link' . ($gCount === 1 ? '' : 's'); ?> · <?php echo ($gParams['gdocs_auth'] ?? 'public') === 'service' ? 'service account' : 'public links'; ?></span>
                                        <?php elseif ($isHikashop || $isVirtuemart) : ?>
                                            <span class="se-text-muted" style="font-size:13px"><?php echo empty($item->categories) ? 'All categories' : count(array_filter(explode(',', $item->categories))) . ' categories'; ?></span>
                                            <?php if ($isVirtuemart) :
                                                $vmParams   = json_decode((string) ($item->params ?? ''), true);
                                                $vmNetOn    = !(is_array($vmParams) && array_key_exists('vm_net_prices', $vmParams) && (string) $vmParams['vm_net_prices'] === '0');
                                                $vmNetTitle = "If ON, the chatbot will give net prices and add a note that the taxes depend on the buyer's chosen country. If OFF, the chatbot gives the price as shown in the shop, including tax.";
                                            ?>
                                                <label class="se-source-switch" title="<?php echo htmlspecialchars($vmNetTitle, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="checkbox" class="se-source-option" data-source-id="<?php echo (int) $item->id; ?>" data-option="vm_net_prices" <?php echo $vmNetOn ? 'checked' : ''; ?> />
                                                    <span class="se-source-switch-track"><span class="se-source-switch-knob"></span></span>
                                                    <span class="se-source-switch-text">Net prices with a comment</span>
                                                    <i class="fa-solid fa-circle-info" style="color:#9ca3af;font-size:12px"></i>
                                                </label>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <a href="<?php echo $this->escape($item->url); ?>" target="_blank" class="se-text-muted" style="font-size:13px;word-break:break-all">
                                                <?php echo $this->escape($item->url); ?> <i class="fa-solid fa-external-link" style="font-size:10px"></i>
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="se-badge" style="background:<?php echo $statusColors[$item->crawl_status] ?? '#6b7280'; ?>;color:#fff">
                                            <?php if (in_array($item->crawl_status, ['crawling','processing'])) : ?><i class="fa-solid fa-spinner fa-spin"></i> <?php endif; ?>
                                            <?php echo ucfirst($this->escape($item->crawl_status)); ?>
                                        </span>
                                        <?php if ($item->crawl_status === 'error' && !empty($item->crawl_error)) : ?>
                                            <div class="small text-danger" style="margin-top:4px;font-size:11px"><?php echo $this->escape(substr($item->crawl_error, 0, 100)); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center" style="font-weight:600"><?php echo (int) $item->chunk_count; ?></td>
                                    <td class="text-center">
                                        <?php if (($item->access ?? 0) == 1) : ?>
                                            <span style="font-size:11px;padding:2px 8px;border-radius:4px;background:#fef3c7;color:#92400e;font-weight:600"><i class="fa-solid fa-lock" style="margin-right:3px"></i>Members</span>
                                        <?php else : ?>
                                            <span style="font-size:11px;padding:2px 8px;border-radius:4px;background:#dcfce7;color:#166534;font-weight:600"><i class="fa-solid fa-globe" style="margin-right:3px"></i>Public</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="se-text-muted">
                                        <?php if (!empty($item->last_crawled)) : ?>
                                            <?php echo HTMLHelper::_('date', $item->last_crawled, 'M j, Y g:ia'); ?>
                                        <?php else : ?>
                                            <span class="text-muted">Never</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isSppb) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processsppb&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Re-index SP Page Builder pages?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isArticles) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processarticles&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Re-index articles now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isText) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processtext&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Process this text content?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-gears"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-process' : 'Process'; ?>
                                            </a>
                                        <?php elseif ($isDocman) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processdocman&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index DOCman documents now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isEdocman) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processedocman&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index EDocman documents now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isRsfiles) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processrsfiles&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index RSFiles! documents now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isZoo) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processzoo&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index ZOO items now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isMtree) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processmtree&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index Mosets Tree listings now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isHikashop) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processhikashop&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index HikaShop products now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isGdocs) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processgdocs&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index Google documents now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php elseif ($isVirtuemart) : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.processvirtuemart&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Index VirtueMart products now?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-rotate"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-index' : 'Index Now'; ?>
                                            </a>
                                        <?php else : ?>
                                            <a href="<?php echo Route::_('index.php?option=com_seaichat&task=knowledgebases.crawl&id=' . $item->id . '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1'); ?>"
                                               class="se-btn se-btn-sm se-btn-primary"
                                               onclick="return confirm('Start crawling this documentation source?');"
                                               style="padding:6px 12px;font-size:12px">
                                                <i class="fa-solid fa-spider"></i>
                                                <?php echo $item->crawl_status === 'complete' ? 'Re-crawl' : 'Crawl Now'; ?>
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                    <td class="se-text-muted"><?php echo $item->id; ?></td>
                                </tr>
                                <?php if ((int) $item->chunk_count > 0) : ?>
                                <tr class="row<?php echo $i % 2; ?>" style="border-top:none">
                                    <td colspan="9" style="padding:0 12px 10px 12px;background:inherit">
                                        <button type="button"
                                            class="se-btn se-btn-sm"
                                            style="padding:4px 10px;font-size:11px;border:1px solid #d1d5db;background:#f9fafb;color:#374151;cursor:pointer"
                                            onclick="seChunksOpen(<?php echo (int)$item->id; ?>, <?php echo htmlspecialchars(json_encode($this->escape($item->title)), ENT_QUOTES); ?>)">
                                            <i class="fa-solid fa-cubes" style="margin-right:4px"></i>View <?php echo (int)$item->chunk_count; ?> chunk<?php echo $item->chunk_count != 1 ? 's' : ''; ?>
                                        </button>
                                    </td>
                                </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php echo $this->pagination->getListFooter(); ?>
        <?php endif; ?>
    </div>
<!-- ====== CHUNKS VIEWER MODAL ====== -->
<div id="seChunksModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.55);z-index:10001;align-items:flex-start;justify-content:center;padding-top:40px;box-sizing:border-box;overflow-y:auto">
    <div style="background:#fff;border-radius:12px;width:90%;max-width:860px;box-shadow:0 24px 64px rgba(0,0,0,0.25);display:flex;flex-direction:column;max-height:calc(100vh - 80px);overflow:hidden">

        <!-- Header -->
        <div style="padding:20px 24px 16px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-shrink:0">
            <div>
                <h2 style="margin:0;font-size:17px;font-weight:700;color:#111827">
                    <i class="fa-solid fa-cubes" style="color:#6366f1;margin-right:8px"></i>
                    Knowledge Base Chunks
                </h2>
                <p id="seChunksSourceLabel" style="margin:4px 0 0;font-size:13px;color:#6b7280"></p>
            </div>
            <button type="button" onclick="seChunksClose()" style="background:none;border:none;cursor:pointer;font-size:20px;color:#6b7280;line-height:1;padding:4px">&times;</button>
        </div>

        <!-- Search bar -->
        <div style="padding:14px 24px;border-bottom:1px solid #f3f4f6;flex-shrink:0;display:flex;gap:10px;align-items:center">
            <div style="position:relative;flex:1">
                <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:10px;top:50%;transform:translateY(-50%);color:#9ca3af;font-size:13px"></i>
                <input type="text" id="seChunksSearch" placeholder="Search chunks…"
                    style="width:100%;padding:8px 12px 8px 32px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;box-sizing:border-box"
                    oninput="seChunksDebounce()">
            </div>
            <span id="seChunksTotalLabel" style="font-size:13px;color:#6b7280;white-space:nowrap"></span>
        </div>

        <!-- Chunk list -->
        <div id="seChunksList" style="flex:1;overflow-y:auto;padding:16px 24px"></div>

        <!-- Pagination footer -->
        <div id="seChunksPager" style="padding:14px 24px;border-top:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;background:#f9fafb">
            <button type="button" id="seChunksPrev" onclick="seChunksFetch(seChunksState.page - 1)"
                style="padding:7px 16px;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;font-size:13px">
                <i class="fa-solid fa-chevron-left"></i> Prev
            </button>
            <span id="seChunksPageLabel" style="font-size:13px;color:#374151"></span>
            <button type="button" id="seChunksNext" onclick="seChunksFetch(seChunksState.page + 1)"
                style="padding:7px 16px;border:1px solid #d1d5db;border-radius:6px;background:#fff;cursor:pointer;font-size:13px">
                Next <i class="fa-solid fa-chevron-right"></i>
            </button>
        </div>
    </div>
</div>

<script>
var seChunksState = { sourceId: 0, page: 1, pages: 1, search: '', debounceTimer: null };
var seChunksToken = '<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>';
var seChunksUrl       = '<?php echo Route::_("index.php?option=com_seaichat&task=ajax.getchunks&format=json", false); ?>';
var seChunksSaveUrl   = '<?php echo Route::_("index.php?option=com_seaichat&task=ajax.savechunk&format=json", false); ?>';
var seChunksDeleteUrl = '<?php echo Route::_("index.php?option=com_seaichat&task=ajax.deletechunk&format=json", false); ?>';

function seChunksOpen(sourceId, title) {
    seChunksState.sourceId = sourceId;
    seChunksState.page = 1;
    seChunksState.search = '';
    document.getElementById('seChunksSearch').value = '';
    document.getElementById('seChunksSourceLabel').textContent = title;
    document.getElementById('seChunksModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    seChunksFetch(1);
}

function seChunksClose() {
    document.getElementById('seChunksModal').style.display = 'none';
    document.body.style.overflow = '';
}

function seChunksDebounce() {
    clearTimeout(seChunksState.debounceTimer);
    seChunksState.debounceTimer = setTimeout(function() {
        seChunksState.search = document.getElementById('seChunksSearch').value;
        seChunksFetch(1);
    }, 350);
}

function seChunksFetch(page) {
    page = Math.max(1, Math.min(page, seChunksState.pages || 1));
    seChunksState.page = page;

    var list = document.getElementById('seChunksList');
    list.innerHTML = '<div style="text-align:center;padding:40px;color:#9ca3af"><i class="fa-solid fa-spinner fa-spin" style="font-size:22px"></i></div>';

    var qs = seChunksToken + '=1'
        + '&source_id=' + seChunksState.sourceId
        + '&page=' + page
        + (seChunksState.search ? '&search=' + encodeURIComponent(seChunksState.search) : '');

    fetch(seChunksUrl + '&' + qs)
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success) {
                list.innerHTML = '<p style="color:#ef4444;padding:20px">' + (data.error || 'Error loading chunks.') + '</p>';
                return;
            }

            seChunksState.pages = data.pages || 1;

            // Total label
            document.getElementById('seChunksTotalLabel').textContent =
                data.total + ' chunk' + (data.total !== 1 ? 's' : '') +
                (seChunksState.search ? ' matching "' + seChunksState.search + '"' : ' total');

            // Pagination
            document.getElementById('seChunksPageLabel').textContent =
                'Page ' + data.page + ' of ' + (data.pages || 1);
            document.getElementById('seChunksPrev').disabled = (data.page <= 1);
            document.getElementById('seChunksNext').disabled = (data.page >= data.pages);
            document.getElementById('seChunksPager').style.display = data.pages > 1 ? 'flex' : 'none';

            if (!data.chunks || data.chunks.length === 0) {
                list.innerHTML = '<div style="text-align:center;padding:40px;color:#9ca3af"><i class="fa-solid fa-inbox" style="font-size:28px;display:block;margin-bottom:10px"></i>No chunks found.</div>';
                return;
            }

            var html = '';
            var lastTitle = null;
            data.chunks.forEach(function(chunk) {
                // Group by page title
                if (chunk.page_title !== lastTitle) {
                    lastTitle = chunk.page_title;
                    var pageUrl = chunk.page_url ? ('<a href="' + seEscape(chunk.page_url) + '" target="_blank" style="color:#6366f1;font-size:12px;margin-left:8px"><i class="fa-solid fa-external-link" style="font-size:10px"></i> ' + seEscape(chunk.page_url) + '</a>') : '';
                    html += '<div style="margin:18px 0 6px;padding-bottom:6px;border-bottom:2px solid #e0e7ff">'
                        + '<strong style="font-size:13px;color:#1e1b4b"><i class="fa-solid fa-file-lines" style="color:#6366f1;margin-right:6px"></i>' + seEscape(chunk.page_title) + '</strong>'
                        + pageUrl
                        + '</div>';
                }

                var highlight = seChunksState.search ? seHighlight(chunk.content, seChunksState.search) : seEscape(chunk.content);
                var cid = chunk.id;

                html += '<div id="se-chunk-' + cid + '" data-chunk-id="' + cid + '" data-raw="' + seEscapeAttr(chunk.content) + '" style="margin-bottom:10px;padding:12px 14px;border:1px solid #e5e7eb;border-radius:8px;background:#fafafa">'
                    + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">'
                    + '  <div style="display:flex;align-items:center;gap:6px">'
                    + '    <span style="font-size:11px;font-weight:600;color:#6366f1;background:#ede9fe;padding:2px 8px;border-radius:4px">Chunk #' + (chunk.chunk_index + 1) + '</span>'
                    + '    ' + (chunk.access == 1 ? '<span style="font-size:10px;font-weight:600;color:#92400e;background:#fef3c7;padding:2px 7px;border-radius:4px"><i class="fa-solid fa-lock" style="margin-right:3px"></i>Members</span>' : '<span style="font-size:10px;font-weight:600;color:#166534;background:#dcfce7;padding:2px 7px;border-radius:4px"><i class="fa-solid fa-globe" style="margin-right:3px"></i>Public</span>')
                    + '  </div>'
                    + '  <div style="display:flex;align-items:center;gap:8px">'
                    + '    <span class="se-chunk-tokens" style="font-size:11px;color:#9ca3af">' + (chunk.token_count || 0) + ' tokens</span>'
                    + '    <button type="button" onclick="seChunkEdit(' + cid + ')" style="background:#f1f5f9;border:1px solid #e2e8f0;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:11px;color:#374151" title="Edit"><i class="fa-solid fa-pen"></i> Edit</button>'
                    + '    <button type="button" onclick="seChunkDelete(' + cid + ')" style="background:#fee2e2;border:1px solid #fecaca;border-radius:5px;padding:3px 8px;cursor:pointer;font-size:11px;color:#dc2626" title="Delete"><i class="fa-solid fa-trash"></i></button>'
                    + '  </div>'
                    + '</div>'
                    + '<div class="se-chunk-view" style="font-size:13px;color:#374151;white-space:pre-wrap;word-break:break-word;line-height:1.6">' + highlight + '</div>'
                    + '<div class="se-chunk-edit-area" style="display:none;margin-top:8px">'
                    + '  <textarea style="width:100%;min-height:120px;font-size:13px;line-height:1.6;padding:8px;border:1px solid #6366f1;border-radius:6px;box-sizing:border-box;resize:vertical;font-family:inherit"></textarea>'
                    + '  <div style="display:flex;gap:8px;margin-top:8px">'
                    + '    <button type="button" onclick="seChunkSave(' + cid + ')" style="padding:6px 16px;background:#6366f1;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600"><i class="fa-solid fa-check"></i> Save</button>'
                    + '    <button type="button" onclick="seChunkCancelEdit(' + cid + ')" style="padding:6px 16px;background:#f1f5f9;border:1px solid #e2e8f0;border-radius:6px;cursor:pointer;font-size:12px">Cancel</button>'
                    + '  </div>'
                    + '</div>'
                    + '</div>';
            });

            list.innerHTML = html;
        })
        .catch(function() {
            list.innerHTML = '<p style="color:#ef4444;padding:20px">Connection error. Please try again.</p>';
        });
}

function seChunkEdit(id) {
    var card = document.getElementById('se-chunk-' + id);
    if (!card) return;
    var raw = card.dataset.raw;
    card.querySelector('.se-chunk-view').style.display = 'none';
    var editArea = card.querySelector('.se-chunk-edit-area');
    editArea.style.display = 'block';
    editArea.querySelector('textarea').value = raw;
    editArea.querySelector('textarea').focus();
}

function seChunkCancelEdit(id) {
    var card = document.getElementById('se-chunk-' + id);
    if (!card) return;
    card.querySelector('.se-chunk-view').style.display = '';
    card.querySelector('.se-chunk-edit-area').style.display = 'none';
}

function seChunkSave(id) {
    var card = document.getElementById('se-chunk-' + id);
    if (!card) return;
    var textarea = card.querySelector('.se-chunk-edit-area textarea');
    var content  = textarea.value.trim();
    if (!content) { alert('Content cannot be empty.'); return; }

    var saveBtn = card.querySelector('.se-chunk-edit-area button');
    saveBtn.disabled = true;
    saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';

    var fd = new FormData();
    fd.append(seChunksToken, '1');
    fd.append('chunk_id', id);
    fd.append('content', content);

    fetch(seChunksSaveUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                // Update the raw content data attribute
                card.dataset.raw = content;
                // Update the visible text (re-escape, no highlight)
                card.querySelector('.se-chunk-view').innerHTML = seEscape(content).replace(/\n/g, '<br>');
                // Update token count
                if (data.token_count !== undefined) {
                    card.querySelector('.se-chunk-tokens').textContent = data.token_count + ' tokens';
                }
                seChunkCancelEdit(id);
            } else {
                alert('Save failed: ' + (data.error || 'Unknown error'));
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<i class="fa-solid fa-check"></i> Save';
            }
        })
        .catch(function() {
            alert('Connection error. Please try again.');
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i class="fa-solid fa-check"></i> Save';
        });
}

function seChunkDelete(id) {
    if (!confirm('Delete this chunk? This cannot be undone.')) return;

    var card = document.getElementById('se-chunk-' + id);
    if (!card) return;

    var fd = new FormData();
    fd.append(seChunksToken, '1');
    fd.append('chunk_id', id);

    fetch(seChunksDeleteUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                card.style.transition = 'opacity 0.25s, max-height 0.3s, margin 0.3s, padding 0.3s';
                card.style.overflow   = 'hidden';
                card.style.maxHeight  = card.offsetHeight + 'px';
                requestAnimationFrame(function() {
                    card.style.opacity   = '0';
                    card.style.maxHeight = '0';
                    card.style.margin    = '0';
                    card.style.padding   = '0';
                    card.style.border    = 'none';
                });
                setTimeout(function() {
                    card.remove();
                    // Decrement total label
                    var lbl = document.getElementById('seChunksTotalLabel');
                    if (lbl) {
                        var m = lbl.textContent.match(/^(\d+)/);
                        if (m) {
                            var n = Math.max(0, parseInt(m[1]) - 1);
                            lbl.textContent = lbl.textContent.replace(/^\d+/, n);
                        }
                    }
                }, 350);
            } else {
                alert('Delete failed: ' + (data.error || 'Unknown error'));
            }
        })
        .catch(function() { alert('Connection error. Please try again.'); });
}

function seEscapeAttr(str) {
    return String(str || '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

function seEscape(str) {
    if (!str) return '';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function seHighlight(text, term) {
    var safe = seEscape(text);
    if (!term) return safe;
    var escapedTerm = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return safe.replace(new RegExp('(' + escapedTerm + ')', 'gi'), '<mark style="background:#fef08a;border-radius:2px">$1</mark>');
}

// Close on backdrop click
document.getElementById('seChunksModal').addEventListener('click', function(e) {
    if (e.target === this) seChunksClose();
});
</script>

    <input type="hidden" name="task" value="">
    <input type="hidden" name="boxchecked" value="0">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
