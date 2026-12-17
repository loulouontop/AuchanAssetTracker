<?php

/**
 * Whether a glpi_plugins row is this plugin (canonical name, on-disk folder, or display name).
 */
function plugin_auchanassettracker_is_our_plugin_row(array $row): bool
{
    $dir = (string) ($row['directory'] ?? '');
    $name = (string) ($row['name'] ?? '');
    $onDisk = function_exists('plugin_auchanassettracker_dir')
        ? plugin_auchanassettracker_dir()
        : basename(__DIR__);

    if ($dir !== '' && strcasecmp($dir, 'auchanassettracker') === 0) {
        return true;
    }
    if ($dir !== '' && $onDisk !== '' && strcasecmp($dir, $onDisk) === 0) {
        return true;
    }
    // Deploy typo / rename still stores our display name from plugin_version_*.
    if ($name === 'AuchanAssetTracker') {
        return true;
    }
    return false;
}

/**
 * Find glpi_plugins rows that belong to this plugin (any directory casing / spelling).
 *
 * @return list<array<string, mixed>>
 */
function plugin_auchanassettracker_find_plugin_rows(): array
{
    global $DB;

    $rows = [];
    if (!$DB->tableExists('glpi_plugins')) {
        return $rows;
    }

    foreach ($DB->request(['FROM' => 'glpi_plugins']) as $row) {
        if (plugin_auchanassettracker_is_our_plugin_row($row)) {
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * Keep a single glpi_plugins row and force directory = exact disk folder name.
 *
 * @return array{id: int, version: string, state: int}|null
 */
function plugin_auchanassettracker_sync_plugin_directory(): ?array
{
    global $DB;

    $rows = plugin_auchanassettracker_find_plugin_rows();
    if ($rows === []) {
        return null;
    }

    // Exact on-disk folder (e.g. AuchanAssetTracker). Never invent another casing.
    $canonical = plugin_auchanassettracker_dir();

    // Prefer a row that already matches the disk name; otherwise rewrite the first.
    $keep = null;
    foreach ($rows as $row) {
        if ((string) $row['directory'] === $canonical) {
            $keep = $row;
            break;
        }
    }
    if ($keep === null) {
        $keep = $rows[0];
    }

    $keepId = (int) $keep['id'];

    foreach ($rows as $row) {
        $id = (int) $row['id'];
        if ($id !== $keepId) {
            $DB->delete('glpi_plugins', ['id' => $id]);
        }
    }

    $DB->update('glpi_plugins', [
        'directory' => $canonical,
        'name'      => 'AuchanAssetTracker',
    ], ['id' => $keepId]);

    // Re-read state/version after update in case another heal changed them.
    $version = (string) ($keep['version'] ?? '');
    $state = (int) ($keep['state'] ?? 2);
    foreach ($DB->request([
        'FROM'  => 'glpi_plugins',
        'WHERE' => ['id' => $keepId],
        'LIMIT' => 1,
    ]) as $fresh) {
        $version = (string) ($fresh['version'] ?? $version);
        $state = (int) ($fresh['state'] ?? $state);
    }

    return [
        'id'      => $keepId,
        'version' => $version,
        'state'   => $state,
    ];
}

/**
 * Heal directory/version drift as soon as setup.php is loaded.
 *
 * GLPI compares folder name vs glpi_plugins.directory with PHP (case-sensitive).
 * A wrong casing creates a ghost DB row ("unable to load") plus a real folder
 * marked "version changed". This heal collapses rows to the disk name and
 * finishes the upgrade so the plugin stays usable.
 */
function plugin_auchanassettracker_self_heal_on_load(): void
{
    global $DB;

    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    // Never interfere while GLPI is uninstalling/disabling this plugin.
    if (!empty($GLOBALS['plugin_auchanassettracker_maintenance'])) {
        return;
    }

    if (!isset($DB) || !is_object($DB) || !method_exists($DB, 'tableExists')) {
        return;
    }

    try {
        if (!$DB->tableExists('glpi_plugins')) {
            return;
        }
    } catch (Throwable) {
        return;
    }

    $info = plugin_auchanassettracker_sync_plugin_directory();
    if ($info === null) {
        return;
    }

    $canonical = plugin_auchanassettracker_dir();
    $needsVersion = $info['version'] !== PLUGIN_AUCHANASSETTRACKER_VERSION;
    // GLPI Plugin states:
    // ACTIVATED=1, NOTINSTALLED=2, TOBECONFIGURED=3, NOTACTIVATED=4, NOTUPDATED=6, REPLACED=7
    $state = (int) $info['state'];

    // Respect explicit uninstall / user disable — only sync the directory name.
    if ($state === 2 /* NOTINSTALLED */ || $state === 4 /* NOTACTIVATED */) {
        return;
    }

    $wasPendingUpdate = ($state === 6); // NOTUPDATED — finish upgrade + re-enable
    $wasActive = ($state === 1);

    // Directory already synced above; nothing else if version/state are fine.
    if (!$needsVersion && !$wasPendingUpdate) {
        return;
    }

    static $upgrading = false;
    if ($upgrading) {
        return;
    }
    $upgrading = true;

    try {
        if (($needsVersion || $wasPendingUpdate) && function_exists('plugin_auchanassettracker_upgrade')) {
            plugin_auchanassettracker_upgrade($info['version']);
        }

        // Auto-activate when updating from ACTIVATED or NOTUPDATED (GLPI "version changed").
        $newState = ($wasActive || $wasPendingUpdate) ? 1 : $state;

        $DB->update('glpi_plugins', [
            'directory' => $canonical,
            'version'   => PLUGIN_AUCHANASSETTRACKER_VERSION,
            'name'      => 'AuchanAssetTracker',
            'state'     => $newState,
        ], ['id' => $info['id']]);
    } catch (Throwable) {
        // Never break GLPI boot because of plugin self-heal.
    } finally {
        $upgrading = false;
    }
}

function plugin_auchanassettracker_install(array $params = []): bool
{
    global $DB;

    $sqlFile = __DIR__ . '/install/install.sql';
    if (is_readable($sqlFile)) {
        foreach (explode(';', (string) file_get_contents($sqlFile)) as $query) {
            $query = trim($query);
            if ($query !== '') {
                $DB->doQuery($query);
            }
        }
    }

    plugin_auchanassettracker_ensure_schema();

    plugin_auchanassettracker_bootstrap();

    if (class_exists('PluginAuchanassettrackerEquipmenttype', false)) {
        PluginAuchanassettrackerEquipmenttype::seedDefaults();
    }
    if (class_exists('PluginAuchanassettrackerManufacturer', false)) {
        PluginAuchanassettrackerManufacturer::seedDefaults();
    }
    if (function_exists('plugin_auchanassettracker_load_translations')) {
        plugin_auchanassettracker_load_translations();
    }
    if (class_exists('PluginAuchanassettrackerProfile', false)) {
        PluginAuchanassettrackerProfile::initProfile(true);
    }

    plugin_auchanassettracker_sync_plugin_directory();
    $rows = plugin_auchanassettracker_find_plugin_rows();
    if ($rows !== []) {
        $DB->update('glpi_plugins', [
            'version' => PLUGIN_AUCHANASSETTRACKER_VERSION,
        ], ['id' => (int) $rows[0]['id']]);
    }

    plugin_auchanassettracker_clear_translation_cache();

    return true;
}

function plugin_auchanassettracker_upgrade($version): bool
{
    global $DB;

    if (is_readable(__DIR__ . '/install/install.sql')) {
        foreach (explode(';', (string) file_get_contents(__DIR__ . '/install/install.sql')) as $query) {
            $query = trim($query);
            if ($query !== '') {
                $DB->doQuery($query);
            }
        }
    }

    plugin_auchanassettracker_ensure_schema();

    plugin_auchanassettracker_bootstrap();

    if (class_exists('PluginAuchanassettrackerEquipmenttype', false)) {
        PluginAuchanassettrackerEquipmenttype::seedDefaults();
    }
    if (class_exists('PluginAuchanassettrackerManufacturer', false)) {
        PluginAuchanassettrackerManufacturer::seedDefaults();
    }
    if (function_exists('plugin_auchanassettracker_load_translations')) {
        plugin_auchanassettracker_load_translations();
    }
    if (class_exists('PluginAuchanassettrackerProfile', false)) {
        PluginAuchanassettrackerProfile::initProfile(true);
    }

    plugin_auchanassettracker_sync_plugin_directory();
    $rows = plugin_auchanassettracker_find_plugin_rows();
    if ($rows !== []) {
        $DB->update('glpi_plugins', [
            'version' => PLUGIN_AUCHANASSETTRACKER_VERSION,
        ], ['id' => (int) $rows[0]['id']]);
    }

    plugin_auchanassettracker_clear_translation_cache();

    return true;
}

function plugin_auchanassettracker_clear_translation_cache(): void
{
    if (!class_exists(\Glpi\Cache\CacheManager::class, false)) {
        return;
    }

    try {
        (new \Glpi\Cache\CacheManager())->getTranslationsCacheInstance()->clear();
    } catch (Throwable) {
        // Ignore cache backend issues during upgrade.
    }
}

function plugin_auchanassettracker_uninstall(): bool
{
    // Soft uninstall: keep tables/data so a later install can reuse them.
    // Flag blocks self-heal from fighting GLPI's uninstall state change.
    $GLOBALS['plugin_auchanassettracker_maintenance'] = true;

    try {
        plugin_auchanassettracker_clear_translation_cache();
    } catch (Throwable) {
        // Still allow GLPI to mark the plugin uninstalled.
    }

    return true;
}

function plugin_auchanassettracker_getDatabaseRelations(): array
{
    return [];
}

/**
 * Add columns introduced after first install (CREATE TABLE IF NOT EXISTS won't alter).
 * Also heal leftover UNIQUE qr_token from older installs (empty '' collides).
 */
function plugin_auchanassettracker_ensure_schema(): void
{
    global $DB;

    $table = 'glpi_plugin_auchanassettracker_equipments';
    if ($DB->tableExists($table)) {
        $columns = [
            'itemtype'             => "VARCHAR(100) NOT NULL DEFAULT 'Computer'",
            'items_id'             => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'manufacturers_id'     => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'models_id'            => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'users_id'             => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'is_recursive'         => 'TINYINT(1) NOT NULL DEFAULT 0',
            'final_reason'         => 'TEXT DEFAULT NULL',
            'final_document'       => 'VARCHAR(255) DEFAULT NULL',
            'final_users_id'       => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'final_date'           => 'TIMESTAMP NULL DEFAULT NULL',
            'service_tickets_id'   => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'service_since'        => 'TIMESTAMP NULL DEFAULT NULL',
        ];

        foreach ($columns as $name => $definition) {
            if ($DB->fieldExists($table, $name)) {
                continue;
            }
            try {
                $DB->doQuery("ALTER TABLE `$table` ADD `$name` $definition");
            } catch (Throwable $e) {
                // Race / stale field cache: column already exists (MySQL 1060).
                $msg = $e->getMessage();
                if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                    throw $e;
                }
            }
        }
    }

    $containers = 'glpi_plugin_auchanassettracker_containers';
    if ($DB->tableExists($containers) && !$DB->fieldExists($containers, 'is_recursive')) {
        try {
            $DB->doQuery(
                "ALTER TABLE `$containers` ADD `is_recursive` TINYINT(1) NOT NULL DEFAULT 0"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                throw $e;
            }
        }
    }

    // Sprint 4: unique QR token per container (add column → backfill → unique index).
    if ($DB->tableExists($containers) && !$DB->fieldExists($containers, 'qr_token')) {
        try {
            $DB->doQuery(
                "ALTER TABLE `$containers` ADD `qr_token` VARCHAR(64) NOT NULL DEFAULT ''"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                throw $e;
            }
        }

        foreach ($DB->request([
            'SELECT' => ['id', 'qr_token'],
            'FROM'   => $containers,
        ]) as $row) {
            if (trim((string) ($row['qr_token'] ?? '')) !== '') {
                continue;
            }
            $DB->update($containers, [
                'qr_token' => bin2hex(random_bytes(16)),
            ], ['id' => (int) $row['id']]);
        }

        try {
            $DB->doQuery(
                "ALTER TABLE `$containers` ADD UNIQUE KEY `qr_token` (`qr_token`)"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1061')
                && !str_contains($msg, 'Duplicate key')
                && !str_contains($msg, 'Duplicate entry')
            ) {
                // Index may already exist under another name — ignore benign cases.
                if (!str_contains($msg, '1062')) {
                    throw $e;
                }
            }
        }
    }

    $alloc = 'glpi_plugin_auchanassettracker_allocations';
    if ($DB->tableExists($alloc)) {
        $alloc_columns = [
            'plugin_auchanassettracker_containers_id_previous'
                => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'reject_comment' => 'TEXT DEFAULT NULL',
            'document_number' => 'VARCHAR(32) DEFAULT NULL',
            'documents_id' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ];
        foreach ($alloc_columns as $name => $definition) {
            if ($DB->fieldExists($alloc, $name)) {
                continue;
            }
            try {
                $DB->doQuery("ALTER TABLE `$alloc` ADD `$name` $definition");
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                    throw $e;
                }
            }
        }

        // Unique PV document numbers (NULL allowed for pending / pre-PV rows).
        try {
            $has_uniq = false;
            if (method_exists($DB, 'listIndexes')) {
                foreach ($DB->listIndexes($alloc) as $idx) {
                    $key = (string) ($idx['Key_name'] ?? $idx['key_name'] ?? '');
                    if ($key === 'document_number') {
                        $has_uniq = true;
                        break;
                    }
                }
            }
            if (!$has_uniq && $DB->fieldExists($alloc, 'document_number')) {
                $DB->doQuery(
                    "ALTER TABLE `$alloc` ADD UNIQUE KEY `document_number` (`document_number`)"
                );
            }
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1061')
                && !str_contains($msg, '1062')
                && !str_contains($msg, 'Duplicate')
            ) {
                // Non-fatal: numbering still works via counter table.
            }
        }
    }

    $pvcounters = 'glpi_plugin_auchanassettracker_pvcounters';
    if (!$DB->tableExists($pvcounters)) {
        try {
            $DB->doQuery(
                "CREATE TABLE `$pvcounters` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    `last_number` INT UNSIGNED NOT NULL DEFAULT 0,
                    `date_creation` TIMESTAMP NULL DEFAULT NULL,
                    `date_mod` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `year` (`year`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            // Race with parallel upgrade — ignore if table appeared.
            if (!$DB->tableExists($pvcounters)) {
                throw $e;
            }
        }
    }

    $transfers = 'glpi_plugin_auchanassettracker_transfers';
    if ($DB->tableExists($transfers) && !$DB->fieldExists($transfers, 'reject_comment')) {
        try {
            $DB->doQuery(
                "ALTER TABLE `$transfers` ADD `reject_comment` TEXT DEFAULT NULL"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                throw $e;
            }
        }
    }
    if ($DB->tableExists($transfers) && !$DB->fieldExists($transfers, 'users_id_rejector')) {
        try {
            $DB->doQuery(
                "ALTER TABLE `$transfers` ADD `users_id_rejector` INT UNSIGNED NOT NULL DEFAULT 0"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                throw $e;
            }
        }
    }

    $titems = 'glpi_plugin_auchanassettracker_transferitems';
    if ($DB->tableExists($titems)
        && !$DB->fieldExists($titems, 'plugin_auchanassettracker_containers_id_previous')
    ) {
        try {
            $DB->doQuery(
                "ALTER TABLE `$titems`
                 ADD `plugin_auchanassettracker_containers_id_previous` INT UNSIGNED NOT NULL DEFAULT 0"
            );
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (!str_contains($msg, '1060') && !str_contains($msg, 'Duplicate column')) {
                throw $e;
            }
        }
    }

    // Sprint 2/3 tables (CREATE IF NOT EXISTS is safe on every load).
    if (is_readable(__DIR__ . '/install/install.sql')) {
        foreach (explode(';', (string) file_get_contents(__DIR__ . '/install/install.sql')) as $query) {
            $query = trim($query);
            if ($query !== '' && (
                str_contains($query, 'glpi_plugin_auchanassettracker_configs')
                || str_contains($query, 'glpi_plugin_auchanassettracker_allocations')
                || str_contains($query, 'glpi_plugin_auchanassettracker_notices')
                || str_contains($query, 'glpi_plugin_auchanassettracker_transfers')
                || str_contains($query, 'glpi_plugin_auchanassettracker_transferitems')
            )) {
                $DB->doQuery($query);
            }
        }
    }

    // Older full-plugin installs kept UNIQUE qr_token DEFAULT ''.
    // Backfill empties so new inserts no longer hit duplicate-key 1062.
    $containers = 'glpi_plugin_auchanassettracker_containers';
    if ($DB->tableExists($containers) && $DB->fieldExists($containers, 'qr_token')) {
        foreach ($DB->request([
            'SELECT' => ['id', 'qr_token'],
            'FROM'   => $containers,
        ]) as $row) {
            $token = trim((string) ($row['qr_token'] ?? ''));
            if ($token !== '') {
                continue;
            }
            $DB->update($containers, [
                'qr_token' => bin2hex(random_bytes(16)),
            ], ['id' => (int) $row['id']]);
        }
    }

    // Location scope moved to native GLPI User.locations_id — clear legacy plugin values.
    $profiles = 'glpi_plugin_auchanassettracker_profiles';
    if ($DB->tableExists($profiles) && $DB->fieldExists($profiles, 'locations_id')) {
        try {
            $DB->update($profiles, ['locations_id' => 0], [
                'locations_id' => ['>', 0],
            ]);
        } catch (Throwable) {
            // Ignore — column may already be unused / empty.
        }
    }

    plugin_auchanassettracker_ensure_equipment_displayprefs();

    // Sprint 5: stock-by-location summary table for dashboard Search.
    $stock = 'glpi_plugin_auchanassettracker_stockbylocations';
    if (!$DB->tableExists($stock)) {
        try {
            $DB->doQuery(
                "CREATE TABLE IF NOT EXISTS `$stock` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `locations_id` INT UNSIGNED NOT NULL DEFAULT 0,
                    `available` INT NOT NULL DEFAULT 0,
                    `allocated` INT NOT NULL DEFAULT 0,
                    `in_service` INT NOT NULL DEFAULT 0,
                    `in_transit` INT NOT NULL DEFAULT 0,
                    `date_mod` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `locations_id` (`locations_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable) {
            // Ignore race / already created.
        }
    }

    if (class_exists('PluginAuchanassettrackerAuditlog', false)) {
        PluginAuchanassettrackerAuditlog::ensureDisplayPreferences();
    }
    if (class_exists('PluginAuchanassettrackerStockbylocation', false)) {
        PluginAuchanassettrackerStockbylocation::ensureDisplayPreferences();
    }
}

/**
 * Seed default Equipment search columns once (users_id = 0 only).
 * Never re-add columns after the user removes them via “Select items to show”.
 */
function plugin_auchanassettracker_ensure_equipment_displayprefs(): void
{
    global $DB;

    if (!$DB->tableExists('glpi_displaypreferences')) {
        return;
    }

    $itemtype = 'PluginAuchanassettrackerEquipment';
    $existing = 0;
    foreach ($DB->request([
        'COUNT' => 'cpt',
        'FROM'  => 'glpi_displaypreferences',
        'WHERE' => [
            'itemtype' => $itemtype,
            'users_id' => 0,
        ],
    ]) as $row) {
        $existing = (int) ($row['cpt'] ?? 0);
    }
    if ($existing > 0) {
        return;
    }

    $default_nums = [1, 8, 2, 4, 5, 7, 11, 12, 13];
    $rank = 1;
    foreach ($default_nums as $num) {
        try {
            $DB->insert('glpi_displaypreferences', [
                'itemtype' => $itemtype,
                'num'      => $num,
                'rank'     => $rank,
                'users_id' => 0,
            ]);
            $rank++;
        } catch (Throwable $e) {
            // Duplicate / race — ignore.
        }
    }
}

/**
 * Register Auchan Asset Tracker as its own top-level menu sector.
 *
 * @param array<string, mixed> $menu
 * @return array<string, mixed>
 */
function plugin_auchanassettracker_redefine_menus(array $menu): array
{
    // Remove any leftover entries under Assets from older versions.
    if (isset($menu['assets']['content']) && is_array($menu['assets']['content'])) {
        foreach ($menu['assets']['content'] as $key => $_) {
            $key_s = (string) $key;
            if (stripos($key_s, 'auchanassettracker') !== false || str_starts_with($key_s, 'aat_')) {
                unset($menu['assets']['content'][$key]);
            }
        }
    }

    $sector = PluginAuchanassettrackerMenu::SECTOR;
    $interface = (string) ($_SESSION['glpiactiveprofile']['interface'] ?? 'central');

    // Helpdesk / simplified interface: dashboard home (pending + my gear; CTA to confirm).
    if ($interface === 'helpdesk') {
        if (!PluginAuchanassettrackerRighthelper::canConfirm()
            && PluginAuchanassettrackerRighthelper::getCurrentRole() === ''
        ) {
            unset($menu[$sector]);
            return $menu;
        }
        $dashboard = plugin_auchanassettracker_web_dir(true) . '/front/dashboard.php';
        $menu[$sector] = [
            'title'   => PluginAuchanassettrackerMenu::getMenuName(),
            'default' => $dashboard,
            'icon'    => PluginAuchanassettrackerMenu::getIcon(),
            'content' => [true],
        ];
        return $menu;
    }

    $ours = PluginAuchanassettrackerMenu::getMenuContent();
    if ($ours === false) {
        unset($menu[$sector]);
        return $menu;
    }

    $menu[$sector] = [
        'title'   => $ours['title'],
        'default' => $ours['page'],
        'icon'    => $ours['icon'],
        'content' => $ours['content'],
    ];

    return $menu;
}

// When GLPI includes setup.php during plugin state checks, heal DB drift first.
plugin_auchanassettracker_self_heal_on_load();
