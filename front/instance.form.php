<?php

/** ProcessFlow – manual start / cancel from the ticket tab. @license GPLv3+ */
include __DIR__ . '/_bootstrap.php';

Session::checkLoginUser();

if (isset($_POST['start'])) {
    $ticket = new Ticket();
    $ticket->check((int) ($_POST['tickets_id'] ?? 0), UPDATE);
    $wid = (int) ($_POST['plugin_processflow_workflows_id'] ?? 0);
    if (isset(PluginProcessflowWorkflow::getManualFor($ticket)[$wid])) {
        PluginProcessflowEngine::start($wid, $ticket);
        Session::addMessageAfterRedirect(__('Workflow started', 'processflow'));
    }
} elseif (isset($_POST['decide_pass']) || isset($_POST['decide_fail'])) {
    $row = PluginProcessflowInstance::getRow((int) ($_POST['id'] ?? 0));
    if ($row && $row['itemtype'] === 'Ticket') {
        $ticket = new Ticket();
        $ticket->check((int) $row['items_id'], UPDATE);
        $comment = PluginProcessflowCompat::limit(PluginProcessflowCompat::oneLine(PluginProcessflowCompat::fromPost((string) ($_POST['comment'] ?? ''))), 500);
        PluginProcessflowEngine::decide((int) $row['id'], isset($_POST['decide_pass']), $comment);
    }
} elseif (isset($_POST['cancel'])) {
    $row = PluginProcessflowInstance::getRow((int) ($_POST['id'] ?? 0));
    if ($row && $row['itemtype'] === 'Ticket') {
        $ticket = new Ticket();
        $ticket->check((int) $row['items_id'], UPDATE);
        if (in_array($row['status'], [PluginProcessflowInstance::STATUS_RUNNING, PluginProcessflowInstance::STATUS_WAITING, PluginProcessflowInstance::STATUS_PENDING_FORM], true)) {
            PluginProcessflowInstance::finish((int) $row['id'], PluginProcessflowInstance::STATUS_CANCELLED,
                sprintf(__('Cancelled by %s', 'processflow'), getUserName(Session::getLoginUserID())));
        }
    }
}
Html::back();
