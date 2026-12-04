<?php

/**
 * -------------------------------------------------------------------------
 * ProcessFlow plugin for GLPI
 * Service-catalog process workflows (conditions, approvals, assignments,
 * notifications, tasks, child tickets, auto-close) in the spirit of the
 * SolarWinds Service Desk "Process Workflow" designer.
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

define('PLUGIN_PROCESSFLOW_VERSION', '2.0.1');
define('PLUGIN_PROCESSFLOW_MIN_GLPI', '10.0.0');
define('PLUGIN_PROCESSFLOW_MAX_GLPI', '12.99.99');

// Self-contained autoloader: PluginProcessflowFooBar -> inc/foobar.class.php
// Works whether or not the GLPI core still autoloads legacy inc/ classes.
spl_autoload_register(static function ($class) {
    $prefix = 'PluginProcessflow';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/inc/' . strtolower(substr($class, strlen($prefix))) . '.class.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/**
 * Plugin bootstrap.
 */
function plugin_init_processflow()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['processflow'] = true;

    if (!Plugin::isPluginActive('processflow')) {
        return;
    }

    Plugin::registerClass('PluginProcessflowProfile', ['addtabon' => ['Profile']]);
    Plugin::registerClass('PluginProcessflowInstance', ['addtabon' => ['Ticket']]);

    if (Session::getLoginUserID() && Session::haveRight(PluginProcessflowWorkflow::$rightname, READ)) {
        $PLUGIN_HOOKS['menu_toadd']['processflow'] = ['config' => 'PluginProcessflowWorkflow'];
    }

    // Engine hooks
    $PLUGIN_HOOKS['item_add']['processflow'] = [
        'Ticket'           => 'plugin_processflow_item_add',
    ];
    $PLUGIN_HOOKS['item_update']['processflow'] = [
        'Ticket'           => 'plugin_processflow_item_update',
        'TicketValidation' => 'plugin_processflow_item_update',
        'TicketTask'       => 'plugin_processflow_item_update',
    ];
    $PLUGIN_HOOKS['item_purge']['processflow'] = [
        'Ticket'           => 'plugin_processflow_item_purge',
    ];

    // Static assets. GLPI 11+ serves plugin assets from /public, GLPI 10 from the plugin root.
    $prefix = PluginProcessflowCompat::assetPrefix();
    $PLUGIN_HOOKS['add_css']['processflow']        = [$prefix . 'css/processflow.css'];
    $PLUGIN_HOOKS['add_javascript']['processflow'] = [$prefix . 'js/processflow.js'];
}

function plugin_version_processflow()
{
    return [
        'name'         => 'ProcessFlow – Service Catalog Process Workflows',
        'version'      => PLUGIN_PROCESSFLOW_VERSION,
        'author'       => 'ProcessFlow contributors',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_PROCESSFLOW_MIN_GLPI,
                'max' => PLUGIN_PROCESSFLOW_MAX_GLPI,
            ],
            'php'  => [
                'min' => '7.4',
            ],
        ],
    ];
}

function plugin_processflow_check_prerequisites()
{
    if (version_compare(GLPI_VERSION, PLUGIN_PROCESSFLOW_MIN_GLPI, 'lt')
        || version_compare(GLPI_VERSION, '13.0.0', 'ge')) {
        echo sprintf(
            'This plugin requires GLPI >= %s and < 13.0.0',
            PLUGIN_PROCESSFLOW_MIN_GLPI
        );
        return false;
    }
    return true;
}

function plugin_processflow_check_config($verbose = false)
{
    return true;
}
