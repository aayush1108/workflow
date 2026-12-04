<?php

/**
 * Workflow execution engine.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginProcessflowEngine
{
    /** Re-entrance guard: updates made by the engine must not re-trigger workflows. */
    private static $executing = 0;

    private const MAX_HOPS = 200;

    /** add()/update() wrappers: plain text in, version-correct sanitization applied. */
    private static function dbAdd(CommonDBTM $item, array $input)
    {
        return $item->add(PluginProcessflowCompat::toDb($input));
    }

    private static function dbUpdate(CommonDBTM $item, array $input): bool
    {
        return (bool) $item->update(PluginProcessflowCompat::toDb($input));
    }

    /* --------------------------------------------------------------
     * Entry points (hooks / cron / manual)
     * ------------------------------------------------------------ */

    /** @var int[] tickets created during this request, processed after the response */
    private static array $queued = [];

    /**
     * Ticket creation must never be slowed down or broken by a workflow: GLPI 11
     * creates form tickets inside a DB transaction and any exception there turns into
     * "Failed to create ticket". So here we only remember the ID; workflows are
     * evaluated once GLPI has committed and answered (see runQueued()).
     */
    public static function onTicketAdd(Ticket $item): void
    {
        $id = (int) $item->getID();
        if ($id <= 0 || self::$executing) {
            return;
        }
        if (self::$queued === []) {
            register_shutdown_function([self::class, 'runQueued']);
        }
        self::$queued[$id] = $id;
    }

    /** @internal shutdown callback */
    public static function runQueued(): void
    {
        $ids = self::$queued;
        self::$queued = [];
        foreach ($ids as $id) {
            self::guard(static function () use ($id) {
                $ticket = new Ticket();
                if ($ticket->getFromDB($id)) {   // false when GLPI rolled the creation back
                    self::dispatch($ticket, PluginProcessflowWorkflow::TRIGGER_CREATE);
                }
            }, 'ticket #' . $id);
        }
    }

    /** Runs $fn and swallows anything it throws – the plugin must never break GLPI. */
    public static function guard(callable $fn, string $context = ''): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log(sprintf('[processflow] %s: %s in %s:%d', $context, $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    public static function onTicketUpdate(Ticket $item): void
    {
        if (self::$executing) {
            return;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($item->getID())) {
            return;
        }
        // Resume "wait until status" instances
        foreach (PluginProcessflowInstance::getWaiting('Ticket', $ticket->getID(), 'status') as $inst) {
            if ((int) $ticket->fields['status'] === (int) $inst['wait_ref']) {
                self::resume((int) $inst['id'], true, __('Expected status reached', 'processflow'));
            }
        }
        if (!empty($item->updates)) {
            self::dispatch($ticket, PluginProcessflowWorkflow::TRIGGER_UPDATE);
        }
    }

    public static function onValidationUpdate(TicketValidation $validation): void
    {
        $status = (int) ($validation->fields['status'] ?? 0);
        if (!in_array($status, [CommonITILValidation::ACCEPTED, CommonITILValidation::REFUSED], true)) {
            return;
        }
        foreach (PluginProcessflowInstance::getWaitingOnValidation((int) $validation->getID(), (int) $validation->fields['tickets_id']) as $inst) {
            $comment = trim(strip_tags((string) ($validation->fields['comment_validation'] ?? '')));
            PluginProcessflowInstance::setVar((int) $inst['id'], 'approval.comment', $comment);
            self::resume(
                (int) $inst['id'],
                $status === CommonITILValidation::ACCEPTED,
                $status === CommonITILValidation::ACCEPTED
                    ? sprintf(__('Approved by %s', 'processflow'), getUserName((int) Session::getLoginUserID()))
                    : sprintf(__('Refused by %s', 'processflow'), getUserName((int) Session::getLoginUserID()))
            );
        }
    }

    public static function onTaskUpdate(TicketTask $task): void
    {
        if ((int) ($task->fields['state'] ?? 0) !== Planning::DONE) {
            return;
        }
        foreach (PluginProcessflowInstance::getWaiting('Ticket', (int) $task->fields['tickets_id'], 'task') as $inst) {
            if ((int) $inst['wait_ref'] === (int) $task->getID()) {
                self::resume((int) $inst['id'], true, sprintf(__('Task done by %s', 'processflow'), getUserName((int) Session::getLoginUserID())));
            }
        }
    }

    /**
     * Passed / Failed decision taken from the ticket tab on a gated step.
     */
    public static function decide(int $iid, bool $passed, string $comment = ''): void
    {
        $inst = PluginProcessflowInstance::getRow($iid);
        if (!$inst || $inst['status'] !== PluginProcessflowInstance::STATUS_WAITING || $inst['wait_type'] !== 'task') {
            return;
        }
        PluginProcessflowInstance::setVar($iid, 'step.comment', $comment);
        $who = getUserName((int) Session::getLoginUserID());
        $msg = $passed ? sprintf(__('Marked passed by %s', 'processflow'), $who) : sprintf(__('Marked failed by %s', 'processflow'), $who);
        if ($comment !== '') {
            $msg .= ' – ' . $comment;
        }
        $taskId = (int) $inst['wait_ref'];
        self::resume($iid, $passed, $msg);

        // close the underlying task so it does not stay in the technicians' to-do list
        $task = new TicketTask();
        if ($taskId && $task->getFromDB($taskId) && (int) $task->fields['state'] !== Planning::DONE) {
            self::$executing++;
            try {
                self::dbUpdate($task, ['id' => $taskId, 'state' => Planning::DONE,
                    'content' => PluginProcessflowCompat::fromDb((string) $task->fields['content']) . '<p><strong>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</strong></p>']);
            } finally {
                self::$executing--;
            }
        }
    }

    public static function dispatch(Ticket $ticket, string $trigger): void
    {
        foreach (PluginProcessflowWorkflow::getCandidates($ticket, $trigger) as $wf) {
            if ($wf['trigger_event'] === PluginProcessflowWorkflow::TRIGGER_FORM
                && $trigger !== PluginProcessflowWorkflow::TRIGGER_CREATE) {
                continue;
            }
            if ($wf['run_once'] && PluginProcessflowInstance::exists((int) $wf['id'], 'Ticket', $ticket->getID())) {
                continue;
            }
            if ($trigger === PluginProcessflowWorkflow::TRIGGER_UPDATE
                && PluginProcessflowInstance::isRunning((int) $wf['id'], 'Ticket', $ticket->getID())) {
                continue;
            }
            $scope = PluginProcessflowWorkflow::scopeMatches($wf, $ticket);
            if ($scope === null) {
                // Ticket probably comes from a form that links itself after creation:
                // park it, a shutdown callback + the cron will retry the detection.
                $iid = PluginProcessflowInstance::create((int) $wf['id'], 'Ticket', $ticket->getID(), PluginProcessflowInstance::STATUS_PENDING_FORM);
                self::deferFormCheck($iid);
                continue;
            }
            if (!$scope) {
                continue;
            }
            $conds = PluginProcessflowCondition::getFor((int) $wf['id'], 0);
            if (!PluginProcessflowCondition::evaluateSet($conds, $wf['conditions_logic'] ?: 'AND', $ticket)) {
                continue;
            }
            self::start((int) $wf['id'], $ticket);
            if ($wf['stop_further']) {
                break;
            }
        }
    }

    public static function start(int $workflows_id, Ticket $ticket, int $existing_instance = 0): int
    {
        $iid = $existing_instance ?: PluginProcessflowInstance::create($workflows_id, 'Ticket', $ticket->getID());
        if ($existing_instance) {
            PluginProcessflowInstance::patch($iid, ['status' => PluginProcessflowInstance::STATUS_RUNNING, 'current_step' => 0]);
        }
        PluginProcessflowInstance::log($iid, 0, '', 'info', __('Workflow started', 'processflow'));
        self::run($iid);
        return $iid;
    }

    private static function deferFormCheck(int $iid): void
    {
        register_shutdown_function(static function () use ($iid) {
            self::guard(static fn () => self::checkPendingForm($iid), 'pending form #' . $iid); // the cron retries
        });
    }

    public static function checkPendingForm(int $iid, bool $final = false): void
    {
        $inst = PluginProcessflowInstance::getRow($iid);
        if (!$inst || $inst['status'] !== PluginProcessflowInstance::STATUS_PENDING_FORM) {
            return;
        }
        $ticket = new Ticket();
        $wf     = new PluginProcessflowWorkflow();
        if (!$ticket->getFromDB($inst['items_id']) || !$wf->getFromDB($inst['plugin_processflow_workflows_id'])) {
            PluginProcessflowInstance::patch($iid, ['status' => PluginProcessflowInstance::STATUS_CANCELLED, 'date_end' => PluginProcessflowCompat::now()]);
            return;
        }
        $scope = PluginProcessflowWorkflow::scopeMatches($wf->fields, $ticket);
        if ($scope === null && !$final) {
            return;
        }
        if (!$scope || !PluginProcessflowCondition::evaluateSet(
            PluginProcessflowCondition::getFor($wf->getID(), 0),
            $wf->fields['conditions_logic'] ?: 'AND',
            $ticket
        )) {
            // Not from the expected form: silently drop the parked instance
            PluginProcessflowInstance::deleteRow($iid);
            return;
        }
        self::start($wf->getID(), $ticket, $iid);
    }

    public static function resume(int $iid, bool $branch, string $message = ''): void
    {
        $inst = PluginProcessflowInstance::getRow($iid);
        if (!$inst || $inst['status'] !== PluginProcessflowInstance::STATUS_WAITING) {
            return;
        }
        $steps = PluginProcessflowStep::getOrdered((int) $inst['plugin_processflow_workflows_id'], true);
        $cur   = (int) $inst['current_step'];
        if ($message) {
            PluginProcessflowInstance::log($iid, $cur, $steps[$cur]['name'] ?? '', $branch ? 'success' : 'warning', $message);
        }
        $next = isset($steps[$cur]) ? self::nextStep($steps, $cur, $branch) : PluginProcessflowStep::END;
        PluginProcessflowInstance::patch($iid, [
            'status'       => PluginProcessflowInstance::STATUS_RUNNING,
            'wait_type'    => '',
            'wait_ref'     => 0,
            'wait_until'   => null,
            'current_step' => $next,
        ]);
        self::run($iid, true);
    }

    /* --------------------------------------------------------------
     * Runner
     * ------------------------------------------------------------ */

    public static function run(int $iid, bool $fromCurrent = false): void
    {
        $inst = PluginProcessflowInstance::getRow($iid);
        if (!$inst) {
            return;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($inst['items_id'])) {
            PluginProcessflowInstance::finish($iid, PluginProcessflowInstance::STATUS_FAILED, __('Ticket not found', 'processflow'));
            return;
        }
        $steps = PluginProcessflowStep::getOrdered((int) $inst['plugin_processflow_workflows_id'], true);
        if (!$steps) {
            PluginProcessflowInstance::finish($iid, PluginProcessflowInstance::STATUS_COMPLETED, __('Workflow has no active step', 'processflow'));
            return;
        }

        $cur = (int) $inst['current_step'];
        if (!$fromCurrent && $cur === 0) {
            $cur = (int) array_key_first($steps);
        } elseif ($cur === 0) {
            $cur = PluginProcessflowStep::END;
        }

        self::$executing++;
        try {
            $hops = 0;
            while ($cur > 0 && isset($steps[$cur])) {
                if (++$hops > self::MAX_HOPS) {
                    PluginProcessflowInstance::finish($iid, PluginProcessflowInstance::STATUS_FAILED, __('Loop detected – execution stopped', 'processflow'));
                    return;
                }
                $step = $steps[$cur];
                PluginProcessflowInstance::patch($iid, ['current_step' => $cur]);
                $ticket->getFromDB($ticket->getID()); // refresh between steps

                try {
                    $res = self::executeStep($step, $ticket, $iid);
                } catch (Throwable $e) {
                    $res = ['result' => 'error', 'message' => $e->getMessage()];
                }

                $level = ['true' => 'success', 'false' => 'warning', 'wait' => 'info', 'error' => 'error'][$res['result']] ?? 'info';
                PluginProcessflowInstance::log($iid, $cur, $step['name'], $level, $res['message'] ?? '');

                if ($res['result'] === 'error') {
                    PluginProcessflowInstance::finish($iid, PluginProcessflowInstance::STATUS_FAILED);
                    return;
                }
                if ($res['result'] === 'wait') {
                    PluginProcessflowInstance::patch($iid, [
                        'status'     => PluginProcessflowInstance::STATUS_WAITING,
                        'wait_type'  => $res['wait_type'],
                        'wait_ref'   => $res['wait_ref'] ?? 0,
                        'wait_until' => $res['wait_until'] ?? null,
                    ]);
                    return;
                }
                $cur = self::nextStep($steps, $cur, $res['result'] === 'true');
            }
            PluginProcessflowInstance::finish($iid, PluginProcessflowInstance::STATUS_COMPLETED, __('Workflow completed', 'processflow'));
        } finally {
            self::$executing--;
        }
    }

    public static function nextStep(array $steps, int $cur, bool $branch): int
    {
        $s    = $steps[$cur];
        $goto = (int) ($branch ? $s['goto_true'] : $s['goto_false']);
        if (!$branch && !PluginProcessflowStep::isBranchingRow($s)) {
            $goto = (int) $s['goto_true'];
        }
        if ($goto === PluginProcessflowStep::END) {
            return PluginProcessflowStep::END;
        }
        if ($goto > 0) {
            return isset($steps[$goto]) ? $goto : PluginProcessflowStep::END;
        }
        // next by rank
        $ids = array_keys($steps);
        $pos = array_search($cur, $ids, true);
        return $ids[$pos + 1] ?? PluginProcessflowStep::END;
    }

    /**
     * @return array{result:string,message?:string,wait_type?:string,wait_ref?:int,wait_until?:string}
     */
    public static function executeStep(array $step, Ticket $ticket, int $iid): array
    {
        $cfg = PluginProcessflowStep::decodeConfig($step);
        switch ($step['step_type']) {
            case 'condition':
                $conds = PluginProcessflowCondition::getFor((int) $step['plugin_processflow_workflows_id'], (int) $step['id']);
                $ok    = PluginProcessflowCondition::evaluateSet($conds, $step['conditions_logic'] ?: 'AND', $ticket);
                if ($ok) {
                    return ['result' => 'true', 'message' => __('Condition met', 'processflow')];
                }
                $failed = [];
                foreach ($conds as $c) {
                    if (!PluginProcessflowCondition::evaluate($c, $ticket)) {
                        $failed[] = html_entity_decode(strip_tags(PluginProcessflowCondition::describe($c)), ENT_QUOTES, 'UTF-8');
                    }
                }
                return ['result' => 'false', 'message' => __('Condition not met', 'processflow') . ($failed ? ' – ' . sprintf(__('failed: %s', 'processflow'), implode('; ', $failed)) : '')];
            case 'approval':
                return self::doApproval($cfg, $ticket, $iid);
            case 'assign':
                return self::doAssign($cfg, $ticket, (int) $step['id']);
            case 'notify':
                return self::doNotify($cfg, $ticket, $iid);
            case 'task':
                return self::doTask($cfg, $ticket, $iid, (int) $step['id'], (string) $step['name']);
            case 'close':
                return self::doClose($cfg, $ticket, $iid);
        }
        return ['result' => 'error', 'message' => sprintf(__('Unknown step type %s', 'processflow'), $step['step_type'])];
    }

    /* --------------------------------------------------------------
     * Placeholders
     * ------------------------------------------------------------ */

    /**
     * Replace placeholders. $esc is applied to every substituted value
     * (e.g. rawurlencode for URLs, JSON escaping for JSON bodies).
     */
    public static function render(string $text, Ticket $ticket, int $iid = 0, ?callable $esc = null): string
    {
        if (strpos($text, '{') === false) {
            return $text;
        }
        $req      = PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $ticket->getID(), CommonITILActor::REQUESTER);
        $reqUser  = new User();
        $hasReq   = $req && $reqUser->getFromDB($req[0]);
        $formRef  = PluginProcessflowFormbridge::getTicketFormRef($ticket->getID());
        $now      = PluginProcessflowCompat::now();
        $vars = [
            '{ticket.id}'       => $ticket->getID(),
            '{ticket.title}'    => PluginProcessflowCompat::fromDb((string) $ticket->fields['name']),
            '{ticket.content}'  => trim(html_entity_decode(strip_tags(html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8')),
            '{ticket.url}'      => Ticket::getFormURLWithID($ticket->getID(), true),
            '{ticket.status}'   => Ticket::getStatus($ticket->fields['status']),
            '{ticket.priority}' => CommonITILObject::getPriorityName($ticket->fields['priority']),
            '{ticket.category}' => $ticket->fields['itilcategories_id'] ? PluginProcessflowCompat::fromDb(Dropdown::getDropdownName('glpi_itilcategories', $ticket->fields['itilcategories_id'])) : '',
            '{requester.name}'  => $hasReq ? PluginProcessflowCompat::fromDb((string) $reqUser->getFriendlyName()) : '',
            '{requester.email}' => $hasReq ? PluginProcessflowCompat::fromDb((string) $reqUser->getDefaultEmail()) : '',
            '{requester.login}' => $hasReq ? PluginProcessflowCompat::fromDb((string) $reqUser->fields['name']) : '',
            '{form.name}'       => $formRef ? PluginProcessflowFormbridge::getFormLabel($formRef, false) : '',
            '{entity.name}'     => PluginProcessflowCompat::fromDb(Dropdown::getDropdownName('glpi_entities', $ticket->fields['entities_id'])),
            '{now}'             => $now,
            '{today}'           => substr($now, 0, 10),
            '{approval.comment}' => '',
            '{step.comment}'    => '',
        ];
        // values saved by previous steps ({asset.name}, {student.grade}, {approval.comment}…)
        if ($iid) {
            foreach (PluginProcessflowInstance::getVars($iid) as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $vars['{' . $k . '}'] = (string) $v;
                }
            }
        }
        // {answer:Question label}
        if (stripos($text, '{answer:') !== false) {
            $answers = PluginProcessflowFormbridge::getTicketAnswers($ticket->getID(), (string) $ticket->fields['content']);
            if (preg_match_all('/\{answer:([^}]+)\}/i', $text, $m)) {
                foreach ($m[0] as $i => $full) {
                    $vars[$full] = $answers[mb_strtolower(trim($m[1][$i]))] ?? '';
                }
            }
        }
        $vars = array_map('strval', $vars);
        if ($esc) {
            $vars = array_map($esc, $vars);
        }
        return strtr($text, $vars);
    }

    public static function jsonEscape(string $v): string
    {
        return substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
    }

    private static function toHtml(string $text): string
    {
        return nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    /* --------------------------------------------------------------
     * Target resolution
     * ------------------------------------------------------------ */

    public static function requesterManagers(Ticket $ticket): array
    {
        $out = [];
        foreach (PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $ticket->getID(), CommonITILActor::REQUESTER) as $uid) {
            $u = new User();
            if ($u->getFromDB($uid) && !empty($u->fields['users_id_supervisor'])) {
                $out[] = (int) $u->fields['users_id_supervisor'];
            }
        }
        return array_values(array_unique($out));
    }

    public static function groupMembers(int $groups_id, bool $managersOnly = false): array
    {
        global $DB;
        $where = ['groups_id' => $groups_id];
        if ($managersOnly) {
            $where['is_manager'] = 1;
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => 'glpi_groups_users.users_id',
            'FROM'   => 'glpi_groups_users',
            'INNER JOIN' => ['glpi_users' => ['ON' => ['glpi_users' => 'id', 'glpi_groups_users' => 'users_id']]],
            'WHERE'  => $where + ['glpi_users.is_active' => 1, 'glpi_users.is_deleted' => 0],
            'ORDER'  => 'glpi_groups_users.users_id',
        ]) as $r) {
            $out[] = (int) $r['users_id'];
        }
        return $out;
    }

    private static function leastLoaded(array $users): int
    {
        global $DB;
        if (!$users) {
            return 0;
        }
        $load = array_fill_keys($users, 0);
        foreach ($DB->request([
            'SELECT' => ['glpi_tickets_users.users_id', 'COUNT' => 'glpi_tickets.id AS n'],
            'FROM'   => 'glpi_tickets_users',
            'INNER JOIN' => ['glpi_tickets' => ['ON' => ['glpi_tickets' => 'id', 'glpi_tickets_users' => 'tickets_id']]],
            'WHERE'  => [
                'glpi_tickets_users.users_id' => $users,
                'glpi_tickets_users.type'     => CommonITILActor::ASSIGN,
                'glpi_tickets.is_deleted'     => 0,
                'NOT' => ['glpi_tickets.status' => [CommonITILObject::SOLVED, CommonITILObject::CLOSED]],
            ],
            'GROUPBY' => 'glpi_tickets_users.users_id',
        ]) as $r) {
            $load[(int) $r['users_id']] = (int) $r['n'];
        }
        asort($load);
        return (int) array_key_first($load);
    }

    private static function roundRobin(int $steps_id, array $users): int
    {
        if (!$users) {
            return 0;
        }
        $step = new PluginProcessflowStep();
        $step->getFromDB($steps_id);
        $cfg  = $step->getConfig();
        $last = (int) ($cfg['rr_last'] ?? 0);
        $next = $users[0];
        foreach ($users as $u) {
            if ($u > $last) {
                $next = $u;
                break;
            }
        }
        $cfg['rr_last'] = $next;
        global $DB;
        $DB->update(PluginProcessflowStep::getTable(), PluginProcessflowCompat::toDb(['config' => json_encode($cfg, JSON_UNESCAPED_UNICODE)]), ['id' => $steps_id]);
        return $next;
    }

    /* --------------------------------------------------------------
     * Step implementations
     * ------------------------------------------------------------ */

    private static function addActor(Ticket $ticket, string $kind, int $id, int $role, bool $replace): bool
    {
        global $DB;
        $map = [
            'User'     => ['Ticket_User', 'users_id'],
            'Group'    => ['Group_Ticket', 'groups_id'],
            'Supplier' => ['Supplier_Ticket', 'suppliers_id'],
        ];
        [$class, $fk] = $map[$kind];
        if ($replace) {
            $link = new $class();
            $link->deleteByCriteria(['tickets_id' => $ticket->getID(), 'type' => $role]);
        }
        if (countElementsInTable($class::getTable(), ['tickets_id' => $ticket->getID(), $fk => $id, 'type' => $role])) {
            return true;
        }
        $link  = new $class();
        $input = ['tickets_id' => $ticket->getID(), $fk => $id, 'type' => $role];
        if ($kind === 'User') {
            $input['use_notification'] = 1;
        }
        return (bool) self::dbAdd($link, $input);
    }

    private static function doAssign(array $c, Ticket $ticket, int $steps_id): array
    {
        $role    = (int) ($c['role'] ?? CommonITILActor::ASSIGN);
        $replace = (int) ($c['replace'] ?? 0) === 1;
        if ((int) ($c['replace'] ?? 0) === 2) {
            // Re-assign: drop every current actor of this role (technicians, groups, suppliers)
            foreach (['Ticket_User', 'Group_Ticket', 'Supplier_Ticket'] as $cls) {
                $link = new $cls();
                $link->deleteByCriteria(['tickets_id' => $ticket->getID(), 'type' => $role]);
            }
        }
        $id      = (int) ($c['target_id'] ?? 0);
        $done    = [];

        switch ($c['target_type'] ?? '') {
            case 'user':
                if ($id && self::addActor($ticket, 'User', $id, $role, $replace)) {
                    $done[] = getUserName($id);
                }
                break;
            case 'group':
                if ($id && self::addActor($ticket, 'Group', $id, $role, $replace)) {
                    $done[] = Dropdown::getDropdownName('glpi_groups', $id);
                }
                break;
            case 'supplier':
                if ($id && self::addActor($ticket, 'Supplier', $id, $role, $replace)) {
                    $done[] = Dropdown::getDropdownName('glpi_suppliers', $id);
                }
                break;
            case 'requester_manager':
                foreach (self::requesterManagers($ticket) as $i => $uid) {
                    if (self::addActor($ticket, 'User', $uid, $role, $replace && $i === 0)) {
                        $done[] = getUserName($uid);
                    }
                }
                break;
            case 'group_manager':
                foreach (self::groupMembers($id, true) as $i => $uid) {
                    if (self::addActor($ticket, 'User', $uid, $role, $replace && $i === 0)) {
                        $done[] = getUserName($uid);
                    }
                }
                break;
            case 'round_robin':
                $uid = self::roundRobin($steps_id, self::groupMembers($id));
                if ($uid && self::addActor($ticket, 'User', $uid, $role, $replace)) {
                    $done[] = getUserName($uid);
                }
                break;
            case 'least_loaded':
                $uid = self::leastLoaded(self::groupMembers($id));
                if ($uid && self::addActor($ticket, 'User', $uid, $role, $replace)) {
                    $done[] = getUserName($uid);
                }
                break;
            case 'category_tech':
            case 'category_group':
                $cat = new ITILCategory();
                if ($ticket->fields['itilcategories_id'] && $cat->getFromDB($ticket->fields['itilcategories_id'])) {
                    if ($c['target_type'] === 'category_tech' && $cat->fields['users_id']) {
                        self::addActor($ticket, 'User', (int) $cat->fields['users_id'], $role, $replace);
                        $done[] = getUserName((int) $cat->fields['users_id']);
                    }
                    if ($c['target_type'] === 'category_group' && $cat->fields['groups_id']) {
                        self::addActor($ticket, 'Group', (int) $cat->fields['groups_id'], $role, $replace);
                        $done[] = Dropdown::getDropdownName('glpi_groups', $cat->fields['groups_id']);
                    }
                }
                break;
        }
        if (!$done) {
            return ['result' => 'false', 'message' => __('Nobody to assign (target empty)', 'processflow')];
        }
        return ['result' => 'true', 'message' => sprintf(__('Assigned: %s', 'processflow'), implode(', ', $done))];
    }

    private static function doApproval(array $c, Ticket $ticket, int $iid): array
    {
        $targets = [];
        $id      = (int) ($c['approver_id'] ?? 0);
        switch ($c['approver_type'] ?? 'requester_manager') {
            case 'user':
                if ($id) {
                    $targets[] = ['User', $id];
                }
                break;
            case 'group':
                if ($id) {
                    global $DB;
                    if ($DB->fieldExists('glpi_ticketvalidations', 'itemtype_target')) {
                        $targets[] = ['Group', $id];
                    } else {
                        foreach (self::groupMembers($id) as $u) {
                            $targets[] = ['User', $u];
                        }
                    }
                }
                break;
            case 'group_manager':
                foreach (self::groupMembers($id, true) as $u) {
                    $targets[] = ['User', $u];
                }
                break;
            case 'requester_manager':
            default:
                foreach (self::requesterManagers($ticket) as $u) {
                    $targets[] = ['User', $u];
                }
        }
        if (!$targets) {
            return ['result' => 'false', 'message' => __('No approver could be resolved – following the "refused" branch', 'processflow')];
        }

        $comment = self::render((string) ($c['comment'] ?? ''), $ticket, $iid);
        $first   = 0;
        $names   = [];
        foreach ($targets as [$type, $tid]) {
            $v     = new TicketValidation();
            $input = PluginProcessflowCompat::validationTarget([
                'tickets_id'         => $ticket->getID(),
                'comment_submission' => $comment,
                'status'             => CommonITILValidation::WAITING,
            ], $type, $tid);
            $vid = (int) self::dbAdd($v, $input);
            if ($vid) {
                $first = $first ?: $vid;
                PluginProcessflowInstance::addValidationRef($iid, $vid);
                $names[] = $type === 'User' ? getUserName($tid) : Dropdown::getDropdownName('glpi_groups', $tid);
            }
        }
        if (!$first) {
            return ['result' => 'error', 'message' => __('Could not create the approval request (check the profile of the approver)', 'processflow')];
        }
        $hours = (int) ($c['timeout_hours'] ?? 0);
        return [
            'result'     => 'wait',
            'wait_type'  => 'approval',
            'wait_ref'   => $first,
            'wait_until' => $hours ? date('Y-m-d H:i:s', strtotime(PluginProcessflowCompat::now()) + $hours * 3600) : null,
            'message'    => sprintf(__('Approval requested from %s', 'processflow'), implode(', ', $names)),
        ];
    }

    private static function collectEmails(array $c, Ticket $ticket): array
    {
        $users = [];
        $tid   = $ticket->getID();
        foreach ((array) ($c['recipients'] ?? []) as $r) {
            switch ($r) {
                case 'requester':
                    $users = array_merge($users, PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $tid, CommonITILActor::REQUESTER));
                    break;
                case 'requester_group':
                    foreach (PluginProcessflowCondition::actorIds('Group_Ticket', 'groups_id', $tid, CommonITILActor::REQUESTER) as $g) {
                        $users = array_merge($users, self::groupMembers($g));
                    }
                    break;
                case 'requester_manager':
                    $users = array_merge($users, self::requesterManagers($ticket));
                    break;
                case 'assigned_users':
                    $users = array_merge($users, PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $tid, CommonITILActor::ASSIGN));
                    break;
                case 'assigned_groups':
                    foreach (PluginProcessflowCondition::actorIds('Group_Ticket', 'groups_id', $tid, CommonITILActor::ASSIGN) as $g) {
                        $users = array_merge($users, self::groupMembers($g));
                    }
                    break;
                case 'observers':
                    $users = array_merge($users, PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $tid, CommonITILActor::OBSERVER));
                    break;
                case 'approvers':
                    global $DB;
                    $field = $DB->fieldExists('glpi_ticketvalidations', 'users_id_validate') ? 'users_id_validate' : null;
                    if ($field) {
                        foreach ($DB->request(['SELECT' => $field, 'FROM' => 'glpi_ticketvalidations', 'WHERE' => ['tickets_id' => $tid]]) as $row) {
                            $users[] = (int) $row[$field];
                        }
                    }
                    break;
            }
        }
        if (!empty($c['extra_user'])) {
            $users[] = (int) $c['extra_user'];
        }
        if (!empty($c['extra_group'])) {
            $users = array_merge($users, self::groupMembers((int) $c['extra_group']));
        }
        $emails = [];
        foreach (array_unique(array_filter($users)) as $uid) {
            $u = new User();
            $m = $u->getFromDB($uid) ? trim((string) PluginProcessflowCompat::fromDb((string) $u->getDefaultEmail())) : '';
            if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL)) {
                $emails[strtolower($m)] = [$m, (string) PluginProcessflowCompat::fromDb((string) $u->getFriendlyName())];
            }
        }
        foreach (array_slice(array_filter(array_map('trim', explode(',', (string) ($c['emails'] ?? '')))), 0, 50) as $m) {
            if (filter_var($m, FILTER_VALIDATE_EMAIL)) {
                $emails[strtolower($m)] = [$m, $m];
            }
        }
        return array_values($emails);
    }

    private static function doNotify(array $c, Ticket $ticket, int $iid): array
    {
        $to = self::collectEmails($c, $ticket);
        if (!$to) {
            return ['result' => 'false', 'message' => __('No recipient with an email address', 'processflow')];
        }
        $subject = PluginProcessflowCompat::limit(PluginProcessflowCompat::oneLine(self::render((string) ($c['subject'] ?? '[#{ticket.id}] {ticket.title}'), $ticket, $iid)), 250);
        $body    = self::render((string) ($c['body'] ?? ''), $ticket, $iid);
        [$from, $fromName] = PluginProcessflowCompat::senderEmail();
        $now = PluginProcessflowCompat::now();

        $queued = 0;
        foreach ($to as [$email, $name]) {
            $q = new QueuedNotification();
            if (self::dbAdd($q, [
                'itemtype'                 => 'Ticket',
                'items_id'                 => $ticket->getID(),
                'notificationtemplates_id' => 0,
                'entities_id'              => $ticket->fields['entities_id'],
                'sent_try'                 => 0,
                'create_time'              => $now,
                'send_time'                => $now,
                'sender'                   => $from,
                'sendername'               => $fromName,
                'recipient'                => $email,
                'recipientname'            => PluginProcessflowCompat::oneLine($name),
                'replyto'                  => $from,
                'replytoname'              => $fromName,
                'name'                     => $subject,
                'body_html'                => self::toHtml($body),
                'body_text'                => $body,
                'messageid'                => sprintf('GLPI-processflow-%d-%d.%s@%s', $ticket->getID(), $iid, uniqid(), php_uname('n')),
                'mode'                     => 'mailing',
            ])) {
                $queued++;
            }
        }
        return ['result' => 'true', 'message' => sprintf(__('%d email(s) queued: %s', 'processflow'), $queued, implode(', ', array_column($to, 0)))];
    }

    /** Who a task goes to, SolarWinds style ("Incident Assignee", group, user…). */
    public static function getTaskAssigneeModes(): array
    {
        return [
            'fixed'             => __('Specific technician and/or group', 'processflow'),
            'ticket_assignee'   => __('Incident assignee (current ticket technician)', 'processflow'),
            'ticket_group'      => __('Incident assigned group', 'processflow'),
            'requester_manager' => __("Requester's manager", 'processflow'),
        ];
    }

    private static function doTask(array $c, Ticket $ticket, int $iid, int $steps_id = 0, string $title = ''): array
    {
        $user  = (int) ($c['users_id_tech'] ?? 0);
        $group = (int) ($c['groups_id_tech'] ?? 0);
        switch ($c['assignee_mode'] ?? 'fixed') {
            case 'ticket_assignee':
                $user  = PluginProcessflowCondition::actorIds('Ticket_User', 'users_id', $ticket->getID(), CommonITILActor::ASSIGN)[0] ?? 0;
                $group = $user ? 0 : (PluginProcessflowCondition::actorIds('Group_Ticket', 'groups_id', $ticket->getID(), CommonITILActor::ASSIGN)[0] ?? 0);
                break;
            case 'ticket_group':
                $user  = 0;
                $group = PluginProcessflowCondition::actorIds('Group_Ticket', 'groups_id', $ticket->getID(), CommonITILActor::ASSIGN)[0] ?? 0;
                break;
            case 'requester_manager':
                $user  = self::requesterManagers($ticket)[0] ?? 0;
                $group = 0;
                break;
        }
        $desc = self::render((string) ($c['content'] ?? ''), $ticket, $iid);
        $html = ($title !== '' ? '<p><strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong></p>' : '') . self::toHtml($desc);

        $task  = new TicketTask();
        $input = [
            'tickets_id'        => $ticket->getID(),
            'content'           => $html,
            'taskcategories_id' => (int) ($c['taskcategories_id'] ?? 0),
            'users_id_tech'     => (int) $user,
            'groups_id_tech'    => (int) $group,
            'actiontime'        => (int) ($c['minutes'] ?? 0) * MINUTE_TIMESTAMP,
            'is_private'        => (int) ($c['is_private'] ?? 0),
            'state'             => Planning::TODO,
        ];
        $id = self::dbAdd($task, $input);
        if (!$id) {
            return ['result' => 'error', 'message' => __('Task creation failed', 'processflow')];
        }
        if ($steps_id) {
            PluginProcessflowInstance::setVar($iid, 'task.' . $steps_id, (int) $id);
        }
        if (!empty($c['wait_done'])) {
            return [
                'result'    => 'wait',
                'wait_type' => 'task',
                'wait_ref'  => (int) $id,
                'message'   => sprintf(__('Task #%d created – waiting for it to be done', 'processflow'), $id),
            ];
        }
        return ['result' => 'true', 'message' => sprintf(__('Task #%d created', 'processflow'), $id)];
    }

    private static function doClose(array $c, Ticket $ticket, int $iid): array
    {
        if (in_array((int) $ticket->fields['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
            return ['result' => 'true', 'message' => __('Ticket already solved/closed', 'processflow')];
        }
        $sol = new ITILSolution();
        $id  = self::dbAdd($sol, [
            'itemtype'         => 'Ticket',
            'items_id'         => $ticket->getID(),
            'solutiontypes_id' => (int) ($c['solutiontypes_id'] ?? 0),
            'content'          => self::toHtml(self::render((string) ($c['solution'] ?? __('Solved by workflow', 'processflow')), $ticket, $iid)),
        ]);
        if (!$id) {
            return ['result' => 'error', 'message' => __('Could not add the solution', 'processflow')];
        }
        if (($c['mode'] ?? 'solve') === 'close') {
            $t = new Ticket();
            $t->getFromDB($ticket->getID());
            self::dbUpdate($t, ['id' => $ticket->getID(), 'status' => CommonITILObject::CLOSED]);
            return ['result' => 'true', 'message' => __('Ticket solved and closed', 'processflow')];
        }
        return ['result' => 'true', 'message' => __('Ticket solved', 'processflow')];
    }
}
