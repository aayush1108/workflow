<?php

/**
 * Ready-made service catalog workflows.
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginProcessflowTemplates
{
    /** Templates are plain PHP text: sanitize like a form submission before add()/update(). */
    private static function dbAdd(CommonDBTM $item, array $input)
    {
        return $item->add(PluginProcessflowCompat::toDb($input));
    }

    private static function dbUpdate(CommonDBTM $item, array $input): bool
    {
        return (bool) $item->update(PluginProcessflowCompat::toDb($input));
    }

    private static function category(string $name): int
    {
        global $DB;
        $it = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories', 'WHERE' => ['name' => $name], 'LIMIT' => 1]);
        if (count($it)) {
            return (int) $it->current()['id'];
        }
        $cat = new ITILCategory();
        return (int) self::dbAdd($cat, [
            'name' => $name, 'entities_id' => 0, 'is_recursive' => 1,
            'is_request' => 1, 'is_incident' => 0, 'is_helpdeskvisible' => 1,
        ]);
    }

    public static function getList(): array
    {
        return [
            'device_request'    => __('Student device request (checklist)', 'processflow'),
            'device_transfer'   => __('Student device – transfer between schools (checklist)', 'processflow'),
            'device_collection' => __('Student device – return / collection (checklist)', 'processflow'),
            'vpn_install'       => __('VPN install – staff (approval + checklist)', 'processflow'),
        ];
    }

    public static function create(string $key): int
    {
        switch ($key) {
            case 'device_request':
                return self::deviceRequest();
            case 'vpn_install':
                return self::vpnInstall();
            case 'device_transfer':
                return self::deviceTransfer();
            case 'device_collection':
                return self::deviceCollection();
        }
        return 0;
    }

    private static function groupId(string $name): int
    {
        global $DB;
        $it = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_groups', 'WHERE' => ['OR' => [['name' => $name], ['completename' => $name]]], 'LIMIT' => 1]);
        return count($it) ? (int) $it->current()['id'] : 0;
    }

    private static function userId(string $first, string $last): int
    {
        global $DB;
        $it = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['firstname' => $first, 'realname' => $last, 'is_deleted' => 0], 'LIMIT' => 1]);
        return count($it) ? (int) $it->current()['id'] : 0;
    }

    /**
     * Generic builder: $defs = key => [name, type, config], $conds = condition rows for the first
     * (condition) step, $routes = key => [true target key|0|-1, false target key|0|-1].
     */
    private static function build(array $wfInput, array $defs, array $conds, array $routes): int
    {
        $wf  = new PluginProcessflowWorkflow();
        $wid = (int) self::dbAdd($wf, $wfInput + [
            'entities_id' => $_SESSION['glpiactive_entity'] ?? 0, 'is_recursive' => 1, 'is_active' => 0,
            'trigger_event' => PluginProcessflowWorkflow::TRIGGER_CREATE, 'ticket_type' => 0,
            'ranking' => 10, 'stop_further' => 1, 'run_once' => 1,
        ]);
        if (!$wid) {
            return 0;
        }
        $step = new PluginProcessflowStep();
        $ids  = [];
        $rank = 10;
        foreach ($defs as $key => [$name, $type, $cfg]) {
            $ids[$key] = (int) self::dbAdd($step, [
                'plugin_processflow_workflows_id' => $wid, 'rank' => $rank, 'name' => $name,
                'step_type' => $type, 'config' => $cfg,
            ]);
            $rank += 10;
        }
        $first = (int) reset($ids);
        $c = new PluginProcessflowCondition();
        foreach ($conds as $i => [$field, $op, $value]) {
            self::dbAdd($c, ['plugin_processflow_workflows_id' => $wid, 'plugin_processflow_steps_id' => $first,
                'field' => $field, 'operator' => $op, 'value' => $value, 'rank' => $i]);
        }
        $res = static fn ($v) => is_string($v) ? ($ids[$v] ?? 0) : (int) $v;
        foreach ($routes as $key => [$t, $f]) {
            self::dbUpdate($step, ['id' => $ids[$key], 'goto_true' => $res($t), 'goto_false' => $res($f)]);
        }
        return $wid;
    }

    private static function checklist(string $desc, string $mode = 'ticket_assignee', int $group = 0, int $user = 0): array
    {
        return ['content' => $desc, 'assignee_mode' => $mode, 'groups_id_tech' => $group, 'users_id_tech' => $user, 'wait_done' => 1];
    }

    /** "Student Device - Device Transfer Request for Elementary/Middle Schools" */
    public static function deviceTransfer(): int
    {
        $l1 = self::groupId('L1 - Tech Support');
        $l2 = self::groupId('Notify - L2 Support Techs');
        return self::build(
            [
                'name' => 'Student Device - Device Transfer Request for Elementary/Middle Schools',
                'comment' => 'Use this ticket when a student is transferring to another school.',
                'itilcategories_id' => self::category('Chromebook - Student device transfer'),
            ],
            [
                'cond'     => ['Required Information', 'condition', []],
                'assign1'  => ['Ticket assigned', 'assign', ['target_type' => 'group', 'target_id' => $l1, 'role' => CommonITILActor::ASSIGN, 'replace' => 0]],
                'pickup'   => ['Device/charger is picked up', 'task', self::checklist('Device/charger is picked up and brought back to SCC')],
                'handover' => ['Device and Ticket are assigned to tech assigned to transfer school', 'task', self::checklist('Device/charger is given to tech and ticket is re-assigned')],
                'deliver'  => ['Device and charger is delivered to school', 'task', self::checklist('Device and charger is delivered to {answer:School student is transferring to}')],
                'assign2'  => ['Ticket is reassigned', 'assign', ['target_type' => 'group', 'target_id' => $l2, 'role' => CommonITILActor::ASSIGN, 'replace' => 2]],
                'systems'  => ['Device is changed in GAC, Sheets and PS', 'task', self::checklist('Move device info in GAC, Sheets and PS', 'ticket_group')],
                'resolve'  => ['Ticket is resolved', 'close', ['mode' => 'solve', 'solution' => 'Device {answer:Serial number of device} transferred from {answer:Current School} to {answer:School student is transferring to}.']],
                'notify'   => ['Send Notification: Required information not included in ticket', 'notify', [
                    'recipients' => ['requester'], 'subject' => '[#{ticket.id}] Required information not included in ticket',
                    'body' => "Hello {requester.name},\n\nRequired information not included in ticket #{ticket.id} ({ticket.title}).\nPlease submit a new request with the student's name, the device serial number, the current school and the school the student is transferring to.\n\n{ticket.url}",
                ]],
                'close'    => ['Closing ticket due to incomplete information', 'close', ['mode' => 'close', 'solution' => 'Closed: required information not included in ticket.']],
            ],
            [
                ['answer', 'notempty', "Student's name"],
                ['answer', 'notempty', 'Serial number of device'],
                ['answer', 'notempty', 'Current School'],
                ['answer', 'notempty', 'School student is transferring to'],
            ],
            [
                'cond'    => [0, 'notify'],
                'resolve' => [-1, 0],
                'close'   => [-1, 0],
            ]
        );
    }

    /** Device collection / withdrawal (device goes back to the IT extras pool). */
    public static function deviceCollection(): int
    {
        $l2    = self::groupId('Notify - L2 Support Techs');
        $diana = self::userId('Diana', 'Valdez');
        return self::build(
            [
                'name' => 'Student Device - Device Collection (student leaving the district)',
                'comment' => 'Collect the device and charger, check it in and move it to IT extras (PowerSchool, Sheets, Google Admin console).',
                'itilcategories_id' => self::category('Chromebook - Student device collection'),
            ],
            [
                'cond'     => ["Student's Name and Grade", 'condition', []],
                'collect'  => ['Device and Charger are collected', 'task', self::checklist('Device and charger are collected')],
                'bin'      => ['Device is moved to No longer in district bin', 'task', self::checklist('')],
                'diana'    => ['Assignment is changed to Diana', 'assign', ['target_type' => 'user', 'target_id' => $diana, 'role' => CommonITILActor::ASSIGN, 'replace' => 2]],
                'checkin'  => ['Device is checked in', 'task', self::checklist('Device is checked in via PS')],
                'sheets'   => ['Device is moved in sheets', 'task', self::checklist('Move device from school location to IT extras location')],
                'gac'      => ['Device is moved in GAC', 'task', self::checklist('Device is moved from the school-grade OU to IT- extras in GAC', 'fixed', $l2)],
                'cart'     => ['Device and Charger are moved to cart', 'task', self::checklist('Device and Charger are moved to cart')],
                'complete' => ['Process Complete', 'close', ['mode' => 'solve', 'solution' => 'Device collected from {answer:Student\'s name} and returned to IT extras.']],
                'notify'   => ['Send Notification: Student device pickup ticket rejected', 'notify', [
                    'recipients' => ['requester'], 'subject' => '[#{ticket.id}] Student device pickup ticket rejected',
                    'body' => "Hello {requester.name},\n\nYour student device pickup request #{ticket.id} was rejected because the student's name and grade level are required.\nPlease submit a new request with this information.\n\n{ticket.url}",
                ]],
                'closed'   => ['Ticket is closed', 'close', ['mode' => 'close', 'solution' => 'Closed: student name / grade missing.']],
            ],
            [
                ['answer', 'notempty', "Student's name"],
                ['answer', 'notempty', 'Grade Level'],
            ],
            [
                'cond'     => [0, 'notify'],
                'complete' => [-1, 0],
                'closed'   => [-1, 0],
            ]
        );
    }

    private static function missingInfo(string $subject, string $what): array
    {
        return ['notify', [
            'recipients' => ['requester'], 'subject' => '[#{ticket.id}] ' . $subject,
            'body' => "Hello {requester.name},\n\nYour request #{ticket.id} ({ticket.title}) is missing required information: $what.\nPlease submit a new request with this information.\n\n{ticket.url}",
        ]];
    }

    /** Student Device Request – new / replacement device for a student (manual checklist). */
    public static function deviceRequest(): int
    {
        $l1 = self::groupId('L1 - Tech Support');
        $l2 = self::groupId('Notify - L2 Support Techs');
        [$nt, $nc] = self::missingInfo('Required information not included in ticket', "student's name, student ID, school and grade level");
        return self::build(
            ['name' => 'Student Device Request', 'comment' => 'New or replacement Chromebook for a student.',
             'itilcategories_id' => self::category('Chromebook - Student device request')],
            [
                'cond'    => ['Required Information', 'condition', []],
                'assign'  => ['Ticket assigned', 'assign', ['target_type' => 'group', 'target_id' => $l1, 'role' => CommonITILActor::ASSIGN, 'replace' => 0]],
                'enroll'  => ['Enrollment is verified in PowerSchool', 'task', self::checklist('Check that {answer:Student\'s name} (ID {answer:Student ID}) is actively enrolled at {answer:School}')],
                'pick'    => ['Device is pulled from IT extras', 'task', self::checklist('Pick a device and charger from IT extras and label it with the student name')],
                'sheets'  => ['Device is assigned in Sheets', 'task', self::checklist('Record serial number / asset tag for the student in the device sheet')],
                'gac'     => ['Device is moved to school-grade OU in GAC', 'task', self::checklist('Move the device to the {answer:School} / {answer:Grade Level} OU in Google Admin console', 'fixed', $l2)],
                'deliver' => ['Device and charger are delivered to student', 'task', self::checklist('Deliver to {answer:School} and have the student / guardian sign the device agreement')],
                'notify'  => ['Send Notification: Device delivered', 'notify', ['recipients' => ['requester'], 'subject' => '[#{ticket.id}] Device delivered to {answer:Student\'s name}',
                    'body' => "Hello {requester.name},\n\nThe device for {answer:Student's name} has been delivered.\n\n{ticket.url}"]],
                'resolve' => ['Ticket is resolved', 'close', ['mode' => 'solve', 'solution' => 'Device delivered to {answer:Student\'s name}.']],
                'nf'      => ['Send Notification: Required information not included in ticket', $nt, $nc],
                'close'   => ['Closing ticket due to incomplete information', 'close', ['mode' => 'close', 'solution' => 'Closed: required information missing.']],
            ],
            [['answer', 'notempty', "Student's name"], ['answer', 'notempty', 'Student ID'], ['answer', 'notempty', 'School'], ['answer', 'notempty', 'Grade Level']],
            ['cond' => [0, 'nf'], 'resolve' => [-1, 0], 'close' => [-1, 0]]
        );
    }

    /** VPN install for staff: manager approval, then network team checklist. */
    public static function vpnInstall(): int
    {
        $net = self::groupId('Network Team');
        [$nt, $nc] = self::missingInfo('VPN request – information missing', 'computer name, operating system and business reason');
        return self::build(
            ['name' => 'VPN install – staff', 'comment' => 'Remote access (VPN) for a staff member: manager approval, account, client install, MFA, test.',
             'itilcategories_id' => self::category('Network - VPN access')],
            [
                'cond'     => ['Required Information', 'condition', []],
                'approval' => ['Manager approval', 'approval', ['approver_type' => 'requester_manager',
                    'comment' => '{requester.name} requests VPN access for {answer:Computer name}. Reason: {answer:Business reason}', 'timeout_hours' => 72]],
                'assign'   => ['Ticket assigned to Network Team', 'assign', ['target_type' => 'group', 'target_id' => $net, 'role' => CommonITILActor::ASSIGN, 'replace' => 0]],
                'account'  => ['VPN access granted', 'task', self::checklist('Add {requester.login} to the VPN-Users group and assign a VPN license')],
                'client'   => ['VPN client installed on device', 'task', self::checklist('Install / push the VPN client and profile on {answer:Computer name} ({answer:Operating system})')],
                'mfa'      => ['MFA enrolled and connection tested', 'task', self::checklist('Enroll MFA with the user and test a connection from off-site')],
                'notify'   => ['Send Notification: VPN ready', 'notify', ['recipients' => ['requester'], 'subject' => '[#{ticket.id}] Your VPN access is ready',
                    'body' => "Hello {requester.name},\n\nVPN is installed on {answer:Computer name}. Open the VPN client, sign in with your district account and approve the MFA prompt.\n\n{ticket.url}"]],
                'resolve'  => ['Ticket is resolved', 'close', ['mode' => 'solve', 'solution' => 'VPN installed and tested on {answer:Computer name}.']],
                'refused'  => ['Send Notification: VPN request not approved', 'notify', ['recipients' => ['requester'], 'subject' => '[#{ticket.id}] VPN request not approved',
                    'body' => "Hello {requester.name},\n\nYour VPN request was not approved by your manager. {approval.comment}\n\n{ticket.url}"]],
                'close_r'  => ['Ticket is closed (not approved)', 'close', ['mode' => 'close', 'solution' => 'Not approved: {approval.comment}']],
                'nf'       => ['Send Notification: Information missing', $nt, $nc],
                'close'    => ['Closing ticket due to incomplete information', 'close', ['mode' => 'close', 'solution' => 'Closed: required information missing.']],
            ],
            [['answer', 'notempty', 'Computer name'], ['answer', 'notempty', 'Operating system'], ['answer', 'notempty', 'Business reason']],
            ['cond' => [0, 'nf'], 'approval' => [0, 'refused'], 'resolve' => [-1, 0], 'close_r' => [-1, 0], 'close' => [-1, 0]]
        );
    }
}
