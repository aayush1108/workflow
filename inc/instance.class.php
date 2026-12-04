<?php

/**
 * A running (or finished) workflow on a ticket, with its execution log.
 * Also provides the "Process workflow" tab on tickets and the automatic action.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Logic of PluginProcessflowInstance. The concrete class (end of file) only declares the GLPI
 * properties, typed or untyped depending on the GLPI version (GLPI 12 types them).
 */
abstract class PluginProcessflowInstanceBase extends CommonDBTM
{

    public const STATUS_PENDING_FORM = 'pending_form';
    public const STATUS_RUNNING      = 'running';
    public const STATUS_WAITING      = 'waiting';
    public const STATUS_COMPLETED    = 'completed';
    public const STATUS_FAILED       = 'failed';
    public const STATUS_CANCELLED    = 'cancelled';

    public static function getTypeName($nb = 0)
    {
        return _n('Workflow execution', 'Workflow executions', $nb, 'processflow');
    }

    public static function getStatuses(): array
    {
        return [
            self::STATUS_PENDING_FORM => [__('Waiting for form link', 'processflow'), 'gray'],
            self::STATUS_RUNNING      => [__('Running', 'processflow'), 'blue'],
            self::STATUS_WAITING      => [__('Waiting', 'processflow'), 'amber'],
            self::STATUS_COMPLETED    => [__('Completed', 'processflow'), 'green'],
            self::STATUS_FAILED       => [__('Failed', 'processflow'), 'red'],
            self::STATUS_CANCELLED    => [__('Cancelled', 'processflow'), 'gray'],
        ];
    }

    public static function badge(string $status): string
    {
        [$label, $color] = self::getStatuses()[$status] ?? [$status, 'gray'];
        return "<span class='pf-badge pf-badge-$color'>" . PluginProcessflowCompat::e($label) . "</span>";
    }

    /* --------------------------------------------------------------
     * Persistence helpers (direct DB access: no rights check, used by the engine)
     * ------------------------------------------------------------ */

    public static function create(int $wid, string $itemtype, int $items_id, string $status = self::STATUS_RUNNING): int
    {
        global $DB;
        $now = PluginProcessflowCompat::now();
        $DB->insert(self::getTable(), PluginProcessflowCompat::toDb([
            'plugin_processflow_workflows_id' => $wid,
            'itemtype'      => $itemtype,
            'items_id'      => $items_id,
            'status'        => $status,
            'current_step'  => 0,
            'vars'          => '{}',
            'date_creation' => $now,
            'date_mod'      => $now,
        ]));
        return (int) $DB->insertId();
    }

    public static function getRow(int $id): ?array
    {
        global $DB;
        $it = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]]);
        return count($it) ? $it->current() : null;
    }

    public static function patch(int $id, array $fields): void
    {
        global $DB;
        $fields['date_mod'] = PluginProcessflowCompat::now();
        $DB->update(self::getTable(), PluginProcessflowCompat::toDb($fields), ['id' => $id]);
    }

    public static function deleteRow(int $id): void
    {
        global $DB;
        $DB->delete('glpi_plugin_processflow_logs', ['plugin_processflow_instances_id' => $id]);
        $DB->delete(self::getTable(), ['id' => $id]);
    }

    public static function finish(int $id, string $status, string $message = ''): void
    {
        if ($message) {
            self::log($id, 0, '', $status === self::STATUS_FAILED ? 'error' : 'success', $message);
        }
        self::patch($id, ['status' => $status, 'date_end' => PluginProcessflowCompat::now(), 'wait_type' => '', 'wait_until' => null]);
    }

    public static function log(int $iid, int $steps_id, string $step_name, string $level, string $message): void
    {
        global $DB;
        if (!in_array($level, ['info', 'success', 'warning', 'error'], true)) {
            $level = 'info';
        }
        $DB->insert('glpi_plugin_processflow_logs', PluginProcessflowCompat::toDb([
            'plugin_processflow_instances_id' => $iid,
            'plugin_processflow_steps_id'     => max(0, $steps_id),
            'step_name' => PluginProcessflowCompat::limit(PluginProcessflowCompat::fromDb($step_name), 255),
            'level'     => $level,
            'message'   => PluginProcessflowCompat::limit($message, 2000),
            'date'      => PluginProcessflowCompat::now(),
        ]));
    }

    public static function getVars(int $iid): array
    {
        $row = self::getRow($iid);
        $v   = json_decode((string) PluginProcessflowCompat::fromDb((string) ($row['vars'] ?? '')), true, 32);
        return is_array($v) ? $v : [];
    }

    public static function getVar(int $iid, string $key)
    {
        return self::getVars($iid)[$key] ?? null;
    }

    public static function setVar(int $iid, string $key, $value): void
    {
        if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $key)) {
            return;
        }
        if (is_string($value)) {
            $value = PluginProcessflowCompat::limit($value, 4000);
        }
        $v       = self::getVars($iid);
        $v[$key] = $value;
        if (count($v) > 200) {
            return; // hard cap: protects the row from unbounded growth
        }
        self::patch($iid, ['vars' => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    public static function addValidationRef(int $iid, int $vid): void
    {
        $refs   = (array) (self::getVar($iid, 'validations') ?? []);
        $refs[] = $vid;
        self::setVar($iid, 'validations', array_values(array_unique($refs)));
    }

    public static function exists(int $wid, string $itemtype, int $items_id): bool
    {
        return countElementsInTable(self::getTable(), [
            'plugin_processflow_workflows_id' => $wid,
            'itemtype' => $itemtype,
            'items_id' => $items_id,
            'NOT'      => ['status' => self::STATUS_PENDING_FORM],
        ]) > 0;
    }

    public static function isRunning(int $wid, string $itemtype, int $items_id): bool
    {
        return countElementsInTable(self::getTable(), [
            'plugin_processflow_workflows_id' => $wid,
            'itemtype' => $itemtype,
            'items_id' => $items_id,
            'status'   => [self::STATUS_RUNNING, self::STATUS_WAITING, self::STATUS_PENDING_FORM],
        ]) > 0;
    }

    public static function getWaiting(string $itemtype, int $items_id, string $wait_type): array
    {
        global $DB;
        return iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['itemtype' => $itemtype, 'items_id' => $items_id, 'status' => self::STATUS_WAITING, 'wait_type' => $wait_type],
        ]), false);
    }

    public static function getWaitingOnValidation(int $vid, int $tickets_id): array
    {
        $out = [];
        foreach (self::getWaiting('Ticket', $tickets_id, 'approval') as $row) {
            $vars = json_decode((string) PluginProcessflowCompat::fromDb((string) $row['vars']), true, 32);
            $refs = (is_array($vars) ? ($vars['validations'] ?? null) : null) ?? [(int) $row['wait_ref']];
            if (in_array($vid, array_map('intval', (array) $refs), true)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    public static function purgeForItem(string $itemtype, int $items_id): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => self::getTable(), 'WHERE' => ['itemtype' => $itemtype, 'items_id' => $items_id]]) as $r) {
            self::deleteRow((int) $r['id']);
        }
    }

    public static function getLogs(int $iid): array
    {
        global $DB;
        return iterator_to_array($DB->request([
            'FROM'  => 'glpi_plugin_processflow_logs',
            'WHERE' => ['plugin_processflow_instances_id' => $iid],
            'ORDER' => ['date ASC', 'id ASC'],
        ]), false);
    }

    /* --------------------------------------------------------------
     * Automatic action
     * ------------------------------------------------------------ */

    public static function cronInfo($name)
    {
        return ['description' => __('ProcessFlow: resume waiting workflows, approval time-outs and form detection', 'processflow')];
    }

    public static function cronProcessflow($task)
    {
        global $DB;
        $now  = PluginProcessflowCompat::now();
        $done = 0;

        // Delays and approval time-outs
        foreach ($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'status' => self::STATUS_WAITING,
                'wait_type' => ['delay', 'approval'],
                'NOT' => ['wait_until' => null],
                'wait_until' => ['<=', $now],
            ],
            'LIMIT' => 200,
        ]) as $row) {
            if ($row['wait_type'] === 'delay') {
                PluginProcessflowEngine::resume((int) $row['id'], true, __('Delay elapsed', 'processflow'));
            } else {
                PluginProcessflowEngine::resume((int) $row['id'], false, __('Approval timed out', 'processflow'));
            }
            $done++;
        }

        // Status waits (in case the status was changed by something not triggering hooks)
        foreach ($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['status' => self::STATUS_WAITING, 'wait_type' => 'status', 'itemtype' => 'Ticket'],
            'LIMIT' => 500,
        ]) as $row) {
            $t = new Ticket();
            if ($t->getFromDB($row['items_id']) && (int) $t->fields['status'] === (int) $row['wait_ref']) {
                PluginProcessflowEngine::resume((int) $row['id'], true, __('Expected status reached', 'processflow'));
                $done++;
            }
        }

        // Deferred form detection (give up after 30 minutes)
        $limit = date('Y-m-d H:i:s', strtotime($now) - 1800);
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['status' => self::STATUS_PENDING_FORM], 'LIMIT' => 200]) as $row) {
            PluginProcessflowEngine::checkPendingForm((int) $row['id'], $row['date_creation'] < $limit);
            $done++;
        }

        $task->addVolume($done);
        return $done ? 1 : 0;
    }

    /* --------------------------------------------------------------
     * Tabs (Ticket + Workflow)
     * ------------------------------------------------------------ */

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Ticket && $item->getID()) {
            if (!Session::haveRight(static::$rightname, READ) && !Session::haveRight('ticket', UPDATE)) {
                return '';
            }
            $n = countElementsInTable(self::getTable(), ['itemtype' => 'Ticket', 'items_id' => $item->getID(), 'NOT' => ['status' => self::STATUS_PENDING_FORM]]);
            return self::createTabEntry(__('Process workflow', 'processflow'), $n);
        }
        if ($item instanceof PluginProcessflowWorkflow && $item->getID()) {
            $n = countElementsInTable(self::getTable(), ['plugin_processflow_workflows_id' => $item->getID()]);
            return self::createTabEntry(__('Executions', 'processflow'), $n);
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        PluginProcessflowCompat::safe(static function () use ($item, $tabnum, $withtemplate) {
            static::renderTab($item, $tabnum, $withtemplate);
        }, 'process tab');
        return true;
    }

    protected static function renderTab(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Ticket) {
            self::showForTicket($item);
        } elseif ($item instanceof PluginProcessflowWorkflow) {
            self::showForWorkflow($item);
        }
        return true;
    }

    public static function showForWorkflow(PluginProcessflowWorkflow $wf): void
    {
        global $DB;
        $e = [PluginProcessflowCompat::class, 'e'];
        echo "<table class='tab_cadre_fixehov'><tr><th>ID</th><th>" . Ticket::getTypeName(1) . "</th><th>" . __('Status') . "</th><th>" . __('Current step', 'processflow') . "</th><th>" . __('Started', 'processflow') . "</th><th>" . __('Ended', 'processflow') . "</th></tr>";
        $steps = PluginProcessflowStep::getOrdered($wf->getID());
        $rows  = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['plugin_processflow_workflows_id' => $wf->getID()],
            'ORDER' => 'id DESC',
            'LIMIT' => 100,
        ]);
        foreach ($rows as $r) {
            $t   = new Ticket();
            $lnk = $t->getFromDB($r['items_id']) ? $t->getLink() : '#' . (int) $r['items_id'];
            echo "<tr class='tab_bg_1'><td>{$r['id']}</td><td>$lnk</td><td>" . self::badge($r['status']) . "</td><td>" . $e($steps[$r['current_step']]['name'] ?? '-') . "</td><td>" . Html::convDateTime($r['date_creation']) . "</td><td>" . Html::convDateTime($r['date_end']) . "</td></tr>";
        }
        if (!count($rows)) {
            echo "<tr class='tab_bg_1'><td colspan='6' class='center'>" . __('No execution yet', 'processflow') . "</td></tr>";
        }
        echo "</table>";
    }

    /** Per-step execution state from the logs: [sid => ['state'=>…, 'date'=>…, 'msg'=>…]] */
    private static function stepStates(array $r, array $logs): array
    {
        $out = [];
        foreach ($logs as $l) {
            $sid = (int) $l['plugin_processflow_steps_id'];
            if (!$sid) {
                continue;
            }
            $state = ['success' => 'done', 'warning' => 'done', 'error' => 'error', 'info' => 'done'][$l['level']] ?? 'done';
            $out[$sid] = ['state' => $state, 'date' => $l['date'], 'msg' => $l['message'], 'level' => $l['level']];
        }
        $cur = (int) $r['current_step'];
        if ($cur > 0 && in_array($r['status'], [self::STATUS_WAITING, self::STATUS_RUNNING], true)) {
            $out[$cur] = ['state' => 'current', 'date' => $out[$cur]['date'] ?? null, 'msg' => $out[$cur]['msg'] ?? '', 'level' => 'info'];
        }
        return $out;
    }

    public static function showForTicket(Ticket $ticket): void
    {
        global $DB;
        $e       = [PluginProcessflowCompat::class, 'e'];
        $canRun  = Session::haveRight(static::$rightname, UPDATE) || Session::haveRight('ticket', UPDATE);
        $manual  = PluginProcessflowWorkflow::getManualFor($ticket);
        $action  = PluginProcessflowCompat::frontUrl('instance.form.php');

        if ($canRun && $manual) {
            echo "<form method='post' action='" . $e($action) . "' class='pf-manual'>";
            echo Html::hidden('tickets_id', ['value' => $ticket->getID()]);
            echo "<i class='ti ti-player-play'></i> " . __('Start a process on this ticket', 'processflow') . " ";
            Dropdown::showFromArray('plugin_processflow_workflows_id', $manual);
            echo " <button type='submit' name='start' class='btn btn-primary btn-sm'>" . __('Start', 'processflow') . "</button>";
            Html::closeForm();
        }

        $rows = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket->getID(), 'NOT' => ['status' => self::STATUS_PENDING_FORM]],
            'ORDER' => 'id DESC',
        ]);
        if (!count($rows)) {
            echo "<div class='center pf-empty'>" . __('No process has run on this ticket', 'processflow') . "</div>";
            return;
        }
        $types = PluginProcessflowStep::getStepTypes();
        foreach ($rows as $r) {
            $iid   = (int) $r['id'];
            $wf    = new PluginProcessflowWorkflow();
            $wf->getFromDB($r['plugin_processflow_workflows_id']);
            $steps = PluginProcessflowStep::getOrdered((int) $r['plugin_processflow_workflows_id']);
            $logs  = self::getLogs($iid);
            $st    = self::stepStates($r, $logs);
            $vars  = self::getVars($iid);
            $live  = in_array($r['status'], [self::STATUS_RUNNING, self::STATUS_WAITING], true);

            echo "<div class='pf-run'>";
            echo "<div class='pf-run-head'><div class='pf-run-status pf-rs-" . $e($r['status']) . "'><span class='pf-ring'></span>"
                . $e(self::getStatuses()[$r['status']][0] ?? $r['status']) . " · <strong>" . $e($wf->fields['name'] ?? '?') . "</strong>"
                . " <span class='text-muted small'>" . sprintf(__('started %s', 'processflow'), Html::convDateTime($r['date_creation'])) . "</span></div>";
            if ($canRun && $live) {
                echo "<form method='post' action='" . $e($action) . "'>" . Html::hidden('id', ['value' => $iid]);
                echo "<button type='submit' name='cancel' class='btn btn-primary btn-sm'>" . __('Stop process', 'processflow') . "</button>";
                Html::closeForm();
            }
            echo "</div>";

            $card = function (int $sid) use ($steps, $types, $st, $vars, $e, $canRun, $action, $iid, $r, $ticket) {
                $s     = $steps[$sid];
                $t     = $types[$s['step_type']] ?? ['?', 'ti ti-help', 'gray'];
                $state = $st[$sid]['state'] ?? 'todo';
                $cfg   = PluginProcessflowStep::decodeConfig($s);
                $gated = $s['step_type'] === 'task' && !empty($cfg['wait_done']);

                // who: the real task assignee once the task exists
                $who = PluginProcessflowStep::assigneeLabel($s);
                if (!empty($vars['task.' . $sid])) {
                    $task = new TicketTask();
                    if ($task->getFromDB((int) $vars['task.' . $sid])) {
                        $names = [];
                        if ($task->fields['users_id_tech']) {
                            $names[] = getUserName((int) $task->fields['users_id_tech']);
                        }
                        if ($task->fields['groups_id_tech']) {
                            $names[] = Dropdown::getDropdownName('glpi_groups', (int) $task->fields['groups_id_tech']);
                        }
                        $who = $names ? implode(', ', $names) : $who;
                    }
                }
                $desc = PluginProcessflowTree::describe($s);
                if ($state !== 'todo' && $desc !== '') {
                    $desc = PluginProcessflowEngine::render($desc, $ticket, $iid);
                }

                $h = "<div class='pf-card pf-st-$state'>";
                $h .= "<div class='pf-card-title'>";
                if ($state === 'current' && $gated && $canRun && $r['wait_type'] === 'task') {
                    $h .= "<form method='post' action='" . $e($action) . "' class='pf-check'>" . Html::hidden('id', ['value' => $iid])
                        . "<button type='submit' name='decide_pass' class='pf-checkbox' title='" . $e(__('Mark as completed', 'processflow')) . "'></button>";
                    $h .= "<span>" . $e($s['name']) . "</span>";
                    $h .= "<span class='pf-check-extra'><input type='text' name='comment' class='pf-check-comment' placeholder='" . $e(__('comment (optional)', 'processflow')) . "'>";
                    $h .= "<button type='submit' name='decide_fail' class='pf-fail-link'>" . __('Mark failed', 'processflow') . "</button></span>";
                    $h .= Html::closeForm(false);
                } else {
                    $mark = $state === 'done' ? "<i class='ti ti-check pf-tick'></i>" : ($state === 'error' ? "<i class='ti ti-x pf-cross'></i>" : ($state === 'current' ? "<span class='pf-spin'></span>" : "<span class='pf-bullet'></span>"));
                    $h .= $mark . "<span>" . $e($s['name']) . "</span>";
                }
                $h .= "</div>";
                if ($desc !== '') {
                    $h .= "<div class='pf-card-desc'>" . nl2br($e($desc)) . "</div>";
                }
                if ($who !== '') {
                    $h .= "<div class='pf-card-meta'>" . __('Assigned to:', 'processflow') . ' ' . ($state === 'todo' ? '' : PluginProcessflowTree::avatar($who) . ' ') . $e($who) . "</div>";
                }
                if ($state === 'done' && !empty($st[$sid]['date'])) {
                    $h .= "<div class='pf-card-done'>" . sprintf(__('Completed %s', 'processflow'), Html::convDateTime($st[$sid]['date']))
                        . ($st[$sid]['msg'] ? ' — ' . $e($st[$sid]['msg']) : '') . "</div>";
                } elseif ($state === 'current' && $st[$sid]['msg']) {
                    $h .= "<div class='pf-card-done'>" . $e($st[$sid]['msg']) . "</div>";
                } elseif ($state === 'error') {
                    $h .= "<div class='pf-card-done pf-log-error'>" . $e($st[$sid]['msg'] ?? '') . "</div>";
                }
                return $h . "</div>";
            };
            $laneState = function (array $lane) use ($st) {
                $first = PluginProcessflowTree::firstId($lane);
                if (!$first) {
                    return '';
                }
                return isset($st[$first]) ? 'taken' : 'skipped';
            };
            $header = function (int $sid) use ($steps, $st, $e) {
                $s = $steps[$sid];
                $state = $st[$sid]['state'] ?? 'todo';
                return "<div class='pf-cond-head pf-st-$state'><span class='pf-chip'>" . $e(PluginProcessflowTree::chip($s['step_type'])) . "</span> <span class='pf-cond-name'>" . $e($s['name']) . "</span>"
                    . (!empty($st[$sid]['msg']) ? "<div class='pf-cond-rules'>" . $e($st[$sid]['msg']) . "</div>" : '') . "</div>";
            };

            $tree = PluginProcessflowTree::build($steps);
            echo "<div class='pf-process pf-process-run'>";
            echo PluginProcessflowTree::render($tree['nodes'], $steps, $card, $laneState, $header);
            echo "</div>";

            echo "<details class='pf-history'><summary>" . sprintf(__('Execution log (%d)', 'processflow'), count($logs)) . "</summary>";
            echo "<table class='tab_cadre_fixehov pf-log'><tr><th>" . __('Date') . "</th><th>" . PluginProcessflowStep::getTypeName(1) . "</th><th>" . __('Result', 'processflow') . "</th></tr>";
            foreach (array_reverse($logs) as $l) {
                echo "<tr class='tab_bg_1'><td class='nowrap'>" . Html::convDateTime($l['date']) . "</td><td>" . $e($l['step_name'] ?: '—') . "</td><td><span class='pf-log-" . $e($l['level']) . "'>" . $e($l['message']) . "</span></td></tr>";
            }
            echo "</table></details></div>";
        }
    }
}

if (PluginProcessflowCompat::typedProperties()) {
    class PluginProcessflowInstance extends PluginProcessflowInstanceBase
    {
        public static string $rightname = 'plugin_processflow_workflow';
    }
} else {
    class PluginProcessflowInstance extends PluginProcessflowInstanceBase
    {
        public static $rightname = 'plugin_processflow_workflow';
    }
}
