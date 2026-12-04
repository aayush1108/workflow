<?php

/**
 * Small compatibility layer smoothing API differences between GLPI 10, 11 and 12.
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginProcessflowCompat
{
    /**
     * GLPI 12 declares typed properties ($rightname, $dohistory, $itemtype…);
     * earlier versions don't. PHP requires subclasses to repeat exactly the same
     * declaration, so the plugin picks the matching variant at runtime.
     */
    public static function typedProperties(): bool
    {
        static $typed = null;
        if ($typed === null) {
            $typed = PHP_VERSION_ID >= 70400
                && (new ReflectionProperty('CommonGLPI', 'rightname'))->hasType();
        }
        return $typed;
    }

    /**
     * Runs a screen-rendering callback. If anything fails, the page still loads and shows
     * what went wrong (full detail for administrators, short message for others) instead of
     * GLPI's generic "An unexpected error occurred". The error is also written to the PHP log.
     */
    public static function safe(callable $render, string $what = ''): bool
    {
        try {
            $render();
            return true;
        } catch (Throwable $e) {
            error_log(sprintf('[processflow] %s: %s in %s:%d', $what, $e->getMessage(), $e->getFile(), $e->getLine()));
            $detail = '';
            if (Session::haveRight('config', UPDATE)) {
                $detail = '<div class="small mt-1"><code>' . self::e(get_class($e) . ': ' . $e->getMessage()) . '</code><br>'
                    . self::e(basename(dirname($e->getFile())) . '/' . basename($e->getFile()) . ':' . $e->getLine()) . '</div>';
            }
            echo '<div class="alert alert-warning m-2"><strong>ProcessFlow</strong> – '
                . self::e(sprintf(__('this part could not be displayed (%s).', 'processflow'), $what ?: __('screen', 'processflow')))
                . $detail . '<div class="small mt-1">' . self::e(__('Please send this message to your administrator / the plugin maintainer.', 'processflow')) . '</div></div>';
            return false;
        }
    }

    public static function glpiMajor(): int
    {
        return (int) explode('.', GLPI_VERSION)[0];
    }

    /** Prefix for add_css/add_javascript hooks (GLPI 11+ serves /public). */
    public static function assetPrefix(): string
    {
        return self::glpiMajor() >= 11 ? '' : 'public/';
    }

    /** Web root of the plugin (front/ and ajax/ endpoints). */
    public static function webDir(): string
    {
        global $CFG_GLPI;
        if (self::glpiMajor() < 11 && method_exists('Plugin', 'getWebDir')) {
            return Plugin::getWebDir('processflow');
        }
        return rtrim($CFG_GLPI['root_doc'] ?? '', '/') . '/plugins/processflow';
    }

    public static function frontUrl(string $page, array $params = []): string
    {
        $url = self::webDir() . '/front/' . $page;
        return $params ? $url . '?' . http_build_query($params) : $url;
    }

    /** Raw query (DB::query was deprecated in favour of DB::doQuery). */
    public static function query(string $sql)
    {
        global $DB;
        if (method_exists($DB, 'doQuery')) {
            return $DB->doQuery($sql);
        }
        return $DB->query($sql);
    }

    public static function now(): string
    {
        return $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
    }

    /** Sender address — config key changed across versions. */
    public static function senderEmail(): array
    {
        global $CFG_GLPI;
        $email = $CFG_GLPI['from_email'] ?? ($CFG_GLPI['admin_email'] ?? '');
        $name  = $CFG_GLPI['from_email_name'] ?? ($CFG_GLPI['admin_email_name'] ?? 'GLPI');
        return [$email, $name];
    }

    /**
     * Fill a TicketValidation input with the approver, whatever the schema version
     * (users_id_validate in legacy schemas, itemtype_target/items_id_target since group approvals).
     */
    public static function validationTarget(array $input, string $itemtype, int $id): array
    {
        global $DB;
        if ($DB->fieldExists('glpi_ticketvalidations', 'itemtype_target')) {
            $input['itemtype_target'] = $itemtype;
            $input['items_id_target'] = $id;
        }
        if ($itemtype === 'User' && $DB->fieldExists('glpi_ticketvalidations', 'users_id_validate')) {
            $input['users_id_validate'] = $id;
        }
        return $input;
    }

    public static function dropdownYesNo(string $name, $value = 0): void
    {
        Dropdown::showYesNo($name, $value);
    }

    /* ------------------------------------------------------------------
     * Data sanitization contract
     *
     * GLPI 10: request input is sanitized globally (HTML special chars encoded +
     * DB-escaped) and the DB layer / CommonDBTM::add()/update() expect values that
     * are ALREADY escaped. Text read back from the DB is HTML-encoded.
     * GLPI 11/12: no global sanitization, the DB layer escapes everything itself,
     * values are stored raw and escaped on output.
     *
     * Rules used everywhere in this plugin:
     *   fromPost() – turn request/CommonDBTM input into real text before processing
     *   fromDb()   – turn a value read from the DB into real text
     *   toDb()     – prepare plain text / arrays for add(), update(), $DB->insert/update
     *   e()        – escape for HTML output (works with raw or GLPI-10-encoded values)
     * ------------------------------------------------------------------ */

    public static function isLegacySanitized(): bool
    {
        return self::glpiMajor() < 11;
    }

    /** @param mixed $value @return mixed */
    public static function fromPost($value)
    {
        if (!self::isLegacySanitized()) {
            return $value;
        }
        if (class_exists('Glpi\\Toolbox\\Sanitizer') && method_exists('Glpi\\Toolbox\\Sanitizer', 'unsanitize')) {
            return \Glpi\Toolbox\Sanitizer::unsanitize($value);
        }
        return self::mapStrings($value, static fn (string $s) => htmlspecialchars_decode(stripslashes($s), ENT_QUOTES));
    }

    /** @param mixed $value @return mixed */
    public static function fromDb($value)
    {
        if (!self::isLegacySanitized()) {
            return $value;
        }
        if (class_exists('Glpi\\Toolbox\\Sanitizer') && method_exists('Glpi\\Toolbox\\Sanitizer', 'decodeHtmlSpecialChars')) {
            return \Glpi\Toolbox\Sanitizer::decodeHtmlSpecialChars($value);
        }
        return self::mapStrings($value, static fn (string $s) => htmlspecialchars_decode($s, ENT_QUOTES));
    }

    /** @param mixed $value @return mixed */
    public static function toDb($value)
    {
        if (!self::isLegacySanitized()) {
            return $value;
        }
        if (class_exists('Glpi\\Toolbox\\Sanitizer') && method_exists('Glpi\\Toolbox\\Sanitizer', 'sanitize')) {
            return \Glpi\Toolbox\Sanitizer::sanitize($value);
        }
        global $DB;
        return self::mapStrings($value, static fn (string $s) => $DB->escape(htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8')));
    }

    /** @param mixed $value @return mixed */
    private static function mapStrings($value, callable $fn)
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::mapStrings($v, $fn);
            }
            return $value;
        }
        return is_string($value) ? $fn($value) : $value;
    }

    /** HTML-escape for output. Accepts raw values and GLPI 10 encoded DB values. */
    public static function e($value): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        if (self::isLegacySanitized()) {
            $value = htmlspecialchars_decode($value, ENT_QUOTES);
        }
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Remove CR/LF and other control chars (header / e-mail subject injection). */
    public static function oneLine($value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));
    }

    public static function limit(?string $value, int $max): string
    {
        return mb_substr((string) $value, 0, $max);
    }

    /** Entity ancestors + itself, for "applies to this entity" checks. */
    public static function entityAndAncestors(int $entities_id): array
    {
        $ids = [$entities_id];
        foreach (getAncestorsOf('glpi_entities', $entities_id) as $id) {
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }
}
