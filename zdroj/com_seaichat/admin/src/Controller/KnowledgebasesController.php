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

use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\KbCrawlerHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\AiChatHelper;
use SolarEclipse\Component\SeAiChat\Administrator\Helper\ReindexHelper;

class KnowledgebasesController extends AdminController
{
    public function getModel($name = 'Kbsource', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    /**
     * Index ALL published Joomla articles in one go.
     * Auto-creates a KB source entry (if one doesn't already exist) then processes it.
     */
    public function processallarticles(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $db = Factory::getContainer()->get('DatabaseDriver');

        try {
            // Check if an "All Articles" auto-created source already exists
            $query = $db->getQuery(true)
                ->select('id')
                ->from($db->quoteName('#__seaichat_kb_sources'))
                ->where($db->quoteName('source_type') . ' = ' . $db->quote('articles'))
                ->where($db->quoteName('url') . ' = ' . $db->quote('auto://all-articles'));
            $db->setQuery($query);
            $existingId = (int) $db->loadResult();

            if ($existingId > 0) {
                $sourceId = $existingId;
            } else {
                // Create a new source entry for all articles
                $now = \Joomla\CMS\Factory::getDate()->toSql();
                $source = new \stdClass();
                $source->title = 'All Joomla Articles';
                $source->source_type = 'articles';
                $source->url = 'auto://all-articles';
                $source->content = '';
                $source->categories = '';  // Empty = all categories
                $source->published = 1;
                $source->crawl_status = 'pending';
                $source->created = $now;
                $source->ordering = 0;
                $db->insertObject('#__seaichat_kb_sources', $source, 'id');
                $sourceId = (int) $source->id;
            }

            // Process all articles through the existing article processor
            $result = KbCrawlerHelper::processArticleSource($sourceId);

            $app->enqueueMessage(
                sprintf('All articles indexed: %d articles found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Error indexing articles: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process/crawl ALL knowledge base sources at once.
     */
    public function processall(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $db = Factory::getContainer()->get('DatabaseDriver');

        // Load all published sources
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->where($db->quoteName('published') . ' = 1')
            ->order('id ASC');
        $db->setQuery($query);
        $sources = $db->loadObjectList() ?: [];

        if (empty($sources)) {
            $app->enqueueMessage('No published knowledge base sources found.', 'warning');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        $totalPages = 0;
        $totalChunks = 0;
        $successCount = 0;
        $errorCount = 0;
        $errors = [];

        foreach ($sources as $source) {
            try {
                $result = KbCrawlerHelper::processSource($source);
                $totalPages += $result['pages'] ?? 0;
                $totalChunks += $result['chunks'] ?? 0;
                $successCount++;
            } catch (\Throwable $e) {
                $errorCount++;
                $errors[] = $source->title . ': ' . $e->getMessage();
            }
        }

        $app->enqueueMessage(
            sprintf(
                'Batch processing complete: %d of %d sources processed successfully — %d pages, %d chunks created.',
                $successCount,
                count($sources),
                $totalPages,
                $totalChunks
            ),
            'success'
        );

        if ($errorCount > 0) {
            foreach ($errors as $err) {
                $app->enqueueMessage('Error — ' . $err, 'error');
            }
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * URL cron endpoint, admin-side copy. The public URL shown in Settings is
     * served by the SITE controller (Site\Controller\KnowledgebasesController);
     * this one is kept so an admin can trigger the same run while logged in.
     */
    public function cronreindex(): void
    {
        $app   = Factory::getApplication();
        $token = trim($app->getInput()->get('cron_token', '', 'string'));

        $db = Factory::getContainer()->get('DatabaseDriver');
        $q  = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($q);
        $params = json_decode((string) $db->loadResult(), true) ?: [];
        $stored = trim((string) ($params['aichat_cron_token'] ?? ''));

        if ($stored === '' || $token === '' || !\hash_equals($stored, $token)) {
            $this->sendJson(['success' => false, 'error' => 'Invalid or missing cron token.']);
            return;
        }

        $result = ReindexHelper::runAll();
        $this->sendJson([
            'success'       => empty($result['errors']) && !$result['locked'],
            'locked'        => $result['locked'],
            'sources_total' => $result['sources_total'],
            'sources_ok'    => $result['sources_ok'],
            'pages'         => $result['pages'],
            'chunks'        => $result['chunks'],
            'errors'        => $result['errors'],
            'warnings'      => $result['warnings'],
            'seconds'       => $result['seconds'],
        ]);
    }

    /**
     * Trigger a crawl for a specific source.
     */
    public function crawl(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            // Dispatch to the correct processor based on the source type, so the
            // generic "crawl" action works regardless of which button triggered it.
            $result = KbCrawlerHelper::processSource($id);

            $type = (string) ($result['type'] ?? 'url');

            if (($result['pages'] ?? 0) === 0) {
                if (in_array($type, ['hikashop', 'virtuemart'], true)) {
                    $app->enqueueMessage('Processing complete but no products were found. Make sure products exist and are published.', 'warning');
                } else {
                    $app->enqueueMessage('Crawl complete but no pages were retrieved. Check the URL is publicly accessible and returns HTML.', 'warning');
                }
            } else {
                $app->enqueueMessage(
                    sprintf('Complete: %d items found, %d chunks created.', $result['pages'], $result['chunks']),
                    'success'
                );
            }
        } catch (\Throwable $e) {
            $app->enqueueMessage('Error: ' . $e->getMessage() . ' (in ' . basename($e->getFile()) . ':' . $e->getLine() . ')', 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process pasted text content for a source.
     */
    public function processtext(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processTextSource($id);
            $app->enqueueMessage(
                sprintf('Text processed: %d chunks created.', $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process Joomla articles for a KB source.
     */
    public function processarticles(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processArticleSource($id);
            $app->enqueueMessage(
                sprintf('Articles processed: %d articles found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process SP Page Builder pages for a KB source.
     */
    public function processsppb(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processSppbSource($id);
            $app->enqueueMessage(
                sprintf('SP Page Builder pages processed: %d pages found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    public function processdocman(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processDocmanSource($id);
            $app->enqueueMessage(
                sprintf('DOCman indexed: %d documents found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process EDocman (JoomDonation) documents for a KB source.
     */
    public function processedocman(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processEdocmanSource($id);
            $app->enqueueMessage(
                sprintf('EDocman indexed: %d documents found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process RSFiles! documents for a KB source.
     */
    public function processrsfiles(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processRsfilesSource($id);
            $app->enqueueMessage(
                sprintf('RSFiles! indexed: %d files found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process ZOO items for a KB source.
     */
    public function processzoo(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processZooSource($id);
            $app->enqueueMessage(
                sprintf('ZOO indexed: %d items found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process Mosets Tree listings for a KB source.
     */
    public function processmtree(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processSource($id);
            $app->enqueueMessage(
                sprintf(
                    'Mosets Tree indexed: %d listings and %d categories, %d chunks created.',
                    $result['listings'] ?? $result['pages'],
                    $result['categories'] ?? 0,
                    $result['chunks']
                ),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Index a Google Docs & Sheets source (Pro).
     */
    public function processgdocs(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processSource($id);

            $app->enqueueMessage(
                sprintf(
                    'Google Docs & Sheets indexed: %d updated, %d unchanged — %d pages, %d chunks in total.',
                    $result['documents'] ?? 0,
                    $result['unchanged'] ?? 0,
                    $result['pages'],
                    $result['chunks']
                ),
                'success'
            );
            foreach (array_slice((array) ($result['warnings'] ?? []), 0, 10) as $w) {
                $app->enqueueMessage(htmlspecialchars($w, ENT_QUOTES, 'UTF-8'), 'warning');
            }
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process HikaShop products for a KB source.
     */
    public function processhikashop(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processHikashopSource($id);
            $app->enqueueMessage(
                sprintf('HikaShop indexed: %d products found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Process VirtueMart products for a KB source.
     */
    public function processvirtuemart(): void
    {
        $this->checkToken('get');

        $app = Factory::getApplication();
        $id  = $app->getInput()->getInt('id', 0);

        if ($id <= 0) {
            $app->enqueueMessage('Invalid source ID.', 'error');
            $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
            return;
        }

        try {
            $result = KbCrawlerHelper::processVirtuemartSource($id);
            $app->enqueueMessage(
                sprintf('VirtueMart indexed: %d products found, %d chunks created.', $result['pages'], $result['chunks']),
                'success'
            );
        } catch (\Throwable $e) {
            $app->enqueueMessage('Processing error: ' . $e->getMessage(), 'error');
        }

        $this->setRedirect(Route::_('index.php?option=com_seaichat&view=knowledgebases', false));
    }

    /**
     * Test an API key pasted directly by the user (POST).
     */
    public function testdirect(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        $apiKey = trim($app->getInput()->post->getRaw('api_key', ''));
        $postProvider = trim($app->getInput()->post->getString('provider', ''));
        $postModel = trim($app->getInput()->post->getString('model', ''));
        $endpoint = trim($app->getInput()->post->getRaw('endpoint', ''));


        if (empty($apiKey)) {
            $this->sendJson(['success' => false, 'error' => 'No API key provided.']);
            return;
        }

        // Use posted provider/model if available, otherwise read from DB
        if (!empty($postProvider)) {
            $provider = $postProvider;
            $model = $postModel !== '' || $provider === 'openai_compatible' ? $postModel : $this->getDefaultModel($provider);
        } else {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsDecoded = json_decode($db->loadResult(), true) ?: [];
            $provider = $paramsDecoded['aichat_provider'] ?? 'anthropic';
            $model = AiChatHelper::getModelForProviderStatic($provider, $paramsDecoded);
            $endpoint = (string) ($paramsDecoded['aichat_compatible_endpoint'] ?? '');

        }

        if ($provider === 'openai_compatible' && !$app->getIdentity()->authorise('core.admin')) {
            $this->sendJson(['success' => false, 'error' => 'You are not authorised to test a custom AI endpoint.']);
            return;
        }

        try {
            $result = AiChatHelper::testConnection($provider, $apiKey, $model, $endpoint);

            if (!empty($result['error'])) {
                $this->sendJson(['success' => false, 'error' => $result['error']]);
            } else {
                $this->sendJson([
                    'success' => true,
                    'model' => $model,
                    'provider' => ucfirst($provider),
                    'response' => $result['content'],
                ]);
            }
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Exception: ' . $e->getMessage()]);
        }
    }

    private function getDefaultModel(string $provider): string
    {
        $defaults = [
            'anthropic' => 'claude-sonnet-5',
            'openai'    => 'gpt-5.4-mini',
            'gemini'    => 'gemini-3.5-flash',
            'deepseek'  => 'deepseek-v4-flash',
        ];
        return $defaults[$provider] ?? 'gpt-5.4-mini';
    }

    /**
     * Save an API key directly to the database, bypassing Joomla's config form.
     */
    public function savekey(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.admin')) {
            $this->sendJson(['success' => false, 'error' => 'You are not authorised to change the API key.']);
            return;
        }
        $apiKey = trim($app->getInput()->post->getRaw('api_key', ''));

        if (empty($apiKey)) {
            $this->sendJson(['success' => false, 'error' => 'No API key provided.']);
            return;
        }

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');

            // Read current params
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $rawParams = $db->loadResult();
            $paramsArray = json_decode($rawParams, true) ?: [];

            // Update the API key
            $paramsArray['aichat_api_key'] = $apiKey;

            // Write back
            $newParams = json_encode($paramsArray);
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($newParams))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();

            // Clear Joomla's component params cache
            $refClass = new \ReflectionClass(\Joomla\CMS\Component\ComponentHelper::class);
            $refProp = $refClass->getProperty('components');
            $refProp->setAccessible(true);
            $components = $refProp->getValue();
            if (isset($components['com_seaichat'])) {
                unset($components['com_seaichat']);
                $refProp->setValue(null, $components);
            }

            $this->sendJson(['success' => true]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
        }
    }

    /**
     * Save all AI chat settings directly to the database.
     */
    public function savesettings(): void
    {
        $this->checkToken();

        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.admin') && !$app->getIdentity()->authorise('core.options', 'com_seaichat')) {
            $this->sendJson(['success' => false, 'error' => 'You are not authorised to change these settings.']);
            return;
        }
        $settingsJson = $app->getInput()->post->getRaw('settings', '');
        $settings = json_decode($settingsJson, true);

        if (empty($settings) || !is_array($settings)) {
            $this->sendJson(['success' => false, 'error' => 'No settings provided.']);
            return;
        }

        // Whitelist of allowed settings keys
        $allowed = [
            'aichat_enabled', 'aichat_menu_items', 'aichat_provider',
            'aichat_model', 'aichat_model_openai', 'aichat_model_gemini', 'aichat_model_deepseek',
            'aichat_max_messages', 'aichat_system_prompt', 'aichat_welcome_message',
            'aichat_widget_position', 'aichat_primary_color',
            'aichat_header_title',
                'aichat_contact_url', 'aichat_contact_text', 'aichat_contact_target',
            'aichat_cta_enabled', 'aichat_sources_enabled',
            'aichat_cta_bg_color', 'aichat_cta_text_color',
            'aichat_user_bubble_bg', 'aichat_user_bubble_text', 'aichat_bot_bubble_bg', 'aichat_bot_bubble_text',
            'aichat_cta_max', 'aichat_sources_max',
        ];

        try {
            $db = Factory::getContainer()->get('DatabaseDriver');

            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $paramsArray = json_decode($db->loadResult(), true) ?: [];

            foreach ($settings as $key => $value) {
                if (in_array($key, $allowed)) {
                    $paramsArray[$key] = $value;
                }
            }

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($paramsArray)))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_seaichat'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $db->setQuery($query);
            $db->execute();

            // Clear component params cache
            try {
                $refClass = new \ReflectionClass(\Joomla\CMS\Component\ComponentHelper::class);
                $refProp = $refClass->getProperty('components');
                $refProp->setAccessible(true);
                $components = $refProp->getValue();
                if (isset($components['com_seaichat'])) {
                    unset($components['com_seaichat']);
                    $refProp->setValue(null, $components);
                }
            } catch (\Throwable $e) {}

            $this->sendJson(['success' => true]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
        }
    }

    private function sendJson(array $data): void
    {
        @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        die;
    }
}
