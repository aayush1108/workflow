<?php

/** ProcessFlow – add / remove conditions. @license GPLv3+ */
include __DIR__ . '/_bootstrap.php';

Session::checkRight(PluginProcessflowWorkflow::$rightname, UPDATE);

$cond = new PluginProcessflowCondition();

if (isset($_POST['add'])) {
    $cond->check(-1, CREATE, $_POST);
    $cond->add($_POST);
} elseif (isset($_POST['purge'])) {
    $cond->check($_POST['id'], PURGE);
    $cond->delete($_POST, true);
}
Html::back();
