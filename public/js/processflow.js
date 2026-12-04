/* ProcessFlow – UI helpers (GPLv3+) */
(function ($) {
    'use strict';
    if (!$) { return; }

    function toggleStepConfig() {
        var type = $('select[name="step_type"]').val();
        $('.pf-step-config').each(function () {
            var on = $(this).data('type') === type;
            $(this).toggle(on);
            // disabled inputs are not posted: only the active type is submitted
            $(this).find(':input').prop('disabled', !on);
        });
    }

    function toggleConditionValue($form) {
        var field = $form.find('select[name="field"]').val();
        $form.find('.pf-cond-value').each(function () {
            var on = $(this).data('field') === field;
            $(this).toggle(on);
            $(this).find(':input').prop('disabled', !on);
        });
    }

    function init(root) {
        var $root = $(root || document);
        if ($root.find('.pf-step-config').length) {
            toggleStepConfig();
        }
        $root.find('.pf-condition-add').each(function () { toggleConditionValue($(this)); });
    }

    $(document).on('change', 'select[name="step_type"]', toggleStepConfig);
    $(document).on('change', '.pf-condition-add select[name="field"]', function () {
        toggleConditionValue($(this).closest('.pf-condition-add'));
    });
    $(function () { init(); });
    // Tabs are loaded with AJAX
    $(document).ajaxComplete(function () { setTimeout(function () { init(); }, 50); });
    $(document).on('glpi.tab.loaded', function () { init(); });
})(window.jQuery);
