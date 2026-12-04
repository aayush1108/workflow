<?php

/**
 * Bridge to service-catalog forms:
 *  - GLPI 11/12 native forms (Glpi\Form\Form, tables glpi_forms_*)
 *  - Formcreator plugin (GLPI 10)
 * Form references are stored as "<source>:<id>", e.g. "glpi:4" or "formcreator:12".
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginProcessflowFormbridge
{
    private static $linkTable = false;

    public static function hasFormcreator(): bool
    {
        global $DB;
        return $DB->tableExists('glpi_plugin_formcreator_forms')
            && class_exists('Plugin') && Plugin::isPluginActive('formcreator');
    }

    public static function hasNativeForms(): bool
    {
        global $DB;
        return $DB->tableExists('glpi_forms_forms');
    }

    public static function describeSources(): string
    {
        $src = [];
        if (self::hasNativeForms()) {
            $src[] = __('GLPI forms', 'processflow');
        }
        if (self::hasFormcreator()) {
            $src[] = 'Formcreator';
        }
        return $src
            ? sprintf(__('Form sources detected: %s', 'processflow'), implode(', ', $src))
            : __('No form engine detected – category/conditions can still be used', 'processflow');
    }

    /** @return array<string,string> ref => label */
    public static function getForms(): array
    {
        global $DB;
        $out = [];
        if (self::hasNativeForms()) {
            $where = $DB->fieldExists('glpi_forms_forms', 'is_deleted') ? ['is_deleted' => 0] : [];
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_forms_forms', 'WHERE' => $where, 'ORDER' => 'name']) as $r) {
                $out['glpi:' . $r['id']] = __('Form', 'processflow') . ' » ' . $r['name'];
            }
        }
        if (self::hasFormcreator()) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_plugin_formcreator_forms', 'WHERE' => ['is_deleted' => 0], 'ORDER' => 'name']) as $r) {
                $out['formcreator:' . $r['id']] = 'Formcreator » ' . $r['name'];
            }
        }
        return $out;
    }

    public static function getFormLabel(?string $ref, bool $withSource = true): string
    {
        global $DB;
        if (!$ref) {
            return '';
        }
        [$src, $id] = array_pad(explode(':', $ref, 2), 2, 0);
        $table = $src === 'glpi' ? 'glpi_forms_forms' : ($src === 'formcreator' ? 'glpi_plugin_formcreator_forms' : null);
        if ($table && $DB->tableExists($table)) {
            $it = $DB->request(['SELECT' => 'name', 'FROM' => $table, 'WHERE' => ['id' => (int) $id]]);
            if (count($it)) {
                $name = $it->current()['name'];
                return $withSource ? ($src === 'glpi' ? __('Form', 'processflow') : 'Formcreator') . ' » ' . $name : $name;
            }
        }
        return $ref;
    }

    /** Find the native-forms table that links an answers set to created items. */
    private static function nativeLinkTable(): ?string
    {
        global $DB;
        if (self::$linkTable !== false) {
            return self::$linkTable;
        }
        self::$linkTable = null;
        $candidates = [
            'glpi_forms_answerssets_formdestinationitems',
            'glpi_forms_destinations_answerssets_formdestinationitems',
        ];
        foreach ($DB->listTables('glpi\_forms\_%') as $t) {
            $candidates[] = is_array($t) ? reset($t) : $t;
        }
        foreach (array_unique($candidates) as $table) {
            if ($DB->tableExists($table)
                && $DB->fieldExists($table, 'forms_answerssets_id')
                && $DB->fieldExists($table, 'itemtype')
                && $DB->fieldExists($table, 'items_id')) {
                self::$linkTable = $table;
                break;
            }
        }
        return self::$linkTable;
    }

    /** @return array{0:string,1:int}|null [source, answers id] */
    private static function getAnswerRef(int $tickets_id): ?array
    {
        global $DB;
        if (self::hasNativeForms() && ($link = self::nativeLinkTable())) {
            $it = $DB->request([
                'SELECT' => 'forms_answerssets_id',
                'FROM'   => $link,
                'WHERE'  => ['itemtype' => 'Ticket', 'items_id' => $tickets_id],
                'LIMIT'  => 1,
            ]);
            if (count($it)) {
                return ['glpi', (int) $it->current()['forms_answerssets_id']];
            }
        }
        if ($DB->tableExists('glpi_plugin_formcreator_formanswers')) {
            $it = $DB->request([
                'SELECT' => 'items_id',
                'FROM'   => 'glpi_items_tickets',
                'WHERE'  => ['itemtype' => 'PluginFormcreatorFormAnswer', 'tickets_id' => $tickets_id],
                'LIMIT'  => 1,
            ]);
            if (count($it)) {
                return ['formcreator', (int) $it->current()['items_id']];
            }
            if ($DB->tableExists('glpi_plugin_formcreator_issues')) {
                // Formcreator 2.x "issues" view keeps original formanswer ↔ ticket mapping
                $it = $DB->request([
                    'SELECT' => 'original_id',
                    'FROM'   => 'glpi_plugin_formcreator_issues',
                    'WHERE'  => ['itemtype' => 'Ticket', 'items_id' => $tickets_id],
                    'LIMIT'  => 1,
                ]);
                if (count($it) && ($oid = (int) $it->current()['original_id'])) {
                    return ['formcreator', $oid];
                }
            }
        }
        return null;
    }

    /** "glpi:4" / "formcreator:12" or null when the ticket does not come from a form (yet). */
    public static function getTicketFormRef(int $tickets_id): ?string
    {
        global $DB;
        $ref = self::getAnswerRef($tickets_id);
        if (!$ref) {
            return null;
        }
        [$src, $aid] = $ref;
        if ($src === 'glpi') {
            $it = $DB->request(['SELECT' => 'forms_forms_id', 'FROM' => 'glpi_forms_answerssets', 'WHERE' => ['id' => $aid]]);
            return count($it) ? 'glpi:' . $it->current()['forms_forms_id'] : null;
        }
        $it = $DB->request(['SELECT' => 'plugin_formcreator_forms_id', 'FROM' => 'glpi_plugin_formcreator_formanswers', 'WHERE' => ['id' => $aid]]);
        return count($it) ? 'formcreator:' . $it->current()['plugin_formcreator_forms_id'] : null;
    }

    /**
     * GLPI native forms store the *key* of a dropdown / radio / checkbox choice
     * ("1", ["1","3"]) and {itemtype, items_id} for GLPI object questions.
     * Turn them into what the requester actually saw ("Apple Device (Macbook)").
     */
    public static function readableAnswer(int $question_id, $raw)
    {
        global $DB;
        try {
            if (is_array($raw) && isset($raw['itemtype'], $raw['items_id']) && is_string($raw['itemtype'])) {
                $ids = (array) $raw['items_id'];
                $names = [];
                foreach ($ids as $id) {
                    if (is_numeric($id) && (int) $id > 0 && is_a($raw['itemtype'], 'CommonDBTM', true)) {
                        $names[] = Dropdown::getDropdownName(getTableForItemType($raw['itemtype']), (int) $id, false, true, false, '');
                    }
                }
                return implode(', ', array_filter(array_map('strval', $names), 'strlen'));
            }
            if ($question_id <= 0 || !$DB->tableExists('glpi_forms_questions')) {
                return $raw;
            }
            static $cache = [];
            if (!array_key_exists($question_id, $cache)) {
                $cache[$question_id] = [];
                $it = $DB->request(['SELECT' => 'extra_data', 'FROM' => 'glpi_forms_questions', 'WHERE' => ['id' => $question_id]]);
                if (count($it)) {
                    $extra = json_decode((string) $it->current()['extra_data'], true);
                    if (is_array($extra) && isset($extra['options']) && is_array($extra['options'])) {
                        $cache[$question_id] = $extra['options'];
                    }
                }
            }
            $options = $cache[$question_id];
            if ($options === []) {
                return $raw;
            }
            $map = static fn ($v) => (is_scalar($v) && array_key_exists((string) $v, $options)) ? (string) $options[(string) $v] : $v;
            return is_array($raw) ? array_map($map, $raw) : $map($raw);
        } catch (Throwable $e) {
            return $raw;
        }
    }

    /**
     * Form answers as [question label => answer] (raw labels).
     * @return array<int,array{0:string,1:string}>
     */
    public static function getAnswerPairs(int $tickets_id): array
    {
        global $DB;
        $ref = self::getAnswerRef($tickets_id);
        if (!$ref) {
            return [];
        }
        [$src, $aid] = $ref;
        $pairs = [];
        if ($src === 'glpi') {
            $it = $DB->request(['SELECT' => 'answers', 'FROM' => 'glpi_forms_answerssets', 'WHERE' => ['id' => $aid]]);
            if (count($it)) {
                $answers = json_decode((string) $it->current()['answers'], true) ?: [];
                foreach ($answers as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    $label = $a['question_label'] ?? ($a['label'] ?? '');
                    $raw   = $a['raw_answer'] ?? ($a['value'] ?? ($a['answer'] ?? ''));
                    $raw   = self::readableAnswer((int) ($a['question_id'] ?? 0), $raw);
                    $pairs[] = [self::flatten($label), self::flatten($raw)];
                }
            }
        } else {
            $join = $DB->tableExists('glpi_plugin_formcreator_questions');
            $req  = [
                'SELECT' => $join ? ['a.answer', 'q.name'] : ['a.answer'],
                'FROM'   => 'glpi_plugin_formcreator_answers AS a',
                'WHERE'  => ['a.plugin_formcreator_formanswers_id' => $aid],
            ];
            if ($join) {
                $req['LEFT JOIN'] = ['glpi_plugin_formcreator_questions AS q' => ['ON' => ['a' => 'plugin_formcreator_questions_id', 'q' => 'id']]];
            }
            foreach ($DB->request($req) as $r) {
                $pairs[] = [self::flatten($r['name'] ?? ''), self::flatten($r['answer'])];
            }
        }
        return $pairs;
    }

    /**
     * Answers indexed by lower-cased question label, used by {answer:Label}.
     * Falls back to "Label: value" lines of the ticket description (what GLPI forms
     * and Formcreator write by default), so it also works without the answer tables.
     */
    public static function getTicketAnswers(int $tickets_id, string $content = ''): array
    {
        $out = [];
        $content = PluginProcessflowCompat::limit(html_entity_decode((string) PluginProcessflowCompat::fromDb($content), ENT_QUOTES, 'UTF-8'), 100000);
        $text    = trim(html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</li>', '</div>', '</tr>'], "\n", $content)), ENT_QUOTES, 'UTF-8'));
        foreach (preg_split('/\R/', $text) as $line) {
            if (preg_match('/^\s*(?:\d+[\).]\s*)?([^:]{1,120}?)\s*:\s*(.+)$/u', $line, $m)) {
                $out[mb_strtolower(trim($m[1]))] = trim($m[2]);
            }
        }
        foreach (self::getAnswerPairs($tickets_id) as [$label, $value]) {
            if ($label !== '') {
                $out[mb_strtolower(trim($label))] = $value;
            }
        }
        return $out;
    }

    /** All answers flattened as "Question: answer" lines, for the form_answer condition. */
    public static function getTicketAnswersText(int $tickets_id): string
    {
        return implode("\n", array_map(fn ($p) => trim($p[0] . ': ' . $p[1]), self::getAnswerPairs($tickets_id)));
    }

    private static function flatten($v): string
    {
        if (is_array($v)) {
            return implode(', ', array_map([self::class, 'flatten'], $v));
        }
        $d = is_string($v) ? json_decode($v, true) : null;
        if (is_array($d)) {
            return self::flatten($d);
        }
        $v = (string) PluginProcessflowCompat::fromDb((string) $v);
        return PluginProcessflowCompat::limit(trim(html_entity_decode(strip_tags(html_entity_decode($v, ENT_QUOTES, 'UTF-8')), ENT_QUOTES, 'UTF-8')), 5000);
    }
}
