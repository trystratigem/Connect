<?php
defined('ABSPATH') || exit;

/** Administrator-only CSV import. All imported locations remain drafts. */
final class SCGC_Import {
    private const LIMIT = 100;
    private const FIELDS = ['date','start','end','type','name', 'address', 'agency', 'phone', 'hours', 'services', 'eligibility'];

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
        if (!in_array('name', $header, true) || !in_array('address', $header, true) ||
            count($header) !== count(array_unique($header)) || array_diff($header, self::FIELDS)) {
            fclose($stream);
            return new WP_Error('header', 'Use name and address as required column headers. Optional columns: agency, phone, hours, services, eligibility.');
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
            if (!$data['error'] && ($data['date'] || $data['start'] || $data['end'] || $data['type'])) {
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
                    'meta_input'=>['_scgc_location'=>$id, '_scgc_start'=>$row['begin'], '_scgc_end'=>$row['finish'], '_scgc_type'=>$row['type']]]), true);
                if (!$event || is_wp_error($event)) $failed[] = $row['line'];
                else $events++;
            }
        }
        printf('<p class="scga-notice">%d draft addresses and %d draft distributions created. Publish distribution locations before publishing events. %s</p>', $count, $events, esc_html($failed ? 'Failed rows: '.implode(', ', $failed) : ''));
    }

    public static function page() {
        if (!current_user_can('manage_options')) return;
        $csv = '';
        $rows = null;
        $confirmed = false;
        echo '<div class="wrap"><h1>Import partners and distributions</h1><p>Imports create drafts. For mobile distributions use name,address,agency,date,start,end,type. Set agency to no. Use YYYY-MM-DD and 24-hour HH:MM in the WordPress timezone. A matching distribution site is reused. Existing locations are never overwritten.</p>';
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
        $sample = "name,address,agency,phone,hours,services,eligibility\nCommunity Pantry,\"12 Oak St, Queens NY 11368\",yes,212-555-0100,Mon 09:00–12:00,Food pantry,Open to everyone\nMobile stop,\"40 Main St, Queens NY 11368\",no,,,,";
        echo '<h2>1. Prepare your spreadsheet</h2><p>Use UTF-8 CSV with up to 100 rows. Each row needs a name and street address. Set agency to yes for partner agencies or no for distribution sites. Keep empty columns with commas. Quote addresses containing commas. For multiple services or eligibility choices, use one option per line inside a quoted cell.</p><a class="scga-button" download="connect-locations.csv" href="data:text/csv;charset=utf-8,' . rawurlencode($sample) . '">Download sample CSV</a><pre style="overflow:auto">' . esc_html($sample) . '</pre><h2>2. Choose a file or paste rows below</h2><input type="file" accept=".csv,text/csv" id="scga-file" aria-label="Choose CSV"><p role="status" id="file-feedback"></p><h2>3. Preview and confirm drafts</h2>';
        echo '<p><strong>Distribution example</strong></p><pre style="overflow:auto">name,address,agency,date,start,end,type
Community Center,"45 Main St, Fort Pierce, FL 34947",no,2027-01-10,09:00,11:00,Mobile distribution</pre>';
        echo '<form action="' . esc_url(admin_url('admin.php?page=scgc-import')) . '" method="post">';
        wp_nonce_field('scgc_import');
        echo '<p><label for="scgc-csv"><strong>CSV data</strong></label></p><p><textarea name="scgc_csv" id="scgc-csv" class="large-text code" rows="10" maxlength="200000" placeholder="name,address,agency,phone,hours,services">' . esc_textarea($csv) . '</textarea></p><p class="description">Required: name, address. Optional: agency (yes/no), phone, hours, services, eligibility. Put values containing commas or line breaks in quotes. Maximum 100 rows per batch.</p>';
        submit_button('Preview import', 'secondary', 'scgc_preview');
        if (is_array($rows) && !$confirmed) {
            $valid = count(array_filter($rows, static function ($row) { return !$row['error']; }));
            printf('<h2>Preview: %d ready, %d skipped</h2>', $valid, count($rows) - $valid);
            echo '<table class="widefat striped"><thead><tr><th>Row</th><th>Name</th><th>Address</th><th>Record</th><th>Validation</th></tr></thead><tbody>';
            foreach ($rows as $row) printf('<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', $row['line'], esc_html($row['name'] . (empty($row['date']) ? '' : ' · '.$row['date'].' '.$row['start'].'–'.$row['end'])), esc_html($row['address']), $row['agency'] === '1' ? 'Partner agency' : (!empty($row['begin']) ? 'Distribution and site' : 'Distribution site'), esc_html($row['error'] ?: 'Ready to import'));
            echo '</tbody></table>';
            if ($valid) {
                echo '<input type="hidden" name="scgc_preview_hash" value="' . esc_attr(wp_hash($csv)) . '">';
                submit_button(sprintf('Import %d rows as drafts', $valid), 'primary', 'scgc_confirm');
            }
        }
        echo '</form><p><a href="' . esc_url(admin_url('admin.php?page=scgc-locations')) . '">View locations</a></p></div>';
    }
}

