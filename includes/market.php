<?php
defined('ABSPATH') || exit;

final class SCGC_Market {
    const OPTION = 'scgc_market_weekly';
    const CLOSURES = 'scgc_market_closed_dates';
    const DAYS = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
    const HEADER = ['name','address','weekday','start','end','cancelled_date'];

    public static function groups() {
        return get_option(SCG_Connect::OPTION, [])['groups'] ?? [];
    }

    public static function register() {
        foreach (self::groups() as $key=>$group) {
            register_taxonomy($key, [SCG_Connect::LOCATION, SCG_Connect::EVENT], [
                'label'=>$group['name'], 'public'=>false, 'show_ui'=>false, 'hierarchical'=>false,
            ]);
        }
    }

    public static function settings($groups) {
        echo '<section class="scga-panel"><h2>Custom filters</h2><p>Add a taxonomy such as County, then enter its terms separated by commas. Assign terms when editing a record. Clear a name to remove its filter.</p>';
        $groups['new'] = ['name'=>'','terms'=>[]];
        foreach ($groups as $key=>$group) {
            $prefix = SCG_Connect::OPTION . '[groups][' . esc_attr($key) . ']';
            printf('<label class="scga-field">Taxonomy name<input name="%s[name]" placeholder="County" value="%s"></label>', $prefix,esc_attr($group['name']));
            printf('<label class="scga-field">Terms<input name="%s[terms]" placeholder="Indian River, Martin, St. Lucie" value="%s"></label>', $prefix,esc_attr(implode(', ', $group['terms'])));
        }
        echo '</section>';
    }

    public static function clean($rows) {
        $groups = [];
        foreach ((array)$rows as $key=>$row) {
            $name = sanitize_text_field($row['name'] ?? '');
            if (!$name) continue;
            if (!preg_match('/^scgc_[a-f0-9]{12}$/D',$key)) $key = 'scgc_' . substr(md5(strtolower($name)),0,12);
            $terms = is_array($row['terms']) ? $row['terms'] : explode(',', $row['terms']);
            $groups[$key] = ['name'=>$name,'terms'=>array_values(array_unique(array_filter(array_map('sanitize_text_field',$terms))))];
        }
        return $groups;
    }

    public static function record_terms($id) {
        $values = [];
        foreach (self::groups() as $key=>$group) {
            $terms = wp_get_post_terms($id,$key,['fields'=>'names']);
            if (!is_wp_error($terms)) $values[$key] = array_values(array_intersect($terms,$group['terms']));
        }
        return $values;
    }

    public static function fields($values) {
        foreach (self::groups() as $key=>$group) {
            echo '<fieldset><legend>' . esc_html($group['name']) . '</legend>';
            foreach ($group['terms'] as $term) {
                printf('<label class="scga-check"><input type="checkbox" name="groups[%s][]" value="%s"%s> %s</label>',esc_attr($key),esc_attr($term),in_array($term,$values[$key] ?? [],true) ? ' checked' : '',esc_html($term));
            }
            echo '</fieldset>';
        }
    }

    public static function selections($raw) {
        $out = [];
        foreach (self::groups() as $key=>$group) {
            $out[$key] = array_values(array_intersect($group['terms'],(array)($raw[$key] ?? [])));
        }
        return $out;
    }

    public static function filters($groups=null) {
        foreach (($groups ?? self::groups()) as $key=>$group) {
            echo '<label>' . esc_html($group['name']) . '<select data-group="' . esc_attr($key) . '"><option value="">All</option>';
            foreach ($group['terms'] as $term) echo '<option value="' . esc_attr($term) . '">' . esc_html($term) . '</option>';
            echo '</select></label>';
        }
    }

    private static function date_ok($date) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d',$date,wp_timezone());
        return $dt && $dt->format('Y-m-d') === $date;
    }

    private static function hours_ok($start,$end) {
        foreach ([$start,$end] as $time) if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time)) return false;
        return $start < $end;
    }

    public static function stop($row) {
        $stop = [];
        foreach (self::HEADER as $field) $stop[$field] = sanitize_text_field($row[$field] ?? '');
        if (!$stop['name'] || !$stop['address'] || !in_array($stop['weekday'],self::DAYS,true) || !self::hours_ok($stop['start'],$stop['end'])) {
            throw new InvalidArgumentException('Enter a name, address, weekday and valid start and end times.');
        }
        if (isset($row['display_address']) && is_string($row['display_address']) && trim($row['display_address']) !== '') {
            $stop['display_address'] = sanitize_text_field($row['display_address']);
        }
        $stop['changes'] = [];
        $date = $stop['cancelled_date'];
        if ($date) {
            if (!self::date_ok($date) || (new DateTimeImmutable($date))->format('l') !== $stop['weekday']) throw new InvalidArgumentException('Cancellation date must match the weekly day.');
            $stop['changes'][$date] = ['status'=>'Cancelled'];
        }
        unset($stop['cancelled_date']);
        return $stop;
    }

    private static function identity($stop) {
        return strtolower(implode('|',[$stop['name'],$stop['address'],$stop['weekday'],$stop['start']]));
    }

    private static function preview_key($token) {
        return 'scgc_market_' . get_current_user_id() . '_' . $token;
    }

    public static function import($stream,$stops) {
        $known = [];
        foreach ($stops as $key=>$saved) $known[self::identity($saved)] = $key;
        $header = fgetcsv($stream,0,',','"','');
        if (!$header) throw new InvalidArgumentException('Empty file.');
        $header[0] = preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
        $header = array_map('trim',$header);
        if ($header !== self::HEADER && $header !== array_merge(self::HEADER,['display_address'])) throw new InvalidArgumentException('Check the first row. Expected: ' . implode(', ',self::HEADER) . '. Optional final column: display_address.');
        $line = 1;
        while (($row = fgetcsv($stream,0,',','"','')) !== false) {
            $line++;
            if ($row === [null]) continue;
            if (count($row) !== count($header)) throw new InvalidArgumentException("Check the columns on row $line.");
            try {
                $stop = self::stop(array_combine($header,$row));
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException("Row $line: " . $error->getMessage());
            }
            $identity = self::identity($stop);
            $id = $known[$identity] ?? substr(md5($identity),0,16);
            if (!isset($known[$identity]) && isset($stops[$id])) $id = wp_generate_uuid4();
            $known[$identity] = $id;
            if (isset($stops[$id])) {
                $stops[$id]['changes'] += $stop['changes'];
                if (isset($stop['display_address'])) $stops[$id]['display_address'] = $stop['display_address'];
            } else $stops[$id] = $stop;
        }
        return $stops;
    }

    public static function change($stop,$data) {
        $date = $data['original'] ?? '';
        if (!self::date_ok($date) || (new DateTimeImmutable($date))->format('l') !== $stop['weekday']) throw new InvalidArgumentException('Select a date on the regular stop day.');
        if ($data['mode'] === 'restore') unset($stop['changes'][$date]);
        elseif ($data['mode'] === 'cancel') $stop['changes'][$date] = ['status'=>'Cancelled'];
        else {
            if (!self::date_ok($data['date']) || !self::hours_ok($data['start'],$data['end'])) throw new InvalidArgumentException('Check the replacement date and times.');
            $stop['changes'][$date] = ['status'=>'Rescheduled','date'=>$data['date'],'start'=>$data['start'],'end'=>$data['end']];
        }
        return $stop;
    }

    public static function closed_dates() {
        $dates = get_option(self::CLOSURES,[]);
        return array_values(array_filter((array)$dates,static fn($d)=>is_string($d) && self::date_ok($d)));
    }

    private static function revision($rows) {
        return md5(serialize([$rows,self::closed_dates()]));
    }

    public static function save() {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        check_admin_referer('scgc_market');
        $data = wp_unslash($_POST);
        $mode = $data['mode'] ?? '';
        $id = sanitize_key($data['stop'] ?? '');
        $week = $data['week'] ?? '';
        $return = self::date_ok($week) ? ['week'=>$week] : [];
        if ($mode === 'template') {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename=market-fresh.csv');
            echo implode(',',array_merge(self::HEADER,['display_address'])) . "\n";
            exit;
        }
        if (!add_option('scgc_market_lock',time(),'',false)) {
            if (get_option('scgc_market_lock',0) < time()-120) delete_option('scgc_market_lock');
            wp_die('Schedule is being updated. Reload and try again.');
        }
        try {
            $stops = get_option(self::OPTION,[]);
            if (!in_array($mode,['close_date','open_date','upload','publish','cancel_day','restore_day','save','remove','move','cancel','restore'],true)) throw new InvalidArgumentException('Choose a schedule action.');
            if (!$id && in_array($mode,['cancel','move','restore','remove'],true)) throw new InvalidArgumentException('Select a stop.');
            if ($id && !isset($stops[$id])) throw new InvalidArgumentException('Stop no longer available.');
            if (($data['revision'] ?? '') !== self::revision($stops)) throw new InvalidArgumentException('Schedule changed. Reload before saving.');
            if (in_array($mode,['close_date','open_date'],true)) {
                $day = $data['closed_date'] ?? '';
                if (!is_string($day) || !self::date_ok($day)) throw new InvalidArgumentException('Choose a cancellation date.');
                $dates = array_fill_keys(self::closed_dates(),true);
                if ($mode === 'close_date') $dates[$day] = true;
                else unset($dates[$day]);
                ksort($dates);
                $dates = array_keys($dates);
                if (!update_option(self::CLOSURES,$dates,false) && self::closed_dates() !== $dates) throw new InvalidArgumentException('Could not save cancellation dates.');
                $return['week'] = $day;
            } elseif ($mode === 'upload') {
                $file = $_FILES['schedule'] ?? [];
                if (($file['error'] ?? 1) || $file['size'] > 1000000 || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Choose a CSV up to 1 MB.');
                $stream = fopen($file['tmp_name'],'r');
                if (!$stream) throw new InvalidArgumentException('Could not read the CSV.');
                $count = 0;
                while (($record = fgetcsv($stream,0,',','"','')) !== false) {
                    if ($record !== [null]) $count++;
                }
                rewind($stream);
                $candidate = self::import($stream,$stops);
                fclose($stream);
                if ($count < 2) throw new InvalidArgumentException('The CSV has no stops. Add a row below the headings.');
                $changes = array_filter($candidate,static fn($row,$id)=> !isset($stops[$id]) || $stops[$id] !== $row, ARRAY_FILTER_USE_BOTH);
                $token = wp_generate_uuid4();
                $preview = ['rows'=>$changes,'revision'=>$data['revision'],'skipped'=>$count-1-count($changes)];
                if (!set_transient(self::preview_key($token),$preview,1800)) throw new InvalidArgumentException('Could not prepare preview. Please try again.');
                delete_option('scgc_market_lock');
                wp_safe_redirect(self::url(['screen'=>'preview','preview'=>$token]+$return));
                exit;
            } elseif ($mode === 'publish') {
                $key = self::preview_key(sanitize_key($data['preview'] ?? ''));
                $preview = get_transient($key);
                if (!$preview || $preview['revision'] !== $data['revision']) throw new InvalidArgumentException('Upload the CSV again for a fresh preview.');
                $stops = array_replace($stops,$preview['rows']);
            } elseif (in_array($mode,['cancel_day','restore_day'],true)) {
                if (!self::date_ok($data['original'])) throw new InvalidArgumentException('Choose a valid date.');
                $day = (new DateTimeImmutable($data['original']))->format('l');
                foreach ($stops as $key=>$row) {
                    if ($row['weekday'] !== $day) continue;
                    $exception = $row['changes'][$data['original']]['status'] ?? '';
                    if ($mode === 'cancel_day' && !$exception) $stops[$key]['changes'][$data['original']] = ['status'=>'Cancelled'];
                    if ($mode === 'restore_day' && $exception === 'Cancelled') unset($stops[$key]['changes'][$data['original']]);
                }
            } elseif ($mode === 'save') {
                if (empty($data['custom_address'])) unset($data['display_address']);
                $stop = self::stop($data);
                $stop['groups'] = self::selections($data['groups'] ?? []);
                if ($id) {
                    $stop['changes'] = array_filter($stops[$id]['changes'],static fn($change,$date) =>
                        max($date,$change['date'] ?? '') >= current_datetime()->format('Y-m-d'),ARRAY_FILTER_USE_BOTH);
                    if ($stop['weekday'] !== $stops[$id]['weekday'] && $stop['changes']) throw new InvalidArgumentException('Restore exceptions before changing the weekly day.');
                }
                foreach ($stops as $other=>$existing) {
                    if ((string)$other !== $id && self::identity($existing) === self::identity($stop)) throw new InvalidArgumentException('This weekly stop already exists. Edit the existing stop to change it.');
                }
                $stops[$id ?: wp_generate_uuid4()] = $stop;
            } elseif ($mode === 'remove') unset($stops[$id]);
            elseif (isset($stops[$id])) $stops[$id] = self::change($stops[$id],$data);
            if (!in_array($mode,['close_date','open_date'],true) && !update_option(self::OPTION,$stops,false) && get_option(self::OPTION,[]) !== $stops) throw new InvalidArgumentException('Could not save schedule.');
        } catch (InvalidArgumentException $error) {
            delete_option('scgc_market_lock');
            if (in_array($mode,['upload','publish'],true)) {
                wp_safe_redirect(self::url(['screen'=>'import','problem'=>$error->getMessage()]+$return));
                exit;
            }
            wp_die(esc_html($error->getMessage()),'', ['back_link'=>true]);
        }
        delete_option('scgc_market_lock');
        if ($mode === 'publish') delete_transient($key);
        if ($mode === 'move') $return['week'] = $data['date'];
        if ($mode === 'restore') $return['week'] = $data['original'];
        if ($mode === 'publish' && $preview['rows']) {
            $today = current_datetime();
            $next = array_map(static fn($row)=>$today->modify('this '.$row['weekday'])->format('Y-m-d'),$preview['rows']);
            $return['week'] = min($next);
        }
        wp_safe_redirect(self::url(['saved'=>1]+$return));
        exit;
    }

    private static function url($params=[]) {
        return admin_url('admin.php?page=scgc-market' . ($params ? '&' . http_build_query($params) : ''));
    }

    private static function form($id='', $class='scga-actions') {
        printf('<form class="%s" method="post" enctype="multipart/form-data" action="%s"><input type="hidden" name="action" value="scgc_market"><input type="hidden" name="stop" value="%s"><input type="hidden" name="week" value="%s"><input type="hidden" name="revision" value="%s">', esc_attr($class),esc_url(admin_url('admin-post.php')),esc_attr($id),esc_attr(self::$week),self::$revision);
        wp_nonce_field('scgc_market', '_wpnonce', false);
    }

    private static function link($label,$params=[],$primary=false) {
        printf('<a class="scga-button%s" href="%s">%s</a>', $primary?' scga-primary':'',esc_url(self::url($params+['week'=>self::$week])),esc_html($label));
    }

    private static function input($label,$key,$value,$type='text') {
        printf('<label class="scga-field"><span>%s</span><input required type="%s" name="%s" value="%s"></label>',esc_html($label),$type,$key,esc_attr($value));
    }

    private static function editor($id,$row,$original) {
        $single = (bool)$original;
        $title = $single ? 'Reschedule one stop' : ($id ? 'Edit weekly stop' : 'Add weekly stop');
        echo '<div class="scga-heading"><div><h1>' . esc_html($title) . '</h1><p class="scga-muted">' . ($single ? 'Only this stop will move. The weekly schedule stays in place.' : 'Use local time. Stops repeat every week until removed.') . '</p></div>';
        self::link('Back to schedule');
        echo '</div>';
        self::form($id,'scga-editor');
        echo '<div class="scga-editor-main"><section class="scga-panel">';
        if ($single) {
            $change = $row['changes'][$original] ?? [];
            echo '<h2>' . esc_html($row['name']) . '</h2><p>' . esc_html($row['address']) . '</p>';
            printf('<input type="hidden" name="original" value="%s"><p>Regular stop · %s</p>',esc_attr($original),esc_html($original.' · '.$row['start'].' – '.$row['end']));
            self::input('New stop date','date',$change['date'] ?? $original,'date');
        } else {
            echo '<h2>Stop details</h2>';
            self::input('Stop name','name',$row['name'] ?? '');
            self::input('Street, city and state','address',$row['address'] ?? '');
            SCG_Connect::address_description($row['display_address'] ?? '','');
            echo '<label class="scga-field"><span>Repeats every</span><select name="weekday">';
            foreach (self::DAYS as $day) printf('<option%s>%s</option>',($row['weekday'] ?? '') === $day?' selected':'',$day);
            echo '</select></label>';
        }
        echo '<div class="scga-field-grid">';
        self::input('Start time','start',$change['start'] ?? $row['start'] ?? '09:00','time');
        self::input('End time','end',$change['end'] ?? $row['end'] ?? '10:00','time');
        echo '</div></section>';
        if (!$single && self::groups()) {
            echo '<section class="scga-panel"><h2>Filters</h2>';
            self::fields($row['groups'] ?? []);
            echo '</section>';
        }
        echo '</div><aside class="scga-editor-side"><section class="scga-panel"><h2>' . ($single?'This stop':'Weekly schedule') . '</h2><p class="scga-muted">Changes appear in the public finder when you save.</p><div class="scga-actions">';
        echo '<button class="scga-button scga-primary" name="mode" value="' . ($single?'move':'save') . '">' . ($single?'Reschedule stop':'Save weekly stop') . '</button>';
        self::link('Back');
        echo '</div>';
        if ($id && !$single) echo '<hr><button class="scga-button" name="mode" value="remove" formnovalidate data-confirm="Remove this stop from every week?">Remove weekly stop</button>';
        echo '</section></aside></form>';
    }

    private static function upload() {
        echo '<div class="scga-heading"><div><h1>Import weekly stops</h1><p class="scga-muted">One row per weekly stop. You’ll review the schedule before publishing.</p></div>';
        self::link('Back to schedule');
        echo '</div><div class="scga-editor"><div class="scga-editor-main"><section class="scga-panel"><h2>1. Prepare your CSV</h2><p>Use the template or the completed stops file. Keep the header row and leave the cancellation date blank for a normal week.</p>';
        self::form();
        echo '<button class="scga-button" name="mode" value="template">Download CSV template</button></form></section><section class="scga-panel"><h2>2. Select a file</h2>';
        self::form('','scga-upload-market');
        echo '<label class="scga-field"><span>Weekly stops CSV · up to 1 MB</span><input type="file" name="schedule" required accept=".csv,text/csv"></label><button class="scga-button scga-primary" name="mode" value="upload">Preview stops</button></form></section></div>';
        echo '<aside class="scga-panel"><h2>Example row</h2><dl class="scga-example">';
        foreach (array_combine(self::HEADER,['Community Center','123 Main St, Vero Beach, FL','Friday','09:00','10:00','2027-01-01']) as $key=>$value) {
            echo '<dt>' . esc_html($key) . '</dt><dd>' . esc_html($value) . '</dd>';
        }
        echo '<dt>display_address</dt><dd>Corner of Main St and Oak Ave</dd></dl><p class="scga-muted">Optional display text changes only the public address. Keep the street address for directions.</p><p class="scga-muted">This stop repeats every Friday from 9 to 10 AM. Only January 1 is cancelled.</p></aside></div>';
    }

    private static function preview($preview,$rows,$token) {
        if (!$preview || $preview['revision'] !== self::$revision) {
            echo '<p class="scga-notice scga-error">The preview expired or the schedule changed. Select your file again.</p>';
            self::upload();
            return;
        }
        $added = count(array_diff_key($preview['rows'],$rows));
        $updated = count(array_intersect_key($preview['rows'],$rows));
        echo '<div class="scga-heading"><div><h1>Review weekly stops</h1><p>' . (int)$added . ' new stops · ' . (int)$updated . ' existing stops to update · ' . (int)$preview['skipped'] . ' unchanged or repeated rows</p></div>';
        self::link('Choose another CSV',['screen'=>'import']);
        echo '</div>';
        if (!$preview['rows']) {
            echo '<p class="scga-notice">No changes to publish. Matching stops are already scheduled.</p>';
            return;
        }
        echo '<section class="scga-panel scga-records"><div class="scga-table-scroll"><table class="scga-table"><thead><tr><th>Weekly stop</th><th>Day</th><th>Time</th><th>Cancelled dates</th><th>Change</th></tr></thead><tbody>';
        foreach ($preview['rows'] as $id=>$row) {
            $dates = array_diff_key($row['changes'],$rows[$id]['changes'] ?? []);
            printf('<tr><td><strong>%s</strong><span class="scga-subline">%s</span></td><td>%s</td><td>%s</td><td>%s</td><td><span class="scga-badge scga-good">%s</span></td></tr>', esc_html($row['name']),esc_html($row['address'] . (!empty($row['display_address'])?' · Display: '.$row['display_address']:'')),esc_html($row['weekday']),esc_html($row['start'].' – '.$row['end']),esc_html(implode(', ',array_keys($dates)) ?: '—'),isset($rows[$id])?'Update stop':'New stop');
        }
        echo '</tbody></table></div><div class="scga-filters">';
        self::form();
        echo '<input type="hidden" name="preview" value="' . esc_attr($token) . '"><button class="scga-button scga-primary" name="mode" value="publish">Publish schedule</button>';
        self::link('Discard preview');
        echo '</form><span class="scga-record-count">Only the changes shown here will go live.</span></div></section>';
    }

    private static $week;
    private static $revision;

    public static function page() {
        $rows = get_option(self::OPTION,[]);
        self::$revision = self::revision($rows);
        $today = current_datetime()->setTime(0,0);
        $date = $_GET['week'] ?? '';
        $start = is_string($date) && self::date_ok($date) ? new DateTimeImmutable($date,wp_timezone()) : $today;
        $monday = $start->modify('monday this week');
        self::$week = $monday->format('Y-m-d');
        $screen = $_GET['screen'] ?? '';
        $id = $_GET['stop'] ?? '';
        if (isset($_GET['saved'])) echo '<p class="scga-notice" role="status">Schedule saved.</p>';
        if (isset($_GET['problem']) && is_string($_GET['problem'])) echo '<p class="scga-notice scga-error" role="alert">' . esc_html(sanitize_text_field(wp_unslash($_GET['problem']))) . '</p>';
        if ($screen === 'import') return self::upload();
        if ($screen === 'preview') {
            $token = sanitize_key($_GET['preview'] ?? '');
            return self::preview(get_transient(self::preview_key($token)),$rows,$token);
        }
        if ($screen === 'new') return self::editor('',[],'');
        if (is_string($id) && isset($rows[$id]) && in_array($screen,['edit','move'],true)) {
            $original = $_GET['original'] ?? '';
            if ($screen === 'edit') return self::editor($id,$rows[$id],'');
            if (is_string($original) && self::date_ok($original)) return self::editor($id,$rows[$id],$original);
        }
        echo '<div class="scga-heading"><div><h1>Market Fresh on the Move</h1><p class="scga-muted">Manage one week at a time. Edit a stop to change its recurring schedule.</p></div><div class="scga-actions">';
        self::link('Import CSV',['screen'=>'import']);
        self::link('＋ Add weekly stop',['screen'=>'new'],true);
        echo '</div></div>';
        $closures = self::closed_dates();
        echo '<details class="scga-panel scga-closures"' . ($closures?' open':'') . '><summary>Universal cancellation dates · ' . count($closures) . '</summary>';
        echo '<p>These dates cancel every Market Fresh stop, including new stops and stops moved onto that date. Removing a date keeps individual cancellations in place.</p>';
        self::form();
        echo '<label>Cancel all stops on <input type="date" name="closed_date" required></label><button name="mode" value="close_date" class="scga-button scga-primary" data-confirm="Cancel all Market Fresh stops on this date?">Add cancellation date</button></form>';
        foreach ($closures as $day) {
            self::form();
            printf('<input type="hidden" name="closed_date" value="%s"><strong>%s</strong><button class="scga-button" name="mode" value="open_date">Remove date</button></form>',esc_attr($day),esc_html((new DateTimeImmutable($day))->format('l, F j, Y')));
        }
        echo '</details>';
        if (!$rows) {
            echo '<section class="scga-panel"><h2>No weekly stops yet</h2><p>Add your first stop or import a CSV. Each stop will repeat on its assigned weekday.</p></section>';
            return;
        }
        echo '<h2 class="scga-week-heading">' . esc_html($monday->format('M j').' – '.$monday->modify('+6 days')->format('M j, Y')) . '</h2>';
        echo '<section class="scga-panel scga-records scga-market"><div class="scga-filters"><div class="scga-actions">';
        self::link('← Previous',['week'=>$monday->modify('-7 days')->format('Y-m-d')]);
        self::link('This week', ['week'=>$today->modify('monday this week')->format('Y-m-d')]);
        self::link('Next →',['week'=>$monday->modify('+7 days')->format('Y-m-d')]);
        echo '</div><form class="scga-actions" method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="scgc-market">';
        echo '<label>Jump to date <input type="date" required name="week" value="' . esc_attr(self::$week) . '"></label><button class="scga-button">Go</button></form>';
        echo '<label class="scga-record-count">Find a stop <input type="search" placeholder="Name or address" data-stop-search></label></div>';
        $days = [];
        foreach ($rows as $key=>$row) {
            $original = $monday->modify('+' . self::order($row)[0] . ' days')->format('Y-m-d');
            $dates = [$original];
            foreach ($row['changes'] as $source=>$change) {
                if (isset($change['date']) && $change['date'] >= self::$week && $change['date'] <= $monday->modify('+6 days')->format('Y-m-d')) $dates[] = $source;
            }
            foreach (array_unique($dates) as $source) {
                $change = $row['changes'][$source] ?? [];
                $visit = $change + ['date'=>$source,'status'=>'Scheduled'] + $row;
                if (in_array($visit['date'],$closures,true)) $visit['status'] = 'Universal cancellation';
                $days[$visit['date']][] = [$key,$source,$visit];
            }
        }
        ksort($days);
        foreach ($days as $day=>$entries) {
            usort($entries,static fn($a,$b)=>$a[2]['start']<=>$b[2]['start']);
            $stamp = new DateTimeImmutable($day,wp_timezone());
            $regular = array_filter($entries,static fn($entry)=>$entry[2]['status']!=='Rescheduled');
            echo '<div class="scga-stop-day"><div class="scga-filters"><h2>' . esc_html($stamp->format('l, M j')) . '</h2><span class="scga-muted">' . count($entries) . ' stops</span>';
            if ($regular && !in_array($day,$closures,true)) {
                self::form();
                echo '<input type="hidden" name="original" value="' . esc_attr($day) . '">';
                $active = array_filter($regular,static fn($entry)=>$entry[2]['status']==='Scheduled');
                if ($active) echo '<button class="scga-button" name="mode" value="cancel_day" data-confirm="Cancel all regular stops on this date?">Cancel day</button>';
                if (count($active)<count($regular)) echo '<button class="scga-button" name="mode" value="restore_day">Restore day</button>';
                echo '</form>';
            }
            echo '</div><div class="scga-table-scroll"><table class="scga-table"><thead><tr><th>Stop</th><th>Time</th><th>Status</th><th class="scga-row-action">Actions</th></tr></thead><tbody>';
            foreach ($entries as [$key,$source,$visit]) {
                $changed = $visit['status'] !== 'Scheduled';
                printf('<tr data-stop-row><td><strong>%s</strong><span class="scga-subline">%s</span></td><td>%s</td><td><span class="scga-badge %s" data-state="%5$s">%s</span>',esc_html($visit['name']),esc_html($visit['address']),esc_html($visit['start'].' – '.$visit['end']),$changed?'':'scga-good',esc_html($visit['status']));
                if ($visit['status']==='Rescheduled') echo '<span class="scga-subline">From ' . esc_html($source) . '</span>';
                echo '</td><td class="scga-row-action">';
                self::form($key);
                echo '<input type="hidden" name="original" value="' . esc_attr($source) . '">';
                self::link('Edit weekly',['screen'=>'edit','stop'=>$key]);
                self::link('Reschedule',['screen'=>'move','stop'=>$key,'original'=>$source]);
                if ($visit['status'] === 'Universal cancellation') echo '<span class="scga-muted">See cancellation dates</span>';
                elseif ($changed) echo '<button class="scga-button" name="mode" value="restore">Restore stop</button>';
                else echo '<button class="scga-button" name="mode" value="cancel">Cancel stop</button>';
                echo '</form></td></tr>';
            }
            echo '</tbody></table></div></div>';
        }
        echo '<p class="scga-filters" data-stop-empty hidden>No stops match your search.</p></section>';
    }

    private static function order($row) {
        return [array_search($row['weekday'],self::DAYS,true),$row['start']];
    }

    public static function visits($rows,$today,$weeks=4) {
        $first = $today->modify('monday this week')->setTime(0,0);
        $limit = $first->modify("+$weeks weeks");
        $closures = self::closed_dates();
        $visits = [];
        foreach ($rows as $row) {
            $day = $first->modify('+' . self::order($row)[0] . ' days');
            $dates = array_keys($row['changes']);
            for (; $day < $limit; $day = $day->modify('+7 days')) $dates[] = $day->format('Y-m-d');
            foreach (array_unique($dates) as $original) {
                $change = $row['changes'][$original] ?? [];
                $visit = $change + ['date'=>$original,'status'=>''] + $row;
                $start = new DateTimeImmutable($visit['date'].' '.$visit['start'],wp_timezone());
                if ($start < $first || $start >= $limit || $visit['date'] < $today->format('Y-m-d')) continue;
                $visit['stamp'] = $start->getTimestamp();
                $visit['original'] = $original;
                if (in_array($visit['date'],$closures,true)) $visit['status'] = 'Cancelled';
                $visits[] = $visit;
            }
        }
        usort($visits,static fn($a,$b)=>$a['stamp']<=>$b['stamp']);
        return $visits;
    }

    public static function calendar($period='week') {
        $schedule = get_option(self::OPTION,[]);
        $stops = [];
        foreach ($schedule as $row) {
            // Publish only the fields needed to expand the weekly schedule.
            $stop = array_intersect_key($row,array_flip(['name','address','display_address','start','end','changes','groups']));
            $stop['day'] = self::order($row)[0];
            $stops[] = $stop;
        }
        if (!$stops) {
            echo '<p class="scgc-scheduling">We’re scheduling upcoming Market Fresh stops. Please check back soon.</p>';
            return;
        }
        printf('<div class="scgc-calendar" data-period-start="%3$s" data-zone="%4$s" data-closed="%5$s" data-today="%1$s" data-stops="%2$s">',esc_attr(current_datetime()->format('Y-m-d')),esc_attr(json_encode($stops)),esc_attr($period),
            esc_attr(wp_timezone()->getName()),esc_attr(json_encode(self::closed_dates())));
        echo '<div class="scgc-period"><div class="scgc-period-nav"><button type="button" data-step="-1" aria-label="Previous week">←</button><h3 aria-live="polite"></h3><button type="button" data-step="1" aria-label="Next week">→</button></div>';
        echo '<div class="scgc-period-tools"><button type="button" data-current>Today</button><div role="group" aria-label="Calendar view"><button type="button" data-period="week" aria-pressed="true">Week</button><button type="button" data-period="month" aria-pressed="false">Month</button></div></div></div>';
        $filters = array_filter(self::groups(),static fn($group)=>!empty($group['terms']));
        if ($filters) {
            echo '<div class="scgc-market-terms">';
            self::filters($filters);
            echo '<button type="button" class="scgc-reset" hidden>Reset filters</button></div>';
        }
        echo '<div class="scgc-month-grid" hidden></div><div class="scgc-agenda" aria-live="polite" aria-atomic="false"></div>';
        echo '<noscript><p>Enable JavaScript to navigate the calendar.</p>';
        $today = current_datetime();
        $first = $period === 'month' ? $today->modify('first day of this month') : $today->modify('monday this week');
        $limit = $first->modify($period === 'month' ? '+1 month' : '+7 days')->format('Y-m-d');
        foreach (self::visits($schedule,$first,6) as $visit) {
            if ($visit['date'] >= $limit) break;
            $link = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($visit['address']);
            printf('<p>%s · <a href="%s">%s</a> · <a href="%s">%s</a> %s</p>',
                esc_html($visit['date'].' · '.$visit['start'].' – '.$visit['end']),esc_url($link),esc_html($visit['name']),
                esc_url($link),esc_html($visit['display_address'] ?? $visit['address']),esc_html($visit['status']));
        }
        echo '</noscript></div>';
    }
}
add_action('init',[SCGC_Market::class,'register'],12);
add_action('admin_post_scgc_market',[SCGC_Market::class,'save']);
