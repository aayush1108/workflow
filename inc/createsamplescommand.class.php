<?php

/**
 * Console command: php bin/console plugins:processflow:create-samples
 * Creates one (inactive) workflow from every ProcessFlow template.
 * Discovered by the GLPI console from plugins' inc/*command.class.php files.
 * @license GPLv3+
 */


if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class PluginProcessflowCreatesamplesCommand extends Command
{
    protected function configure()
    {
        $this->setName('plugins:processflow:create-samples');
        $this->setDescription('ProcessFlow: create the sample workflows from all templates (inactive)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!isset($_SESSION['glpiactive_entity'])) {
            $_SESSION['glpiactive_entity'] = 0;
        }
        foreach (PluginProcessflowTemplates::getList() as $key => $label) {
            $id = PluginProcessflowTemplates::create($key);
            $output->writeln(($id ? "<info>created #$id</info>  " : '<error>FAILED</error>  ') . $label);
        }
        return 0;
    }
}
