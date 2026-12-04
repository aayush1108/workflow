<?php

/**
 * ProcessFlow – install / uninstall and GLPI hook callbacks.
 * @license GPLv3+
 */


if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

function plugin_processflow_install()
{
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();
    $engine    = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

    $tables = [];

    $tables['glpi_plugin_processflow_workflows'] = "
        CREATE TABLE `glpi_plugin_processflow_workflows` (
          `id` int {$sign} NOT NULL AUTO_INCREMENT,
          `name` varchar(255) NOT NULL DEFAULT '',
          `comment` text,
          `entities_id` int {$sign} NOT NULL DEFAULT '0',
          `is_recursive` tinyint NOT NULL DEFAULT '1',
          `is_active` tinyint NOT NULL DEFAULT '0',
          `trigger_event` varchar(32) NOT NULL DEFAULT 'create',
          `ticket_type` tinyint NOT NULL DEFAULT '0',
          `itilcategories_id` int {$sign} NOT NULL DEFAULT '0',
          `include_subcategories` tinyint NOT NULL DEFAULT '1',
          `form_ref` varchar(64) NOT NULL DEFAULT '',
          `ranking` int NOT NULL DEFAULT '10',
          `stop_further` tinyint NOT NULL DEFAULT '0',
          `run_once` tinyint NOT NULL DEFAULT '1',
          `conditions_logic` varchar(3) NOT NULL DEFAULT 'AND',
          `date_creation` timestamp NULL DEFAULT NULL,
          `date_mod` timestamp NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `entities_id` (`entities_id`),
          KEY `is_active` (`is_active`),
          KEY `itilcategories_id` (`itilcategories_id`),
          KEY `ranking` (`ranking`)
        ) {$engine}";

    $tables['glpi_plugin_processflow_steps'] = "
        CREATE TABLE `glpi_plugin_processflow_steps` (
          `id` int {$sign} NOT NULL AUTO_INCREMENT,
          `plugin_processflow_workflows_id` int {$sign} NOT NULL DEFAULT '0',
          `rank` int NOT NULL DEFAULT '0',
          `name` varchar(255) NOT NULL DEFAULT '',
          `step_type` varchar(32) NOT NULL DEFAULT 'notify',
          `config` longtext,
          `goto_true` int NOT NULL DEFAULT '0',
          `goto_false` int NOT NULL DEFAULT '0',
          `conditions_logic` varchar(3) NOT NULL DEFAULT 'AND',
          `is_active` tinyint NOT NULL DEFAULT '1',
          `date_creation` timestamp NULL DEFAULT NULL,
          `date_mod` timestamp NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `plugin_processflow_workflows_id` (`plugin_processflow_workflows_id`),
          KEY `rank` (`rank`)
        ) {$engine}";

    $tables['glpi_plugin_processflow_conditions'] = "
        CREATE TABLE `glpi_plugin_processflow_conditions` (
          `id` int {$sign} NOT NULL AUTO_INCREMENT,
          `plugin_processflow_workflows_id` int {$sign} NOT NULL DEFAULT '0',
          `plugin_processflow_steps_id` int {$sign} NOT NULL DEFAULT '0',
          `field` varchar(64) NOT NULL DEFAULT '',
          `operator` varchar(16) NOT NULL DEFAULT 'eq',
          `value` text,
          `rank` int NOT NULL DEFAULT '0',
          PRIMARY KEY (`id`),
          KEY `plugin_processflow_workflows_id` (`plugin_processflow_workflows_id`),
          KEY `plugin_processflow_steps_id` (`plugin_processflow_steps_id`)
        ) {$engine}";

    $tables['glpi_plugin_processflow_instances'] = "
        CREATE TABLE `glpi_plugin_processflow_instances` (
          `id` int {$sign} NOT NULL AUTO_INCREMENT,
          `plugin_processflow_workflows_id` int {$sign} NOT NULL DEFAULT '0',
          `itemtype` varchar(100) NOT NULL DEFAULT 'Ticket',
          `items_id` int {$sign} NOT NULL DEFAULT '0',
          `current_step` int NOT NULL DEFAULT '0',
          `status` varchar(16) NOT NULL DEFAULT 'running',
          `wait_type` varchar(16) NOT NULL DEFAULT '',
          `wait_ref` int NOT NULL DEFAULT '0',
          `wait_until` timestamp NULL DEFAULT NULL,
          `vars` longtext,
          `date_creation` timestamp NULL DEFAULT NULL,
          `date_mod` timestamp NULL DEFAULT NULL,
          `date_end` timestamp NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `item` (`itemtype`, `items_id`),
          KEY `status` (`status`),
          KEY `plugin_processflow_workflows_id` (`plugin_processflow_workflows_id`)
        ) {$engine}";

    $tables['glpi_plugin_processflow_logs'] = "
        CREATE TABLE `glpi_plugin_processflow_logs` (
          `id` int {$sign} NOT NULL AUTO_INCREMENT,
          `plugin_processflow_instances_id` int {$sign} NOT NULL DEFAULT '0',
          `plugin_processflow_steps_id` int {$sign} NOT NULL DEFAULT '0',
          `step_name` varchar(255) NOT NULL DEFAULT '',
          `level` varchar(8) NOT NULL DEFAULT 'info',
          `message` text,
          `date` timestamp NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `plugin_processflow_instances_id` (`plugin_processflow_instances_id`)
        ) {$engine}";

    foreach ($tables as $table => $sql) {
        if (!$DB->tableExists($table)) {
            PluginProcessflowCompat::query($sql);
        }
    }

    // Schema upgrades from earlier versions (additive only, never destructive)
    $columns = [
        'glpi_plugin_processflow_instances' => [
            'vars' => 'longtext',
        ],
    ];
    foreach ($columns as $table => $defs) {
        foreach ($defs as $field => $def) {
            if ($DB->tableExists($table) && !$DB->fieldExists($table, $field)) {
                PluginProcessflowCompat::query("ALTER TABLE `$table` ADD `$field` $def");
            }
        }
    }

    // 2.0 removed external connections: drop the old table (it only held credentials) and right
    if ($DB->tableExists('glpi_plugin_processflow_connections')) {
        PluginProcessflowCompat::query('DROP TABLE `glpi_plugin_processflow_connections`');
    }
    ProfileRight::deleteProfileRights(['plugin_processflow_connection']);
    // steps of types removed in 2.0 are deactivated (kept for reference, never executed)
    if ($DB->tableExists('glpi_plugin_processflow_steps')) {
        $DB->update(
            'glpi_plugin_processflow_steps',
            ['is_active' => 0],
            ['NOT' => ['step_type' => ['condition', 'approval', 'assign', 'task', 'notify', 'close']]]
        );
    }

    // Rights
    PluginProcessflowProfile::installRights();

    // Automatic action (resumes waits, approval time-outs, deferred form detection)
    CronTask::register(
        'PluginProcessflowInstance',
        'processflow',
        5 * MINUTE_TIMESTAMP,
        [
            'comment' => 'ProcessFlow: resume waiting workflow instances',
            'mode'    => CronTask::MODE_EXTERNAL,
            'state'   => CronTask::STATE_WAITING,
        ]
    );

    return true;
}

function plugin_processflow_uninstall()
{
    global $DB;

    foreach (
        [
            'glpi_plugin_processflow_connections',
            'glpi_plugin_processflow_logs',
            'glpi_plugin_processflow_instances',
            'glpi_plugin_processflow_conditions',
            'glpi_plugin_processflow_steps',
            'glpi_plugin_processflow_workflows',
        ] as $table
    ) {
        if ($DB->tableExists($table)) {
            PluginProcessflowCompat::query("DROP TABLE `$table`");
        }
    }

    PluginProcessflowProfile::uninstallRights();
    CronTask::unregister('processflow');

    return true;
}

/* ----------------------------------------------------------------------
 * Item hooks
 * -------------------------------------------------------------------- */

// Hooks run inside GLPI's own saves: they must never throw back into GLPI.
function plugin_processflow_item_add(CommonDBTM $item)
{
    if ($item instanceof Ticket) {
        PluginProcessflowEngine::guard(static fn () => PluginProcessflowEngine::onTicketAdd($item), 'item_add');
    }
}

function plugin_processflow_item_update(CommonDBTM $item)
{
    PluginProcessflowEngine::guard(static function () use ($item) {
        if ($item instanceof TicketValidation) {
            PluginProcessflowEngine::onValidationUpdate($item);
        } elseif ($item instanceof TicketTask) {
            PluginProcessflowEngine::onTaskUpdate($item);
        } elseif ($item instanceof Ticket) {
            PluginProcessflowEngine::onTicketUpdate($item);
        }
    }, 'item_update');
}

function plugin_processflow_item_purge(CommonDBTM $item)
{
    if ($item instanceof Ticket) {
        PluginProcessflowEngine::guard(static fn () => PluginProcessflowInstance::purgeForItem('Ticket', $item->getID()), 'item_purge');
    }
}
