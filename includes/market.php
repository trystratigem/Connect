<?php
defined('ABSPATH') || exit;

final class SCGC_Market {
    const OPTION = 'scgc_market_weekly';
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

    public static function filters() {
        foreach (self::groups() as $key=>$group) {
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
        $stop['changes'] = [];
        $date = $stop['cancelled_date'];
        if ($date) {
            if (!self::date_ok($date) || (new DateTimeImmutable($date))->format('l') !== $stop['weekday']) throw new InvalidArgumentException('Cancellation date must match the weekly day.');
            $stop['changes'][$date] = ['status'=>'Cancelled'];
        }
        unset($stop['cancelled_date']);
        return $stop;
    }

    public static function import($stream,$stops) {
        $header = fgetcsv($stream,0,',','"','');
        if (!$header) throw new InvalidArgumentException('Empty file.');
        $header[0] = preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
        if ($header !== self::HEADER) throw new InvalidArgumentException('Use the Market Fresh CSV template.');
        $line = 1;
        while (($row = fgetcsv($stream,0,',','"','')) !== false) {
            $line++;
            if ($row === [null]) continue;
            if (count($row) !== count($header)) throw new InvalidArgumentException("Check the columns on row $line.");
            $stop = self::stop(array_combine($header,$row));
            $id = substr(md5(strtolower($stop['name'].'|'.$stop['address'].'|'.$stop['weekday'].'|'.$stop['start'])),0,16);
            if (isset($stops[$id])) {
                $stops[$id]['changes'] += $stop['changes'];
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

    public static function save() {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        check_admin_referer('scgc_market');
        $data = wp_unslash($_POST);
        $mode = $data['mode'] ?? '';
        $id = sanitize_key($data['stop'] ?? '');
        if ($mode === 'template') {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename=market-fresh.csv');
            echo implode(',',self::HEADER) . "\n";
            exit;
        }
        if (!add_option('scgc_market_lock',time(),'',false)) {
            if (get_option('scgc_market_lock',0) < time()-120) delete_option('scgc_market_lock');
            wp_die('Schedule is being updated. Reload and try again.');
        }
        try {
            $stops = get_option(self::OPTION,[]);
            if ($data['revision'] !== md5(serialize($stops))) throw new InvalidArgumentException('Schedule changed. Reload before saving.');
            if ($mode === 'upload') {
                $file = $_FILES['schedule'] ?? [];
                if (($file['error'] ?? 1) || $file['size'] > 1000000 || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Choose a CSV up to 1 MB.');
                $stream = fopen($file['tmp_name'],'r');
                if (!$stream) throw new InvalidArgumentException('Could not read the CSV.');
                $stops = self::import($stream,$stops);
                fclose($stream);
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
                $stop = self::stop($data);
                $stop['groups'] = self::selections($data['groups'] ?? []);
                if ($id) {
                    $stop['changes'] = array_filter($stops[$id]['changes'],static fn($change,$date) =>
                        max($date,$change['date'] ?? '') >= current_datetime()->format('Y-m-d'),ARRAY_FILTER_USE_BOTH);
                    if ($stop['weekday'] !== $stops[$id]['weekday'] && $stop['changes']) throw new InvalidArgumentException('Restore exceptions before changing the weekly day.');
                }
                $stops[$id ?: wp_generate_uuid4()] = $stop;
            } elseif ($mode === 'remove') unset($stops[$id]);
            elseif (isset($stops[$id])) $stops[$id] = self::change($stops[$id],$data);
            if (!update_option(self::OPTION,$stops,false) && get_option(self::OPTION,[]) !== $stops) throw new InvalidArgumentException('Could not save schedule.');
        } catch (InvalidArgumentException $error) {
            delete_option('scgc_market_lock');
            wp_die(esc_html($error->getMessage()),'', ['back_link'=>true]);
        }
        delete_option('scgc_market_lock');
        wp_safe_redirect(admin_url('admin.php?page=scgc-market&saved=1'));
        exit;
    }

    private static function form($id='') {
        printf('<form class="scgc-week" method="post" enctype="multipart/form-data" action="%s"><input type="hidden" name="action" value="scgc_market"><input type="hidden" name="stop" value="%s"><input type="hidden" name="revision" value="%s">',esc_url(admin_url('admin-post.php')),esc_attr($id),md5(serialize(get_option(self::OPTION,[]))));
        wp_nonce_field('scgc_market');
    }

    private static function editor($id,$row) {
        self::form($id);
        foreach (['name'=>'Stop name','address'=>'Street, city and state','start'=>'Opens','end'=>'Closes'] as $field=>$label) {
            printf('<label class="scga-field">%s<input type="%s" name="%s" value="%s" required></label>', $label,in_array($field,['start','end'])?'time':'text',$field,esc_attr($row[$field] ?? ''));
        }
        echo '<label class="scga-field">Every<select name="weekday">';
        foreach (self::DAYS as $day) printf('<option%s>%s</option>',($row['weekday'] ?? '') === $day?' selected':'',$day);
        echo '</select></label>';
        self::fields($row['groups'] ?? []);
        echo '<button class="scga-button scga-primary" name="mode" value="save">Save weekly stop</button>';
        if ($id) echo '<button class="scga-button" name="mode" value="remove" formnovalidate data-confirm="Remove this stop and its weekly schedule?">Remove stop</button>';
        echo '</form>';
    }

    public static function page() {
        echo '<h1>Market Fresh on the Move</h1><p>Stops repeat weekly in the WordPress time zone. A date change affects only one visit. The finder shows this week and the next three weeks.</p>';
        if (isset($_GET['saved'])) echo '<p role="status">Schedule saved.</p>';
        echo '<section class="scga-panel"><h2>Import weekly stops</h2>';
        self::form();
        echo '<button class="scga-button" name="mode" value="template" formnovalidate>Download blank CSV</button><input type="file" accept=".csv" name="schedule" required><button class="scga-button" name="mode" value="upload">Import CSV</button></form><p>Use English weekdays, 24-hour times and optional YYYY-MM-DD cancellations. Matching name, address, weekday and start time keeps the existing stop.</p></section>';
        echo '<details class="scga-panel"><summary>Add weekly stop</summary>';
        self::editor('',[]);
        echo '</details>';
        $rows = get_option(self::OPTION,[]);
        if ($rows) {
            echo '<section class="scga-panel"><h2>Change a day</h2><p>Cancel or restore regular stops for one date. Rescheduled visits keep their separate dates.</p>';
            self::form();
            echo '<label class="scga-field">Date<input type="date" name="original" required></label><button class="scga-button" name="mode" value="cancel_day" data-confirm="Cancel all regular stops on this date?">Cancel day</button><button class="scga-button" name="mode" value="restore_day">Restore day</button></form></section>';
        }
        uasort($rows,static fn($a,$b)=>self::order($a)<=>self::order($b));
        $today = current_datetime()->setTime(0,0);
        $last = '';
        foreach ($rows as $id=>$row) {
            if ($last !== $row['weekday']) echo '<h2>' . esc_html($row['weekday']) . '</h2>';
            $last = $row['weekday'];
            echo '<section class="scga-panel"><h3>' . esc_html($row['start'].' – '.$row['end'].' · '.$row['name']) . '</h3><p>' . esc_html($row['address']) . '</p>';
            self::form($id);
            echo '<label class="scga-field">Visit<select name="original">';
            $next = $today->modify('this ' . $last);
            if ($next < $today) $next = $next->modify('+7 days');
            $dates = array_keys($row['changes']);
            for ($i=0;$i<16;$i++) $dates[] = $next->modify("+$i weeks")->format('Y-m-d');
            sort($dates);
            foreach (array_unique($dates) as $date) {
                $change = $row['changes'][$date] ?? [];
                if ($date < $today->format('Y-m-d') && ($change['date'] ?? '') < $today->format('Y-m-d')) continue;
                printf('<option value="%s">%s</option>',esc_attr($date),esc_html($date . ' ' . ($change['status'] ?? '') . ' ' . ($change['date'] ?? '') . ' ' . ($change['start'] ?? '')));
            }
            echo '</select></label><button class="scga-button" name="mode" value="cancel">Cancel visit</button><button class="scga-button" name="mode" value="restore">Restore visit</button></form>';
            echo '<details><summary>Reschedule one visit</summary>';
            self::form($id);
            echo '<label class="scga-field">Original visit<select name="original">';
            foreach (array_unique($dates) as $date) printf('<option%s>%s</option>',$date===$next->format('Y-m-d')?' selected':'',esc_html($date));
            echo '</select></label><label class="scga-field">New date<input type="date" name="date" required></label>';
            foreach (['start','end'] as $field) printf('<label class="scga-field">%s<input type="time" name="%s" value="%s" required></label>', ucfirst($field),$field,esc_attr($row[$field]));
            echo '<button class="scga-button" name="mode" value="move">Reschedule</button></form></details><details><summary>Edit weekly stop</summary>';
            self::editor($id,$row);
            echo '</details></section>';
        }
    }

    private static function order($row) {
        return [array_search($row['weekday'],self::DAYS,true),$row['start']];
    }

    public static function visits($rows,$today) {
        $first = $today->modify('monday this week')->setTime(0,0);
        $limit = $first->modify('+4 weeks');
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
                $visits[] = $visit;
            }
        }
        usort($visits,static fn($a,$b)=>$a['stamp']<=>$b['stamp']);
        return $visits;
    }

    public static function cards($format) {
        $today = current_datetime();
        $visits = self::visits(get_option(self::OPTION,[]),$today);
        $monday = $today->modify('monday this week')->setTime(0,0);
        foreach ($visits as $row) {
            $week = (int)$monday->diff(new DateTimeImmutable($row['date'],wp_timezone()))->days;
            $week = intdiv($week,7);
            $cancel = $row['status'] === 'Cancelled';
            printf('<article class="scgc-card" data-week="%6$d" data-date="%1$s" data-until="%1$s" data-type="Market Fresh" data-address="%2$s" data-groups="%3$s" data-cancelled="%4$d"><h3>%5$s</h3>',esc_attr($row['date']),esc_attr($row['address']),esc_attr(json_encode($row['groups'] ?? [])),(int)$cancel,esc_html($row['name']),$week);
            if ($cancel) echo '<strong class="scgc-cancel">Cancelled</strong>';
            if ($row['status']==='Rescheduled') echo '<strong>Rescheduled from ' . esc_html($row['original']) . '</strong>';
            $end = new DateTimeImmutable($row['date'].' '.$row['end'],wp_timezone());
            echo '<p class="scgc-date">' . esc_html(wp_date('D, M j, Y · g:i A',$row['stamp']) . ' – ' . wp_date('g:i A',$end->getTimestamp())) . '</p>';
            $url = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($row['address']);
            if (!$cancel) echo '<a class="scgc-address" target="_blank" rel="noopener" href="' . esc_url($url) . '">' . esc_html($row['address']) . '</a>';
            else echo '<p>' . esc_html($row['address']) . '</p>';
            if (!$cancel && $format !== 'list') echo '<button type="button" class="scgc-show-map" hidden>Show on map</button>';
            echo '</article>';
        }
        return count($visits);
    }
}
add_action('init',[SCGC_Market::class,'register'],12);
add_action('admin_post_scgc_market',[SCGC_Market::class,'save']);
