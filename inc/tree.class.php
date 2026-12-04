<?php

/**
 * Turns the step graph into a SolarWinds-style tree:
 *   CONDITION SET  ── ON TRUE: step, step, step…   ── ON FALSE: step, step…
 * Used by the designer and by the "Process" tab of tickets.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginProcessflowTree
{
    /** @return array{nodes:array,orphans:array} */
    public static function build(array $steps): array
    {
        if (!$steps) {
            return ['nodes' => [], 'orphans' => []];
        }
        $seen  = [];
        $nodes = self::path((int) array_key_first($steps), $steps, $seen);
        return ['nodes' => $nodes, 'orphans' => array_values(array_diff(array_keys($steps), array_keys($seen)))];
    }

    private static function path(int $cur, array $steps, array &$seen): array
    {
        $out = [];
        while ($cur > 0 && isset($steps[$cur])) {
            if (isset($seen[$cur])) {
                $out[] = ['kind' => 'jump', 'id' => $cur];
                break;
            }
            $seen[$cur] = true;
            $t = PluginProcessflowEngine::nextStep($steps, $cur, true);
            $f = PluginProcessflowEngine::nextStep($steps, $cur, false);
            if (PluginProcessflowStep::isBranchingRow($steps[$cur]) && $t !== $f) {
                $out[] = [
                    'kind'  => 'branch',
                    'id'    => $cur,
                    'true'  => self::path($t, $steps, $seen),
                    'false' => self::path($f, $steps, $seen),
                ];
                break;
            }
            $out[] = ['kind' => 'step', 'id' => $cur];
            $cur   = $t;
        }
        return $out;
    }

    /** First step id of a lane (to know which lane was taken). */
    public static function firstId(array $lane): int
    {
        foreach ($lane as $n) {
            return (int) $n['id'];
        }
        return 0;
    }

    public static function chip(string $type): string
    {
        $map = [
            'condition'   => __('CONDITION SET', 'processflow'),
            'approval'    => __('APPROVAL', 'processflow'),
            'task'        => __('TASK', 'processflow'),
        ];
        return $map[$type] ?? strtoupper($type);
    }

    /**
     * @param callable $card fn(int $sid): string  renders a step card
     * @param callable|null $laneState fn(array $lane): string  '' | 'taken' | 'skipped'
     */
    public static function render(array $nodes, array $steps, callable $card, ?callable $laneState = null, ?callable $header = null): string
    {
        $e    = [PluginProcessflowCompat::class, 'e'];
        $html = '';
        foreach ($nodes as $n) {
            $sid = (int) $n['id'];
            if ($n['kind'] === 'step') {
                $html .= $card($sid);
            } elseif ($n['kind'] === 'jump') {
                $html .= "<div class='pf-jump'><i class='ti ti-corner-down-right'></i> " . sprintf(__('continues at “%s”', 'processflow'), $e($steps[$sid]['name'] ?? '?')) . "</div>";
            } else {
                $s = $steps[$sid];
                [$yes, $no] = PluginProcessflowStep::branchLabels($s['step_type']);
                $html .= "<div class='pf-branchnode'>";
                $html .= $header ? $header($sid) : "<div class='pf-cond-head'><span class='pf-chip'>" . $e(self::chip($s['step_type'])) . "</span> <span class='pf-cond-name'>" . $e($s['name']) . "</span></div>";
                foreach (['true' => $yes, 'false' => $no] as $k => $label) {
                    $st = $laneState ? $laneState($n[$k]) : '';
                    $html .= "<div class='pf-lane pf-lane-$k " . ($st ? "pf-lane-$st" : '') . "'>";
                    $html .= "<div class='pf-lane-label'><span class='pf-dot'></span>" . $e(mb_strtoupper(sprintf(__('On %s', 'processflow'), $label))) . "</div>";
                    $html .= $n[$k]
                        ? "<div class='pf-lane-body'>" . self::render($n[$k], $steps, $card, $laneState, $header) . "</div>"
                        : "<div class='pf-lane-body'><div class='pf-jump'>" . __('End of process', 'processflow') . "</div></div>";
                    $html .= "</div>";
                }
                $html .= "</div>";
            }
        }
        return $html;
    }

    /** Text shown under a card title (SolarWinds shows description / "State: Resolved" / "To: …"). */
    public static function describe(array $row): string
    {
        $cfg = PluginProcessflowStep::decodeConfig($row);
        switch ($row['step_type']) {
            case 'task':
                return (string) ($cfg['content'] ?? '');
            case 'close':
                return sprintf(__('State: %s', 'processflow'), ($cfg['mode'] ?? 'solve') === 'close' ? __('Closed') : __('Solved'));
            case 'notify':
                return sprintf(__('To: %s', 'processflow'), implode(', ', array_map([PluginProcessflowStep::class, 'recipientLabel'], (array) ($cfg['recipients'] ?? [])))) . ' — ' . ($cfg['subject'] ?? '');
            case 'assign':
                return '';
        }
        return html_entity_decode(strip_tags(PluginProcessflowStep::summary($row['step_type'], $cfg, (int) $row['id'], (int) $row['plugin_processflow_workflows_id'])), ENT_QUOTES, 'UTF-8');
    }

    public static function avatar(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)), fn ($w) => preg_match('/^[\p{L}\p{N}]/u', $w)));
        $ini   = mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1) . mb_substr($parts[1] ?? '', 0, 1));
        $hue   = crc32($name) % 360;
        return "<span class='pf-avatar' style='background:hsl($hue,55%,45%)'>" . PluginProcessflowCompat::e($ini) . "</span>";
    }
}
