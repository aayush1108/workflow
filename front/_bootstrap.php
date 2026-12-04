<?php

/**
 * Shared bootstrap for front/ and ajax/ endpoints.
 * GLPI 10 needs inc/includes.php; GLPI 11+ boots the kernel before executing plugin scripts.
 */
if (!defined('GLPI_ROOT')) {
    include __DIR__ . '/../../../inc/includes.php';
}
