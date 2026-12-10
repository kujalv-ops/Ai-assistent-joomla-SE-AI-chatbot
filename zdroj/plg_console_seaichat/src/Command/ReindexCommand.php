<?php

/**
 * @package     Joomla
 * @subpackage  plg_console_seaichat
 *
 * @copyright   (C) 2026 SE Extensions
 * Modified 2026-12-03 for SE AI Chatbot Local.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace SolarEclipse\Plugin\Console\SeAiChat\Command;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * php cli/joomla.php seaichat:reindex [--source=ID ...] [--list]
 */
final class ReindexCommand extends AbstractCommand
{
    protected static $defaultName = 'seaichat:reindex';

    protected function configure(): void
    {
        $this->setDescription('Reindex the SE AI Chatbot knowledge base');
        $this->addOption('source', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only reindex this source ID (repeatable)');
        $this->addOption('list', 'l', InputOption::VALUE_NONE, 'List knowledge base sources and exit');
        $this->setHelp(
            "Reindexes every published SE AI Chatbot knowledge base source.\n\n"
            . "Example cron job (every night at 2am):\n"
            . "  0 2 * * * php /path/to/joomla/cli/joomla.php seaichat:reindex --no-interaction >/dev/null 2>&1\n\n"
        );
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!ComponentHelper::isEnabled('com_seaichat')) {
            $io->error('SE AI Chatbot (com_seaichat) is not installed or not enabled.');
            return 1;
        }

        $helper = '\\SolarEclipse\\Component\\SeAiChat\\Administrator\\Helper\\ReindexHelper';
        if (!class_exists($helper)) {
            $io->error('SE AI Chatbot helper classes not found. Reinstall SE AI Chatbot 3.8.0 or later.');
            return 1;
        }

        if ($input->getOption('list')) {
            return $this->listSources($io);
        }

        $io->title('SE AI Chatbot — knowledge base reindex');

        $verbose = $output->isVerbose();
        $result  = $helper::runAll([
            'sourceIds' => (array) $input->getOption('source'),
            'logger'    => static function (string $message, string $level) use ($io, $verbose): void {
                if ($level === 'warning') {
                    $io->warning($message);
                } elseif ($verbose) {
                    $io->writeln($message);
                }
            },
        ]);

        if ($result['locked']) {
            $io->warning('Another reindex is already running. Nothing done.');
            return 0;
        }

        if ($result['sources_total'] === 0) {
            $io->warning('No published knowledge base sources found.');
            return 0;
        }

        foreach ($result['warnings'] as $w) {
            $io->writeln('<comment>' . $w . '</comment>');
        }

        $summary = sprintf(
            '%d of %d sources indexed (%d skipped) — %d pages, %d chunks in %.1fs.',
            $result['sources_ok'],
            $result['sources_total'],
            $result['skipped'],
            $result['pages'],
            $result['chunks'],
            $result['seconds']
        );

        if (!empty($result['errors'])) {
            $io->error(array_merge([$summary], $result['errors']));
            return 1;
        }

        $io->success($summary);

        return 0;
    }

    private function listSources(SymfonyStyle $io): int
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $q  = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'source_type', 'published', 'crawl_status', 'page_count', 'chunk_count', 'last_crawled']))
            ->from($db->quoteName('#__seaichat_kb_sources'))
            ->order($db->quoteName('id') . ' ASC');
        $db->setQuery($q);

        $rows = [];
        foreach ($db->loadObjectList() ?: [] as $r) {
            $rows[] = [
                $r->id,
                $r->title,
                $r->source_type,
                $r->published ? 'yes' : 'no',
                $r->crawl_status,
                $r->page_count,
                $r->chunk_count,
                $r->last_crawled ?: '-',
            ];
        }

        $io->table(['ID', 'Title', 'Type', 'Published', 'Status', 'Pages', 'Chunks', 'Last indexed'], $rows);

        return 0;
    }
}
