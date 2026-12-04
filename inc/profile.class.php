<?php

/**
 * Rights management (tab on Administration > Profiles).
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Logic of PluginProcessflowProfile. The concrete class (end of file) only declares the GLPI
 * properties, typed or untyped depending on the GLPI version (GLPI 12 types them).
 */
abstract class PluginProcessflowProfileBase extends Profile
{

    public static function getAllRights(): array
    {
        $rights = [READ => __('Read'), CREATE => __('Create'), UPDATE => __('Update'), PURGE => ['short' => __('Purge'), 'long' => _x('button', 'Delete permanently')]];
        return [
            [
                'itemtype' => 'PluginProcessflowWorkflow',
                'label'    => PluginProcessflowWorkflow::getTypeName(Session::getPluralNumber()),
                'field'    => PluginProcessflowWorkflow::$rightname,
                'rights'   => $rights,
            ],
        ];
    }

    public static function installRights(): void
    {
        global $DB;
        $all    = READ | CREATE | UPDATE | PURGE;
        $rights = [PluginProcessflowWorkflow::$rightname];

        foreach ($rights as $right) {
            if (!countElementsInTable('glpi_profilerights', ['name' => $right])) {
                ProfileRight::addProfileRights([$right]);
                // Least privilege: only profiles that can update the GLPI configuration get it by default
                foreach ($DB->request(['SELECT' => 'profiles_id', 'FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'config', 'rights' => ['&', UPDATE]]]) as $r) {
                    $DB->update('glpi_profilerights', ['rights' => $all], ['profiles_id' => $r['profiles_id'], 'name' => $right]);
                }
            }
            if (isset($_SESSION['glpiactiveprofile']) && Session::haveRight('config', UPDATE)) {
                $_SESSION['glpiactiveprofile'][$right] = $all;
            }
        }
    }

    public static function uninstallRights(): void
    {
        $rights = [PluginProcessflowWorkflow::$rightname, 'plugin_processflow_connection'];
        ProfileRight::deleteProfileRights($rights);
        foreach ($rights as $right) {
            if (isset($_SESSION['glpiactiveprofile'])) {
                unset($_SESSION['glpiactiveprofile'][$right]);
            }
        }
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && $item->getField('interface') !== 'helpdesk') {
            return self::createTabEntry(__('ProcessFlow', 'processflow'));
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Profile)) {
            return true;
        }
        $profile = new Profile();
        $profile->getFromDB($item->getID());
        $canedit = Session::haveRightsOr(static::$rightname, [CREATE, UPDATE, PURGE]);

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . $profile->getFormURL() . "'>";
        }
        $profile->displayRightsChoiceMatrix(self::getAllRights(), [
            'canedit'       => $canedit,
            'default_class' => 'tab_bg_2',
            'title'         => __('Process workflows', 'processflow'),
        ]);
        if ($canedit) {
            echo "<div class='center'>";
            echo Html::hidden('id', ['value' => $item->getID()]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo "</div>";
            Html::closeForm();
        }
        echo "</div>";
        return true;
    }
}

if (PluginProcessflowCompat::typedProperties()) {
    class PluginProcessflowProfile extends PluginProcessflowProfileBase
    {
        public static string $rightname = 'profile';
    }
} else {
    class PluginProcessflowProfile extends PluginProcessflowProfileBase
    {
        public static $rightname = 'profile';
    }
}
