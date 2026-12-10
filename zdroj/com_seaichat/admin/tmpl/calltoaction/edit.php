<?php

/**
 * @package     Joomla
 * @subpackage  com_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Localized 2026-12-10 for SE AI Chatbot Local, using upstream 3.10.1 strings.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;

$wa = $this->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_seaichat.admin', 'com_seaichat/admin.css', ['version' => 'auto']);

$isNew = empty($this->item->id);
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" />

<form action="<?php echo Route::_('index.php?option=com_seaichat&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="adminForm" class="se-ticket-form">
    <div class="se-ticket-layout">
        <div class="se-ticket-main">
            <div class="se-card">
                <div class="se-card-header">
                    <h3 class="se-card-title"><i class="fa-solid fa-bullhorn"></i> <?php echo Text::_('COM_SEAICHAT_T_CALL_TO_ACTION'); ?></h3>
                </div>
                <div class="se-card-body">
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-heading"></i> <?php echo Text::_('COM_SEAICHAT_T_TITLE'); ?></label>
                        <?php echo $this->form->getInput('title'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> <?php echo Text::_('COM_SEAICHAT_T_INTERNAL_NAME_FOR_THIS_CTA_NOT'); ?>
                        </div>
                    </div>

                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-tags"></i> <?php echo Text::_('COM_SEAICHAT_T_TRIGGER_KEYWORDS'); ?></label>
                        <?php echo $this->form->getInput('keywords'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                            <i class="fa-solid fa-info-circle"></i> <?php echo Text::_('COM_SEAICHAT_T_COMMA_SEPARATED_WORDS_WHEN_ANY_OF'); ?>
                        </div>
                    </div>

                    <div style="border-top:1px solid #e5e7eb;margin:20px 0;padding-top:20px">
                        <div style="font-size:14px;font-weight:600;color:#374151;margin-bottom:16px">
                            <i class="fa-solid fa-hand-pointer"></i> <?php echo Text::_('COM_SEAICHAT_T_BUTTON_APPEARANCE'); ?>
                        </div>

                        <div class="se-form-group">
                            <label class="se-form-label"><i class="fa-solid fa-font"></i> <?php echo Text::_('COM_SEAICHAT_T_BUTTON_LABEL_2'); ?></label>
                            <?php echo $this->form->getInput('button_label'); ?>
                            <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                                <i class="fa-solid fa-info-circle"></i> <?php echo Text::_('COM_SEAICHAT_T_THE_TEXT_DISPLAYED_ON_THE_BUTTON'); ?>
                            </div>
                        </div>

                        <div class="se-form-group">
                            <label class="se-form-label"><i class="fa-solid fa-link"></i> <?php echo Text::_('COM_SEAICHAT_T_BUTTON_URL'); ?></label>
                            <?php echo $this->form->getInput('button_url'); ?>
                            <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                                <i class="fa-solid fa-info-circle"></i> <?php echo Text::_('COM_SEAICHAT_T_WHERE_THE_BUTTON_LINKS_TO_USE'); ?>
                            </div>
                        </div>

                        <div style="display:flex;gap:16px">
                            <div class="se-form-group" style="flex:1">
                                <label class="se-form-label"><i class="fa-solid fa-icons"></i> <?php echo Text::_('COM_SEAICHAT_T_BUTTON_ICON'); ?></label>
                                <?php echo $this->form->getInput('button_icon'); ?>
                                <div class="form-text text-muted" style="margin-top:4px;font-size:12px">
                                    <i class="fa-solid fa-info-circle"></i> <?php echo Text::_('COM_SEAICHAT_T_FONT_AWESOME_ICON_CLASS_WITHOUT_FA'); ?>
                                </div>
                            </div>

                            <div class="se-form-group" style="flex:1">
                                <label class="se-form-label"><i class="fa-solid fa-up-right-from-square"></i> <?php echo Text::_('COM_SEAICHAT_T_OPEN_LINK_IN'); ?></label>
                                <?php echo $this->form->getInput('button_target'); ?>
                            </div>
                        </div>
                    </div>

                    <?php if (!$isNew) : ?>
                        <div style="border-top:1px solid #e5e7eb;margin:20px 0;padding-top:20px">
                            <div style="font-size:14px;font-weight:600;color:#374151;margin-bottom:12px">
                                <i class="fa-solid fa-eye"></i> <?php echo Text::_('COM_SEAICHAT_T_PREVIEW'); ?>
                            </div>
                            <div style="background:#f9fafb;border-radius:12px;padding:16px">
                                <div id="se-cta-preview" style="display:flex;flex-wrap:wrap;gap:8px">
                                    <a href="<?php echo $this->escape($this->item->button_url); ?>"
                                       target="<?php echo $this->escape($this->item->button_target ?: '_self'); ?>"
                                       style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:#2E486B;color:#fff;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;transition:all 0.2s;cursor:pointer">
                                        <?php if (!empty($this->item->button_icon)) : ?>
                                            <i class="fa-solid <?php echo $this->escape($this->item->button_icon); ?>"></i>
                                        <?php endif; ?>
                                        <?php echo $this->escape($this->item->button_label); ?>
                                    </a>
                                </div>
                                <div class="form-text text-muted" style="margin-top:8px;font-size:11px">
                                    <?php echo Text::_('COM_SEAICHAT_T_THIS_IS_HOW_THE_BUTTON_WILL'); ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="se-ticket-sidebar">
            <div class="se-card">
                <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-sliders"></i> <?php echo Text::_('COM_SEAICHAT_T_PROPERTIES'); ?></h3></div>
                <div class="se-card-body">
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-eye"></i> <?php echo Text::_('COM_SEAICHAT_T_PUBLISHED'); ?></label>
                        <?php echo $this->form->getInput('published'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px"><?php echo Text::_('COM_SEAICHAT_T_UNPUBLISHED_CTAS_WON_T_APPEAR_IN'); ?></div>
                    </div>
                    <?php
                    // v3.9.0: language (sites with more than one content language).
                    $seLang = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\LanguageHelper';
                    if ($seLang::isMultilingual()) :
                    ?>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-language"></i> <?php echo Text::_('COM_SEAICHAT_T_LANGUAGE'); ?></label>
                        <?php echo $this->form->getInput('language'); ?>
                        <div class="form-text text-muted" style="margin-top:4px;font-size:12px"><?php echo Text::_('COM_SEAICHAT_T_ALL_THE_BUTTON_CAN_APPEAR_FOR'); ?></div>
                    </div>
                    <?php endif; ?>
                    <div class="se-form-group">
                        <label class="se-form-label"><i class="fa-solid fa-sort"></i> <?php echo Text::_('COM_SEAICHAT_T_ORDERING'); ?></label>
                        <?php echo $this->form->getInput('ordering'); ?>
                    </div>
                </div>
            </div>

            <?php if ($isNew) : ?>
                <div class="se-card">
                    <div class="se-card-header"><h3 class="se-card-title"><i class="fa-solid fa-lightbulb"></i> <?php echo Text::_('COM_SEAICHAT_T_HOW_IT_WORKS'); ?></h3></div>
                    <div class="se-card-body">
                        <div style="font-size:13px;color:#6b7280;line-height:1.6">
                            <p style="margin:0 0 10px"><strong><?php echo Text::_('COM_SEAICHAT_T_1_SET_KEYWORDS'); ?></strong></p>
                            <p style="margin:0 0 12px"><?php echo Text::_('COM_SEAICHAT_T_CHOOSE_WORDS_THAT_RELATE_TO_THIS'); ?></p>
                            <p style="margin:0 0 10px"><strong><?php echo Text::_('COM_SEAICHAT_T_2_CONFIGURE_THE_BUTTON'); ?></strong></p>
                            <p style="margin:0 0 12px"><?php echo Text::_('COM_SEAICHAT_T_SET_THE_LABEL_URL_AND_ICON'); ?></p>
                            <p style="margin:0 0 10px"><strong><?php echo Text::_('COM_SEAICHAT_T_3_KEYWORD_MATCHING'); ?></strong></p>
                            <p style="margin:0"><?php echo Text::_('COM_SEAICHAT_T_KEYWORDS_ARE_MATCHED_AGAINST_BOTH_THE'); ?></p>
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
