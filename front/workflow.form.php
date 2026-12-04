<?php

/** ProcessFlow – workflow form. @license GPLv3+ */
include __DIR__ . '/_bootstrap.php';

Session::checkRight(PluginProcessflowWorkflow::$rightname, READ);

$wf = new PluginProcessflowWorkflow();

if (isset($_POST['create_sample'])) {
    $wf->check(-1, CREATE, $_POST);
    $id = PluginProcessflowTemplates::create((string) ($_POST['template'] ?? 'hardware'));
    Html::redirect($id ? PluginProcessflowWorkflow::getFormURLWithID($id) . '&forcetab=PluginProcessflowStep$1' : PluginProcessflowCompat::frontUrl('workflow.php'));
} elseif (isset($_POST['add'])) {
    $wf->check(-1, CREATE, $_POST);
    if ($id = $wf->add($_POST)) {
        Html::redirect(PluginProcessflowWorkflow::getFormURLWithID($id) . '&forcetab=PluginProcessflowStep$1');
    }
    Html::back();
} elseif (isset($_POST['update'])) {
    $wf->check($_POST['id'], UPDATE);
    $wf->update($_POST);
    Html::back();
} elseif (isset($_POST['purge'])) {
    $wf->check($_POST['id'], PURGE);
    $wf->delete($_POST, true);
    $wf->redirectToList();
} else {
    Html::header(
        PluginProcessflowWorkflow::getTypeName(Session::getPluralNumber()),
        '',
        'config',
        'PluginProcessflowWorkflow'
    );
    $wf->display(['id' => (int) ($_GET['id'] ?? 0)]);
    Html::footer();
}
