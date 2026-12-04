<?php

/** ProcessFlow – list of workflows. @license GPLv3+ */
include __DIR__ . '/_bootstrap.php';

Session::checkRight(PluginProcessflowWorkflow::$rightname, READ);

Html::header(
    PluginProcessflowWorkflow::getTypeName(Session::getPluralNumber()),
    '',
    'config',
    'PluginProcessflowWorkflow'
);

if (Session::haveRight(PluginProcessflowWorkflow::$rightname, CREATE)) {
    echo "<div class='pf-list-actions'>";
    echo "<form method='post' action='" . PluginProcessflowCompat::frontUrl('workflow.form.php') . "' class='d-inline'>";
    Dropdown::showFromArray('template', PluginProcessflowTemplates::getList(), ['width' => '380px']);
    echo " <button type='submit' name='create_sample' value='1' class='btn btn-outline-secondary'><i class='ti ti-template'></i> "
        . __('Create from template', 'processflow') . "</button>";
    Html::closeForm();
    echo "</div>";
}

Search::show('PluginProcessflowWorkflow');

Html::footer();
