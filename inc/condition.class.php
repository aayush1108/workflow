<?php

/**
 * Conditions. Rows with plugin_processflow_steps_id = 0 are workflow entry conditions;
 * other rows belong to a "condition" (branch) step.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Logic of PluginProcessflowCondition. The concrete class (end of file) only declares the GLPI
 * properties, typed or untyped depending on the GLPI version (GLPI 12 types them).
 */
abstract class PluginProcessflowConditionBase extends CommonDBChild
{

    public static function getTypeName($nb = 0)
    {
        return _n('Condition', 'Conditions', $nb, 'processflow');
    }

    /** field key => [label, kind, itemtype-for-dropdown] */
    public static function getFields(): array
    {
        return [
            'type'               => [__('Ticket type'), 'list', null],
            'itilcategories_id'  => [__('Category'), 'dropdown', 'ITILCategory'],
            'status'             => [__('Status'), 'list', null],
            'priority'           => [__('Priority'), 'list', null],
            'urgency'            => [__('Urgency'), 'list', null],
            'impact'             => [__('Impact'), 'list', null],
            'requesttypes_id'    => [__('Request source'), 'dropdown', 'RequestType'],
            'locations_id'       => [__('Location'), 'dropdown', 'Location'],
            'entities_id'        => [Entity::getTypeName(1), 'dropdown', 'Entity'],
            'requester_user'     => [__('Requester'), 'dropdown', 'User'],
            'requester_group'    => [__('Requester group'), 'dropdown', 'Group'],
            'requester_in_group' => [__('Requester is member of group', 'processflow'), 'dropdown', 'Group'],
            'assigned_group'     => [__('Assigned to group', 'processflow'), 'dropdown', 'Group'],
            'assigned_user'      => [__('Assigned to technician', 'processflow'), 'dropdown', 'User'],
            'name'               => [__('Title'), 'text', null],
            'content'            => [__('Description'), 'text', null],
            'form'               => [__('Submitted form', 'processflow'), 'form', null],
            'answer'             => [__('Request input (form question)', 'processflow'), 'answer', null],
            'form_answer'        => [__('Form answers (any field)', 'processflow'), 'text', null],
            'global_validation'  => [__('Approval status', 'processflow'), 'list', null],
            'hour'               => [__('Hour of day (0-23)', 'processflow'), 'number', null],
            'weekday'            => [__('Day of week (1=Mon … 7=Sun)', 'processflow'), 'number', null],
        ];
    }

    public static function getOperators(): array
    {
        return [
            'eq'          => __('is', 'processflow'),
            'neq'         => __('is not', 'processflow'),
            'in'          => __('is one of (comma separated)', 'processflow'),
            'under'       => __('is under (incl. children)', 'processflow'),
            'contains'    => __('contains', 'processflow'),
            'notcontains' => __('does not contain', 'processflow'),
            'regex'       => __('matches regex', 'processflow'),
            'gt'          => __('greater than', 'processflow'),
            'lt'          => __('less than', 'processflow'),
            'empty'       => __('is empty', 'processflow'),
            'notempty'    => __('is not empty', 'processflow'),
        ];
    }

    public static function getListValues(string $field): array
    {
        switch ($field) {
            case 'type':
                return [Ticket::INCIDENT_TYPE => __('Incident'), Ticket::DEMAND_TYPE => __('Request')];
            case 'status':
                return Ticket::getAllStatusArray();
            case 'priority':
            case 'urgency':
            case 'impact':
                $out = [];
                foreach ([5, 4, 3, 2, 1] as $i) {
                    $out[$i] = $field === 'priority' ? CommonITILObject::getPriorityName($i)
                        : ($field === 'urgency' ? CommonITILObject::getUrgencyName($i) : CommonITILObject::getImpactName($i));
                }
                if ($field === 'priority') {
                    $out = [6 => CommonITILObject::getPriorityName(6)] + $out;
                }
                return $out;
            case 'global_validation':
                return CommonITILValidation::getAllStatusArray();
        }
        return [];
    }

    public function prepareInputForAdd($input)
    {
        $wid = (int) ($input['plugin_processflow_workflows_id'] ?? 0);
        $sid = (int) ($input['plugin_processflow_steps_id'] ?? 0);
        if (!$wid || !countElementsInTable(PluginProcessflowWorkflow::getTable(), ['id' => $wid])) {
            return false;
        }
        // a step condition must target a "condition" step of the same workflow
        if ($sid && !countElementsInTable(PluginProcessflowStep::getTable(), ['id' => $sid, 'plugin_processflow_workflows_id' => $wid, 'step_type' => 'condition'])) {
            Session::addMessageAfterRedirect(__('Invalid step', 'processflow'), false, ERROR);
            return false;
        }
        return $this->validate($this->normalizeValue($input));
    }

    public function prepareInputForUpdate($input)
    {
        unset($input['plugin_processflow_workflows_id'], $input['plugin_processflow_steps_id']);
        return $this->validate($this->normalizeValue($input));
    }

    /** @return array|false */
    private function validate(array $input)
    {
        $field = $input['field'] ?? ($this->fields['field'] ?? '');
        $op    = $input['operator'] ?? ($this->fields['operator'] ?? '');
        if (!isset(self::getFields()[$field]) || !isset(self::getOperators()[$op])) {
            Session::addMessageAfterRedirect(__('Invalid condition', 'processflow'), false, ERROR);
            return false;
        }
        if (isset($input['value'])) {
            $raw = PluginProcessflowCompat::limit((string) PluginProcessflowCompat::fromPost($input['value']), 2000);
            if ($op === 'regex' && self::safeRegex($raw) === null) {
                Session::addMessageAfterRedirect(__('Invalid regular expression', 'processflow'), false, ERROR);
                return false;
            }
            $input['value'] = PluginProcessflowCompat::toDb($raw);
        }
        if (isset($input['rank'])) {
            $input['rank'] = max(0, min(100000, (int) $input['rank']));
        }
        return $input;
    }

    /** The form posts value__<field>; keep only the one matching the selected field. */
    private function normalizeValue(array $input): array
    {
        if (isset($input['field']) && isset($input['value__' . $input['field']])) {
            $v = $input['value__' . $input['field']];
            if ($input['field'] === 'answer' && is_array($v)) {
                $input['value'] = trim((string) ($v['label'] ?? '')) . (trim((string) ($v['expected'] ?? '')) !== '' ? ' :: ' . trim((string) $v['expected']) : '');
            } else {
                $input['value'] = is_array($v) ? implode(',', $v) : $v;
            }
        }
        foreach (array_keys($input) as $k) {
            if (strpos($k, 'value__') === 0) {
                unset($input[$k]);
            }
        }
        return $input;
    }

    /* --------------------------------------------------------------
     * Evaluation
     * ------------------------------------------------------------ */

    public static function getFor(int $workflows_id, int $steps_id): array
    {
        global $DB;
        return iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_processflow_workflows_id' => $workflows_id,
                'plugin_processflow_steps_id'     => $steps_id,
            ],
            'ORDER' => ['rank ASC', 'id ASC'],
        ]), false);
    }

    public static function evaluateSet(array $conditions, string $logic, Ticket $ticket): bool
    {
        if (!$conditions) {
            return true;
        }
        foreach ($conditions as $c) {
            $r = self::evaluate($c, $ticket);
            if ($logic === 'OR' && $r) {
                return true;
            }
            if ($logic !== 'OR' && !$r) {
                return false;
            }
        }
        return $logic !== 'OR';
    }

    public static function evaluate(array $c, Ticket $ticket): bool
    {
        $c['value'] = (string) PluginProcessflowCompat::fromDb((string) ($c['value'] ?? ''));
        if ($c['field'] === 'answer') {
            // value = "Question label" or "Question label :: expected"
            [$label, $exp] = array_map('trim', array_pad(explode('::', (string) $c['value'], 2), 2, ''));
            $answers    = PluginProcessflowFormbridge::getTicketAnswers($ticket->getID(), (string) ($ticket->fields['content'] ?? ''));
            $actual     = $answers[mb_strtolower($label)] ?? '';
            $c['value'] = $exp;
        } else {
            $actual = self::actualValue($c['field'], $ticket);
        }
        $expect = (string) $c['value'];
        $list   = array_map('trim', explode(',', $expect));
        $values = is_array($actual) ? array_map('strval', $actual) : [(string) $actual];
        $scalar = is_array($actual) ? implode("\n", $actual) : (string) $actual;

        switch ($c['operator']) {
            case 'eq':
                return in_array($expect, $values, true);
            case 'neq':
                return !in_array($expect, $values, true);
            case 'in':
                return count(array_intersect($list, $values)) > 0;
            case 'under':
                foreach ($values as $v) {
                    if ($v === $expect) {
                        return true;
                    }
                    if ((int) $v > 0 && in_array($c['field'], ['itilcategories_id', 'locations_id', 'entities_id', 'requester_group', 'assigned_group'], true)) {
                        $table = self::treeTable($c['field']);
                        if (in_array((int) $expect, array_map('intval', getAncestorsOf($table, (int) $v)), true)) {
                            return true;
                        }
                    }
                }
                return false;
            case 'contains':
                return $expect !== '' && mb_stripos($scalar, $expect) !== false;
            case 'notcontains':
                return $expect === '' || mb_stripos($scalar, $expect) === false;
            case 'regex':
                $re = self::safeRegex($expect);
                if ($re === null) {
                    return false;
                }
                // bounded backtracking: an admin regex can't hang the request (ReDoS)
                $old = ini_get('pcre.backtrack_limit');
                ini_set('pcre.backtrack_limit', '100000');
                $res = @preg_match($re, PluginProcessflowCompat::limit($scalar, 20000));
                ini_set('pcre.backtrack_limit', (string) $old);
                return $res === 1;
            case 'gt':
                return is_numeric($scalar) && (float) $scalar > (float) $expect;
            case 'lt':
                return is_numeric($scalar) && (float) $scalar < (float) $expect;
            case 'empty':
                return trim($scalar) === '' || $scalar === '0';
            case 'notempty':
                return !(trim($scalar) === '' || $scalar === '0');
        }
        return false;
    }

    private static function treeTable(string $field): string
    {
        switch ($field) {
            case 'itilcategories_id':
                return 'glpi_itilcategories';
            case 'locations_id':
                return 'glpi_locations';
            case 'entities_id':
                return 'glpi_entities';
            default:
                return 'glpi_groups';
        }
    }

    private static function safeRegex(string $pattern): ?string
    {
        if ($pattern === '' || strlen($pattern) > 500) {
            return null;
        }
        // only the delimiters "/" "#" "~" and flags imsxu are accepted (no "e" or other modifiers)
        if (!preg_match('/^([\/#~]).+\1[imsxu]*$/s', $pattern)) {
            $pattern = '/' . str_replace('/', '\/', $pattern) . '/iu';
        }
        return @preg_match($pattern, '') === false ? null : $pattern;
    }

    /** @return string|array */
    public static function actualValue(string $field, Ticket $ticket)
    {
        global $DB;
        $f  = $ticket->fields;
        $id = $ticket->getID();

        switch ($field) {
            case 'type':
            case 'itilcategories_id':
            case 'status':
            case 'priority':
            case 'urgency':
            case 'impact':
            case 'requesttypes_id':
            case 'locations_id':
            case 'entities_id':
            case 'global_validation':
                return $f[$field] ?? '';
            case 'name':
                return (string) PluginProcessflowCompat::fromDb((string) ($f['name'] ?? ''));
            case 'content':
                return trim(strip_tags(html_entity_decode((string) ($f['content'] ?? ''), ENT_QUOTES, 'UTF-8')));
            case 'requester_user':
                return self::actorIds('Ticket_User', 'users_id', $id, CommonITILActor::REQUESTER);
            case 'assigned_user':
                return self::actorIds('Ticket_User', 'users_id', $id, CommonITILActor::ASSIGN);
            case 'requester_group':
                return self::actorIds('Group_Ticket', 'groups_id', $id, CommonITILActor::REQUESTER);
            case 'assigned_group':
                return self::actorIds('Group_Ticket', 'groups_id', $id, CommonITILActor::ASSIGN);
            case 'requester_in_group':
                $users = self::actorIds('Ticket_User', 'users_id', $id, CommonITILActor::REQUESTER);
                if (!$users) {
                    return [];
                }
                $out = [];
                foreach ($DB->request(['SELECT' => 'groups_id', 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $users]]) as $r) {
                    $out[] = $r['groups_id'];
                }
                return $out;
            case 'form':
                return PluginProcessflowFormbridge::getTicketFormRef($id) ?? '';
            case 'form_answer':
                return PluginProcessflowFormbridge::getTicketAnswersText($id);
            case 'hour':
                return (int) date('G', strtotime(PluginProcessflowCompat::now()));
            case 'weekday':
                return (int) date('N', strtotime(PluginProcessflowCompat::now()));
        }
        return '';
    }

    public static function actorIds(string $class, string $fk, int $tickets_id, int $type): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'SELECT' => $fk,
            'FROM'   => $class::getTable(),
            'WHERE'  => ['tickets_id' => $tickets_id, 'type' => $type],
        ]) as $r) {
            $out[] = (int) $r[$fk];
        }
        return $out;
    }

    /* --------------------------------------------------------------
     * UI
     * ------------------------------------------------------------ */

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof PluginProcessflowWorkflow && $item->getID()) {
            $n = count(self::getFor($item->getID(), 0));
            return self::createTabEntry(__('Entry conditions', 'processflow'), $n);
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        PluginProcessflowCompat::safe(static function () use ($item, $tabnum, $withtemplate) {
            static::renderTab($item, $tabnum, $withtemplate);
        }, 'conditions');
        return true;
    }

    protected static function renderTab(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof PluginProcessflowWorkflow) {
            self::showList($item->getID(), 0, $item->can($item->getID(), UPDATE));
        }
        return true;
    }

    public static function describe(array $c): string
    {
        $fields = self::getFields();
        $label  = $fields[$c['field']][0] ?? $c['field'];
        $op     = self::getOperators()[$c['operator']] ?? $c['operator'];
        $c['value'] = (string) PluginProcessflowCompat::fromDb((string) ($c['value'] ?? ''));
        if ($c['field'] === 'answer') {
            [$q, $exp] = array_map('trim', array_pad(explode('::', (string) $c['value'], 2), 2, ''));
            return '“' . PluginProcessflowCompat::e($q) . '” ' . $op . ($exp !== '' ? ' <strong>' . PluginProcessflowCompat::e($exp) . '</strong>' : '');
        }
        return $label . ' ' . $op . ' ' . self::displayValue($c['field'], (string) $c['value']);
    }

    public static function displayValue(string $field, string $value): string
    {
        $def = self::getFields()[$field] ?? null;
        if ($field === 'answer') {
            [$label, $exp] = array_map('trim', array_pad(explode('::', $value, 2), 2, ''));
            return '“' . PluginProcessflowCompat::e($label) . '”' . ($exp !== '' ? ' → <strong>' . PluginProcessflowCompat::e($exp) . '</strong>' : '');
        }
        if (!$def || $value === '') {
            return '<em>' . PluginProcessflowCompat::e($value) . '</em>';
        }
        $parts = [];
        foreach (array_map('trim', explode(',', $value)) as $v) {
            if ($def[1] === 'dropdown' && is_numeric($v)) {
                $parts[] = Dropdown::getDropdownName(getTableForItemType($def[2]), (int) $v);
            } elseif ($def[1] === 'list') {
                $parts[] = self::getListValues($field)[$v] ?? $v;
            } elseif ($def[1] === 'form') {
                $parts[] = PluginProcessflowFormbridge::getFormLabel($v);
            } else {
                $parts[] = $v;
            }
        }
        return '<strong>' . PluginProcessflowCompat::e(implode(', ', $parts)) . '</strong>';
    }

    public static function showList(int $workflows_id, int $steps_id, bool $canedit): void
    {
        $rows = self::getFor($workflows_id, $steps_id);
        echo "<div class='pf-conditions'>";
        if ($steps_id === 0) {
            echo "<p class='text-muted'>" . __('The workflow only starts when its trigger and scope match AND these conditions are met.', 'processflow') . "</p>";
        }
        echo "<table class='tab_cadre_fixehov'><tr><th>#</th><th>" . __('Condition', 'processflow') . "</th><th></th></tr>";
        if (!$rows) {
            echo "<tr class='tab_bg_1'><td colspan='3' class='center'>" . __('No condition: always true', 'processflow') . "</td></tr>";
        }
        $i = 1;
        foreach ($rows as $row) {
            echo "<tr class='tab_bg_1'><td>" . $i++ . "</td><td>" . self::describe($row) . "</td><td class='right'>";
            if ($canedit) {
                echo "<form method='post' action='" . PluginProcessflowCompat::frontUrl('condition.form.php') . "' class='d-inline'>";
                echo Html::hidden('id', ['value' => $row['id']]);
                echo "<button type='submit' name='purge' class='btn btn-sm btn-outline-danger' title='" . __('Delete') . "'><i class='ti ti-trash'></i></button>";
                Html::closeForm();
            }
            echo "</td></tr>";
        }
        echo "</table>";

        if ($canedit) {
            self::showAddForm($workflows_id, $steps_id);
        }
        echo "</div>";
    }

    public static function showAddForm(int $workflows_id, int $steps_id): void
    {
        $rand = mt_rand();
        echo "<form method='post' action='" . PluginProcessflowCompat::frontUrl('condition.form.php') . "' class='pf-condition-add' data-rand='$rand'>";
        echo Html::hidden('plugin_processflow_workflows_id', ['value' => $workflows_id]);
        echo Html::hidden('plugin_processflow_steps_id', ['value' => $steps_id]);
        echo "<div class='pf-inline-row'>";

        $fieldOptions = [];
        foreach (self::getFields() as $k => $def) {
            $fieldOptions[$k] = $def[0];
        }
        echo "<div>";
        Dropdown::showFromArray('field', $fieldOptions, ['rand' => "f$rand", 'class' => 'pf-cond-field']);
        echo "</div><div>";
        Dropdown::showFromArray('operator', self::getOperators(), ['rand' => "o$rand"]);
        echo "</div><div class='pf-cond-values'>";

        foreach (self::getFields() as $k => $def) {
            echo "<div class='pf-cond-value' data-field='$k' style='display:none'>";
            switch ($def[1]) {
                case 'dropdown':
                    $def[2]::dropdown(['name' => "value__$k", 'rand' => "v{$k}$rand", 'entity_sons' => true, 'right' => 'all']);
                    break;
                case 'list':
                    Dropdown::showFromArray("value__$k", self::getListValues($k), ['rand' => "v{$k}$rand"]);
                    break;
                case 'form':
                    Dropdown::showFromArray("value__$k", PluginProcessflowFormbridge::getForms(), ['rand' => "v{$k}$rand", 'display_emptychoice' => true]);
                    break;
                case 'answer':
                    echo "<input type='text' class='form-control' name='value__answer[label]' placeholder='" . __("Question label, e.g. Student's name", 'processflow') . "'> ";
                    echo "<input type='text' class='form-control' name='value__answer[expected]' placeholder='" . __('Value (not needed for empty / not empty)', 'processflow') . "'>";
                    break;
                default:
                    echo "<input type='text' class='form-control' name='value__$k' placeholder='" . __('Value', 'processflow') . "'>";
            }
            echo "</div>";
        }
        echo "</div><div>";
        echo "<button type='submit' name='add' class='btn btn-primary'><i class='ti ti-plus'></i> " . __('Add condition', 'processflow') . "</button>";
        echo "</div></div>";
        Html::closeForm();
    }
}

if (PluginProcessflowCompat::typedProperties()) {
    class PluginProcessflowCondition extends PluginProcessflowConditionBase
    {
        public static string $itemtype = 'PluginProcessflowWorkflow';
        public static string $items_id = 'plugin_processflow_workflows_id';
        public static string $rightname = 'plugin_processflow_workflow';
        public bool $dohistory = false;
    }
} else {
    class PluginProcessflowCondition extends PluginProcessflowConditionBase
    {
        public static $itemtype = 'PluginProcessflowWorkflow';
        public static $items_id = 'plugin_processflow_workflows_id';
        public static $rightname = 'plugin_processflow_workflow';
        public $dohistory = false;
    }
}
