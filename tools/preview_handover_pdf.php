<?php

/**
 * Offline preview of the handover PDF (no GLPI bootstrap).
 *
 * Usage:
 *   php tools/preview_handover_pdf.php [en|ro] [/path/out.pdf]
 */

declare(strict_types=1);

$lang = strtolower($argv[1] ?? 'en');
$out  = $argv[2] ?? ('/tmp/handover_preview_' . $lang . '.pdf');

$root = dirname(__DIR__);

class Html
{
    public static function entities_deep($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}
class PluginAuchanassettrackerQrhelper
{
    public static function normalizeLanguage($l)
    {
        return str_starts_with(strtolower((string) $l), 'ro') ? 'ro_RO' : 'en_GB';
    }
    public static function getPreferredLanguage()
    {
        return 'en_GB';
    }
    public static function getGlpiBaseUrl()
    {
        return 'https://solaris.example.local';
    }
}
class PluginAuchanassettrackerMailhelper
{
    public static function formatUserDisplayName($id)
    {
        return 'User ' . $id;
    }
}
class PluginAuchanassettrackerAllocation
{
    public static function getTable()
    {
        return 'x';
    }
}
class PluginAuchanassettrackerEquipment
{
}
class PluginAuchanassettrackerPluginlog
{
    public static function warning($m)
    {
    }
    public static function exception($e, $c = '')
    {
    }
}
class PluginAuchanassettrackerAuditlog
{
    public static function record(...$a)
    {
    }
}

require_once $root . '/inc/handoverpdf.class.php';

$payload = [
    'document_number'     => 'PV-2026-0004',
    'assigned_by'         => 'lokmane',
    'assigner_department' => 'grp 1',
    'received_by'         => 'lokmane',
    'receiver_department' => 'grp 1',
    'location'            => 'DSI-DEB',
    'equipment_name'      => 'cable',
    'manufacturer_model'  => 'Adobe',
    'serial_number'       => '',
    'assignment_date'     => '2026-12-17 15:46:37',
    'validation_datetime' => '2026-12-17 15:47:54',
    'validated_by'        => 'lokmane',
    'links' => [
        'assigned_by'    => 'https://example.local/front/user.form.php?id=11',
        'received_by'    => 'https://example.local/front/user.form.php?id=11',
        'validated_by'   => 'https://example.local/front/user.form.php?id=11',
        'location'       => 'https://example.local/front/location.form.php?id=3',
        'equipment_name' => 'https://example.local/plugins/AuchanAssetTracker/front/equipment.form.php?id=99',
        'serial_number'  => 'https://example.local/plugins/AuchanAssetTracker/front/equipment.form.php?id=99',
    ],
];

$lang_code = str_starts_with($lang, 'ro') ? 'ro_RO' : 'en_GB';
$bytes = PluginAuchanassettrackerHandoverpdf::renderPdf($payload, $lang_code);
file_put_contents($out, $bytes);
$names = PluginAuchanassettrackerHandoverpdf::buildDocNames($payload, $lang_code);
fwrite(STDOUT, $out . ' (' . strlen($bytes) . " bytes)\n");
fwrite(STDOUT, 'doc name: ' . $names['name'] . "\n");
