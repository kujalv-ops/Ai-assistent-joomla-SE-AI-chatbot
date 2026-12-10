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

use Joomla\CMS\Router\Route;
use Joomla\CMS\HTML\HTMLHelper;

$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.admin', 'com_seaichat/admin.css', ['version' => 'auto']);

$stats = $this->stats;
$recentChats = $this->recentChats;
$diag = $this->diagnostics;
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<div class="se-dashboard">
    <div class="se-dashboard-header">
        <div class="se-brand">
            <div class="se-brand-icon">
                <i class="fa-solid fa-robot"></i>
            </div>
            <div>
                <h1 class="se-brand-title">SE AI Chatbot · Local</h1>
                <p class="se-brand-subtitle">AI-Powered Chat Assistant</p>
            </div>
        </div>
        <a href="<?php echo Route::_('index.php?option=com_seaichat&view=settings'); ?>" class="se-btn se-btn-primary">
            <i class="fa-solid fa-gear"></i> Settings
        </a>
    </div>


    <!-- Diagnostics -->
    <div class="se-card" style="margin-bottom:24px">
        <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-stethoscope"></i> System Status</h3></div>
        <div class="se-card-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:12px">
                <?php
                $checks = [
                    ['label' => 'AI Enabled', 'ok' => $diag->ai_enabled, 'icon' => 'fa-toggle-on'],
                    ['label' => 'API Key Set', 'ok' => $diag->api_key_set, 'icon' => 'fa-key'],
                    ['label' => 'Plugin Registered', 'ok' => $diag->plugin_registered, 'icon' => 'fa-puzzle-piece'],
                    ['label' => 'Plugin Enabled', 'ok' => $diag->plugin_enabled, 'icon' => 'fa-plug-circle-check'],
                    ['label' => 'Plugin File Exists', 'ok' => $diag->plugin_file_exists, 'icon' => 'fa-file-code'],
                ];
                foreach ($checks as $check) :
                    $color = $check['ok'] ? '#10b981' : '#ef4444';
                    $icon = $check['ok'] ? 'fa-circle-check' : 'fa-circle-xmark';
                ?>
                    <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:<?php echo $check['ok'] ? '#ecfdf5' : '#fef2f2'; ?>;border-radius:8px;font-size:13px">
                        <i class="fa-solid <?php echo $icon; ?>" style="color:<?php echo $color; ?>;font-size:16px"></i>
                        <div>
                            <div style="font-weight:600;color:#374151"><?php echo $check['label']; ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:#eff6ff;border-radius:8px;font-size:13px">
                    <i class="fa-solid fa-bars-staggered" style="color:#3b82f6;font-size:16px"></i>
                    <div>
                        <div style="font-weight:600;color:#374151">Pages: <?php echo $diag->menu_filter; ?></div>
                    </div>
                </div>
            </div>
            <?php if (!$diag->plugin_file_exists) : ?>
                <div style="margin-top:12px;padding:10px 14px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;font-size:13px;color:#991b1b">
                    <i class="fa-solid fa-triangle-exclamation" style="margin-right:6px"></i>
                    <strong>Plugin file missing.</strong> The file <code>plugins/system/seaichat/seaichat.php</code> was not found. Try reinstalling the component, or manually copy the plugin files from <code>administrator/components/com_seaichat/plugins/system/seaichat/</code> to <code>plugins/system/seaichat/</code>.
                </div>
            <?php elseif (!$diag->plugin_enabled) : ?>
                <div style="margin-top:12px;padding:10px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                    <i class="fa-solid fa-triangle-exclamation" style="margin-right:6px"></i>
                    <strong>Plugin is disabled.</strong> Go to <strong>System → Manage → Plugins</strong>, search for "SE AI Chatbot" and enable it.
                </div>
            <?php elseif (!$diag->ai_enabled) : ?>
                <div style="margin-top:12px;padding:10px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                    <i class="fa-solid fa-info-circle" style="margin-right:6px"></i>
                    AI Chat is disabled. Go to <a href="<?php echo Route::_('index.php?option=com_seaichat&view=settings'); ?>"><strong>Settings</strong></a> and enable it.
                </div>
            <?php elseif (!$diag->api_key_set) : ?>
                <div style="margin-top:12px;padding:10px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:13px;color:#92400e">
                    <i class="fa-solid fa-info-circle" style="margin-right:6px"></i>
                    No API key configured. Go to <a href="<?php echo Route::_('index.php?option=com_seaichat&view=settings'); ?>"><strong>Settings</strong></a> to add your API key.
                </div>
            <?php endif; ?>
            <?php if (!$diag->plugin_registered || !$diag->plugin_enabled || !$diag->plugin_file_exists) : ?>
                <div style="margin-top:12px">
                    <button type="button" id="se-repair-plugin" class="se-btn se-btn-primary" style="padding:8px 18px;font-size:13px">
                        <i class="fa-solid fa-wrench" id="se-repair-icon"></i> Repair Plugin Installation
                    </button>
                    <span id="se-repair-result" style="margin-left:10px;font-size:13px"></span>
                </div>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    document.getElementById('se-repair-plugin').addEventListener('click', function() {
                        var btn = this, icon = document.getElementById('se-repair-icon'), res = document.getElementById('se-repair-result');
                        btn.disabled = true; icon.className = 'fa-solid fa-spinner fa-spin'; res.textContent = '';
                        var fd = new FormData();
                        fd.append('<?php echo \Joomla\CMS\Session\Session::getFormToken(); ?>', '1');
                        fetch('index.php?option=com_seaichat&task=ajax.repairplugin&format=raw', { method:'POST', body:fd, credentials:'same-origin' })
                        .then(function(r) { return r.text().then(function(t) { try { return JSON.parse(t); } catch(e) { return {success:false, message:'Server error: ' + t.substring(0,200).replace(/<[^>]*>/g,' ')}; } }); })
                        .then(function(d) {
                            btn.disabled = false; icon.className = 'fa-solid fa-wrench';
                            if (d.success) {
                                res.innerHTML = '<span style="color:#10b981"><i class="fa-solid fa-circle-check"></i> ' + d.message + '</span>';
                                setTimeout(function() { location.reload(); }, 1500);
                            } else {
                                res.innerHTML = '<span style="color:#ef4444"><i class="fa-solid fa-circle-xmark"></i> ' + (d.message || 'Failed') + '</span>';
                            }
                        }).catch(function(e) {
                            btn.disabled = false; icon.className = 'fa-solid fa-wrench';
                            res.innerHTML = '<span style="color:#ef4444">Error: ' + e.message + '</span>';
                        });
                    });
                });
                </script>
            <?php endif; ?>
        </div>
    </div>

    <div class="se-stats-grid">
        <div class="se-stat-card se-stat-total">
            <div class="se-stat-icon"><i class="fa-solid fa-comments"></i></div>
            <div class="se-stat-content">
                <span class="se-stat-number"><?php echo $stats->total_chats; ?></span>
                <span class="se-stat-label">Total Chats</span>
            </div>
        </div>
        <div class="se-stat-card se-stat-open">
            <div class="se-stat-icon"><i class="fa-solid fa-bolt"></i></div>
            <div class="se-stat-content">
                <span class="se-stat-number"><?php echo $stats->chats_today; ?></span>
                <span class="se-stat-label">Today</span>
            </div>
        </div>
        <div class="se-stat-card se-stat-answered">
            <div class="se-stat-icon"><i class="fa-solid fa-circle-check"></i></div>
            <div class="se-stat-content">
                <span class="se-stat-number"><?php echo $stats->active_chats; ?></span>
                <span class="se-stat-label">Active</span>
            </div>
        </div>
        <div class="se-stat-card se-stat-urgent">
            <div class="se-stat-icon"><i class="fa-solid fa-book-open"></i></div>
            <div class="se-stat-content">
                <span class="se-stat-number"><?php echo $stats->kb_sources; ?></span>
                <span class="se-stat-label">KB Sources</span>
            </div>
        </div>
    </div>

    <div class="se-card">
        <div class="se-card-header">
            <h3 class="se-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Recent Conversations</h3>
            <a href="<?php echo Route::_('index.php?option=com_seaichat&view=chatlogs'); ?>" class="se-btn se-btn-ghost">
                View All <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
        <div class="se-card-body se-card-body--flush">
            <?php if (empty($recentChats)) : ?>
                <?php
                // Only prompt for the next thing actually missing. Sources are
                // used by the chatbot automatically once published and indexed;
                // there is no separate "attach" step. (v3.7.0)
                $hasSources = !empty($stats->kb_sources);
                $hasIndexed = !empty($stats->kb_indexed);
                $isEnabled  = !empty($stats->chatbot_enabled);
                $urlSettings = Route::_('index.php?option=com_seaichat&view=settings');
                $urlAddKb    = Route::_('index.php?option=com_seaichat&task=kbsource.add');
                $urlKbList   = Route::_('index.php?option=com_seaichat&view=knowledgebases');
                ?>
                <div class="se-empty-state">
                    <?php if (!$isEnabled) : ?>
                        <div class="se-empty-icon"><i class="fa-solid fa-power-off"></i></div>
                        <p>No conversations yet. The chatbot is switched off, so visitors can't see it. Turn it on in Settings.</p>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                            <a href="<?php echo $urlSettings; ?>" class="se-btn se-btn-primary"><i class="fa-solid fa-gear"></i> Configure</a>
                            <?php if (!$hasSources) : ?>
                                <a href="<?php echo $urlAddKb; ?>" class="se-btn se-btn-secondary"><i class="fa-solid fa-plus"></i> Add KB Source</a>
                            <?php endif; ?>
                        </div>
                    <?php elseif (!$hasSources) : ?>
                        <div class="se-empty-icon"><i class="fa-solid fa-book-open"></i></div>
                        <p>No conversations yet. Add a knowledge base source so the chatbot can answer questions about your site.</p>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                            <a href="<?php echo $urlAddKb; ?>" class="se-btn se-btn-primary"><i class="fa-solid fa-plus"></i> Add KB Source</a>
                            <a href="<?php echo $urlSettings; ?>" class="se-btn se-btn-secondary"><i class="fa-solid fa-gear"></i> Configure</a>
                        </div>
                    <?php elseif (!$hasIndexed) : ?>
                        <div class="se-empty-icon"><i class="fa-solid fa-rotate"></i></div>
                        <p>No conversations yet. You have <?php echo (int) $stats->kb_sources; ?> knowledge base source<?php echo (int) $stats->kb_sources === 1 ? '' : 's'; ?>, but nothing has been indexed. Index your sources so the chatbot can use them.</p>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                            <a href="<?php echo $urlKbList; ?>" class="se-btn se-btn-primary"><i class="fa-solid fa-book-open"></i> Go to Knowledge Base</a>
                        </div>
                    <?php else : ?>
                        <div class="se-empty-icon"><i class="fa-solid fa-circle-check"></i></div>
                        <p>Your chatbot is ready and using <?php echo (int) $stats->kb_indexed; ?> knowledge base source<?php echo (int) $stats->kb_indexed === 1 ? '' : 's'; ?>. Sources are used automatically; there's nothing to attach. Conversations will appear here once someone chats on your site.</p>
                        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                            <a href="<?php echo htmlspecialchars(\Joomla\CMS\Uri\Uri::root()); ?>" target="_blank" rel="noopener" class="se-btn se-btn-primary"><i class="fa-solid fa-arrow-up-right-from-square"></i> Try it on your site</a>
                            <a href="<?php echo $urlKbList; ?>" class="se-btn se-btn-secondary"><i class="fa-solid fa-book-open"></i> Knowledge Base</a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else : ?>
                <table class="se-table">
                    <thead><tr><th>User</th><th>First Message</th><th>Messages</th><th>Status</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentChats as $chat) :
                            $messages = json_decode($chat->messages, true) ?: [];
                            $msgCount = count($messages);
                            $firstUserMsg = '';
                            foreach ($messages as $m) { if (($m['role'] ?? '') === 'user') { $firstUserMsg = $m['content'] ?? ''; break; } }
                        ?>
                            <tr>
                                <td class="se-text-muted"><?php echo $this->escape($chat->user_name ?: 'Guest'); ?></td>
                                <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo $this->escape(substr($firstUserMsg, 0, 80)); ?></td>
                                <td class="text-center" style="font-weight:600"><?php echo $msgCount; ?></td>
                                <td><span class="se-badge" style="background:<?php echo $chat->status === 'active' ? '#3b82f6' : '#6b7280'; ?>;color:#fff"><?php echo ucfirst($chat->status); ?></span></td>
                                <td class="se-text-muted"><?php echo HTMLHelper::_('date', $chat->modified, 'M j, Y g:ia'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>
