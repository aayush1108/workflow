<?php

/**
 * A process workflow: trigger + scope (entity, ticket type, category, form) + entry
 * conditions + an ordered graph of steps.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Logic of PluginProcessflowWorkflow. The concrete class (end of file) only declares the GLPI
 * properties, typed or untyped depending on the GLPI version (GLPI 12 types them).
 */
abstract class PluginProcessflowWorkflowBase extends CommonDBTM
{

    public const TRIGGER_CREATE = 'create';
    public const TRIGGER_UPDATE = 'update';
    public const TRIGGER_FORM   = 'form';
    public const TRIGGER_MANUAL = 'manual';

    public static function getTypeName($nb = 0)
    {
        return _n('Process workflow', 'Process workflows', $nb, 'processflow');
    }

    public static function getIcon()
    {
        return 'ti ti-git-merge';
    }

    public static function getTriggers(): array
    {
        return [
            self::TRIGGER_CREATE => __('Ticket is created', 'processflow'),
            self::TRIGGER_FORM   => __('Ticket is created from a form (service catalog)', 'processflow'),
            self::TRIGGER_UPDATE => __('Ticket is updated', 'processflow'),
            self::TRIGGER_MANUAL => __('Started manually by a technician', 'processflow'),
        ];
    }

    public static function getTicketTypes(): array
    {
        return [
            0                      => __('Any type', 'processflow'),
            Ticket::INCIDENT_TYPE  => __('Incident'),
            Ticket::DEMAND_TYPE    => __('Request'),
        ];
    }

    public static function getMenuContent()
    {
        $menu = [
            'title' => self::getTypeName(Session::getPluralNumber()),
            'page'  => PluginProcessflowCompat::frontUrl('workflow.php'),
            'icon'  => self::getIcon(),
        ];
        if (Session::haveRight(static::$rightname, CREATE)) {
            $menu['links']['add'] = PluginProcessflowCompat::frontUrl('workflow.form.php');
        }
        $menu['links']['search'] = PluginProcessflowCompat::frontUrl('workflow.php');
        return $menu;
    }

    public function defineTabs($options = [])
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab('PluginProcessflowCondition', $ong, $options);
        $this->addStandardTab('PluginProcessflowStep', $ong, $options);
        $this->addStandardTab('PluginProcessflowInstance', $ong, $options);
        $this->addStandardTab('Log', $ong, $options);
        return $ong;
    }

    public function prepareInputForAdd($input)
    {
        $input['date_creation'] = PluginProcessflowCompat::now();
        return $this->prepareInputForUpdate($input);
    }

    public function prepareInputForUpdate($input)
    {
        if (isset($input['name'])) {
            $name = trim((string) PluginProcessflowCompat::fromPost($input['name']));
            if ($name === '') {
                Session::addMessageAfterRedirect(__('A name is required', 'processflow'), false, ERROR);
                return false;
            }
            $input['name'] = PluginProcessflowCompat::toDb(PluginProcessflowCompat::limit($name, 255));
        }
        if (isset($input['trigger_event']) && !isset(self::getTriggers()[$input['trigger_event']])) {
            Session::addMessageAfterRedirect(__('Invalid trigger', 'processflow'), false, ERROR);
            return false;
        }
        if (isset($input['ticket_type']) && !isset(self::getTicketTypes()[(int) $input['ticket_type']])) {
            $input['ticket_type'] = 0;
        }
        if (isset($input['form_ref']) && $input['form_ref'] !== '' && !preg_match('/^(glpi|formcreator):\d{1,10}$/', (string) $input['form_ref'])) {
            Session::addMessageAfterRedirect(__('Invalid form', 'processflow'), false, ERROR);
            return false;
        }
        if (isset($input['conditions_logic'])) {
            $input['conditions_logic'] = $input['conditions_logic'] === 'OR' ? 'OR' : 'AND';
        }
        foreach (['is_active', 'is_recursive', 'include_subcategories', 'stop_further', 'run_once'] as $b) {
            if (isset($input[$b])) {
                $input[$b] = (int) (bool) $input[$b];
            }
        }
        foreach (['ranking' => [0, 1000000], 'itilcategories_id' => [0, PHP_INT_MAX]] as $f => [$min, $max]) {
            if (isset($input[$f])) {
                $input[$f] = max($min, min($max, (int) $input[$f]));
            }
        }
        $trigger = $input['trigger_event'] ?? ($this->fields['trigger_event'] ?? '');
        $form    = $input['form_ref'] ?? ($this->fields['form_ref'] ?? '');
        if ($trigger === self::TRIGGER_FORM && $form === '') {
            Session::addMessageAfterRedirect(__('Select the form that starts this workflow', 'processflow'), false, WARNING);
        }
        $input['date_mod'] = PluginProcessflowCompat::now();
        return $input;
    }

    public function cleanDBonPurge()
    {
        global $DB;
        foreach (['PluginProcessflowStep', 'PluginProcessflowCondition', 'PluginProcessflowInstance'] as $cls) {
            $obj = new $cls();
            $obj->deleteByCriteria(['plugin_processflow_workflows_id' => $this->getID()], true);
        }
    }

    public function rawSearchOptions()
    {
        $tab   = [];
        $tab[] = ['id' => 'common', 'name' => self::getTypeName(1)];
        $tab[] = [
            'id'            => 1,
            'table'         => $this->getTable(),
            'field'         => 'name',
            'name'          => __('Name'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => 2,
            'table'    => $this->getTable(),
            'field'    => 'id',
            'name'     => __('ID'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => 3,
            'table'    => $this->getTable(),
            'field'    => 'is_active',
            'name'     => __('Active'),
            'datatype' => 'bool',
        ];
        $tab[] = [
            'id'       => 4,
            'table'    => $this->getTable(),
            'field'    => 'trigger_event',
            'name'     => __('Trigger', 'processflow'),
            'datatype' => 'specific',
        ];
        $tab[] = [
            'id'       => 5,
            'table'    => 'glpi_itilcategories',
            'field'    => 'completename',
            'name'     => __('Category'),
            'datatype' => 'dropdown',
        ];
        $tab[] = [
            'id'       => 6,
            'table'    => $this->getTable(),
            'field'    => 'ranking',
            'name'     => __('Ranking', 'processflow'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => 7,
            'table'    => $this->getTable(),
            'field'    => 'form_ref',
            'name'     => __('Form', 'processflow'),
            'datatype' => 'specific',
        ];
        $tab[] = [
            'id'       => 8,
            'table'    => $this->getTable(),
            'field'    => 'ticket_type',
            'name'     => _n('Type', 'Types', 1),
            'datatype' => 'specific',
        ];
        $tab[] = [
            'id'       => 16,
            'table'    => $this->getTable(),
            'field'    => 'comment',
            'name'     => __('Comments'),
            'datatype' => 'text',
        ];
        $tab[] = [
            'id'       => 19,
            'table'    => $this->getTable(),
            'field'    => 'date_mod',
            'name'     => __('Last update'),
            'datatype' => 'datetime',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => 80,
            'table'    => 'glpi_entities',
            'field'    => 'completename',
            'name'     => Entity::getTypeName(1),
            'datatype' => 'dropdown',
        ];
        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        switch ($field) {
            case 'trigger_event':
                return PluginProcessflowCompat::e(self::getTriggers()[$values[$field]] ?? $values[$field]);
            case 'ticket_type':
                return PluginProcessflowCompat::e(self::getTicketTypes()[$values[$field]] ?? $values[$field]);
            case 'form_ref':
                return PluginProcessflowCompat::e(PluginProcessflowFormbridge::getFormLabel((string) $values[$field]));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public function showForm($ID, array $options = [])
    {
        return PluginProcessflowCompat::safe(function () use ($ID, $options) {
            $this->renderForm($ID, $options);
        }, 'workflow form');
    }

    protected function renderForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);
        if (!$ID) {
            $this->fields['is_active']             = 0;
            $this->fields['is_recursive']          = 1;
            $this->fields['trigger_event']         = self::TRIGGER_CREATE;
            $this->fields['include_subcategories'] = 1;
            $this->fields['ranking']               = 10;
            $this->fields['run_once']              = 1;
            $this->fields['conditions_logic']      = 'AND';
        }
        $this->showFormHeader($options);
        $e = [PluginProcessflowCompat::class, 'e'];

        echo "<tr class='tab_bg_1'><td><label for='pf_name'>" . __('Name') . " <span class='red'>*</span></label></td>";
        echo "<td><input type='text' id='pf_name' class='form-control' name='name' value='" . $e($this->fields['name']) . "' required></td>";
        echo "<td>" . __('Active') . "</td><td>";
        Dropdown::showYesNo('is_active', $this->fields['is_active']);
        echo "</td></tr>";

        echo "<tr class='tab_bg_1'><th colspan='4'>" . __('When does this workflow start?', 'processflow') . "</th></tr>";

        echo "<tr class='tab_bg_1'><td>" . __('Trigger', 'processflow') . "</td><td>";
        Dropdown::showFromArray('trigger_event', self::getTriggers(), [
            'value' => $this->fields['trigger_event'],
            'rand'  => 'pftrigger',
        ]);
        echo "</td><td>" . __('Ticket type') . "</td><td>";
        Dropdown::showFromArray('ticket_type', self::getTicketTypes(), ['value' => $this->fields['ticket_type']]);
        echo "</td></tr>";

        echo "<tr class='tab_bg_1'><td>" . __('Service catalog category', 'processflow') . "</td><td>";
        ITILCategory::dropdown([
            'name'                => 'itilcategories_id',
            'value'               => $this->fields['itilcategories_id'],
            'entity'              => $this->fields['entities_id'] ?? 0,
            'emptylabel'          => __('Any category', 'processflow'),
        ]);
        echo "</td><td>" . __('Include sub-categories', 'processflow') . "</td><td>";
        Dropdown::showYesNo('include_subcategories', $this->fields['include_subcategories']);
        echo "</td></tr>";

        echo "<tr class='tab_bg_1'><td>" . __('Form', 'processflow') . "</td><td>";
        $forms = ['' => __('Any / no form', 'processflow')] + PluginProcessflowFormbridge::getForms();
        Dropdown::showFromArray('form_ref', $forms, ['value' => $this->fields['form_ref']]);
        echo "<div class='text-muted small mt-1'>" . PluginProcessflowFormbridge::describeSources() . "</div>";
        echo "</td><td>" . __('Entry conditions must match', 'processflow') . "</td><td>";
        Dropdown::showFromArray('conditions_logic', [
            'AND' => __('All conditions (AND)', 'processflow'),
            'OR'  => __('Any condition (OR)', 'processflow'),
        ], ['value' => $this->fields['conditions_logic']]);
        echo "</td></tr>";

        echo "<tr class='tab_bg_1'><th colspan='4'>" . __('Execution', 'processflow') . "</th></tr>";
        echo "<tr class='tab_bg_1'><td>" . __('Ranking (lower runs first)', 'processflow') . "</td><td>";
        echo "<input type='number' class='form-control' name='ranking' min='0' value='" . (int) $this->fields['ranking'] . "'>";
        echo "</td><td>" . __('Stop evaluating other workflows when this one matches', 'processflow') . "</td><td>";
        Dropdown::showYesNo('stop_further', $this->fields['stop_further']);
        echo "</td></tr>";
        echo "<tr class='tab_bg_1'><td>" . __('Run only once per ticket', 'processflow') . "</td><td>";
        Dropdown::showYesNo('run_once', $this->fields['run_once']);
        echo "</td><td>" . __('Comments') . "</td><td>";
        echo "<textarea class='form-control' name='comment' rows='3'>" . $e($this->fields['comment']) . "</textarea>";
        echo "</td></tr>";

        $this->showFormButtons($options);
        return true;
    }

    /**
     * Active workflows that could apply to a ticket, ordered by ranking.
     */
    public static function getCandidates(Ticket $ticket, string $trigger): array
    {
        global $DB;

        $entity  = (int) $ticket->fields['entities_id'];
        $tree    = PluginProcessflowCompat::entityAndAncestors($entity);
        $result  = [];

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'is_active' => 1,
                'OR'        => [
                    ['entities_id' => $entity],
                    ['entities_id' => $tree, 'is_recursive' => 1],
                ],
            ],
            'ORDER' => ['ranking ASC', 'id ASC'],
        ]);
        foreach ($iterator as $row) {
            $t = $row['trigger_event'];
            $ok = ($t === $trigger)
                || ($trigger === self::TRIGGER_CREATE && $t === self::TRIGGER_FORM);
            if ($ok) {
                $result[] = $row;
            }
        }
        return $result;
    }

    /**
     * Scope check: ticket type, category tree, form.
     * Returns true / false, or null when the form origin cannot be determined yet.
     */
    public static function scopeMatches(array $wf, Ticket $ticket): ?bool
    {
        if ((int) $wf['ticket_type'] > 0 && (int) $wf['ticket_type'] !== (int) $ticket->fields['type']) {
            return false;
        }
        $cat = (int) $wf['itilcategories_id'];
        if ($cat > 0) {
            $tcat = (int) $ticket->fields['itilcategories_id'];
            if ($tcat !== $cat) {
                if (!$wf['include_subcategories'] || !$tcat
                    || !in_array($cat, array_map('intval', getAncestorsOf('glpi_itilcategories', $tcat)), true)) {
                    return false;
                }
            }
        }
        if ($wf['trigger_event'] === self::TRIGGER_FORM || $wf['form_ref'] !== '') {
            $form = PluginProcessflowFormbridge::getTicketFormRef($ticket->getID());
            if ($form === null) {
                // Form engines link the answers to the ticket only after the ticket exists:
                // defer the decision (shutdown callback + automatic action re-check).
                return null;
            }
            if ($wf['form_ref'] !== '' && $form !== $wf['form_ref']) {
                return false;
            }
        }
        return true;
    }

    /** Manual workflows available for a ticket (used by the ticket tab). */
    public static function getManualFor(Ticket $ticket): array
    {
        $out = [];
        foreach (self::getCandidates($ticket, self::TRIGGER_MANUAL) as $wf) {
            if (self::scopeMatches($wf, $ticket)) {
                $out[$wf['id']] = $wf['name'];
            }
        }
        return $out;
    }
}

if (PluginProcessflowCompat::typedProperties()) {
    class PluginProcessflowWorkflow extends PluginProcessflowWorkflowBase
    {
        public static string $rightname = 'plugin_processflow_workflow';
        public bool $dohistory = true;
    }
} else {
    class PluginProcessflowWorkflow extends PluginProcessflowWorkflowBase
    {
        public static $rightname = 'plugin_processflow_workflow';
        public $dohistory = true;
    }
}
