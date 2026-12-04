<?php

/** ProcessFlow – step editor. @license GPLv3+ */
include __DIR__ . '/_bootstrap.php';

Session::checkRight(PluginProcessflowWorkflow::$rightname, READ);

$step = new PluginProcessflowStep();

$designer = static function (int $wid): string {
    return PluginProcessflowWorkflow::getFormURLWithID($wid) . '&forcetab=PluginProcessflowStep$1';
};

if (isset($_POST['add'])) {
    $step->check(-1, CREATE, $_POST);
    $id = $step->add($_POST);
    if ($id && ($_POST['step_type'] ?? '') === 'condition') {
        Html::redirect(PluginProcessflowCompat::frontUrl('step.form.php', ['id' => $id]));
    }
    Html::redirect($designer((int) $_POST['plugin_processflow_workflows_id']));
} elseif (isset($_POST['update'])) {
    $step->check($_POST['id'], UPDATE);
    $step->update($_POST);
    if (($_POST['step_type'] ?? '') === 'condition') {
        Html::back();
    }
    Html::redirect($designer((int) $step->fields['plugin_processflow_workflows_id']));
} elseif (isset($_POST['purge'])) {
    $step->check($_POST['id'], PURGE);
    $wid = (int) $step->fields['plugin_processflow_workflows_id'];
    $step->delete($_POST, true);
    Html::redirect($designer($wid));
} else {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id) {
        $step->check($id, READ);
    } else {
        $parent = ['plugin_processflow_workflows_id' => (int) ($_GET['plugin_processflow_workflows_id'] ?? 0)];
        $step->check(-1, CREATE, $parent);
    }
    Html::header(PluginProcessflowStep::getTypeName(1), '', 'config', 'PluginProcessflowWorkflow');
    $step->showForm($id, [
        'plugin_processflow_workflows_id' => (int) ($_GET['plugin_processflow_workflows_id'] ?? 0),
        'step_type'                       => is_string($_GET['step_type'] ?? null) && isset(PluginProcessflowStep::getStepTypes()[$_GET['step_type']]) ? $_GET['step_type'] : 'notify',
    ]);
    Html::footer();
}
