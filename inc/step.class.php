<?php

/**
 * A workflow step. Steps run in rank order; any step can jump elsewhere with
 * goto_true / goto_false (0 = next step, -1 = end workflow, >0 = step id).
 * Condition and approval steps use both branches; other steps only goto_true.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Logic of PluginProcessflowStep. The concrete class (end of file) only declares the GLPI
 * properties, typed or untyped depending on the GLPI version (GLPI 12 types them).
 */
abstract class PluginProcessflowStepBase extends CommonDBChild
{

    public const NEXT = 0;
    public const END  = -1;

    public static function getTypeName($nb = 0)
    {
        return _n('Step', 'Steps', $nb, 'processflow');
    }

    /** type => [label, icon, color, branching] */
    public static function getStepTypes(): array
    {
        return [
            'condition'     => [__('Condition (branch)', 'processflow'), 'ti ti-arrows-split-2', 'amber', true],
            'approval'      => [__('Approval', 'processflow'), 'ti ti-thumb-up', 'violet', true],
            'assign'        => [__('Assign', 'processflow'), 'ti ti-user-check', 'blue', false],
            'notify'        => [__('Send notification', 'processflow'), 'ti ti-mail', 'cyan', false],
            'task'          => [__('Create task', 'processflow'), 'ti ti-checkbox', 'green', false],
            'close'         => [__('Resolve / close ticket', 'processflow'), 'ti ti-circle-check', 'red', false],
        ];
    }

    public static function isBranching(string $type, array $cfg = []): bool
    {
        if ($type === 'task') {
            return !empty($cfg['wait_done']);
        }
        return (bool) (self::getStepTypes()[$type][3] ?? false);
    }

    public static function isBranchingRow(array $row): bool
    {
        return self::isBranching((string) $row['step_type'], self::decodeConfig($row));
    }

    /** Labels of the two branches for a step type. */
    public static function branchLabels(string $type): array
    {
        switch ($type) {
            case 'approval':
                return [__('Approved', 'processflow'), __('Refused / timed out', 'processflow')];
            case 'task':
                return [__('Passed', 'processflow'), __('Failed', 'processflow')];
        }
        return [__('True', 'processflow'), __('False', 'processflow')];
    }

    public function getConfig(): array
    {
        return self::decodeConfig($this->fields);
    }

    public static function decodeConfig(array $row): array
    {
        $c = json_decode((string) PluginProcessflowCompat::fromDb((string) ($row['config'] ?? '')), true, 16);
        return is_array($c) ? $c : [];
    }

    public function prepareInputForAdd($input)
    {
        $wid = (int) ($input['plugin_processflow_workflows_id'] ?? 0);
        $wf  = new PluginProcessflowWorkflow();
        if (!$wid || !$wf->getFromDB($wid)) {
            Session::addMessageAfterRedirect(__('Unknown workflow', 'processflow'), false, ERROR);
            return false;
        }
        if (!isset($input['step_type']) || !isset(self::getStepTypes()[$input['step_type']])) {
            Session::addMessageAfterRedirect(__('Invalid step type', 'processflow'), false, ERROR);
            return false;
        }
        $input['date_creation'] = PluginProcessflowCompat::now();
        if (empty($input['rank'])) {
            $input['rank'] = self::nextRank($wid);
        }
        if (!array_key_exists('config', $input)) {
            $input['config'] = [];
        }
        return $this->sanitizeInput($input, $wid, (string) $input['step_type']);
    }

    public function prepareInputForUpdate($input)
    {
        // a step can never be moved to another workflow
        unset($input['plugin_processflow_workflows_id']);
        $wid  = (int) $this->fields['plugin_processflow_workflows_id'];
        $type = (string) ($input['step_type'] ?? $this->fields['step_type']);
        if (!isset(self::getStepTypes()[$type])) {
            Session::addMessageAfterRedirect(__('Invalid step type', 'processflow'), false, ERROR);
            return false;
        }
        if (isset($input['step_type']) && $input['step_type'] !== $this->fields['step_type'] && !isset($input['config'])) {
            $input['config'] = [];
        }
        $input['date_mod'] = PluginProcessflowCompat::now();
        return $this->sanitizeInput($input, $wid, $type);
    }

    /** Whitelist / type-check every field and the per-type configuration. */
    private function sanitizeInput(array $input, int $wid, string $type)
    {
        if (isset($input['name'])) {
            $input['name'] = PluginProcessflowCompat::toDb(PluginProcessflowCompat::limit(trim((string) PluginProcessflowCompat::fromPost($input['name'])), 255));
        }
        if (isset($input['rank'])) {
            $input['rank'] = max(0, min(1000000, (int) $input['rank']));
        }
        if (isset($input['is_active'])) {
            $input['is_active'] = (int) (bool) $input['is_active'];
        }
        if (isset($input['conditions_logic'])) {
            $input['conditions_logic'] = $input['conditions_logic'] === 'OR' ? 'OR' : 'AND';
        }
        foreach (['goto_true', 'goto_false'] as $g) {
            if (!isset($input[$g])) {
                continue;
            }
            $v = (int) $input[$g];
            if ($v > 0 && !countElementsInTable(self::getTable(), ['id' => $v, 'plugin_processflow_workflows_id' => $wid])) {
                $v = self::NEXT; // jump targets must belong to the same workflow
            }
            $input[$g] = max(self::END, $v);
        }
        if (array_key_exists('config', $input)) {
            $raw = $input['config'];
            if (is_string($raw)) {
                $raw = json_decode((string) PluginProcessflowCompat::fromPost($raw), true, 16);
                if (!is_array($raw)) {
                    Session::addMessageAfterRedirect(__('Invalid step configuration', 'processflow'), false, ERROR);
                    return false;
                }
            } else {
                $raw = (array) PluginProcessflowCompat::fromPost((array) $raw);
                if (isset($raw[$type]) && is_array($raw[$type])) {
                    $raw = $raw[$type]; // form posts config[<type>][...]
                }
            }
            $cfg = self::cleanConfig($type, $raw, $wid);
            if (isset($cfg['_error'])) {
                Session::addMessageAfterRedirect(PluginProcessflowCompat::e($cfg['_error']), false, ERROR);
                return false;
            }
            $input['config'] = PluginProcessflowCompat::toDb((string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        return $input;
    }

    /**
     * Strict per-type configuration whitelist. Unknown keys are dropped, ids are cast,
     * enumerations are checked, texts are length-limited.
     */
    public static function cleanConfig(string $type, array $c, int $wid): array
    {
        $str  = static fn ($k, int $max = 5000): string => PluginProcessflowCompat::limit(is_scalar($c[$k] ?? null) ? (string) $c[$k] : '', $max);
        $int  = static fn ($k, int $min = 0, int $max = PHP_INT_MAX): int => max($min, min($max, (int) (is_scalar($c[$k] ?? null) ? $c[$k] : 0)));
        $bool = static fn ($k): int => empty($c[$k]) ? 0 : 1;
        $enum = static fn ($k, array $allowed, $default) => in_array($c[$k] ?? null, $allowed, false) ? $c[$k] : $default;
        $pick = static function (string $kind, string $prefix) use ($c): int {
            if (isset($c[$prefix . '_id']) && !isset($c[$prefix . '_user']) && !isset($c[$prefix . '_group']) && !isset($c[$prefix . '_supplier'])) {
                return (int) $c[$prefix . '_id'];
            }
            switch ($kind) {
                case 'user':
                    return (int) ($c[$prefix . '_user'] ?? 0);
                case 'supplier':
                    return (int) ($c[$prefix . '_supplier'] ?? 0);
                case 'group':
                case 'group_manager':
                case 'round_robin':
                case 'least_loaded':
                    return (int) ($c[$prefix . '_group'] ?? 0);
            }
            return 0;
        };

        switch ($type) {
            case 'condition':
                return [];
            case 'approval':
                $t = (string) $enum('approver_type', array_keys(self::getTargetTypes(true)), 'requester_manager');
                return ['approver_type' => $t, 'approver_id' => $pick($t, 'approver'), 'comment' => $str('comment'), 'timeout_hours' => $int('timeout_hours', 0, 8760)];
            case 'assign':
                $t = (string) $enum('target_type', array_keys(self::getTargetTypes()), 'group');
                $out = ['target_type' => $t, 'target_id' => $pick($t, 'target'),
                        'role' => (int) $enum('role', [CommonITILActor::REQUESTER, CommonITILActor::ASSIGN, CommonITILActor::OBSERVER], CommonITILActor::ASSIGN),
                        'replace' => $int('replace', 0, 2)];
                if (isset($c['rr_last'])) {
                    $out['rr_last'] = $int('rr_last');
                }
                return $out;
            case 'notify':
                $rec = array_values(array_intersect((array) ($c['recipients'] ?? []), array_keys(self::getRecipientTypes())));
                $emails = [];
                foreach (array_slice(preg_split('/[\s,;]+/', $str('emails', 2000)) ?: [], 0, 50) as $m) {
                    if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL)) {
                        $emails[] = $m;
                    }
                }
                return ['recipients' => $rec, 'extra_user' => $int('extra_user'), 'extra_group' => $int('extra_group'),
                        'emails' => implode(', ', $emails), 'subject' => PluginProcessflowCompat::oneLine($str('subject', 250)), 'body' => $str('body', 20000)];
            case 'task':
                return ['content' => $str('content', 20000),
                        'assignee_mode' => (string) $enum('assignee_mode', array_keys(PluginProcessflowEngine::getTaskAssigneeModes()), 'ticket_assignee'),
                        'users_id_tech' => $int('users_id_tech'), 'groups_id_tech' => $int('groups_id_tech'), 'taskcategories_id' => $int('taskcategories_id'),
                        'minutes' => $int('minutes', 0, 100000), 'is_private' => $bool('is_private'), 'wait_done' => $bool('wait_done')];
            case 'close':
                return ['mode' => (string) $enum('mode', ['solve', 'close'], 'solve'), 'solutiontypes_id' => $int('solutiontypes_id'), 'solution' => $str('solution', 20000)];
        }
        return ['_error' => __('Invalid step type', 'processflow')];
    }

    public static function nextRank(int $workflows_id): int
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => ['MAX' => 'rank AS m'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['plugin_processflow_workflows_id' => $workflows_id],
        ])->current();
        return ((int) ($row['m'] ?? 0)) + 10;
    }

    public function cleanDBonPurge()
    {
        $c = new PluginProcessflowCondition();
        $c->deleteByCriteria(['plugin_processflow_steps_id' => $this->getID()], true);
    }

    public static function getOrdered(int $workflows_id, bool $activeOnly = false): array
    {
        global $DB;
        $where = ['plugin_processflow_workflows_id' => $workflows_id];
        if ($activeOnly) {
            $where['is_active'] = 1;
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => $where, 'ORDER' => ['rank ASC', 'id ASC']]) as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /* --------------------------------------------------------------
     * Tab on workflow: the visual designer
     * ------------------------------------------------------------ */

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof PluginProcessflowWorkflow && $item->getID()) {
            return self::createTabEntry(__('Workflow designer', 'processflow'), count(self::getOrdered($item->getID())));
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        PluginProcessflowCompat::safe(static function () use ($item, $tabnum, $withtemplate) {
            static::renderTab($item, $tabnum, $withtemplate);
        }, 'designer');
        return true;
    }

    protected static function renderTab(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof PluginProcessflowWorkflow) {
            self::showDesigner($item);
        }
        return true;
    }

    public static function gotoLabel(int $goto, array $steps): string
    {
        if ($goto === self::END) {
            return __('end workflow', 'processflow');
        }
        if ($goto === self::NEXT) {
            return __('next step', 'processflow');
        }
        return isset($steps[$goto]) ? $steps[$goto]['name'] : __('(missing step)', 'processflow');
    }

    public static function showDesigner(PluginProcessflowWorkflow $wf): void
    {
        $wid     = $wf->getID();
        $canedit = $wf->can($wid, UPDATE);
        $steps   = self::getOrdered($wid);
        $types   = self::getStepTypes();
        $e       = [PluginProcessflowCompat::class, 'e'];

        echo "<div class='pf-designer' data-workflow='$wid'>";

        // Toolbar
        echo "<div class='pf-toolbar'>";
        echo "<div><strong>" . $e($wf->fields['name']) . "</strong> ";
        echo $wf->fields['is_active']
            ? "<span class='pf-badge pf-badge-green'>" . __('Active') . "</span>"
            : "<span class='pf-badge pf-badge-gray'>" . __('Draft', 'processflow') . "</span>";
        echo "</div>";
        if ($canedit) {
            echo "<div class='pf-toolbar-actions'>";
            foreach ($types as $k => $t) {
                echo "<a class='pf-palette pf-c-{$t[2]}' href='" . $e(PluginProcessflowCompat::frontUrl('step.form.php', ['plugin_processflow_workflows_id' => $wid, 'step_type' => $k])) . "' title='" . $e($t[0]) . "'><i class='{$t[1]}'></i><span>" . $e($t[0]) . "</span></a>";
            }
            echo "</div>";
        }
        echo "</div>";

        // Start node
        $trig = PluginProcessflowWorkflow::getTriggers()[$wf->fields['trigger_event']] ?? '';
        $scope = [];
        if ($wf->fields['itilcategories_id']) {
            $scope[] = __('Category') . ': ' . Dropdown::getDropdownName('glpi_itilcategories', $wf->fields['itilcategories_id']);
        }
        if ($wf->fields['form_ref']) {
            $scope[] = __('Form', 'processflow') . ': ' . PluginProcessflowFormbridge::getFormLabel($wf->fields['form_ref']);
        }
        $nc = count(PluginProcessflowCondition::getFor($wid, 0));
        if ($nc) {
            $scope[] = sprintf(_n('%d entry condition', '%d entry conditions', $nc, 'processflow'), $nc);
        }
        echo "<div class='pf-process'>";
        echo "<div class='pf-start'><i class='ti ti-player-play'></i> <strong>" . __('Start', 'processflow') . "</strong> — " . $e($trig) . ($scope ? ' · ' . $e(implode(' · ', $scope)) : '') . "</div>";

        if (!$steps) {
            echo "<div class='pf-empty'>" . __('No step yet. Pick a step type in the toolbar to build the process.', 'processflow') . "</div>";
        } else {
            $tree = PluginProcessflowTree::build($steps);
            $card = function (int $sid) use ($steps, $types, $e, $canedit) {
                $s    = $steps[$sid];
                $t    = $types[$s['step_type']] ?? ['?', 'ti ti-help', 'gray', false];
                $cfg  = self::decodeConfig($s);
                $edit = PluginProcessflowCompat::frontUrl('step.form.php', ['id' => $sid]);
                $who  = self::assigneeLabel($s);
                $desc = PluginProcessflowTree::describe($s);
                $h  = "<div class='pf-card pf-c-{$t[2]}" . ($s['is_active'] ? '' : ' pf-disabled') . "'>";
                $h .= "<div class='pf-card-title'><i class='{$t[1]}'></i> <a href='" . $e($edit) . "'>" . $e($s['name'] ?: $t[0]) . "</a>";
                $h .= "<span class='pf-card-type'>" . $e($t[0]) . (!empty($cfg['wait_done']) ? ' · ' . __('checklist', 'processflow') : '') . "</span>";
                if ($canedit) {
                    $h .= "<a class='pf-card-edit' href='" . $e($edit) . "' title='" . __('Edit') . "'><i class='ti ti-pencil'></i></a>";
                }
                $h .= "</div>";
                if ($desc !== '') {
                    $h .= "<div class='pf-card-desc'>" . nl2br($e($desc)) . "</div>";
                }
                if ($who !== '') {
                    $h .= "<div class='pf-card-meta'>" . __('Assigned to:', 'processflow') . ' ' . PluginProcessflowTree::avatar($who) . ' ' . $e($who) . "</div>";
                }
                return $h . "</div>";
            };
            $header = function (int $sid) use ($steps, $e, $wid) {
                $s    = $steps[$sid];
                $edit = PluginProcessflowCompat::frontUrl('step.form.php', ['id' => $sid]);
                $h  = "<div class='pf-cond-head'><span class='pf-chip'>" . $e(PluginProcessflowTree::chip($s['step_type'])) . "</span> ";
                $h .= "<a class='pf-cond-name' href='" . $e($edit) . "'>" . $e($s['name']) . "</a>";
                $h .= "<div class='pf-cond-rules'>" . self::summary($s['step_type'], self::decodeConfig($s), $sid, $wid) . "</div></div>";
                return $h;
            };
            echo PluginProcessflowTree::render($tree['nodes'], $steps, $card, null, $header);
            if ($tree['orphans']) {
                echo "<div class='pf-orphans'><div class='pf-lane-label'>" . __('Steps not reachable from the start (only used as jump targets or not connected)', 'processflow') . "</div>";
                foreach ($tree['orphans'] as $sid) {
                    echo $card((int) $sid);
                }
                echo "</div>";
            }
        }
        echo "<div class='pf-end'><i class='ti ti-flag'></i> " . __('End', 'processflow') . "</div>";
        echo "</div></div>";
    }

    /** One-line human summary of a step's configuration. */
    public static function summary(string $type, array $cfg, int $sid = 0, int $wid = 0): string
    {
        $e = [PluginProcessflowCompat::class, 'e'];
        switch ($type) {
            case 'condition':
                $c = PluginProcessflowCondition::getFor($wid, $sid);
                if (!$c) {
                    return '<em>' . __('no condition', 'processflow') . '</em>';
                }
                return implode(' <b>&amp;</b> ', array_map([PluginProcessflowCondition::class, 'describe'], $c));
            case 'approval':
                return $e(self::targetLabel($cfg['approver_type'] ?? '', (int) ($cfg['approver_id'] ?? 0)))
                    . (!empty($cfg['timeout_hours']) ? ' · ' . sprintf(__('timeout %dh', 'processflow'), (int) $cfg['timeout_hours']) : '');
            case 'assign':
                $roles = [CommonITILActor::ASSIGN => __('assignee', 'processflow'), CommonITILActor::OBSERVER => __('observer', 'processflow'), CommonITILActor::REQUESTER => __('requester', 'processflow')];
                return $e(self::targetLabel($cfg['target_type'] ?? '', (int) ($cfg['target_id'] ?? 0)) . ' (' . ($roles[$cfg['role'] ?? CommonITILActor::ASSIGN] ?? '') . ')');
            case 'notify':
                return $e(implode(', ', array_map([self::class, 'recipientLabel'], (array) ($cfg['recipients'] ?? []))) . ' — "' . ($cfg['subject'] ?? '') . '"');
            case 'task':
                $who = [];
                if (($cfg['assignee_mode'] ?? 'fixed') !== 'fixed') {
                    $who[] = PluginProcessflowEngine::getTaskAssigneeModes()[$cfg['assignee_mode']] ?? '';
                } elseif (!empty($cfg['users_id_tech'])) {
                    $who[] = getUserName((int) $cfg['users_id_tech']);
                }
                if (($cfg['assignee_mode'] ?? 'fixed') === 'fixed' && !empty($cfg['groups_id_tech'])) {
                    $who[] = Dropdown::getDropdownName('glpi_groups', (int) $cfg['groups_id_tech']);
                }
                return $e(mb_substr(strip_tags((string) ($cfg['content'] ?? '')), 0, 80)
                    . ($who ? ' · ' . implode(', ', $who) : '')
                    . (!empty($cfg['wait_done']) ? ' · ' . __('waits until done', 'processflow') : ''));
            case 'close':
                return $e(($cfg['mode'] ?? 'solve') === 'close' ? __('Close') : __('Solve'));
        }
        return '';
    }

    /** Short "Assigned to" label for a task / assign step, used by the process tree. */
    public static function assigneeLabel(array $row): string
    {
        $cfg = self::decodeConfig($row);
        if ($row['step_type'] === 'task') {
            $mode = $cfg['assignee_mode'] ?? 'fixed';
            if ($mode === 'ticket_assignee') {
                return __('Incident Assignee', 'processflow');
            }
            if ($mode === 'ticket_group') {
                return __('Incident assigned group', 'processflow');
            }
            if ($mode === 'requester_manager') {
                return __("Requester's manager", 'processflow');
            }
            $who = [];
            if (!empty($cfg['users_id_tech'])) {
                $who[] = getUserName((int) $cfg['users_id_tech']);
            }
            if (!empty($cfg['groups_id_tech'])) {
                $who[] = Dropdown::getDropdownName('glpi_groups', (int) $cfg['groups_id_tech']);
            }
            return implode(', ', $who);
        }
        if ($row['step_type'] === 'assign') {
            return self::targetLabel($cfg['target_type'] ?? '', (int) ($cfg['target_id'] ?? 0));
        }
        return '';
    }

    public static function getTargetTypes(bool $approval = false): array
    {
        $t = [
            'user'              => User::getTypeName(1),
            'group'             => Group::getTypeName(1),
            'requester_manager' => __("Requester's manager (supervisor)", 'processflow'),
            'group_manager'     => __('Managers of a group', 'processflow'),
        ];
        if (!$approval) {
            $t['supplier']      = Supplier::getTypeName(1);
            $t['round_robin']   = __('Round robin in group', 'processflow');
            $t['least_loaded']  = __('Least loaded technician in group', 'processflow');
            $t['category_tech'] = __('Technician of the category', 'processflow');
            $t['category_group'] = __('Group of the category', 'processflow');
        }
        return $t;
    }

    public static function targetLabel(string $type, int $id): string
    {
        $label = self::getTargetTypes()[$type] ?? $type;
        switch ($type) {
            case 'user':
                return $id ? getUserName($id) : $label;
            case 'group':
            case 'group_manager':
            case 'round_robin':
            case 'least_loaded':
                return $label . ($id ? ': ' . Dropdown::getDropdownName('glpi_groups', $id) : '');
            case 'supplier':
                return $label . ($id ? ': ' . Dropdown::getDropdownName('glpi_suppliers', $id) : '');
        }
        return $label;
    }

    public static function getRecipientTypes(): array
    {
        return [
            'requester'       => __('Requester(s)', 'processflow'),
            'requester_group' => __('Requester group(s)', 'processflow'),
            'requester_manager' => __("Requester's manager", 'processflow'),
            'assigned_users'  => __('Assigned technician(s)', 'processflow'),
            'assigned_groups' => __('Assigned group(s) members', 'processflow'),
            'observers'       => __('Observers', 'processflow'),
            'approvers'       => __('Approvers', 'processflow'),
        ];
    }

    public static function recipientLabel(string $r): string
    {
        if (strpos($r, 'email:') === 0) {
            return substr($r, 6);
        }
        if (strpos($r, 'user:') === 0) {
            return getUserName((int) substr($r, 5));
        }
        if (strpos($r, 'group:') === 0) {
            return Dropdown::getDropdownName('glpi_groups', (int) substr($r, 6));
        }
        return self::getRecipientTypes()[$r] ?? $r;
    }

    /* --------------------------------------------------------------
     * Step edit form
     * ------------------------------------------------------------ */

    public function showForm($ID, array $options = [])
    {
        return PluginProcessflowCompat::safe(function () use ($ID, $options) {
            $this->renderForm($ID, $options);
        }, 'step form');
    }

    protected function renderForm($ID, array $options = [])
    {
        $e = [PluginProcessflowCompat::class, 'e'];
        $this->initForm($ID, $options);
        if (!$ID) {
            $this->fields['plugin_processflow_workflows_id'] = (int) ($options['plugin_processflow_workflows_id'] ?? 0);
            $this->fields['step_type'] = $options['step_type'] ?? 'notify';
            $this->fields['is_active'] = 1;
            $this->fields['goto_true'] = 0;
            $this->fields['goto_false'] = 0;
            $this->fields['name'] = self::getStepTypes()[$this->fields['step_type']][0] ?? '';
        }
        $wid   = (int) $this->fields['plugin_processflow_workflows_id'];
        $cfg   = $this->getConfig();
        $type  = $this->fields['step_type'];
        $steps = self::getOrdered($wid);

        $this->showFormHeader($options);
        echo Html::hidden('plugin_processflow_workflows_id', ['value' => $wid]);

        echo "<tr class='tab_bg_1'><td>" . __('Workflow', 'processflow') . "</td><td>";
        $wf = new PluginProcessflowWorkflow();
        if ($wf->getFromDB($wid)) {
            echo "<a href='" . $e($wf->getLinkURL()) . "&forcetab=PluginProcessflowStep$1'>" . $e($wf->fields['name']) . "</a>";
        }
        echo "</td><td>" . __('Active') . "</td><td>";
        Dropdown::showYesNo('is_active', $this->fields['is_active']);
        echo "</td></tr>";

        echo "<tr class='tab_bg_1'><td>" . __('Step type', 'processflow') . "</td><td>";
        $tlist = [];
        foreach (self::getStepTypes() as $k => $t) {
            $tlist[$k] = $t[0];
        }
        Dropdown::showFromArray('step_type', $tlist, ['value' => $type, 'rand' => 'pfsteptype']);
        echo "</td><td>" . __('Name') . "</td><td>";
        echo "<input type='text' class='form-control' name='name' value='" . $e($this->fields['name']) . "'>";
        echo "</td></tr>";
        echo "<tr class='tab_bg_1'><td>" . __('Order', 'processflow') . "</td><td>";
        echo "<input type='number' min='0' step='1' class='form-control' style='max-width:120px' name='rank' value='" . (int) ($this->fields['rank'] ?? 0) . "'>";
        echo "<div class='text-muted small'>" . __('Steps run in this order unless the routing jumps elsewhere (leave 0 to add at the end)', 'processflow') . "</div>";
        echo "</td><td></td><td></td></tr>";

        echo "<tr class='tab_bg_1'><td colspan='4'>";
        foreach (array_keys(self::getStepTypes()) as $k) {
            $c = $k === $type ? $cfg : [];
            echo "<div class='pf-step-config' data-type='$k'" . ($k === $type ? '' : " style='display:none'") . ">";
            $this->showConfigFields($k, $c);
            echo "</div>";
        }
        echo "</td></tr>";

        // Routing
        $gotoChoices = [self::NEXT => __('Next step', 'processflow'), self::END => __('End workflow', 'processflow')];
        foreach ($steps as $sid => $s) {
            if ($sid !== (int) $ID) {
                $gotoChoices[$sid] = sprintf('#%d %s', $s['rank'], $s['name']);
            }
        }
        echo "<tr class='tab_bg_1'><th colspan='4'>" . __('Routing', 'processflow') . "</th></tr>";
        echo "<tr class='tab_bg_1'><td><span class='pf-lbl-true'>" . __('Then / Yes / Approved', 'processflow') . "</span></td><td>";
        Dropdown::showFromArray('goto_true', $gotoChoices, ['value' => (int) $this->fields['goto_true']]);
        echo "</td><td><span class='pf-lbl-false'>" . __('Otherwise / No / Refused', 'processflow') . "</span></td><td>";
        Dropdown::showFromArray('goto_false', $gotoChoices, ['value' => (int) $this->fields['goto_false']]);
        echo "<div class='text-muted small'>" . __('Used by condition, approval and checklist task steps', 'processflow') . "</div>";
        echo "</td></tr>";

        $this->showFormButtons($options);

        if ($ID && $type === 'condition') {
            echo "<div class='center'><h3>" . __('Branch conditions', 'processflow') . "</h3>";
            echo "<p>" . __('Conditions logic', 'processflow') . ": <strong>" . ($this->fields['conditions_logic'] === 'OR' ? __('Any condition (OR)', 'processflow') : __('All conditions (AND)', 'processflow')) . "</strong></p>";
            PluginProcessflowCondition::showList($wid, (int) $ID, $this->can($ID, UPDATE));
            echo "</div>";
        }
        return true;
    }

    private function row(string $label, callable $render, string $help = ''): void
    {
        echo "<div class='pf-field'><label>" . $label . "</label><div>";
        $render();
        if ($help) {
            echo "<div class='text-muted small'>$help</div>";
        }
        echo "</div></div>";
    }

    private function showConfigFields(string $type, array $c): void
    {
        $e  = [PluginProcessflowCompat::class, 'e'];
        $n  = fn ($k) => "config[$type][$k]";
        $r  = fn ($k) => $type . '_' . $k . mt_rand();
        $ph = __('Placeholders: {ticket.id} {ticket.title} {ticket.content} {ticket.url} {ticket.status} {ticket.priority} {ticket.category} {requester.name} {requester.email} {form.name} {entity.name} {approval.comment} {step.comment} {answer:Question label} {now} {today}', 'processflow');

        echo "<div class='pf-config-grid'>";
        switch ($type) {
            case 'condition':
                $this->row(__('Conditions logic', 'processflow'), function () {
                    Dropdown::showFromArray('conditions_logic', ['AND' => __('All conditions (AND)', 'processflow'), 'OR' => __('Any condition (OR)', 'processflow')], ['value' => $this->fields['conditions_logic'] ?? 'AND']);
                }, __('Save the step, then add its conditions below. Route the Yes / No branches in the Routing section.', 'processflow'));
                break;

            case 'approval':
                $this->row(__('Approver', 'processflow'), function () use ($n, $c, $r) {
                    Dropdown::showFromArray($n('approver_type'), self::getTargetTypes(true), ['value' => $c['approver_type'] ?? 'requester_manager', 'rand' => $r('t')]);
                });
                $this->row(User::getTypeName(1) . ' / ' . Group::getTypeName(1), function () use ($n, $c) {
                    echo "<div class='pf-dual'>";
                    User::dropdown(['name' => $n('approver_user'), 'value' => ($c['approver_type'] ?? '') === 'user' ? ($c['approver_id'] ?? 0) : 0, 'right' => 'all']);
                    Group::dropdown(['name' => $n('approver_group'), 'value' => in_array($c['approver_type'] ?? '', ['group', 'group_manager'], true) ? ($c['approver_id'] ?? 0) : 0]);
                    echo "</div>";
                }, __('Used when the approver is a specific user, group or group managers', 'processflow'));
                $this->row(__('Approval request comment', 'processflow'), function () use ($n, $c, $e) {
                    echo "<textarea class='form-control' rows='3' name='" . $n('comment') . "'>" . $e($c['comment'] ?? '') . "</textarea>";
                });
                $this->row(__('Time-out (hours, 0 = never)', 'processflow'), function () use ($n, $c) {
                    echo "<input type='number' min='0' class='form-control' name='" . $n('timeout_hours') . "' value='" . (int) ($c['timeout_hours'] ?? 0) . "'>";
                }, __('When the time-out is reached the "Refused" branch is followed', 'processflow'));
                break;

            case 'assign':
                $this->row(__('Assign to', 'processflow'), function () use ($n, $c, $r) {
                    Dropdown::showFromArray($n('target_type'), self::getTargetTypes(), ['value' => $c['target_type'] ?? 'group', 'rand' => $r('t')]);
                });
                $this->row(__('Target', 'processflow'), function () use ($n, $c) {
                    $tt = $c['target_type'] ?? '';
                    echo "<div class='pf-dual'>";
                    User::dropdown(['name' => $n('target_user'), 'value' => $tt === 'user' ? ($c['target_id'] ?? 0) : 0, 'right' => 'own_ticket']);
                    Group::dropdown(['name' => $n('target_group'), 'value' => in_array($tt, ['group', 'group_manager', 'round_robin', 'least_loaded'], true) ? ($c['target_id'] ?? 0) : 0, 'condition' => ['is_assign' => 1]]);
                    Supplier::dropdown(['name' => $n('target_supplier'), 'value' => $tt === 'supplier' ? ($c['target_id'] ?? 0) : 0]);
                    echo "</div>";
                }, __('Pick the user, group or supplier that matches the type above', 'processflow'));
                $this->row(__('Role on ticket', 'processflow'), function () use ($n, $c) {
                    Dropdown::showFromArray($n('role'), [
                        CommonITILActor::ASSIGN    => __('Assigned to'),
                        CommonITILActor::OBSERVER  => __('Observer'),
                        CommonITILActor::REQUESTER => __('Requester'),
                    ], ['value' => $c['role'] ?? CommonITILActor::ASSIGN]);
                });
                $this->row(__('Existing actors', 'processflow'), function () use ($n, $c) {
                    Dropdown::showFromArray($n('replace'), [
                        0 => __('Keep them (add)', 'processflow'),
                        1 => __('Replace those of the same kind', 'processflow'),
                        2 => __('Re-assign: replace all technicians and groups', 'processflow'),
                    ], ['value' => (int) ($c['replace'] ?? 0)]);
                });
                break;

            case 'notify':
                $this->row(__('Recipients', 'processflow'), function () use ($n, $c) {
                    Dropdown::showFromArray($n('recipients'), self::getRecipientTypes(), [
                        'values'   => array_values(array_filter((array) ($c['recipients'] ?? ['requester']), fn ($x) => strpos($x, ':') === false)),
                        'multiple' => true,
                    ]);
                });
                $this->row(__('Additional user / group', 'processflow'), function () use ($n, $c) {
                    echo "<div class='pf-dual'>";
                    User::dropdown(['name' => $n('extra_user'), 'value' => $c['extra_user'] ?? 0, 'right' => 'all']);
                    Group::dropdown(['name' => $n('extra_group'), 'value' => $c['extra_group'] ?? 0]);
                    echo "</div>";
                });
                $this->row(__('Additional emails (comma separated)', 'processflow'), function () use ($n, $c, $e) {
                    echo "<input type='text' class='form-control' name='" . $n('emails') . "' value='" . $e($c['emails'] ?? '') . "'>";
                });
                $this->row(__('Subject'), function () use ($n, $c, $e) {
                    echo "<input type='text' class='form-control' name='" . $n('subject') . "' value='" . $e($c['subject'] ?? '[#{ticket.id}] {ticket.title}') . "'>";
                });
                $this->row(__('Body', 'processflow'), function () use ($n, $c, $e) {
                    echo "<textarea class='form-control' rows='7' name='" . $n('body') . "'>" . $e($c['body'] ?? '') . "</textarea>";
                }, $ph);
                break;

            case 'task':
                $this->row(__('Task description', 'processflow'), function () use ($n, $c, $e) {
                    echo "<textarea class='form-control' rows='4' name='" . $n('content') . "'>" . $e($c['content'] ?? '') . "</textarea>";
                }, __('The step name is the task title (e.g. "Device and charger are collected").', 'processflow') . ' ' . $ph);
                $this->row(__('Assigned to', 'processflow'), function () use ($n, $c) {
                    Dropdown::showFromArray($n('assignee_mode'), PluginProcessflowEngine::getTaskAssigneeModes(), ['value' => $c['assignee_mode'] ?? 'ticket_assignee']);
                }, __('"Incident assignee" is resolved when the task starts, so it follows re-assignments done earlier in the process', 'processflow'));
                $this->row(__('Technician / group (when "specific")', 'processflow'), function () use ($n, $c) {
                    echo "<div class='pf-dual'>";
                    User::dropdown(['name' => $n('users_id_tech'), 'value' => $c['users_id_tech'] ?? 0, 'right' => 'own_ticket']);
                    Group::dropdown(['name' => $n('groups_id_tech'), 'value' => $c['groups_id_tech'] ?? 0, 'condition' => ['is_task' => 1]]);
                    echo "</div>";
                });
                $this->row(TaskCategory::getTypeName(1), function () use ($n, $c) {
                    TaskCategory::dropdown(['name' => $n('taskcategories_id'), 'value' => $c['taskcategories_id'] ?? 0]);
                });
                $this->row(__('Duration (minutes)', 'processflow'), function () use ($n, $c) {
                    echo "<input type='number' min='0' class='form-control' name='" . $n('minutes') . "' value='" . (int) ($c['minutes'] ?? 0) . "'>";
                });
                $this->row(__('Private'), function () use ($n, $c) {
                    Dropdown::showYesNo($n('is_private'), $c['is_private'] ?? 0);
                });
                $this->row(__('Wait until the task is done (gate)', 'processflow'), function () use ($n, $c) {
                    Dropdown::showYesNo($n('wait_done'), $c['wait_done'] ?? 1);
                }, __('The workflow pauses until the technician marks the task Done (= Passed) or clicks Passed / Failed in the ticket\'s Process workflow tab. Route both branches below.', 'processflow'));
                break;

            case 'close':
                $this->row(__('Action'), function () use ($n, $c) {
                    Dropdown::showFromArray($n('mode'), ['solve' => __('Solve (add solution)', 'processflow'), 'close' => __('Solve and close', 'processflow')], ['value' => $c['mode'] ?? 'solve']);
                });
                $this->row(SolutionType::getTypeName(1), function () use ($n, $c) {
                    SolutionType::dropdown(['name' => $n('solutiontypes_id'), 'value' => $c['solutiontypes_id'] ?? 0]);
                });
                $this->row(__('Solution'), function () use ($n, $c, $e) {
                    echo "<textarea class='form-control' rows='4' name='" . $n('solution') . "'>" . $e($c['solution'] ?? '') . "</textarea>";
                }, $ph);
                break;
        }
        echo "</div>";
    }
}

if (PluginProcessflowCompat::typedProperties()) {
    class PluginProcessflowStep extends PluginProcessflowStepBase
    {
        public static string $itemtype = 'PluginProcessflowWorkflow';
        public static string $items_id = 'plugin_processflow_workflows_id';
        public static string $rightname = 'plugin_processflow_workflow';
        public bool $dohistory = true;
    }
} else {
    class PluginProcessflowStep extends PluginProcessflowStepBase
    {
        public static $itemtype = 'PluginProcessflowWorkflow';
        public static $items_id = 'plugin_processflow_workflows_id';
        public static $rightname = 'plugin_processflow_workflow';
        public $dohistory = true;
    }
}
