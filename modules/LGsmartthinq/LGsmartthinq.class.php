<?php
/**
 * LG smartthinq
 * @package project
 * @author Wizard <sergejey@gmail.com>
 * @copyright http://majordomo.smartliving.ru/ (c)
 * @version 0.1 (wizard, 20:08:26 [Aug 06, 2019])
 */
//API_USERNAME
//

require DIR_MODULES . '/LGsmartthinq/LGAPI.php';

class LGsmartthinq extends module
{
    public $api;
    public $wash_warning = Null; # причина, по которой команда, скорее всего, не сработает (показывается в карточке устройства)
    private $help_cache_checked = array();

    /**
     * LGsmartthinq
     *
     * Module class constructor
     *
     * @access private
     */

    function __construct()
    {
        $this->name = "LGsmartthinq";
        $this->title = "LG smartthinq";
        $this->module_category = "<#LANG_SECTION_DEVICES#>";
        $this->api = new LGAPI(Null, Null, Null, Null, Null);
        $this->checkInstalled();
    }

    /**
     * saveParams
     *
     * Saving module parameters
     *
     * @access public
     */
    function saveParams($data = 1)
    {
        $p = array();
        if (IsSet($this->id)) {
            $p["id"] = $this->id;
        }
        if (IsSet($this->view_mode)) {
            $p["view_mode"] = $this->view_mode;
        }
        if (IsSet($this->edit_mode)) {
            $p["edit_mode"] = $this->edit_mode;
        }
        if (IsSet($this->data_source)) {
            $p["data_source"] = $this->data_source;
        }
        if (IsSet($this->tab)) {
            $p["tab"] = $this->tab;
        }
        return parent::saveParams($p);
    }

    /**
     * getParams
     *
     * Getting module parameters from query string
     *
     * @access public
     */
    function getParams()
    {
        global $id;
        global $mode;
        global $view_mode;
        global $edit_mode;
        global $data_source;
        global $tab;
        if (isset($id)) {
            $this->id = $id;
        }
        if (isset($mode)) {
            $this->mode = $mode;
        }
        if (isset($view_mode)) {
            $this->view_mode = $view_mode;
        }
        if (isset($edit_mode)) {
            $this->edit_mode = $edit_mode;
        }
        if (isset($data_source)) {
            $this->data_source = $data_source;
        }
        if (isset($tab)) {
            $this->tab = $tab;
        }
    }

    /**
     * Run
     *
     * Description
     *
     * @access public
     */
    function run()
    {
        global $session;
        $page = $this->help_page_if_requested();
        if ($page !== Null) {
            $this->result = $page; # готовая вкладка без admin() и без шаблонизатора
            return;
        }
        $out = array();
        if ($this->action == 'admin') {
            $this->admin($out);
        } else {
            $this->usual($out);
        }
        if (IsSet($this->owner->action)) {
            $out['PARENT_ACTION'] = $this->owner->action;
        }
        if (IsSet($this->owner->name)) {
            $out['PARENT_NAME'] = $this->owner->name;
        }
        $out['VIEW_MODE'] = $this->view_mode;
        $out['EDIT_MODE'] = $this->edit_mode;
        $out['MODE'] = $this->mode;
        $out['ACTION'] = $this->action;
        $out['DATA_SOURCE'] = $this->data_source;
        $out['TAB'] = $this->tab;
        $this->data = $out;
        $p = new parser(DIR_TEMPLATES . $this->name . "/" . $this->name . ".html", $this->data, $this);
        $this->result = $p->result;
    }

    /**
     * BackEnd
     *
     * Module backend
     *
     * @access public
     */
    function admin(&$out)
    {
        global $api_url;
        global $api_redirected_url;
        $this->getConfig();
        if ($this->view_mode == 'update_debug') {
            # отдельный запрос: только режим отладки, без входа в LG и без записи токенов/остальных настроек
            global $api_debug;
            $this->config['API_DEBUG'] = $api_debug ? 1 : 0; # неотмеченная галочка в запросе отсутствует
            $this->saveConfig();
            $this->redirect("?");
            return;
        }
        $out['API_COUNTRY'] = $this->config['API_COUNTRY'] ?? '';
        $out['API_LANGUAGE'] = $this->config['API_LANGUAGE'] ?? '';
        $out['API_REFRESH_PERIOD'] = $this->config['API_REFRESH_PERIOD'] ?? '';
        $out['API_REDIRECTED_URL'] = $this->config['API_REDIRECTED_URL'] ?? '';
        $this->debug_flag_to_out($out);
        $this->api->set_debug(!empty($this->config['API_DEBUG']));
        global $api_country;
        global $api_language;
        $this->api->set_api_property("country", $this->config['API_COUNTRY'] ?? '');
        $this->api->set_api_property("language", $this->config['API_LANGUAGE'] ?? '');
        $this->api->check_gateway();
        $out['OAUTH_URL'] = $this->api->oauth_url();
        if ($this->view_mode == 'update_settings') {
            global $api_key;
            global $api_access_token;
            global $api_refresh_token;
            $this->config['API_COUNTRY'] = $api_country;
            $this->config['API_LANGUAGE'] = $api_language;
            global $api_refresh_period;
            $this->config['API_REFRESH_PERIOD'] = $api_refresh_period;
            $this->api->set_api_property("country", $api_country);
            $this->api->set_api_property("language", $api_language);
            $this->api->check_gateway();
            $api_url = $this->api->oauth_url();
            $this->config['API_URL'] = $api_url;
            $this->config['API_REDIRECTED_URL'] = $api_redirected_url;
            if ($api_redirected_url) {
                $this->api->parse_redirected_url($api_redirected_url);
                $this->api->login();
                $this->config['API_ACCESS_TOKEN'] = $this->api->get_access_token();
                $this->config['API_REFRESH_TOKEN'] = $this->api->get_refresh_token();
                $this->config['API_USER_NUMBER'] = $this->api->get_user_number();
            }
            $this->saveConfig();
            $this->redirect("?");
        }
        if (isset($this->data_source) && empty($_GET['data_source']) && empty($_POST['data_source'])) {
            $out['SET_DATASOURCE'] = 1;
        }
        if ($this->data_source == 'lgsmarthinq_devices' || $this->data_source == '') {
            if ($this->view_mode == '' || $this->view_mode == 'search_lgsmarthinq_devices') {
                $this->search_lgsmarthinq_devices($out);
            }
            if ($this->view_mode == 'edit_lgsmarthinq_devices') {
                $this->edit_lgsmarthinq_devices($out, $this->id);
            }
            if ($this->view_mode == 'delete_lgsmarthinq_devices') {
                $this->delete_lgsmarthinq_devices($this->id);
                $this->redirect("?data_source=lgsmarthinq_devices");
            }
        }
        if (isset($this->data_source) && empty($_GET['data_source']) && empty($_POST['data_source'])) {
            $out['SET_DATASOURCE'] = 1;
        }
        if ($this->data_source == 'lgsmarthinq_values') {
            if ($this->view_mode == '' || $this->view_mode == 'search_lgsmarthinq_values') {
                $this->search_lgsmarthinq_values($out);
            }
            if ($this->view_mode == 'edit_lgsmarthinq_values') {
                $this->edit_lgsmarthinq_values($out, $this->id);
            }
        }
    }

    /**
     * FrontEnd
     *
     * Module frontend
     *
     * @access public
     */
    function usual(&$out)
    {
        $this->admin($out);
    }

    /**
     * lgsmarthinq_devices search
     *
     * @access public
     */
    function search_lgsmarthinq_devices(&$out)
    {
        require(DIR_MODULES . $this->name . '/lgsmarthinq_devices_search.inc.php');
    }

    /**
     * lgsmarthinq_devices edit/add
     *
     * @access public
     */
    function edit_lgsmarthinq_devices(&$out, $id)
    {
        require(DIR_MODULES . $this->name . '/lgsmarthinq_devices_edit.inc.php');
    }

    /**
     * lgsmarthinq_devices delete record
     *
     * @access public
     */
    function delete_lgsmarthinq_devices($id)
    {
        $rec = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE ID='$id'");
        // some action for related tables
        SQLExec("DELETE FROM lgsmarthinq_devices WHERE ID='" . $rec['ID'] . "'");
    }

    /**
     * lgsmarthinq_values search
     *
     * @access public
     */
    function search_lgsmarthinq_values(&$out)
    {
        require(DIR_MODULES . $this->name . '/lgsmarthinq_values_search.inc.php');
    }

    /**
     * lgsmarthinq_values edit/add
     *
     * @access public
     */
    function edit_lgsmarthinq_values(&$out, $id)
    {
        require(DIR_MODULES . $this->name . '/lgsmarthinq_values_edit.inc.php');
    }

    function propertySetHandle($object, $property, $value)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $table = 'lgsmarthinq_values';
        $properties = SQLSelect("SELECT * FROM $table WHERE LINKED_OBJECT LIKE '" . DBSafe($object) . "' AND LINKED_PROPERTY LIKE '" . DBSafe($property) . "'");
        $total = count($properties);
        if ($total) {
            for ($i = 0; $i < $total; $i++) {
                $values = $properties[$i];
                $linked_object = $values['LINKED_OBJECT'];
                $linked_method = $values['LINKED_METHOD'];
                $device_id = $values['DEVICE_ID'];
                $Programm = gg("$linked_object.Programm");
                if ($property == 'command') {
                    if ($value == 'Start' && $Programm >= 0) {
                        $this->start_wash($device_id, $Programm);
                    } else if ($value == 'Stop') {
                        $this->stop_wash($device_id);
                    } else if ($value == 'Pause') {
                        $this->pause_wash($device_id);
                    } else if ($value == 'Resume') {
                        $this->resume_wash($device_id);
                    } else if ($value == 'StartSmartMode') {
                        $this->start_smart_mode($device_id);
                    } else if ($value == 'WakeUp') {
                        $this->wake_up_device($device_id);
                    } else if ($value == 'Off') {
                        $this->power_off_device($device_id);
                    } else if ($value == 'SetCustomProgramm' || $value == 'StartCustomProgramm') {
                        # значение=3 у стиральной машинке F2J7HSR2S = Моя программа
                        $params = array(
                            'Course' => $Programm,
                            'Wash' => gg("$linked_object.SetWash"),#0,
                            'SpinSpeed' => gg("$linked_object.SetSpinSpeed"),#1,
                            'WaterTemp' => gg("$linked_object.SetWaterTemp"),#1,
                            'RinseOption' => gg("$linked_object.SetRinseOption"),#1,
                            'Reserve_Time_H' => gg("$linked_object.SetReserve_Time_H"),#0,
                            'Reserve_Time_M' => gg("$linked_object.SetReserve_Time_M"),#0,
                            'LoadItem' => gg("$linked_object.SetLoadItem"),#0,
                            'Option1' => gg("$linked_object.SetOption1"),#3,
                            'Option2' => gg("$linked_object.SetOption2"),#0,
                            'SmartCourse' => gg("$linked_object.SetSmartCourse"),#0,
                        );
                        if ($value == 'StartCustomProgramm') {
                            $this->start_wash($device_id, $Programm, $params);
                        } else {
                            $this->set_custom_program($device_id, $Programm, $params);
                        }
                    }
                } else if ($property == 'status') {
                    if ($value == 1 && $Programm >= 0) {
                        $this->start_wash($device_id, $Programm);
                    } else if ($value == 0) {
                        $this->stop_wash($device_id);
                    }
                }

                if (isset($linked_object) && isset($linked_method)) {
                    callMethodSafe("$linked_object.$linked_method");
                }
            }
        }
    }

    /**
     * start_wash
     *
     * Публичная точка входа для запуска стирки по device_id: можно звать из сценариев,
     * consoles, callMethodSafe("LGsmartthinq.start_wash", ...), а не только через
     * связанное свойство объекта (см. propertySetHandle).
     * Если $params не задан - стартует $course с параметрами курса по умолчанию.
     * Если $params задан - предварительно прописывает кастомную программу (see update_course_command).
     *
     * @access public
     */
    function start_wash($device_id, $course = Null, $params = Null)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("start_wash: device not found, device_id='$device_id'");
            return Null;
        }
        if (!isset($course) || $course === '') {
            $course = $device->Course;
        }
        if (!isset($course) || $course === '') {
            $this->debug_log("start_wash: no program (course) specified for device_id='$device_id'");
            return Null;
        }
        if ($this->child_lock_on($device_id, 'start_wash')) {
            return Null;
        }
        $device->Course = $course;
        $device->Programm = $course; #FIXME надо придумать как передавать программу стирки
        $this->wake_up_and_wait($device); # будим машинку и ждём, пока она проснётся
        if ($this->api->is_smart_course($device, $course)) {
            # как в приложении LG: умный курс сначала скачивается в машинку, потом запускается
            if (!$this->api->download_smart_course($device, $course, $params)) {
                $this->debug_log("start_wash: умный курс '$course' не скачался в устройство device_id='$device_id', Start не отправляется");
                return Null;
            }
        } else if ($params) {
            $this->api->update_course_command($device, $params);
        }
        return $this->api->start_command($device, 'Control', 'Operation', 'Start', $params);
    }

    # WakeUp и ожидание выхода из режима ожидания; если не проснулась - пишем в лог и всё равно пробуем команду
    function wake_up_and_wait($device)
    {
        $wake = clone $device;
        $wake->Programm = Null; # иначе к WakeUp прикрепились бы данные курса от Start
        $this->api->start_command($wake, 'Control', 'Operation', 'WakeUp', Null);
        if (!$this->api->wait_until_awake($wake)) {
            $this->debug_log("wake_up_and_wait: устройство deviceId='$device->deviceId' не подтвердило пробуждение за 20 с, продолжаю");
            return false;
        }
        return true;
    }

    /**
     * Диагностика ThinQ2: сырые ответы network-status и energy-history (формат в документации приложения не
     * раскрыт). Сохраняются в LGAPI_probe_<deviceType>_<network|energy>.json рядом с модулем и возвращаются.
     */
    function probe_device($device_id)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            return Null;
        }
        $type = preg_match('/^[A-Za-z0-9_-]+$/', (string)$device->deviceType) ? $device->deviceType : 'unknown';
        $result = array();
        foreach (array('network' => 'get_network_status', 'energy' => 'get_energy_history') as $kind => $method) {
            $json = json_encode($this->api->$method($device), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $this->api->write_file_atomic(__DIR__ . "/LGAPI_probe_{$type}_{$kind}.json", $json); # ответ показывается и без сохранения
            $result[$kind] = $json;
        }
        return $result;
    }

    # ChildLock - физическая защита от детей на панели машинки (бит Option2 из Monitoring.protocol),
    # удалённой команды снять её нет - это читаемый статус, а не управляемая настройка (см. LGAPI_configuration_<deviceType>.json)
    function child_lock_on($device_id, $caller)
    {
        if ($this->get_device_property($device_id, 'ChildLock') != '@CP_ON_EN_W') {
            return false;
        }
        $this->debug_log("$caller: device_id='$device_id' - включена защита от детей на панели, Start не отправляется. Снимите блокировку руками на самой машинке");
        return true;
    }

    /**
     * start_smart_mode
     *
     * Запуск "умного режима" устройства (SmartMode из конфига модели, например MODE020 - готовый старт
     * со своими параметрами). Без $mode берётся первый режим из конфига. Как и start_wash, сначала будит машинку.
     *
     * @access public
     */
    function start_smart_mode($device_id, $mode = Null)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("start_smart_mode: device not found, device_id='$device_id'");
            return Null;
        }
        if ($this->child_lock_on($device_id, 'start_smart_mode')) {
            return Null;
        }
        $this->wake_up_and_wait($device);
        return $this->api->start_smart_mode($device, $mode);
    }

    /**
     * pause_wash
     *
     * Пауза: приложение LG на кнопку "Пауза" шлёт ту же OperationStop (машинка переходит в состояние PAUSE).
     * Как и в приложении, при включённой защите от детей команда не отправляется.
     *
     * @access public
     */
    function pause_wash($device_id)
    {
        return $this->stop_or_pause($device_id, 'pause_wash');
    }

    /**
     * resume_wash
     *
     * Продолжить после паузы: Start с параметрами текущей программы из мониторинга и InitialBit=0 (не проверено на
     * реальной машинке). Работает только из состояния PAUSE.
     *
     * @access public
     */
    function resume_wash($device_id)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("resume_wash: device not found, device_id='$device_id'");
            return Null;
        }
        if ($this->child_lock_on($device_id, 'resume_wash')) {
            return Null;
        }
        return $this->api->resume_program($device);
    }

    /**
     * stop_wash
     *
     * @access public
     */
    function stop_wash($device_id)
    {
        return $this->stop_or_pause($device_id, 'stop_wash');
    }

    /**
     * Stop и Pause - одна и та же команда OperationStop (в приложении LG кнопка "Пауза" во время стирки). Как в приложении:
     * при включённой защите от детей не шлём, из режима ожидания (Standby) сначала будим. После отправки читаем состояние
     * и пишем в лог (при включённой отладке), сменился ли State: ответ API 0000 означает только "команда принята облаком".
     */
    function stop_or_pause($device_id, $caller)
    {
        $this->wash_warning = Null;
        $this->getConfig();
        $this->debug_log("$caller: старт, device_id='$device_id'");
        if ($this->child_lock_on($device_id, $caller)) {
            return Null;
        }
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("$caller: device not found, device_id='$device_id'");
            return Null;
        }
        $before = $this->read_state_for_log($device, $caller, 'до команды');
        if (is_array($before) && (string)($before['Standby'] ?? '') === LGAPI::STANDBY_ON) {
            $this->debug_log("$caller: машинка в режиме ожидания (Standby), сначала WakeUp");
            $awake = $this->wake_up_and_wait($device);
            $this->debug_log("$caller: после WakeUp " . ($awake ? 'проснулась' : 'не проснулась, шлю Stop всё равно'));
            $before = $this->read_state_for_log($device, $caller, 'после WakeUp');
        }
        if (is_array($before) && $this->api->is_active_state($before['State'] ?? Null)
            && (string)($before['RemoteStart'] ?? '') !== LGAPI::FLAG_ON) {
            # проверено на WTWS3: машинка принимает Stop (ответ 0000), но выполняет его только при включённом на панели
            # "удалённом запуске"; Start с RemoteStart=1 этот режим не включает (в мониторинге бит остаётся 0)
            $this->wash_warning = 'remote_off';
            $this->debug_log("$caller: на панели машинки выключен \"удалённый запуск\" (RemoteStart), Stop/Pause в этом режиме она, скорее всего, не выполнит; Start и Resume от него не зависят");
        }
        $from = is_array($before) ? ($before['State'] ?? Null) : Null;
        $result = $this->api->start_command($device, 'Control', 'Operation', 'Stop', Null);
        $code = $result->returnCd ?? ($this->api->get_last_error_code() ?? 'нет ответа');
        if ($result === Null) {
            $this->debug_log("$caller: команда не отправлена или отклонена (код $code: " . $this->api->get_last_error_message() . ')');
        }
        $after = $result === Null ? Null : $this->api->wait_state_change($device, $from); # без $from просто пишем состояние в лог
        $this->debug_log("$caller: итог device_id='$device_id' State до=" . ($from ?? '?') . ", ответ API=" . $code
            . ", State после=" . (is_array($after) ? ($after['State'] ?? '?') : '?')
            . $this->stop_verdict($result, $from, $after));
        return $result;
    }

    # Читает состояние и пишет его в лог (сводка + hex байтов мониторинга); при неудаче - причину
    function read_state_for_log($device, $caller, $when)
    {
        $encoded = $this->api->read_device_bytes($device, 8); # первый ответ мониторинга часто приходит только через несколько секунд
        if ($encoded === Null) {
            $this->debug_log("$caller: состояние $when не прочитано, код LG: " . ($this->api->get_state_error_code() ?? 'нет данных мониторинга'));
            return Null;
        }
        $this->debug_log("$caller: состояние $when: " . $this->api->state_summary($device, $encoded));
        return $this->api->decode_data($device, $encoded);
    }

    # Короткий вывод для лога: чем закончилась команда
    function stop_verdict($result, $from, $after)
    {
        if ($result === Null) {
            return ' (команда до машинки не дошла - причина в строках выше: код LG и мониторинг)';
        }
        if ($from === Null || !is_array($after)) {
            return ' (состояние до или после не прочитано: изменение State проверить нельзя, смотрите строки wait_state_change)';
        }
        if (($after['State'] ?? Null) === $from) {
            return ' (команда отправлена, но State не изменился: машинка её приняла и не выполнила - см. PreState/Option2/Error в строках выше)';
        }
        return ' (State изменился - команда выполнена)';
    }

    /**
     * wake_up_device
     *
     * @access public
     */
    function wake_up_device($device_id)
    {
        return $this->send_simple_command($device_id, 'Operation', 'WakeUp');
    }

    /**
     * power_off_device
     *
     * @access public
     */
    function power_off_device($device_id)
    {
        return $this->send_simple_command($device_id, 'Power', 'Off');
    }

    /**
     * set_custom_program
     *
     * Прописывает кастомную программу (курс "Моя программа") без запуска.
     *
     * @access public
     */
    function set_custom_program($device_id, $course, $params = array())
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("set_custom_program: device not found, device_id='$device_id'");
            return Null;
        }
        $device->Course = $course;
        return $this->api->update_course_command($device, $params);
    }

    function send_simple_command($device_id, $command, $value)
    {
        $this->getConfig();
        $this->set_tokens_to_api();
        $device = $this->getDeviceByID($device_id);
        if (!$device || !$device->deviceId) {
            $this->debug_log("send_simple_command: device not found, device_id='$device_id'");
            return Null;
        }
        return $this->api->start_command($device, 'Control', $command, $value, Null);
    }

    function getDeviceByID($device_id)
    {
        $fields = array(
            'deviceId' => Null,
            'modelJsonUrl' => Null,
            'deviceType' => Null,
            'langPackModelUri' => Null,
            'langPackProductTypeUri' => Null,
            'Course' => Null,
        );
        $device = new stdClass;
        foreach ($fields as $property => $value) {
            $values = SQLSelectOne("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID = $device_id AND TITLE = '$property'");
            $device->$property = $values['VALUE'] ?? Null;
        }
        return $device;
    }

    function set_tokens_to_api()
    {
        $this->getConfig();
        $access_token = $this->config['API_ACCESS_TOKEN'];
        $refresh_token = $this->config['API_REFRESH_TOKEN'];
        $user_number = $this->config['API_USER_NUMBER'];
        $this->api->set_debug(!empty($this->config['API_DEBUG']));
        if (isset($access_token)) {
            $this->api->set_access_token($access_token);
        }
        if (isset($user_number)) {
            $this->api->set_api_property('user_number', $user_number);
        }
        if ($refresh_token) {
            $this->api->set_api_property('refresh_token', $refresh_token);
        }
        $country = $this->config['API_COUNTRY'];
        $language = $this->config['API_LANGUAGE'];
        if (isset($country) && isset($language)) {
            $this->api->set_api_property("country", $country);
            $this->api->set_api_property("language", $language);
        }
    }

    /**
     * Флаг для [#if API_DEBUG#] в форме настроек. Ключ задаётся только когда режим включён: шаблонизатор Majordomo
     * проверяет значение сравнением с пустой строкой, а в PHP 8 `0 != ''` истинно - 0 считался бы "заданным",
     * и галочка не снималась бы никогда.
     */
    function debug_flag_to_out(&$out)
    {
        unset($out['API_DEBUG']);
        if (!empty($this->config['API_DEBUG'])) {
            $out['API_DEBUG'] = 1;
        }
    }

    /**
     * Вкладка "Описание работы" отдаётся готовой строкой (LGHelp::page): справка собрана заранее демоном опроса, при
     * открытии ничего не генерируется, не вызывается admin() (в нём сетевые запросы) и не работает шаблонизатор
     * Majordomo, который на слабом железе сам по себе очень медленный на больших страницах. Если что-то не так
     * (нет устройства, шаблона, исключение), возвращается Null и вкладку рисует обычный путь через шаблон.
     */
    function help_page_if_requested()
    {
        if ($this->view_mode != 'edit_lgsmarthinq_devices' || $this->tab != 'help' || !(int)$this->id) {
            return Null;
        }
        try {
            $rec = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE ID='" . (int)$this->id . "'");
            if (empty($rec['ID'])) {
                return Null;
            }
            require_once(__DIR__ . '/LGHelp.php');
            $this->getConfig();
            $started = microtime(true);
            $builds = LGHelp::$builds;
            $page = LGHelp::page($rec['ID'], (string)($rec['TITLE'] ?? ''), $this->get_device_property($rec['ID'], 'deviceType'),
                $this->data_source ? $this->data_source : 'lgsmarthinq_devices');
            $this->debug_log(sprintf("Описание работы device_id=%d: %s за %d мс", $rec['ID'],
                LGHelp::$builds > $builds ? 'собрано (кеша не было)' : 'из кеша', (microtime(true) - $started) * 1000));
            return $page;
        } catch (Throwable $e) {
            $this->debug_log("Описание работы: " . $e->getMessage());
            return Null;
        }
    }

    # Для демона опроса: справку для типа устройства собираем заранее, а не при открытии вкладки
    function refresh_help_cache($device)
    {
        $type = (string)($device->deviceType ?? '');
        if ($type === '' || (time() - ($this->help_cache_checked[$type] ?? 0)) < 300) {
            return;
        }
        $this->help_cache_checked[$type] = time();
        try {
            require_once(__DIR__ . '/LGHelp.php');
            $started = microtime(true);
            $builds = LGHelp::$builds;
            LGHelp::ensure_cache($type);
            if (LGHelp::$builds > $builds) {
                $this->debug_log(sprintf("Описание работы: кеш для типа %s собран за %d мс", $type, (microtime(true) - $started) * 1000));
            }
        } catch (Throwable $e) {
            $this->debug_log("Описание работы: не удалось собрать кеш: " . $e->getMessage());
        }
    }

    /**
     * Единственное место, откуда модуль пишет в лог (debmes) и в консоль. Без настройки "Режим отладки"
     * (API_DEBUG) не выводится ничего. В консоль - только из CLI (демон опроса), чтобы не портить страницы админки.
     */
    function debug_log($message, $console = false)
    {
        if (empty($this->config)) {
            $this->getConfig(); # из карточки устройства метод вызывается без загруженных настроек
        }
        if (empty($this->config['API_DEBUG'])) {
            return;
        }
        debmes($message, 'lgsmarthinq');
        if ($console && PHP_SAPI === 'cli') {
            echo $message . "\n";
        }
    }

    function processSubscription($event, $details = '')
    {
        $this->getConfig();
        if ($event == 'SAY') {
            $level = $details['level'];
            $message = $details['message'];
            //...
        }
    }

    # Сколько опросов подряд устройство должно отсутствовать в списке аккаунта LG, чтобы считать его пропавшим
    const MISSING_CYCLES = 3;

    # Свойства устройства из БД: TITLE => строка (нужно set_device_property, иначе он вставляет дубли)
    function device_props($device_id)
    {
        $props = array();
        foreach ((array)SQLSelect("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='$device_id'") as $row) {
            $props[$row['TITLE']] = $row;
        }
        return $props;
    }

    function processCycle()
    {
        $this->getConfig();

        if ($this->config['API_REFRESH_PERIOD'] <= 0) {
            return Null;
        }
        $this->set_tokens_to_api();
        $result = $this->api->set_devices();
        if (!$result) {
            return Null;
        } else {
            $devices = $this->api->get_devices(); # получение устройств с api
            foreach ($devices as $device) {
                $device_id = $this->getMJDDeviceId($device);
                if (!$device_id) {
                    $device_id = $this->addDevice2MJD($device);
                    if ($device_id) {
                        $this->debug_log("added device: '$device->deviceId' => '$device_id' id in DB ");
                    } else {
                        $this->debug_log("Cannot add device. No deviceId from api");
                    }
                }
                if ($device_id) {
                    $this->api->save_device_localization($device);
                    $this->refresh_help_cache($device);
                    $prop = $this->device_props($device_id);
                    $snapshot = $device->snapshot ?? Null;
                    $prop_to_update = array();
                    foreach ($device as $key => $value) {
                        $prop_to_update[$key] = $value;
                    }
                    if (isset($snapshot)) {
                        $washer_dryer_snapshot = $snapshot->washerDryer ?? Null;
                        if(isset($washer_dryer_snapshot)){
                            foreach ($washer_dryer_snapshot as $key => $value){
                                $prop_to_update[$key] = $value;
                            }
                        }
                    }
                    if (isset($device) && ($device->deviceState ?? Null) != 'D') { # $device->deviceState == 'E' значит включена
                        $decoded_properties = $this->api->read_device_state($device);
                        $error_code = $this->api->get_state_error_code();
                        if ($error_code !== Null) {
                            $error_message = "[$error_code] " . $this->api->return_code_message($error_code);
                            $this->debug_log("device_id=$device_id (deviceId=$device->deviceId): $error_message, опрос состояния пропущен");
                            $prop_to_update['ApiError'] = $error_message;
                        } else {
                            foreach ((array)$decoded_properties as $key => $value) {
                                $prop_to_update[$key] = $value;
                            }
                            $prop_to_update['ApiError'] = '';
                        }
                    }
                    $prop_to_update['MissingCount'] = 0;
                    foreach ($prop_to_update as $key => $value) {
                        $this->set_device_property($device_id, $key, $value, $prop);
                    }
                }
            }
            $this->flag_missing_devices($devices);
            $this->merge_replaced_devices($devices);
        }
    }

    # Строка без привязок к объектам (создана опросом автоматически): ни у устройства, ни у его значений нет linked_object
    function row_is_unlinked($row)
    {
        if (!in_array((string)($row['LINKED_OBJECT'] ?? ''), array('', '0'), true)) {
            return false;
        }
        foreach ((array)SQLSelect("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='" . $row['ID'] . "'") as $value) {
            if (!in_array((string)($value['LINKED_OBJECT'] ?? ''), array('', '0'), true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Устройство перепривязали в приложении ThinQ: у него новый deviceId, а привязки (объект washer, свойства, методы)
     * остались у старой записи. Если старая запись уже помечена отсутствующей (MISSING_CYCLES опросов), а рядом есть
     * ровно одна более новая автоматически созданная запись того же типа без привязок - старая запись получает
     * новый deviceId и свежие значения, а дубль удаляется. Неоднозначные случаи (несколько кандидатов) не трогаем.
     */
    function merge_replaced_devices($api_devices)
    {
        $seen = array();
        foreach ((array)$api_devices as $api_device) {
            if (!empty($api_device->deviceId)) {
                $seen[$api_device->deviceId] = true;
            }
        }
        if (!$seen) {
            return;
        }
        $orphans = array();
        $fresh = array();
        foreach ((array)SQLSelect("SELECT * FROM lgsmarthinq_devices") as $row) {
            $type = (string)$this->get_device_property($row['ID'], 'deviceType');
            if ($type === '') {
                continue;
            }
            if (isset($seen[$row['DEVICE_ID']]) || ($row['MAC'] !== '' && isset($seen[$row['MAC']]))) {
                if ($this->row_is_unlinked($row)) {
                    $fresh[$type][] = $row;
                }
            } else if ((int)$this->get_device_property($row['ID'], 'MissingCount') >= self::MISSING_CYCLES) {
                $orphans[$type][] = $row;
            }
        }
        foreach ($orphans as $type => $old_rows) {
            $new_rows = $fresh[$type] ?? array();
            if (count($old_rows) != 1 || count($new_rows) != 1 || (int)$new_rows[0]['ID'] < (int)$old_rows[0]['ID']) {
                continue;
            }
            $old = $old_rows[0];
            $new = $new_rows[0];
            $old_props = $this->device_props($old['ID']);
            foreach ($this->device_props($new['ID']) as $title => $value_row) {
                $this->set_device_property($old['ID'], $title, $value_row['VALUE'], $old_props);
            }
            SQLExec("DELETE FROM lgsmarthinq_values WHERE DEVICE_ID='" . $new['ID'] . "'");
            SQLExec("DELETE FROM lgsmarthinq_devices WHERE ID='" . $new['ID'] . "'");
            $old_device_id = $old['DEVICE_ID'];
            $old['DEVICE_ID'] = $new['DEVICE_ID'];
            if ($new['MAC'] !== '') {
                $old['MAC'] = $new['MAC'];
            }
            $old['UPDATED'] = date('Y-m-d H:i:s');
            SQLUpdate('lgsmarthinq_devices', $old);
            $this->debug_log("device_id=" . $old['ID'] . ": устройство перепривязано в ThinQ, deviceId '$old_device_id' -> '" . $new['DEVICE_ID'] . "'; привязки сохранены, дубль id=" . $new['ID'] . " удалён");
        }
    }

    # Устройства из БД, которых давно нет в списке аккаунта LG (удалены/перепривязаны, смена deviceId):
    # после MISSING_CYCLES опросов подряд получают ApiError, чтобы это было видно на вкладке "Данные".
    function flag_missing_devices($api_devices)
    {
        $seen = array();
        foreach ((array)$api_devices as $api_device) {
            if (!empty($api_device->deviceId)) {
                $seen[$api_device->deviceId] = true;
            }
        }
        if (!$seen) {
            return;
        }
        foreach ((array)SQLSelect("SELECT * FROM lgsmarthinq_devices") as $row) {
            if (isset($seen[$row['DEVICE_ID']]) || ($row['MAC'] !== '' && isset($seen[$row['MAC']]))) {
                continue;
            }
            if ($row['DEVICE_ID'] === '' && $row['MAC'] === '') {
                continue;
            }
            $prop = $this->device_props($row['ID']);
            $count = (int)($prop['MissingCount']['VALUE'] ?? 0) + 1;
            $this->set_device_property($row['ID'], 'MissingCount', $count, $prop);
            if ($count >= self::MISSING_CYCLES) {
                $message = 'Устройство отсутствует в аккаунте LG (удалено или перепривязано в приложении ThinQ)';
                if ($count == self::MISSING_CYCLES) {
                    $this->debug_log("device_id=" . $row['ID'] . " (deviceId=" . $row['DEVICE_ID'] . "): $message");
                }
                $this->set_device_property($row['ID'], 'ApiError', $message, $prop);
            }
        }
    }

    /**
     * Install
     *
     * Module installation routine
     *
     * @access private
     */
    function install($data = '')
    {
        subscribeToEvent($this->name, 'SAY');
        parent::install();
    }

    /**
     * Uninstall
     *
     * Module uninstall routine
     *
     * @access public
     */
    function uninstall()
    {
        unsubscribeFromEvent('SAY');
        SQLExec('DROP TABLE IF EXISTS lgsmarthinq');
        SQLExec('DROP TABLE IF EXISTS lgsmarthinq_devices');
        SQLExec('DROP TABLE IF EXISTS lgsmarthinq_values');
        parent::uninstall();
    }

    /**
     * dbInstall
     *
     * Database installation routine
     *
     * @access private
     */
    function dbInstall($data)
    {
        /*
        lgsmarthinq -
        lgsmarthinq_devices -
        lgsmarthinq_values -
        */
        $data = <<<EOD
 lgsmarthinq: ID int(10) unsigned NOT NULL auto_increment
 lgsmarthinq: TITLE varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq: VALUE varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq: UPDATED datetime
 lgsmarthinq_devices: ID int(10) unsigned NOT NULL auto_increment
 lgsmarthinq_devices: DEVICE_ID text NOT NULL DEFAULT ''
 lgsmarthinq_devices: MAC text NOT NULL DEFAULT '' 
 lgsmarthinq_devices: IMAGE text NOT NULL DEFAULT ''
 lgsmarthinq_devices: TITLE varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_devices: LINKED_OBJECT varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_devices: LINKED_PROPERTY varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_devices: LINKED_METHOD varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_devices: UPDATED datetime
 lgsmarthinq_values: ID int(10) unsigned NOT NULL auto_increment
 lgsmarthinq_values: TITLE varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_values: VALUE varchar(255) DEFAULT ''
 lgsmarthinq_values: DEVICE_ID int(10) NOT NULL DEFAULT '0'
 lgsmarthinq_values: LINKED_OBJECT varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_values: LINKED_PROPERTY varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_values: LINKED_METHOD varchar(100) NOT NULL DEFAULT ''
 lgsmarthinq_values: UPDATED datetime
EOD;
        parent::dbInstall($data);
    }

    function saveTokens($access_token, $refresh_token)
    {
        $this->set_api_property('ACCESS_TOKEN', $access_token);
        $this->set_api_property('REFRESH_TOKEN', $refresh_token);
    }

    function get_api_property($property)
    {
        $values = SQLSelectOne("SELECT * FROM lgsmarthinq WHERE TITLE='$property'");
        $result = $values['VALUE'];
        return $result;
    }

    function set_api_property($property, $value)
    {
        $values = SQLSelectOne("SELECT * FROM lgsmarthinq WHERE TITLE='$property'");
        if (isset($values) && isset($values['ID'])) {
            $values['VALUE'] = "$value";
            SQLUpdate('lgsmarthinq', $values);
        } else {
            $values = array(
                'TITLE' => $property,
                'VALUE' => "$value",
            );
            SQLInsert('lgsmarthinq', $values);
        }
        return $values;
    }

    function getMJDDeviceId($device)
    {
        $device_id = $this->getMJDDeviceIdByAPIDeviceId($device);
        if (!$device_id) {
            $device_id = $this->getMJDDeviceIdByMacAddress($device);
        }
        return $device_id;
    }

    function getMJDDeviceIdByAPIDeviceId($device)
    {
        $result = $this->getDeviceIdByField('DEVICE_ID', $device->deviceId, $device);
        return $result;
    }

    function getMJDDeviceIdByMacAddress($device)
    {
        $result = $this->getDeviceIdByField('MAC', $device->deviceId, $device);
        return $result;
    }

    function getDeviceIdByField($field, $value, $device)
    {
        $result = Null;
        if (!$value) {
            $this->debug_log("Can not get device id by value '$value' and field '$field'");
            return Null;
        }
        $select = "SELECT * FROM lgsmarthinq_devices WHERE $field='$value'";
        try {
            $values = SQLSelectOne($select);
        } catch (Exception $e) {
            $this->debug_log($e->getMessage(), true);
            $values = Null;
        }
        if (!empty($values['ID'])) {
            $values['DEVICE_ID'] = $device->deviceId;
            $values['UPDATED'] = date('Y-m-d H:i:s');
            SQLUpdate('lgsmarthinq_devices', $values);
            $result = $values['ID'];
        }
        return $result;
    }

    function addDevice2MJD($device)
    {
        $id = $this->getMJDDeviceId($device);
        if (!$id && $device->deviceId) {
            $values = array(
                'DEVICE_ID' => $device->deviceId,
                'TITLE' => $device->alias ?? '',
                'IMAGE' => $device->smallImageUrl ?? '',
                'UPDATED' => date('Y-m-d H:i:s'),
            );
            SQLInsert('lgsmarthinq_devices', $values);
            $id = $this->getMJDDeviceId($device);
        }
        return $id;
    }

    function get_device_property($id, $property)
    {
        $values = SQLSelectOne("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='$id' and TITLE='$property'");
        $result = $values['VALUE'] ?? Null;
        return $result;
    }

    function set_device_property($id, $property, $value, $prop="")
    {

        if (!$id || !$property || is_object($value) || !is_string($property)) {
            return Null;
        } else if (is_array($value)) {

			$value = json_encode($value);
        }
            
        if (isset($prop[$property]) && isset($prop[$property]['ID'])) {
			$values = $prop[$property];
			//if (!$values['LINKED_PROPERTY']) {
			//	$values['LINKED_PROPERTY'] = $property;
			//}
			//if (!$values['LINKED_OBJECT']) {
			//	$values['LINKED_OBJECT'] = $device_linked_object;
			//}
			if($values['VALUE']!= $value){
				$linked_object = $values['LINKED_OBJECT'];
				//if (!$linked_object) {
				//	$linked_object = $device_linked_object;
				//}
				if (isset($linked_object)) {
					sg("$linked_object.$property", $value);
					$linked_method = $values['LINKED_METHOD'];
					if (isset($linked_method)) {
						$params['VALUE'] = $value;
						$params['OLD_VALUE'] = $values['VALUE'];
						callMethodSafe("$linked_object.$linked_method", $params);
					}
				}
				$values['VALUE'] = isset($values['VALUE'])? $value:0;
				$values['UPDATED'] = date('Y-m-d H:i:s');
				SQLUpdate('lgsmarthinq_values', $values);
			}
        } else {
			$device_values = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE ID='$id'");
			$device_linked_object = $device_values['LINKED_OBJECT'] ?? Null;
            $values = array(
                'TITLE' => $property,
                'DEVICE_ID' => $id,
                'VALUE' => $value,
                'LINKED_PROPERTY' => $property,
                'LINKED_OBJECT' => isset($device_values['LINKED_OBJECT']) ? $device_values['LINKED_OBJECT'] : 0,
				'UPDATED' => date('Y-m-d H:i:s'),
            );
            SQLInsert('lgsmarthinq_values', $values);
        }
		
        return $values;
    }

    function getAccessToken()
    {
        $this->getConfig();
        $access_token = $this->api->get_access_token();
        $this->config['API_USERNAME'] = $access_token;
        $refresh_token = $this->api->get_refresh_token();
        $this->config['API_PASSWORD'] = $refresh_token;
        return $access_token;
    }

    function getRefreshToken()
    {
        $this->getConfig();
        return $this->config['API_PASSWORD'];
    }
// --------------------------------------------------------------------
}
/*
*
* TW9kdWxlIGNyZWF0ZWQgQXVnIDA2LCAyMDE5IHVzaW5nIFNlcmdlIEouIHdpemFyZCAoQWN0aXZlVW5pdCBJbmMgd3d3LmFjdGl2ZXVuaXQuY29tKQ==
*
*/
