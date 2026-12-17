<?php

/**
 * Formal Equipment Handover and Receipt Report (Proces-verbal de predare-primire).
 *
 * Generates PV-YYYY-NNNN on electronic confirmation, builds a bilingual PDF,
 * and attaches it to the allocation, recipient user, equipment, and linked GLPI asset.
 */
class PluginAuchanassettrackerHandoverpdf
{
    public const COUNTER_TABLE = 'glpi_plugin_auchanassettracker_pvcounters';

    /**
     * Assign document number (if needed), generate PDF, attach to GLPI items.
     *
     * @return array{ok: bool, document_number: string, documents_id: int, error?: string}
     */
    public static function generateForAllocation(int $allocation_id): array
    {
        $empty = [
            'ok'              => false,
            'document_number' => '',
            'documents_id'    => 0,
        ];

        $alloc = new PluginAuchanassettrackerAllocation();
        if (!$alloc->getFromDB($allocation_id)) {
            return $empty + ['error' => 'allocation_not_found'];
        }

        if (($alloc->fields['allocation_status'] ?? '') !== PluginAuchanassettrackerAllocation::STATUS_CONFIRMED) {
            return $empty + ['error' => 'not_confirmed'];
        }

        // Idempotent: already generated.
        $existing_doc = (int) ($alloc->fields['documents_id'] ?? 0);
        $existing_num = trim((string) ($alloc->fields['document_number'] ?? ''));
        if ($existing_doc > 0 && $existing_num !== '') {
            return [
                'ok'              => true,
                'document_number' => $existing_num,
                'documents_id'    => $existing_doc,
            ];
        }

        $validation_dt = (string) ($alloc->fields['confirmation_date'] ?? '');
        if ($validation_dt === '' || $validation_dt === 'NULL') {
            $validation_dt = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        }

        $document_number = $existing_num !== ''
            ? $existing_num
            : self::allocateDocumentNumber($validation_dt);

        if ($document_number === '') {
            return $empty + ['error' => 'numbering_failed'];
        }

        $payload = self::buildPayload($alloc->fields, $document_number, $validation_dt);
        if ($payload === null) {
            return $empty + ['error' => 'payload_failed'];
        }

        $lang = PluginAuchanassettrackerQrhelper::getPreferredLanguage();
        $pdf_bytes = self::renderPdf($payload, $lang);
        if ($pdf_bytes === '') {
            return $empty + ['error' => 'pdf_failed'];
        }

        $names = self::buildDocNames($payload, $lang);
        $doc_id = self::storeAndAttach(
            $pdf_bytes,
            $names['filename'],
            $names['name'],
            $payload,
            $allocation_id
        );
        if ($doc_id <= 0) {
            // Persist number even if attach failed so numbering stays unique.
            self::persistAllocationDocument($allocation_id, $document_number, 0);
            return $empty + [
                'error'           => 'attach_failed',
                'document_number' => $document_number,
            ];
        }

        self::persistAllocationDocument($allocation_id, $document_number, $doc_id);

        PluginAuchanassettrackerAuditlog::record(
            'handover_pdf_generated',
            PluginAuchanassettrackerAllocation::class,
            $allocation_id,
            $document_number . ' doc=' . $doc_id
        );

        return [
            'ok'              => true,
            'document_number' => $document_number,
            'documents_id'    => $doc_id,
        ];
    }

    /**
     * Sequential PV-YYYY-NNNN (single counter for all equipment categories; resets each year).
     */
    public static function allocateDocumentNumber(string $when): string
    {
        global $DB;

        $year = (int) date('Y', strtotime($when) ?: time());
        if ($year < 2000 || $year > 2100) {
            $year = (int) date('Y');
        }

        if (!$DB->tableExists(self::COUNTER_TABLE)) {
            plugin_auchanassettracker_ensure_schema();
        }
        if (!$DB->tableExists(self::COUNTER_TABLE)) {
            return '';
        }

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $next = 0;

        try {
            if (method_exists($DB, 'beginTransaction')) {
                $DB->beginTransaction();
            }

            $row = null;
            // Row lock when supported (avoids duplicate PV numbers under concurrency).
            try {
                $res = $DB->doQuery(
                    'SELECT `id`, `last_number` FROM `' . self::COUNTER_TABLE
                    . '` WHERE `year` = ' . (int) $year . ' LIMIT 1 FOR UPDATE'
                );
                if ($res && method_exists($DB, 'fetchAssoc')) {
                    $row = $DB->fetchAssoc($res) ?: null;
                } elseif ($res && is_object($res) && method_exists($res, 'fetch_assoc')) {
                    $row = $res->fetch_assoc() ?: null;
                }
            } catch (Throwable $e) {
                $row = null;
            }

            if ($row === null) {
                foreach ($DB->request([
                    'FROM'  => self::COUNTER_TABLE,
                    'WHERE' => ['year' => $year],
                    'LIMIT' => 1,
                ]) as $r) {
                    $row = $r;
                    break;
                }
            }

            if ($row === null) {
                $ok = $DB->insert(self::COUNTER_TABLE, [
                    'year'          => $year,
                    'last_number'   => 1,
                    'date_creation' => $now,
                    'date_mod'      => $now,
                ]);
                if (!$ok) {
                    // Race: another process inserted — re-read and increment.
                    foreach ($DB->request([
                        'FROM'  => self::COUNTER_TABLE,
                        'WHERE' => ['year' => $year],
                        'LIMIT' => 1,
                    ]) as $r) {
                        $row = $r;
                        break;
                    }
                    if ($row === null) {
                        if (method_exists($DB, 'rollBack')) {
                            $DB->rollBack();
                        }
                        return '';
                    }
                    $next = (int) ($row['last_number'] ?? 0) + 1;
                    $DB->update(self::COUNTER_TABLE, [
                        'last_number' => $next,
                        'date_mod'    => $now,
                    ], ['id' => (int) $row['id']]);
                } else {
                    $next = 1;
                }
            } else {
                $next = (int) ($row['last_number'] ?? 0) + 1;
                $DB->update(self::COUNTER_TABLE, [
                    'last_number' => $next,
                    'date_mod'    => $now,
                ], ['id' => (int) $row['id']]);
            }

            if (method_exists($DB, 'commit')) {
                $DB->commit();
            }
        } catch (Throwable $e) {
            if (method_exists($DB, 'rollBack')) {
                try {
                    $DB->rollBack();
                } catch (Throwable $e2) {
                    // ignore
                }
            }
            if (class_exists('PluginAuchanassettrackerPluginlog')) {
                PluginAuchanassettrackerPluginlog::warning(
                    'PV numbering failed: ' . $e->getMessage()
                );
            }
            return '';
        }

        if ($next <= 0) {
            return '';
        }

        return sprintf('PV-%04d-%04d', $year, $next);
    }

    /**
     * @param array<string, mixed> $alloc_fields
     * @return array<string, mixed>|null
     */
    public static function buildPayload(array $alloc_fields, string $document_number, string $validation_dt): ?array
    {
        $eq_id = (int) ($alloc_fields['plugin_auchanassettracker_equipments_id'] ?? 0);
        $eq = new PluginAuchanassettrackerEquipment();
        if ($eq_id <= 0 || !$eq->getFromDB($eq_id)) {
            return null;
        }

        $allocator_id = (int) ($alloc_fields['users_id_allocator'] ?? 0);
        $recipient_id = (int) ($alloc_fields['users_id_recipient'] ?? 0);
        $validator_id = (int) Session::getLoginUserID();
        if ($validator_id <= 0) {
            $validator_id = $recipient_id;
        }

        $locations_id = (int) ($eq->fields['locations_id'] ?? 0);
        // Prefer recipient user's location when set.
        $ru = new User();
        if ($recipient_id > 0 && $ru->getFromDB($recipient_id)) {
            $uloc = (int) ($ru->fields['locations_id'] ?? 0);
            if ($uloc > 0) {
                $locations_id = $uloc;
            }
        }

        $mfr = '';
        $mfr_id = (int) ($eq->fields['manufacturers_id'] ?? 0);
        if ($mfr_id > 0) {
            $mfr = trim(strip_tags((string) Dropdown::getDropdownName('glpi_manufacturers', $mfr_id)));
        }
        $model = trim((string) ($eq->fields['model'] ?? ''));
        $mfr_model = trim($mfr . ($mfr !== '' && $model !== '' ? ' / ' : '') . $model);

        $eq_name = trim((string) ($eq->fields['name'] ?? ''));
        if ($eq_name === '') {
            $eq_name = '#' . $eq_id;
        }

        $serial = trim((string) ($eq->fields['serial'] ?? ''));

        $base = rtrim(PluginAuchanassettrackerQrhelper::getGlpiBaseUrl(), '/');
        $eq_url = self::absoluteUrl(
            plugin_auchanassettracker_web_dir(false) . '/front/equipment.form.php?id=' . $eq_id
        );

        $user_url = static function (int $uid) use ($base): string {
            if ($uid <= 0 || !class_exists('User')) {
                return '';
            }
            $path = User::getFormURLWithID($uid);
            if (is_string($path) && str_starts_with($path, 'http')) {
                return $path;
            }
            return $base . '/' . ltrim((string) $path, '/');
        };

        $loc_url = '';
        if ($locations_id > 0 && class_exists('Location')) {
            $path = Location::getFormURLWithID($locations_id);
            if (is_string($path) && str_starts_with($path, 'http')) {
                $loc_url = $path;
            } else {
                $loc_url = $base . '/' . ltrim((string) $path, '/');
            }
        }

        $location_name = '';
        if ($locations_id > 0) {
            $location_name = trim(strip_tags(
                (string) Dropdown::getDropdownName('glpi_locations', $locations_id)
            ));
            if ($location_name === '' || $location_name === '&nbsp;' || $location_name === '-') {
                $location_name = '#' . $locations_id;
            }
        }

        return [
            'document_number'      => $document_number,
            'assigned_by'          => PluginAuchanassettrackerMailhelper::formatUserDisplayName($allocator_id)
                ?: ('#' . $allocator_id),
            'assigner_department'  => self::userDepartment($allocator_id),
            'received_by'          => PluginAuchanassettrackerMailhelper::formatUserDisplayName($recipient_id)
                ?: ('#' . $recipient_id),
            'receiver_department'  => self::userDepartment($recipient_id),
            'location'             => $location_name,
            'equipment_name'       => $eq_name,
            'manufacturer_model'   => $mfr_model,
            'serial_number'        => $serial,
            'assignment_date'      => self::formatDateTime((string) ($alloc_fields['allocation_date'] ?? '')),
            'validation_datetime'  => self::formatDateTime($validation_dt),
            'validated_by'         => PluginAuchanassettrackerMailhelper::formatUserDisplayName($validator_id)
                ?: PluginAuchanassettrackerMailhelper::formatUserDisplayName($recipient_id),
            'links' => [
                'assigned_by'     => $user_url($allocator_id),
                'received_by'     => $user_url($recipient_id),
                'validated_by'    => $user_url($validator_id > 0 ? $validator_id : $recipient_id),
                'location'        => $loc_url,
                'equipment_name'  => $eq_url,
                'serial_number'   => $eq_url,
            ],
            'ids' => [
                'allocation_id'   => (int) ($alloc_fields['id'] ?? 0),
                'equipment_id'    => $eq_id,
                'recipient_id'    => $recipient_id,
                'allocator_id'    => $allocator_id,
                'locations_id'    => $locations_id,
                'entities_id'     => (int) ($eq->fields['entities_id'] ?? 0),
                'itemtype'        => (string) ($eq->fields['itemtype'] ?? ''),
                'items_id'        => (int) ($eq->fields['items_id'] ?? 0),
            ],
        ];
    }

    public static function userDepartment(int $users_id): string
    {
        global $DB;

        if ($users_id <= 0) {
            return '';
        }

        // Prefer default group, then any group.
        if ($DB->tableExists('glpi_groups_users') && $DB->tableExists('glpi_groups')) {
            $criteria = [
                'SELECT' => [
                    'glpi_groups.name AS gname',
                    'glpi_groups_users.is_userdefault',
                ],
                'FROM'   => 'glpi_groups_users',
                'INNER JOIN' => [
                    'glpi_groups' => [
                        'ON' => [
                            'glpi_groups' => 'id',
                            'glpi_groups_users' => 'groups_id',
                        ],
                    ],
                ],
                'WHERE'  => [
                    'glpi_groups_users.users_id' => $users_id,
                ],
                'ORDER'  => 'glpi_groups_users.is_userdefault DESC, glpi_groups.name ASC',
                'LIMIT'  => 1,
            ];
            // Older GLPI may not have is_userdefault.
            if (!$DB->fieldExists('glpi_groups_users', 'is_userdefault')) {
                $criteria['SELECT'] = ['glpi_groups.name AS gname'];
                $criteria['ORDER'] = 'glpi_groups.name ASC';
            }
            foreach ($DB->request($criteria) as $row) {
                $name = trim((string) ($row['gname'] ?? ''));
                if ($name !== '') {
                    return $name;
                }
            }
        }

        // Fallback: user category.
        $u = new User();
        if ($u->getFromDB($users_id)) {
            $cat = (int) ($u->fields['usercategories_id'] ?? 0);
            if ($cat > 0 && $DB->tableExists('glpi_usercategories')) {
                $name = trim(strip_tags(
                    (string) Dropdown::getDropdownName('glpi_usercategories', $cat)
                ));
                if ($name !== '' && $name !== '&nbsp;' && $name !== '-') {
                    return $name;
                }
            }
        }

        return '';
    }

    public static function formatDateTime(string $dt): string
    {
        $dt = trim($dt);
        if ($dt === '' || str_starts_with($dt, '0000-00-00')) {
            return '';
        }
        $ts = strtotime($dt);
        if ($ts === false) {
            return $dt;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    public static function absoluteUrl(string $path): string
    {
        $base = rtrim(PluginAuchanassettrackerQrhelper::getGlpiBaseUrl(), '/');
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        return $base . '/' . ltrim($path, '/');
    }

    /**
     * Document name = Document No. = PV-YYYY-NNNN.pdf
     *
     * @param array<string, mixed> $payload
     * @return array{name: string, filename: string}
     */
    public static function buildDocNames(array $payload, string $lang = ''): array
    {
        $num = trim((string) ($payload['document_number'] ?? ''));
        if ($num === '' || !preg_match('/^PV-\d{4}-\d+$/', $num)) {
            $num = 'PV-0000-0000';
        }
        $name = $num . '.pdf';

        return [
            'name'     => $name,
            'filename' => $name,
        ];
    }

    /** @deprecated Use buildDocNames() */
    public static function buildFilename(array $payload, string $lang): string
    {
        return self::buildDocNames($payload, $lang)['filename'];
    }

    /**
     * Keep readable labels; strip path separators and control chars.
     */
    public static function safeDocLabel(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '—') {
            return '';
        }
        $value = str_replace(["\0", '/', '\\', ':', '*', '?', '"', '<', '>', '|'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;
        $value = trim($value);
        if (function_exists('mb_substr')) {
            if (mb_strlen($value) > 80) {
                $value = rtrim(mb_substr($value, 0, 80));
            }
        } elseif (strlen($value) > 80) {
            $value = rtrim(substr($value, 0, 80));
        }
        return $value;
    }

    public static function slugFilename(string $value): string
    {
        $value = self::safeDocLabel($value);
        if ($value === '') {
            return '';
        }
        if (function_exists('iconv')) {
            $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if (is_string($trans) && $trans !== '') {
                $value = $trans;
            }
        }
        $value = preg_replace('/[^A-Za-z0-9]+/', '_', $value) ?? '';
        $value = trim($value, '_');
        if (strlen($value) > 40) {
            $value = substr($value, 0, 40);
            $value = rtrim($value, '_');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function renderPdf(array $payload, string $lang): string
    {
        $lib = dirname(__DIR__) . '/inc/lib/tfpdf';
        $ttfonts = $lib . '/font/unifont/ttfonts.php';
        $tfpdf = $lib . '/tfpdf.php';
        if (!is_readable($ttfonts) || !is_readable($tfpdf)) {
            return '';
        }
        require_once $ttfonts;
        require_once $tfpdf;

        $is_ro = str_starts_with(strtolower(
            PluginAuchanassettrackerQrhelper::normalizeLanguage($lang)
        ), 'ro');

        $L = $is_ro ? self::labelsRo() : self::labelsEn();

        $pdf = new tFPDF('P', 'mm', 'A4');
        // Keep footer on the same page (avoid orphan "Automatically generated…" page).
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(18, 12, 18);
        $pdf->AddPage();
        $pdf->AddFont('DejaVu', '', 'DejaVuSans.ttf', true);
        $pdf->AddFont('DejaVu', 'B', 'DejaVuSans-Bold.ttf', true);

        $page_w = $pdf->GetPageWidth();

        // Service-card style header: full-bleed Auchan | RETAIL bar (correct aspect).
        $header_img_jpg = dirname(__DIR__) . '/public/img/auchan-retail-header.jpg';
        $header_img_png = dirname(__DIR__) . '/public/img/auchan-retail-header.png';
        $header_h = 28; // matches ServiceCard (~79pt)
        if (is_readable($header_img_jpg)) {
            $pdf->Image($header_img_jpg, 0, 0, $page_w, $header_h);
        } elseif (is_readable($header_img_png)) {
            $pdf->Image($header_img_png, 0, 0, $page_w, $header_h);
        } else {
            $pdf->SetFillColor(227, 6, 19);
            $pdf->Rect(0, 0, $page_w, $header_h, 'F');
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('DejaVu', 'B', 14);
            $brand = 'Auchan | RETAIL';
            $bw = $pdf->GetStringWidth($brand);
            $pdf->SetXY($page_w - 18 - $bw, ($header_h / 2) - 3);
            $pdf->Cell($bw, 6, $brand, 0, 0, 'L');
        }

        // Timestamp under header (ServiceCard style), right-aligned.
        $stamp = (string) ($payload['validation_datetime'] ?? '');
        if ($stamp === '') {
            $stamp = date('d-m-Y H:i');
        } else {
            $ts = strtotime($stamp);
            $stamp = $ts !== false ? date('d-m-Y H:i', $ts) : $stamp;
        }
        $pdf->SetY($header_h + 3);
        $pdf->SetFont('DejaVu', '', 9);
        $pdf->SetTextColor(120, 125, 135);
        $pdf->Cell(0, 5, $stamp, 0, 1, 'R');

        $pdf->Ln(4);
        $pdf->SetTextColor(30, 30, 30);
        $pdf->SetFont('DejaVu', 'B', 18);
        foreach ($L['title_lines'] as $line) {
            $pdf->Cell(0, 9, $line, 0, 1, 'C');
        }

        $pdf->Ln(3);
        $pdf->SetDrawColor(180, 185, 190);
        $pdf->SetLineWidth(0.25);
        $y = $pdf->GetY();
        $pdf->Line(18, $y, $page_w - 18, $y);
        $pdf->Ln(7);

        // Document No.: blank when missing (never "_" / "—").
        $doc_no = trim((string) ($payload['document_number'] ?? ''));
        $pdf->SetTextColor(30, 30, 30);
        $pdf->SetFont('DejaVu', '', 11);
        $pdf->Write(6, $L['doc_no'] . ' ');
        if ($doc_no !== '' && $doc_no !== '_' && $doc_no !== '—') {
            $pdf->SetFont('DejaVu', 'B', 11);
            $pdf->SetTextColor(20, 42, 90);
            $pdf->Write(6, $doc_no);
        }
        $pdf->Ln(10);

        $pdf->SetTextColor(30, 30, 30);
        $pdf->SetFont('DejaVu', '', 11);
        self::writeIntro($pdf, $payload, $L, $is_ro);
        $pdf->Ln(8);

        $pdf->SetTextColor(20, 42, 90);
        $pdf->SetFont('DejaVu', 'B', 12);
        $pdf->Cell(0, 7, $L['equipment_heading'], 0, 1, 'L');
        $pdf->Ln(2);

        $pdf->SetTextColor(30, 30, 30);
        $pdf->SetFont('DejaVu', '', 11);
        $serial = self::blankIfPlaceholder((string) ($payload['serial_number'] ?? ''));
        self::writeBulletLinked(
            $pdf,
            $L['equipment'],
            (string) $payload['equipment_name'],
            (string) ($payload['links']['equipment_name'] ?? '')
        );
        self::writeBullet(
            $pdf,
            $L['manufacturer_model'],
            self::blankIfPlaceholder((string) ($payload['manufacturer_model'] ?? ''))
        );
        self::writeBulletLinked(
            $pdf,
            $L['serial'],
            $serial,
            $serial !== '' ? (string) ($payload['links']['serial_number'] ?? '') : ''
        );

        $pdf->Ln(8);
        self::writeSentenceWithLinks($pdf, $payload, $L['assignment'], [
            'assigned_by'     => (string) $payload['assigned_by'],
            'assignment_date' => (string) $payload['assignment_date'],
        ], [
            'assigned_by' => (string) ($payload['links']['assigned_by'] ?? ''),
        ]);
        $pdf->Ln(5);
        self::writeSentenceWithLinks($pdf, $payload, $L['validation'], [
            'received_by'         => (string) ($payload['validated_by'] ?? $payload['received_by']),
            'validation_datetime' => (string) $payload['validation_datetime'],
        ], [
            'received_by' => (string) ($payload['links']['validated_by']
                ?: ($payload['links']['received_by'] ?? '')),
        ]);

        $pdf->Ln(12);
        $pdf->SetTextColor(120, 125, 135);
        $pdf->SetFont('DejaVu', '', 9);
        $pdf->MultiCell(0, 4.5, $L['disclaimer'], 0, 'L');

        // Footer on the SAME page (do not force SetY(-n) — that created a blank page 2).
        $pdf->Ln(8);
        $pdf->SetDrawColor(180, 185, 190);
        $pdf->Line(18, $pdf->GetY(), $page_w - 18, $pdf->GetY());
        $pdf->Ln(4);
        $pdf->SetFont('DejaVu', '', 8);
        $pdf->SetTextColor(140, 145, 155);
        $pdf->Cell(0, 4, $L['footer'], 0, 1, 'C');

        return $pdf->Output('S');
    }

    /** Empty / placeholder values render as blank (never "_" or "—"). */
    public static function blankIfPlaceholder(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '_' || $value === '—' || $value === '-' || $value === '–') {
            return '';
        }
        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function labelsEn(): array
    {
        return [
            'title_lines' => ['EQUIPMENT HANDOVER AND RECEIPT REPORT'],
            'doc_no' => 'Document No.:',
            'equipment_heading' => 'EQUIPMENT DETAILS',
            'equipment' => 'Equipment',
            'manufacturer_model' => 'Manufacturer / Model',
            'serial' => 'Serial number (S/N)',
            'disclaimer' => 'This report is automatically generated by Solaris. The assignment and electronic validation dates and times are retrieved from the corresponding Solaris records.',
            'footer' => 'Automatically generated by the Solaris platform',
            'assignment' => 'The equipment was assigned in Solaris by {assigned_by} on {assignment_date}.',
            'validation' => 'Receipt of the equipment was electronically validated in Solaris by {received_by} on {validation_datetime}.',
            'intro_parts' => [
                'This report records that ',
                ', from the department ',
                ', handed over to ',
                ', from the department ',
                ', at ',
                ', the equipment listed below:',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function labelsRo(): array
    {
        return [
            'title_lines' => [
                'PROCES-VERBAL DE PREDARE-PRIMIRE A',
                'ECHIPAMENTULUI',
            ],
            'doc_no' => 'Nr. document:',
            'equipment_heading' => 'DATELE ECHIPAMENTULUI',
            'equipment' => 'Denumire echipament',
            'manufacturer_model' => 'Producător / Model',
            'serial' => 'Serie (S/N)',
            'disclaimer' => 'Prezentul proces-verbal este generat automat de platforma Solaris. Data și ora alocării, respectiv data și ora validării electronice, sunt preluate din înregistrările corespunzătoare din Solaris.',
            'footer' => 'Document generat automat de platforma Solaris',
            'assignment' => 'Echipamentul a fost alocat în Solaris de către {assigned_by}, la data și ora {assignment_date}.',
            'validation' => 'Primirea echipamentului a fost validată electronic în Solaris de către {received_by}, la data și ora {validation_datetime}.',
            'intro_parts' => [
                'Prin prezentul proces-verbal se consemnează faptul că ',
                ', din cadrul departamentului ',
                ', a predat către ',
                ', din departamentul ',
                ', cu locația ',
                ', echipamentul menționat mai jos:',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $L
     */
    private static function writeIntro(tFPDF $pdf, array $payload, array $L, bool $_is_ro = false): void
    {
        $parts = $L['intro_parts'];
        $links = $payload['links'] ?? [];

        $pdf->Write(6, $parts[0]);
        self::writeLinked($pdf, (string) $payload['assigned_by'], (string) ($links['assigned_by'] ?? ''));
        $pdf->Write(6, $parts[1]);
        $pdf->Write(6, (string) $payload['assigner_department']);
        $pdf->Write(6, $parts[2]);
        self::writeLinked($pdf, (string) $payload['received_by'], (string) ($links['received_by'] ?? ''));
        $pdf->Write(6, $parts[3]);
        $pdf->Write(6, (string) $payload['receiver_department']);
        $pdf->Write(6, $parts[4]);
        self::writeLinked($pdf, (string) $payload['location'], (string) ($links['location'] ?? ''));
        $pdf->Write(6, $parts[5]);
    }

    private static function writeLinked(tFPDF $pdf, string $text, string $url): void
    {
        $text = self::blankIfPlaceholder($text);
        if ($text === '') {
            return;
        }
        if ($url !== '') {
            $pdf->SetTextColor(0, 90, 170);
            $pdf->SetFont('DejaVu', 'B', 11);
            $pdf->Write(6, $text, $url);
            $pdf->SetFont('DejaVu', '', 11);
            $pdf->SetTextColor(30, 30, 30);
        } else {
            $pdf->SetFont('DejaVu', 'B', 11);
            $pdf->Write(6, $text);
            $pdf->SetFont('DejaVu', '', 11);
        }
    }

    private static function writeBullet(tFPDF $pdf, string $label, string $value): void
    {
        $value = self::blankIfPlaceholder($value);
        $pdf->SetX(22);
        $pdf->Write(6, '•   ' . $label . ': ');
        if ($value !== '') {
            $pdf->SetFont('DejaVu', 'B', 11);
            $pdf->Write(6, $value);
            $pdf->SetFont('DejaVu', '', 11);
        }
        $pdf->Ln(7);
    }

    private static function writeBulletLinked(tFPDF $pdf, string $label, string $value, string $url): void
    {
        $value = self::blankIfPlaceholder($value);
        $pdf->SetX(22);
        $pdf->Write(6, '•   ' . $label . ': ');
        if ($value !== '') {
            self::writeLinked($pdf, $value, $url);
        }
        $pdf->Ln(7);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $values
     * @param array<string, string> $links
     */
    private static function writeSentenceWithLinks(
        tFPDF $pdf,
        array $payload,
        string $template,
        array $values,
        array $links
    ): void {
        $pieces = preg_split('/(\{[a-z_]+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($pieces === false) {
            $pdf->MultiCell(0, 6, $template, 0, 'L');
            return;
        }
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            if (preg_match('/^\{([a-z_]+)\}$/', $piece, $m)) {
                $key = $m[1];
                $val = $values[$key] ?? ($payload[$key] ?? '');
                $url = $links[$key] ?? '';
                if ($url !== '') {
                    self::writeLinked($pdf, (string) $val, $url);
                } else {
                    $pdf->SetFont('DejaVu', 'B', 11);
                    $pdf->Write(6, (string) $val);
                    $pdf->SetFont('DejaVu', '', 11);
                }
            } else {
                $pdf->Write(6, $piece);
            }
        }
    }

    /**
     * Store PDF in GLPI_DOC_DIR and create Document + Document_Item links.
     *
     * Prefer writing the file ourselves (filepath + sha1sum). GLPI's temp-upload
     * helper expects `_filename` to *include* the prefix, and rejects `/` in names.
     *
     * @param array<string, mixed> $payload
     */
    public static function storeAndAttach(
        string $pdf_bytes,
        string $filename,
        string $display_name,
        array $payload,
        int $allocation_id
    ): int {
        if ($pdf_bytes === '' || !class_exists('Document')) {
            return 0;
        }

        // GLPI forbids directory separators in Document filenames.
        $filename = str_replace(['/', '\\'], '-', $filename);
        $filename = ltrim($filename, '.-');
        if ($filename === '' || !str_ends_with(strtolower($filename), '.pdf')) {
            $filename = 'handover-report.pdf';
        }

        $entities_id = (int) ($payload['ids']['entities_id'] ?? 0);
        if ($entities_id <= 0 && class_exists('Session') && method_exists('Session', 'getActiveEntity')) {
            $entities_id = (int) Session::getActiveEntity();
        }

        if ($display_name === '') {
            $display_name = $filename;
        }

        // 1) Preferred: place file under GLPI_DOC_DIR and register filepath.
        $doc_id = self::storeDocumentManually(
            $pdf_bytes,
            $filename,
            $display_name,
            $entities_id,
            $payload,
            $allocation_id
        );

        // 2) Fallback: GLPI temp upload (prefix MUST be part of _filename).
        if ($doc_id <= 0 && defined('GLPI_TMP_DIR') && is_dir(GLPI_TMP_DIR) && is_writable(GLPI_TMP_DIR)) {
            $prefix = uniqid('aatpv_', true);
            $tmp_name = $prefix . $filename;
            $tmp_path = rtrim(GLPI_TMP_DIR, '/') . '/' . $tmp_name;
            if (file_put_contents($tmp_path, $pdf_bytes) !== false) {
                $doc = new Document();
                $doc_id = (int) $doc->add([
                    'name'         => $display_name,
                    'entities_id'  => $entities_id,
                    'is_recursive' => 1,
                    'mime'         => 'application/pdf',
                    'comment'      => sprintf(
                        'Solaris handover report %s (allocation #%d)',
                        (string) ($payload['document_number'] ?? ''),
                        $allocation_id
                    ),
                    // GLPI looks up GLPI_TMP_DIR/$_filename then strips $_prefix_filename.
                    '_filename'               => [$tmp_name],
                    '_prefix_filename'        => [$prefix],
                    '_tag_filename'           => [uniqid('', true)],
                    '_only_if_upload_succeed' => 1,
                ]);
                @unlink($tmp_path);

                // Guard: never keep a Document row without a stored file.
                if ($doc_id > 0) {
                    $check = new Document();
                    if (!$check->getFromDB($doc_id)
                        || trim((string) ($check->fields['filepath'] ?? '')) === ''
                        || !is_file(GLPI_DOC_DIR . '/' . $check->fields['filepath'])
                    ) {
                        $check->delete(['id' => $doc_id], true);
                        $doc_id = 0;
                    }
                }
            }
        }

        if ($doc_id <= 0) {
            return 0;
        }

        $targets = self::attachmentTargets($payload, $allocation_id);
        foreach ($targets as $target) {
            self::linkDocument($doc_id, $target['itemtype'], $target['items_id'], $entities_id);
        }

        return $doc_id;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{itemtype: string, items_id: int}>
     */
    public static function attachmentTargets(array $payload, int $allocation_id): array
    {
        $ids = $payload['ids'] ?? [];
        $targets = [];

        if ($allocation_id > 0) {
            $targets[] = [
                'itemtype' => PluginAuchanassettrackerAllocation::class,
                'items_id' => $allocation_id,
            ];
        }

        $eq_id = (int) ($ids['equipment_id'] ?? 0);
        if ($eq_id > 0) {
            $targets[] = [
                'itemtype' => PluginAuchanassettrackerEquipment::class,
                'items_id' => $eq_id,
            ];
        }

        $recipient = (int) ($ids['recipient_id'] ?? 0);
        if ($recipient > 0) {
            $targets[] = [
                'itemtype' => 'User',
                'items_id' => $recipient,
            ];
        }

        $itemtype = (string) ($ids['itemtype'] ?? '');
        $items_id = (int) ($ids['items_id'] ?? 0);
        if ($itemtype !== '' && $items_id > 0 && class_exists($itemtype)) {
            $targets[] = [
                'itemtype' => $itemtype,
                'items_id' => $items_id,
            ];
        }

        return $targets;
    }

    public static function linkDocument(int $documents_id, string $itemtype, int $items_id, int $entities_id = 0): void
    {
        global $DB;

        if ($documents_id <= 0 || $itemtype === '' || $items_id <= 0 || !class_exists('Document_Item')) {
            return;
        }

        // Skip duplicate links.
        if ($DB->tableExists('glpi_documents_items')) {
            foreach ($DB->request([
                'FROM'  => 'glpi_documents_items',
                'WHERE' => [
                    'documents_id' => $documents_id,
                    'itemtype'     => $itemtype,
                    'items_id'     => $items_id,
                ],
                'LIMIT' => 1,
            ]) as $_) {
                return;
            }
        }

        $di = new Document_Item();
        $di->add([
            'documents_id' => $documents_id,
            'itemtype'     => $itemtype,
            'items_id'     => $items_id,
            'entities_id'  => $entities_id,
            'is_recursive' => 1,
        ]);
    }

    /**
     * Manual document storage when Document::add upload helpers are unavailable.
     *
     * @param array<string, mixed> $payload
     */
    private static function storeDocumentManually(
        string $pdf_bytes,
        string $filename,
        string $display,
        int $entities_id,
        array $payload,
        int $allocation_id
    ): int {
        if (!defined('GLPI_DOC_DIR') || !class_exists('Document')) {
            return 0;
        }
        if (!is_dir(GLPI_DOC_DIR) || !is_writable(GLPI_DOC_DIR)) {
            return 0;
        }

        $sha = sha1($pdf_bytes);
        $subdir = substr($sha, 0, 2);
        $dir = rtrim(GLPI_DOC_DIR, '/') . '/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return 0;
        }
        $stored = $subdir . '/' . $sha;
        $full = rtrim(GLPI_DOC_DIR, '/') . '/' . $stored;
        if (!is_file($full)) {
            if (file_put_contents($full, $pdf_bytes) === false) {
                return 0;
            }
            @chmod($full, 0640);
        }

        if (!is_file($full)) {
            return 0;
        }

        $doc = new Document();
        // Do NOT pass `_filename` here — that triggers moveDocument() first.
        $id = (int) $doc->add([
            'name'         => $display,
            'filename'     => $filename,
            'filepath'     => $stored,
            'mime'         => 'application/pdf',
            'sha1sum'      => $sha,
            'filesize'     => strlen($pdf_bytes),
            'entities_id'  => $entities_id,
            'is_recursive' => 1,
            'comment'      => sprintf(
                'Solaris handover report %s (allocation #%d)',
                (string) ($payload['document_number'] ?? ''),
                $allocation_id
            ),
        ]);

        if ($id <= 0) {
            return 0;
        }

        // Ensure the row points at a real file (avoid empty-filepath orphans).
        $check = new Document();
        if (!$check->getFromDB($id)
            || trim((string) ($check->fields['filepath'] ?? '')) === ''
            || !is_file(GLPI_DOC_DIR . '/' . $check->fields['filepath'])
        ) {
            $check->delete(['id' => $id], true);
            return 0;
        }

        return $id;
    }

    public static function persistAllocationDocument(
        int $allocation_id,
        string $document_number,
        int $documents_id
    ): void {
        global $DB;

        if ($allocation_id <= 0 || !$DB->tableExists(PluginAuchanassettrackerAllocation::getTable())) {
            return;
        }

        $patch = [
            'id' => $allocation_id,
            'date_mod' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ];
        if ($DB->fieldExists(PluginAuchanassettrackerAllocation::getTable(), 'document_number')) {
            $patch['document_number'] = $document_number;
        }
        if ($documents_id > 0
            && $DB->fieldExists(PluginAuchanassettrackerAllocation::getTable(), 'documents_id')
        ) {
            $patch['documents_id'] = $documents_id;
        }

        $alloc = new PluginAuchanassettrackerAllocation();
        $alloc->update($patch);
    }

    public static function documentDownloadUrl(int $documents_id): string
    {
        if ($documents_id <= 0) {
            return '';
        }
        $base = rtrim(PluginAuchanassettrackerQrhelper::getGlpiBaseUrl(), '/');
        return $base . '/front/document.send.php?docid=' . $documents_id;
    }

    public static function documentNumberLink(array $row): string
    {
        $num = trim((string) ($row['document_number'] ?? ''));
        if ($num === '' || $num === '_' || $num === '—') {
            return '';
        }
        $doc_id = (int) ($row['documents_id'] ?? 0);
        $safe = Html::entities_deep($num);
        if ($doc_id <= 0) {
            return $safe;
        }
        $href = self::documentDownloadUrl($doc_id);
        return "<a href='" . Html::entities_deep($href) . "' target='_blank' rel='noopener'>"
            . $safe . '</a>';
    }
}
