<?php
defined('ABSPATH') || exit;

/** Administrator-only CSV import. All imported locations remain drafts. */
final class SCGC_Import {
    private const LIMIT = 100;
    private const FIELDS = ['date','start','end','type','name', 'address', 'agency', 'phone', 'hours', 'services', 'eligibility','display_address'];

    public static function init() {
        // Registered by the Connect workspace.
    }

    private static function key($name, $address) {
        $value = static function ($text) {
            return strtolower(preg_replace('/\s+/u', ' ', trim(remove_accents($text))));
        };
        return $value($name) . '|' . $value($address);
    }

    private static function parse($csv) {
        if (strlen($csv) > 200000) return new WP_Error('size', 'CSV is too large. Use batches of up to 100 locations.');
        $stream = fopen('php://temp', 'r+');
        if (!$stream) return new WP_Error('stream', 'Unable to read CSV.');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($stream);
        $header = fgetcsv($stream, 0, ',', '"', '');
        $header = is_array($header) ? array_map(static function ($value) { return strtolower(trim((string) $value)); }, $header) : [];
        $template_role = null;
        $events_only = in_array('distribution_name',$header,true);
        $templates = ['agency_name'=>'yes','location_name'=>'no','distribution_name'=>'no'];
        foreach ($templates as $column=>$flag) {
            $position = array_search($column,$header,true);
            if ($position === false) continue;
            $header[$position] = 'name';
            $template_role = $flag;
        }
        if (!in_array('name', $header, true) || !in_array('address', $header, true) ||
            count($header) !== count(array_unique($header)) || array_diff($header, self::FIELDS)) {
            fclose($stream);
            return new WP_Error('header', 'Use name and address as required column headers. Optional columns: display_address, agency, phone, hours, services, eligibility.');
        }
        $existing = [];
        $ids = get_posts(['post_type' => SCG_Connect::LOCATION, 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'numberposts' => -1, 'fields' => 'ids']);
        foreach ($ids as $id) {
            $role = get_post_meta($id,'_scgc_agency',true) === '1' ? '1' : '0';
            $existing[$role . self::key(get_the_title($id), get_post_meta($id, '_scgc_address', true))] = $id;
        }
        $seen = [];
        $rows = [];
        $row_number = 1;
        while (($cells = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $row_number++;
            if ($cells === [null] || !array_filter($cells, static function ($cell) { return trim((string) $cell) !== ''; })) continue;
            if (count($rows) >= self::LIMIT) {
                fclose($stream);
                return new WP_Error('limit', 'Import no more than 100 nonempty rows per batch.');
            }
            if (count($cells) !== count($header)) {
                $rows[] = ['name' => '', 'address' => '', 'agency' => '', 'line' => $row_number, 'error' => 'Column count does not match header.'];
                continue;
            }
            $record = array_combine($header, $cells);
            if ($template_role !== null) $record['agency'] = $template_role;
            $data = [];
            foreach (self::FIELDS as $field) {
                $value = (string) ($record[$field] ?? '');
                $data[$field] = in_array($field, ['hours', 'services', 'eligibility'], true) ? sanitize_textarea_field($value) : sanitize_text_field($value);
            }
            $agency = strtolower($data['agency']);
            $data['line'] = $row_number;
            $data['error'] = '';
            if (!$data['name'] || !$data['address']) $data['error'] = 'Name and address are required.';
            elseif (!in_array($agency, ['', '0', '1', 'yes', 'no', 'true', 'false'], true)) $data['error'] = 'Agency must be yes or no (or 1 or 0).';
            $data['agency'] = in_array($agency, ['1', 'yes', 'true'], true) ? '1' : '0';
            $key = $data['agency'] . self::key($data['name'], $data['address']);
            $data['location'] = $existing[$key] ?? 0;
            $data['begin'] = $data['finish'] = 0;
            if (!$data['error'] && ($events_only || $data['date'] || $data['start'] || $data['end'] || $data['type'])) {
                if ($template_role !== null && $data['type'] !== '' && !in_array($data['type'],array_column(SCG_Connect::distribution_types(),'name'),true)) {
                    $data['error'] = 'Unknown distribution type. Choose a saved type or leave it blank.';
                }
                // Accept the common display formats exported by Excel and Google Sheets.
                if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D',$data['date'],$parts)) {
                    $data['date'] = sprintf('%04d-%02d-%02d',$parts[3],$parts[1],$parts[2]);
                }
                foreach (['start','end'] as $field) {
                    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::00)?\s*([ap]m)?$/iD',$data[$field],$parts)) {
                        $hour = (int) $parts[1];
                        if (!empty($parts[3])) {
                            if ($hour < 1 || $hour > 12) continue;
                            $hour = $hour%12 + (strtolower($parts[3])==='pm' ? 12 : 0);
                        }
                        $data[$field] = sprintf('%02d:%s',$hour,$parts[2]);
                    }
                }
                $data['begin'] = SCG_Connect::timestamp($data['date'].'T'.$data['start']);
                $data['finish'] = SCG_Connect::timestamp($data['date'].'T'.$data['end']);
                if ($data['agency'] === '1' || !$data['begin'] || !$data['finish'] || $data['finish'] <= $data['begin']) {
                    $data['error'] = 'Use agency no, YYYY-MM-DD and increasing HH:MM times.';
                } elseif ($data['location'] && SCG_Connect::scheduled($data['location'],$data['begin'])) {
                    $data['error'] = 'Distribution already scheduled.';
                }
                $key .= '|' . $data['begin'];
            } elseif ($data['location']) $data['error'] = 'Already in directory.';
            if (!$data['error'] && isset($seen[$key])) $data['error'] = 'Duplicate row.';
            if (!$data['error']) $seen[$key] = true;
            $rows[] = $data;
        }
        fclose($stream);
        return $rows ?: new WP_Error('empty', 'No location rows were found.');
    }

    private static function import($rows) {
        $count = 0;
        $failed = [];
        $sites = [];
        $events = 0;
        foreach ($rows as $row) {
            if ($row['error']) continue;
            $key = $row['agency'] . self::key($row['name'], $row['address']);
            $id = $row['location'] ?: ($sites[$key] ?? 0);
            if (!$id) {
                $id = wp_insert_post(wp_slash([
                'post_type' => SCG_Connect::LOCATION, 'post_status' => 'draft', 'post_title' => $row['name'],
                'meta_input' => [
                    '_scgc_eligibility' => $row['eligibility'],
                    '_scgc_display_address' => empty($row['begin']) ? ($row['display_address'] ?? '') : '',
                    '_scgc_address' => $row['address'], '_scgc_agency' => $row['agency'],
                    '_scgc_phone' => $row['phone'], '_scgc_hours' => $row['hours'],
                    '_scgc_services' => $row['services'], '_scgc_inactive' => '0',
                ],
            ]), true);
                if (is_wp_error($id) || !$id) {
                    $failed[] = $row['line'];
                    continue;
                }
                $sites[$key] = $id;
                $count++;
            }
            if ($row['begin']) {
                $event = wp_insert_post(wp_slash(['post_type'=>SCG_Connect::EVENT, 'post_title'=>$row['name'], 'post_status'=>'draft',
                    'meta_input'=>['_scgc_location'=>$id, '_scgc_display_address'=>$row['display_address'] ?? '', '_scgc_start'=>$row['begin'], '_scgc_end'=>$row['finish'], '_scgc_type'=>$row['type']]]), true);
                if (!$event || is_wp_error($event)) $failed[] = $row['line'];
                else $events++;
            }
        }
        printf('<p class="scga-notice">%d draft addresses and %d draft distributions created. Review the drafts below. When publishing distributions, you can include their draft locations. %s</p>', $count, $events, esc_html($failed ? 'Failed rows: '.implode(', ', $failed) : ''));
    }

    public static function page() {
        echo '<p><a class="scga-button" href="' . esc_url(admin_url('admin.php?page=scgc-market')) . '">Import Market Fresh weekly stops</a></p>';
        if (!current_user_can('manage_options')) return;
        $csv = '';
        $rows = null;
        $confirmed = false;
        echo '<div class="wrap"><h1>Import CSV</h1>';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_admin_referer('scgc_import');
            $csv = isset($_POST['scgc_csv']) && is_string($_POST['scgc_csv']) ? wp_unslash($_POST['scgc_csv']) : '';
            $rows = self::parse($csv);
            if (is_wp_error($rows)) {
                printf('<div class="scga-notice notice-error"><p>%s</p></div>', esc_html($rows->get_error_message()));
                $rows = null;
            } elseif (isset($_POST['scgc_confirm']) && isset($_POST['scgc_preview_hash']) && is_string($_POST['scgc_preview_hash']) &&
                hash_equals(wp_hash($csv), sanitize_text_field(wp_unslash($_POST['scgc_preview_hash'])))) {
                self::import($rows);
                $confirmed = true;
            }
        }
        echo '<section class="scga-panel"><h2>Download a blank template</h2><div class="scga-templates">';
        $templates = [
            'Partner agencies'=>'agency_name,address,phone,hours,services,eligibility,display_address',
            'Distribution locations'=>'location_name,address,phone,display_address',
            'Distributions'=>'distribution_name,address,date,start,end,type,display_address',
        ];
        foreach ($templates as $label=>$header) {
            printf('<a class="scga-button" download="connect-%s.csv" href="data:text/csv;charset=utf-8,%s"><span class="dashicons dashicons-download" aria-hidden="true"></span>%s CSV</a>', esc_attr(sanitize_title($label)), rawurlencode($header."\r\n"), esc_html($label));
        }
        echo '</div></section><section class="scga-panel"><h2>Upload your spreadsheet</h2><input id="scga-file" type="file" accept=".csv,text/csv" aria-label="Choose CSV"><p id="file-feedback" role="status"></p>';
        echo '<form action="' . esc_url(admin_url('admin.php?page=scgc-import')) . '" method="post">';
        wp_nonce_field('scgc_import');
        echo '<details><summary>Paste or edit CSV instead</summary><textarea aria-label="CSV data" name="scgc_csv" id="scgc-csv" class="large-text code" rows="7" maxlength="200000">' . esc_textarea($csv) . '</textarea></details><p>Preview before importing. New records are saved as drafts.</p>';
        submit_button('Preview import', 'secondary', 'scgc_preview');
        if (is_array($rows) && !$confirmed) {
            $valid = count(array_filter($rows, static function ($row) { return !$row['error']; }));
            printf('<h2>Preview: %d ready, %d skipped</h2>', $valid, count($rows) - $valid);
            echo '<table class="widefat striped"><thead><tr><th>Row</th><th>Name</th><th>Address</th><th>Record</th><th>Validation</th></tr></thead><tbody>';
            foreach ($rows as $row) printf('<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', $row['line'], esc_html($row['name'] . (empty($row['date']) ? '' : ' · '.$row['date'].' '.$row['start'].'–'.$row['end'])), esc_html(SCG_Connect::public_address($row['address'])), $row['agency'] === '1' ? 'Partner agency' : (!empty($row['begin']) ? 'Distribution and site' : 'Distribution site'), esc_html($row['error'] ?: 'Ready to import'));
            echo '</tbody></table>';
            if ($valid) {
                echo '<input type="hidden" name="scgc_preview_hash" value="' . esc_attr(wp_hash($csv)) . '">';
                submit_button(sprintf('Import %d rows as drafts', $valid), 'primary', 'scgc_confirm');
            }
        }
        echo '</form></section>';
        if ($confirmed) {
            echo '<h2>Review and publish</h2>';
            foreach (['scgc-agencies'=>'Bulk publish partner agencies','scgc-locations'=>'Bulk publish distribution locations','scgc-distributions'=>'Bulk publish distributions'] as $page=>$label) {
                printf('<a class="scga-button" href="%s">%s</a> ', esc_url(add_query_arg(['page'=>$page,'status'=>'drafts'],admin_url('admin.php'))),esc_html($label));
            }
        }
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=scgc-locations')) . '">View locations</a></p></div>';
    }
}

