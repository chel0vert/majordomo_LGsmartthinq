<?php
/*
* @version 0.1 (wizard)
*/
if ($this->owner->name == 'panel') {
    $out['CONTROLPANEL'] = 1;
}
$table_name = 'lgsmarthinq_devices';
$rec = SQLSelectOne("SELECT * FROM $table_name WHERE ID='$id'");

global $wash_action;
global $wash_course;
if ($rec['ID']) {
    if ($wash_action == 'start') {
        $this->start_wash($rec['ID'], $wash_course);
        $out['WASH_RESULT'] = 'started';
    } else if ($wash_action == 'stop') {
        $this->stop_wash($rec['ID']);
        $out['WASH_RESULT'] = 'stopped';
    } else if ($wash_action == 'pause') {
        $this->pause_wash($rec['ID']);
        $out['WASH_RESULT'] = 'paused';
    } else if ($wash_action == 'resume') {
        $this->resume_wash($rec['ID']);
        $out['WASH_RESULT'] = 'resumed';
    } else if ($wash_action == 'wake') {
        $this->wake_up_device($rec['ID']);
        $out['WASH_RESULT'] = 'woken';
    } else if ($wash_action == 'off') {
        $this->power_off_device($rec['ID']);
        $out['WASH_RESULT'] = 'off';
    } else if ($wash_action == 'smart') {
        $this->start_smart_mode($rec['ID']);
        $out['WASH_RESULT'] = 'smart';
    } else if ($wash_action == 'probe') {
        require_once(__DIR__ . '/LGHelp.php');
        $probe = $this->probe_device($rec['ID']);
        $out['PROBE_RESULT'] = $probe ? LGHelp::esc(implode("\n\n", $probe)) : '';
        $out['WASH_RESULT'] = 'probed';
    }
    if ($this->wash_warning) {
        $out['WASH_WARNING_' . strtoupper($this->wash_warning)] = 1; # только когда есть: 0 шаблонизатор на PHP 8 считает заданным
    }
    if ($this->tab == '') {
        require_once(__DIR__ . '/LGHelp.php');
        $device_type = $this->get_device_property($rec['ID'], 'deviceType');
        $out['COURSE_OPTIONS'] = LGHelp::course_options($device_type);
        if (LGHelp::has_smart_mode($device_type)) {
            $out['HAS_SMART_MODE'] = 1; # только когда есть: 0 шаблонизатор Majordomo на PHP 8 считает заданным
        }
    }
}

if ($this->mode == 'update' && !$wash_action) { # кнопки управления (wash_action) отправляют ту же форму, но запись не сохраняют
    $ok = 1;
    // step: default
    if ($this->tab == '') {
        //updating '<%LANG_TITLE%>' (varchar, required)
        $rec['TITLE'] = gr('title');
        if ($rec['TITLE'] == '') {
            $out['ERR_TITLE'] = 1;
            $ok = 0;
        }
        //updating '<%LANG_LINKED_OBJECT%>' (varchar)
        $rec['LINKED_OBJECT'] = gr('linked_object');
        //updating '<%LANG_LINKED_PROPERTY%>' (varchar)
        $rec['LINKED_PROPERTY'] = gr('linked_property');
        //updating '<%LANG_METHOD%>' (varchar)
        $rec['LINKED_METHOD'] = gr('linked_method');
        //updating '<%LANG_UPDATED%>' (datetime)
        global $updated_date;
        global $updated_minutes;
        global $updated_hours;
        $rec['UPDATED'] = $updated_date ? toDBDate($updated_date) . " $updated_hours:$updated_minutes:00" : date('Y-m-d H:i:s');
    }
    // step: data
    if ($this->tab == 'data') {
    }
    //UPDATING RECORD
    if ($ok) {
        if ($rec['ID']) {
            SQLUpdate($table_name, $rec); // update
        } else {
            $new_rec = 1;
            $rec['ID'] = SQLInsert($table_name, $rec); // adding new record
        }
        $out['OK'] = 1;
    } else {
        $out['ERR'] = 1;
    }
}
// step: default
if ($this->tab == '') {
    $updated_hours = $updated_hours ?? null; # заданы только при сохранении формы
    $updated_minutes = $updated_minutes ?? null;
    if (!empty($rec['UPDATED'])) {
        $tmp = explode(' ', $rec['UPDATED']);
        $out['UPDATED_DATE'] = fromDBDate($tmp[0]);
        $tmp2 = explode(':', $tmp[1] ?? '');
        $updated_hours = $tmp2[0];
        $updated_minutes = $tmp2[1] ?? null;
    }
    for ($i = 0; $i < 60; $i++) {
        $title = $i;
        if ($i < 10) $title = "0$i";
        if ($title == $updated_minutes) {
            $out['UPDATED_MINUTES'][] = array('TITLE' => $title, 'SELECTED' => 1);
        } else {
            $out['UPDATED_MINUTES'][] = array('TITLE' => $title);
        }
    }
    for ($i = 0; $i < 24; $i++) {
        $title = $i;
        if ($i < 10) $title = "0$i";
        if ($title == $updated_hours) {
            $out['UPDATED_HOURS'][] = array('TITLE' => $title, 'SELECTED' => 1);
        } else {
            $out['UPDATED_HOURS'][] = array('TITLE' => $title);
        }
    }
}
// step: data
if ($this->tab == 'data') {
}
if ($this->tab == 'data') {
    //dataset2
    $new_id = 0;
    if ($this->mode == 'update') {
        global $title_new;
        if ($title_new) {
            $prop = array('TITLE' => $title_new, 'DEVICE_ID' => $rec['ID']);
            $new_id = SQLInsert('lgsmarthinq_values', $prop);
        }
    }
    global $delete_id;
    if ($delete_id) {
        SQLExec("DELETE FROM lgsmarthinq_values WHERE ID='" . (int)$delete_id . "'");
    }
    $properties = SQLSelect("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='" . $rec['ID'] . "' ORDER BY ID");
    $total = count($properties);
    for ($i = 0; $i < $total; $i++) {
        if ($properties[$i]['ID'] == $new_id) continue;
        if ($this->mode == 'update') {
            global ${'title' . $properties[$i]['ID']};
            $properties[$i]['TITLE'] = trim(${'title' . $properties[$i]['ID']});
            global ${'value' . $properties[$i]['ID']};
            $properties[$i]['VALUE'] = trim(${'value' . $properties[$i]['ID']});
            global ${'linked_object' . $properties[$i]['ID']};
            $properties[$i]['LINKED_OBJECT'] = trim(${'linked_object' . $properties[$i]['ID']});
            global ${'linked_property' . $properties[$i]['ID']};
            $properties[$i]['LINKED_PROPERTY'] = trim(${'linked_property' . $properties[$i]['ID']});
            global ${'linked_method' . $properties[$i]['ID']};
            $properties[$i]['LINKED_METHOD'] = trim(${'linked_method' . $properties[$i]['ID']});
            SQLUpdate('lgsmarthinq_values', $properties[$i]);
            $old_linked_object = $properties[$i]['LINKED_OBJECT'];
            $old_linked_property = $properties[$i]['LINKED_PROPERTY'];
            if ($old_linked_object && $old_linked_object != $properties[$i]['LINKED_OBJECT'] && $old_linked_property && $old_linked_property != $properties[$i]['LINKED_PROPERTY']) {
                removeLinkedProperty($old_linked_object, $old_linked_property, $this->name);
            }
            if ($properties[$i]['LINKED_OBJECT'] && $properties[$i]['LINKED_PROPERTY']) {
                addLinkedProperty($properties[$i]['LINKED_OBJECT'], $properties[$i]['LINKED_PROPERTY'], $this->name);
            }
        }
    }
    $out['PROPERTIES'] = $properties;
}
if ($this->tab == 'help' && $rec['ID']) {
    require_once(__DIR__ . '/LGHelp.php');
    $out['HELP_HTML'] = LGHelp::render_cached($rec['ID'], $this->get_device_property($rec['ID'], 'deviceType'));
}
if (is_array($rec)) {
    foreach ($rec as $k => $v) {
        if (!is_array($v)) {
            $rec[$k] = htmlspecialchars((string)$v);
        }
    }
}
outHash($rec, $out);
