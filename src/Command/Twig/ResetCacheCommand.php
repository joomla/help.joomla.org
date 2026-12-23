<?php

/**
 * Joomla! Help Site
 *
 * @copyright  Copyright (C) 2016 - 2017 Open Source Matters, Inc. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 *
 * Portions of this code are derived from the previous help screen proxy component,
 * please see https://github.com/joomla-projects/help-proxy for attribution
 */

namespace Joomla\Help\Command\Twig;

use Joomla\Console\Command\AbstractCommand;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;
use Joomla\Registry\Registry;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Twig\Environment;
use Twig\Error\Error as TwigError;

/**
 * Twig cache reset command
 */
class ResetCacheCommand extends AbstractCommand
{
    /**
     * The default command name
     *
     * @var  string|null
     */
    protected static $defaultName = 'twig:reset-cache';

    /**
     * The Twig environment
     *
     * @var  Environment
     */
    private $twig;

    /**
     * The application configuration registry
     *
     * @var  Registry
     */
    private $config;

    /**
     * Instantiate the command.
     *
     * @param   Environment  $twig    The Twig environment
     * @param   Registry     $config  The application configuration registry
     */
    public function __construct(Environment $twig, Registry $config)
    {
        $this->twig   = $twig;
        $this->config = $config;

        parent::__construct();
    }

    /**
     * Internal function to execute the command.
     *
     * @param   InputInterface   $input   The input to inject into the command.
     * @param   OutputInterface  $output  The output to inject into the command.
     *
     * @return  integer  The command exit code
     */
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);

        $symfonyStyle->title('Reset Twig Cache');

        // Check if caching is enabled, Twig doesn't use the cache in debug mode
        if ($this->config->get('template.cache.enabled', false) === false || $this->config->get('template.debug', false) !== false) {
            $symfonyStyle->comment('Twig caching is disabled.');

            return 0;
        }

        $symfonyStyle->comment('Resetting Twig cache.');

        $twigCache = $this->config->get('template.cache.path', '');

        // First remove the existing cache files
        if (is_dir(JPATH_ROOT . '/' . $twigCache)) {
            foreach (Folder::folders(JPATH_ROOT . '/' . $twigCache) as $folder) {
                Folder::delete(JPATH_ROOT . '/' . $twigCache . '/' . $folder);
            }
        }

        // Now get a list of all the templates; the paths use the system's directory separator
        $templatesPath = Path::clean(JPATH_ROOT . '/templates', '/') . '/';
        $files         = Folder::files(JPATH_ROOT . '/templates', '.twig', true, true);

        // Load each template now
        $engine       = $this->twig;
        $errorFiles   = [];

        foreach ($files as $file) {
            $template = substr(Path::clean($file, '/'), \strlen($templatesPath));

            try {
                $engine->load($template);
            } catch (TwigError $e) {
                $errorFiles[] = $file;
            }
        }

        if (\count($errorFiles)) {
            $symfonyStyle->error('The following Twig resources failed to cache: ' . implode(', ', $errorFiles));

            return 1;
        }

        $symfonyStyle->success('The cached Twig resources were successfully created.');

        return 0;
    }

    /**
     * Configures the current command.
     *
     * @return  void
     */
    protected function configure(): void
    {
        $this->setDescription('Resets the Twig template cache');
    }
}
