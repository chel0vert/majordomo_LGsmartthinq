<?php

class LGAPI
{

    private $access_token;
    private $redirected_url;
    private $oauth2_backend_url;
    private $oauth_code;
    private $user_number;
    private $refresh_token;
    private $session_id;
    private $homeId;

    private $GATEWAY_URL = 'https://route.lgthinq.com:46030/v1/service/application/gateway-uri';
    private $API_KEY = 'VGhpblEyLjAgU0VSVklDRQ==';
    private $MESSAGE_ID = 'MJD';
    private $SECURITY_KEY = 'nuts_securitykey';
    private $DATA_ROOT = 'result';
    private $SVC_CODE = 'SVC202';
    private $SVC_PHASE = 'OP';
    private $CLIENT_ID = 'LGAO221A02';
    private $DATE_FORMAT = 'D, d M Y H:i:s +0000';
    private $APP_LEVEL = 'PRD';
    private $APP_OS = 'ANDROID';
    private $APP_TYPE = 'NUTS';
    private $APP_VER = '3.0.2100';
    private $auth_base = Null;
    private $api_root = Null;
    private $api_devices_root = Null;
    private $localization_tried = array();
    private $debug = false;
    private $gateway_failed_at = 0;
    private $oauth_root; # теоретически может отличаться в зависимости от региона
    private $country = 'RU';
    private $language = 'ru-RU';
    private $devices = array();
    private $workId = array();
    private $error = Null;
    private $OAUTH_REDIRECT_URI  = 'https://kr.m.lgaccount.com/login/iabClose';
    private $OAUTH_SECRET_KEY = "c053c2a6ddeb7ad97cb0eed0dcb31cf8";
    private $OAUTH_CLIENT_KEY = "LGAO221A02";

    private $last_error_code = Null;
    private $last_error_message = Null;
    # коды returnCd/resultCode, для которых повтор запроса бессмысленнен - ошибка не временная
    private $NON_RETRYABLE_RETURN_CODES = array('0009', '0011');
    private $RETURN_CODE_MESSAGES = array(
        '0009' => 'Device does not exist (deviceId не зарегистрирован в этом LG-аккаунте - устройство могли удалить/перепривязать)',
        '0011' => 'Устройством сейчас управляет другой пользователь (повторить позже)',
        '0102' => 'Токен доступа устарел',
        '0111' => 'Устройство не успело ответить на команду (команда, скорее всего, дошла - результат видно по состоянию)',
        '0106' => 'Устройство не в сети (выключено из розетки или нет Wi-Fi)',
        '9000' => 'Нет питания или связи с устройством',
        '9003' => 'Не удалось создать сессию',
        '9999' => 'Прочая ошибка шлюза LG',
    );
    private $config_memo = array();
    private $state_error_code = Null;
    const STANDBY_ON = '@CP_ON_EN_W';
    const FLAG_ON = '@CP_ON_EN_W';
    # состояния, в которых имеет смысл останавливать/ставить на паузу
    private static $ACTIVE_STATES = array('@WM_STATE_RUNNING_W', '@WM_STATE_RINSING_W', '@WM_STATE_SPINNING_W', '@WM_STATE_DETECTING_W', '@WM_STATE_DRYING_W');
    const STATE_PAUSE = '@WM_STATE_PAUSE_W';

    function __construct($country, $language, $redirected_url=Null)
    {
        $this->country = $country;        # require
        $this->language = $language;       # require
        if ($redirected_url) {
            $this->redirected_url = $redirected_url; # require
            $this->parse_redirected_url($redirected_url);
            $this->login();
        }
    }

    /**
     * Единственное место, откуда модуль пишет в лог (debmes) и в консоль. Без режима отладки
     * (set_debug(true), настройка модуля "Режим отладки") не выводится ничего. В консоль - только при запуске
     * из CLI (демон опроса), чтобы не портить страницы админки.
     */
    function set_debug($enabled)
    {
        $this->debug = (bool)$enabled;
    }

    function is_debug()
    {
        return $this->debug;
    }

    function log($message, $console = false)
    {
        if (!$this->debug) {
            return;
        }
        debmes($message, 'lgsmarthinq');
        if ($console && PHP_SAPI === 'cli') {
            echo $message . "\n";
        }
    }

    # Одна строка на запрос к API с кодом, отличным от 0000: метод, конечная точка, команда и код ответа. Заголовки (в них токен), тела запросов
    # и полные ответы не пишутся.
    private function log_request($method, $url, $data, $code, $try)
    {
        if (!$this->debug || (string)$code === '0000') { # успешные ответы (0000) не пишем
            return;
        }
        $what = basename((string)parse_url($url, PHP_URL_PATH));
        if (is_array($data) && isset($data['cmd'])) {
            $what .= ' ' . $data['cmd'] . '/' . ($data['cmdOpt'] ?? '') . '/' . ($data['value'] ?? '');
        }
        $this->log("$method $what -> " . ($code === Null ? 'нет кода ответа' : $code) . ($try > 1 ? " (попытка $try)" : ''));
    }

    function parse_redirected_url($redirected_url){
        $query = parse_url($redirected_url, PHP_URL_QUERY);
        $key_value = explode ("&", $query);
        $result = array();
        foreach ($key_value as $item) {
            $array = explode("=", $item);
            $result[$array[0]] = $array[1];
        }
        $this->set_api_property('user_number', $result['user_number']);
        $this->set_api_property('oauth_code', $result['code']);
        $this->set_api_property('oauth2_backend_url', urldecode($result['oauth2_backend_url']));
        return $result;
    }


    /**
     * $retry_errors = false - для команд управления: повтор ошибочного ответа (0111 "устройство не успело ответить", 9999)
     * отправил бы ту же команду машинке ещё раз (двойной сигнал, пауза/стоп "переключаются"). Повторяется только запрос
     * после обновления токена (0102/9003).
     */
    function lgedm_post($url = '', $data = array(), $add_headers = Null, $data_root = Null, $retry_errors = true)
    {
        $success = false;
        $try = 1;
        $result = Null;

        $json_request = $this->generate_json_request($data, $data_root);
        do {
            $headers = $this->headers($add_headers);
            $response = $this->http_request('POST', $url, $headers, $json_request);
            $result = json_decode($response);
            if (!$data_root) {
                $data_root = $this->DATA_ROOT;
            }
            $code = $result->resultCode ?? Null;
            if (!$code){
                $code = $result->$data_root->returnCd ?? Null;
            }
            if (!$code && preg_match('~<returnCd>(\d+)</returnCd>~', (string)$response, $xml)) {
                $code = $xml[1]; # шлюз иногда отвечает XML вместо JSON (например, 9999)
            }
            $this->log_request('POST', $url, $data, $code, $try);
            if ($code == "0102" || $code == "9003" ) {
                $this->update_access_token();
                $this->set_api_error($response);
            } else if ($code == '0000') {
                $success = true;
                $this->set_api_error(Null); # unset error
                $this->last_error_code = Null;
                $this->last_error_message = Null;
            } else if ($code == '0106') {
                $success = true;
                $this->set_api_error(Null); # unset error
                $this->last_error_code = $code;
                $this->last_error_message = $this->return_code_message($code);
            } else {
                $this->set_api_error($response);
                $this->last_error_code = $code;
                $this->last_error_message = $this->return_code_message($code);
                $this->log("LG API ошибка $code (" . $this->last_error_message . "): " . substr((string)$response, 0, 300));
                if (!$retry_errors || in_array($code, $this->NON_RETRYABLE_RETURN_CODES)) {
                    break;
                }
            }
            $try = $try + 1;
        } while (!$success && $try <= 10);
        return $result->$data_root ?? Null;
    }

    function lgedm_get($url = '', $data = array(), $add_headers = Null, $max_tries = 10)
    {
        $success = false;
        $try = 1;
        $result = Null;

        $json_request = $this->generate_json_request($data);

        do {
            $headers = $this->headers($add_headers);
            $response = $this->http_request('GET', $url, $headers, $json_request);
            $result = json_decode($response);
            $data_root = $this->DATA_ROOT;
            $code = $result->resultCode ?? Null;
            $this->log_request('GET', $url, $data, $code, $try);
            if ($code == "0102" || $code == "9003") {
                $this->update_access_token();
                $this->login();
                $this->set_api_error($response);
            } else if ($code == '0000') {
                $success = true;
                $this->set_api_error(Null); # unset error
                $this->last_error_code = Null;
                $this->last_error_message = Null;
            } else {
                $this->set_api_error($response);
                $this->last_error_code = $code;
                $this->last_error_message = $this->return_code_message($code);
                $this->log("LG API ошибка $code (" . $this->last_error_message . "): " . substr((string)$response, 0, 300));
                if (in_array($code, $this->NON_RETRYABLE_RETURN_CODES)) {
                    break;
                }
            }
            $try = $try + 1;
        } while (!$success && $try <= $max_tries);
        return $result->$data_root ?? Null;
    }

    function headers($headers)
    {
        $result = array(
            'Accept:application/json',
            'Content-type: application/json;charset=UTF-8',
            'x-api-key:' . $this->API_KEY,
            'x-client-id:' . $this->CLIENT_ID,
            'x-country-code:' . $this->country,
            'x-language-code:' . $this->language,
            'x-message-id:' . $this->MESSAGE_ID,
            'x-service-code:' . $this->SVC_CODE,
            'x-service-phase:' . $this->SVC_PHASE,
            'x-thinq-app-level:' . $this->APP_LEVEL,
            'x-thinq-app-os:' . $this->APP_OS,
            'x-thinq-app-type:' . $this->APP_TYPE,
            'x-thinq-app-ver:' . $this->APP_VER,
            'x-thinq-security-key:' . $this->SECURITY_KEY,
        );
        if (isset($headers)) {
            array_push($result, $headers);
        }
        if (isset($this->access_token)) {
            array_push($result, 'x-emp-token: ' . $this->access_token);
        }

        if (isset($this->user_number)) {
            array_push($result, 'x-user-no: ' . $this->user_number);
        }
        return $result;
    }

    function update_access_token()
    {
        $this->check_gateway();
        $refresh_token = $this->get_refresh_token();
        if ($refresh_token) {
            $access_token = $this->get_new_access_token($refresh_token);
            $this->set_access_token($access_token);
        } else {
            $this->log('Нет refresh-токена, обновить access-токен нельзя', true);
        }
        return $this->get_access_token();
    }

    function generate_json_request($data = Null, $data_root = Null)
    {
        if (!$data_root) {
            $data_root = $this->DATA_ROOT;
        }
        $json = array(
            $data_root => $data
        );
        return json_encode($json);
    }

    function gateway_info()
    {
        return $this->lgedm_get($this->GATEWAY_URL, array('x-country-code' => $this->country, 'x-language-code' => $this->language), Null, 2);
    }

    # Адреса сервисов LG (шлюз) почти не меняются: хранятся в файле на сутки отдельно для страны и языка и общие для демона
    # и страниц админки. Раньше запрос к шлюзу уходил перед каждым обращением к API и при каждом открытии страницы.
    function gateway_cache_file()
    {
        return __DIR__ . '/LGAPI_gateway_' . preg_replace('/[^A-Za-z0-9_-]/', '', $this->country . '_' . $this->language) . '.json';
    }

    private function apply_gateway($info)
    {
        if (!is_array($info) || empty($info['thinq1Uri']) || empty($info['thinq2Uri'])) {
            return false;
        }
        $this->auth_base = $info['empUri'] ?? Null;
        $this->api_devices_root = $info['thinq1Uri'];
        $this->api_root = $info['thinq2Uri'];
        $this->oauth_root = $info['empOauthBaseUri'] ?? Null;
        return true;
    }

    function set_gateway()
    {
        $file = $this->gateway_cache_file();
        clearstatcache(true, $file);
        if (is_readable($file) && (time() - filemtime($file)) <= (24 * 60 * 60)
            && $this->apply_gateway(json_decode(file_get_contents($file), true))) {
            return;
        }
        if (time() - $this->gateway_failed_at < 60) {
            return; # шлюз только что не ответил - не повторяем при каждом вызове API
        }
        $response = $this->gateway_info();
        $info = array(
            'empUri' => $response->empUri ?? Null,
            'thinq1Uri' => $response->thinq1Uri ?? Null,
            'thinq2Uri' => $response->thinq2Uri ?? Null,
            'empOauthBaseUri' => $response->uris->empOauthBaseUri ?? Null,
        );
        if ($this->apply_gateway($info)) {
            $this->write_file_atomic($file, json_encode($info));
        } else {
            $this->gateway_failed_at = time();
            $this->log("Не удалось получить адреса сервисов LG (шлюз)");
        }
    }

    function check_gateway()
    {
        if (
            !isset($this->auth_base)
            || !isset($this->api_root)
            || !isset($this->api_devices_root)
            || !isset($this->oauth_root)
        ) {
            $this->set_gateway();
        }
    }

    function oauth_url()
    {
        $url = $this->auth_base . '/spx/login/signIn';
        $params = array(
            'country' => $this->country,
            'language' => $this->language,
            'svc_list' => $this->SVC_CODE,
            'client_id' => $this->CLIENT_ID,
            'division' => 'ha',
            'state' => '56f9761ecb1943aa9217e455d1fb06a9',
            'show_thirdparty_login' => 'GGL,AMZ,FBK',
            'redirect_uri' => 'https://kr.m.lgaccount.com/login/iabClose'
        );
        return "$url?" . http_build_query($params);
    }

    function user_name_url()
    {
        $url = $this->auth_base . '/spx/login/signIn';
        $params = array(
            'country' => $this->country,
            'language' => $this->language,
            'svc_list' => $this->SVC_CODE,
            'client_id' => $this->CLIENT_ID,
            'division' => 'ha',
            'state' => '56f9761ecb1943aa9217e455d1fb06a9',
            'show_thirdparty_login' => 'GGL,AMZ,FBK',
            'redirect_uri' => 'https://kr.m.lgaccount.com/login/iabClose'
        );
        return "$url?" . http_build_query($params);
    }

    function set_access_token($access_token = Null)
    {
        $this->access_token = $access_token;
    }

    function set_refresh_token($refresh_token = Null)
    {
        $this->refresh_token = $refresh_token;
    }

    function get_refresh_token()
    {
        return $this->refresh_token;
    }

    function get_session_id()
    {
        return $this->session_id;
    }

    function set_session_id($session_id = Null)
    {
        if (isset($session_id)) {
            $this->session_id = $session_id;
        }
        return $this->session_id;
    }

    function get_access_token()
    {
        return $this->access_token;
    }

    function update_session_id($data_root=Null)
    {
        if (!$data_root) {
            $data_root = $this->DATA_ROOT;
        }

        $this->check_gateway();

        $url = $this->api_root . "/member/login";

        $headers = array(
            'x-thinq-application-key: ' . $this->APP_KEY,
            'x-thinq-security-key: ' . $this->SECURITY_KEY,
            'Accept: application/json',
            'Content-Type:application/json',
        );

        $data = array(
            'countryCode' => $this->country,
            'langCode' => $this->language,
            'loginType' => 'EMP',
            'token' => $this->access_token,
        );

        $json_request = $this->generate_json_request($data);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json_request);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $response = curl_exec($ch);
        curl_close($ch);

        $data_root = $this->DATA_ROOT;
        $json = json_decode($response);
        $result = $json->$data_root;
        $this->set_session_id((string)$result->jsessionId);

        return $result;
    }

    function login()
    {
        $this->check_gateway();

        if (!$this->oauth2_backend_url) {
            $values = $this->parse_redirected_url($this->redirected_url);
            $this->oauth2_backend_url = urldecode($values['oauth2_backend_url']);
        }

        $path = "oauth/1.0/oauth2/token";
        $url = $this->oauth2_backend_url . $path;

        $data = array(
            'code' => $this->oauth_code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->OAUTH_REDIRECT_URI,
        );

        $query = http_build_query($data);
        $date = $this->oauth2_datetime();
        $signature = $this->signature("/".$path."?".$query, $date);
        $headers = array(
            'x-lge-appkey: '. $this->CLIENT_ID,
            'x-lge-oauth-signature: '.$signature,
            'x-lge-oauth-date: ' . $date,
            'Accept: application/json',
        );

        $response = $this->http_request('POST', $url, $headers, $query);
        $json = json_decode($response);
        if (!($json->access_token ?? Null) || !($json->refresh_token ?? Null)) {
            $this->log("Не удалось получить токены по redirected url, нужен новый: " . substr((string)$response, 0, 300), true);
        } else {
            $this->set_api_property('access_token', $json->access_token);
            $this->set_api_property('refresh_token', $json->refresh_token);
        }
        return $json;
    }

    function get_new_access_token($refresh_token = Null)
    {
        if (!$refresh_token) {
            $this->log('Нет refresh-токена, access-токен не обновить', true);
            return Null;
        }

        if (!$this->oauth_root) {
            $this->set_gateway();
        }

        $path = "oauth2/token";
        $url = rtrim($this->oauth_root, "/")."/".$path;

        $query = "grant_type=refresh_token&refresh_token=".$refresh_token;
        $date = $this->refresh_datetime();
        $signature_message = "/oauth2/token?".$query;
        $signature = $this->signature($signature_message, $date);

        $headers = array(
            'lgemp-x-app-key: '. $this->OAUTH_CLIENT_KEY,
            'lgemp-x-signature: '.$signature,
            'lgemp-x-date: ' . $date,
            'Accept: application/json',
        );
        $response = $this->http_request('POST', $url, $headers, $query);
        $json = json_decode($response);
        if ($json->error ?? Null) {
            # без заголовков (в них подпись) и без refresh-токена
            $this->log("Не удалось обновить access-токен: " . substr((string)$response, 0, 300));
        }
        $result = $json->access_token ?? Null;
        if ( $result ) {
            $this->set_api_property('access_token', $result);
        }
        return $result;
    }

    function oauth2_datetime()
    {
        $result = date($this->DATE_FORMAT, time() - date("Z"));
        return $result;
    }

    function refresh_datetime()
    {
        $date = new DateTime('now', new DateTimeZone('UTC'));
        return $date->format($this->DATE_FORMAT);
    }

    function get_items($response)
    {
        return $response->devices ?? array();
    }

    function get_devices()
    {
        return $this->devices;
    }
/*
    function set_devices()
    {
        $this->check_gateway();
        $url = $this->api_root . "/service/application/dashboard";
        $data = array();

        $result = $this->lgedm_get($url, $data);
        if ($result && count($result->item) > 0) {
            $this->devices = $this->get_items($result);
        } else {
            $this->devices = Null;
        }
        return $this->devices;
    }
*/

    function set_devices()
    {
        $this->check_gateway();
        $homes = $this->get_homes();
        if (is_array($homes)) {
            $devices = array();
            foreach($homes as $home) {
                $homeId = $home->homeId;
                $url = $this->api_root . "/service/homes/" . $homeId;
                $data = array();
                $result = $this->lgedm_get($url, $data);
				//print_r( $result);
                if ($result && count($result->devices ?? array()) > 0) {
                    $home_devices = $this->get_items($result);
                    $devices = array_merge($devices, $home_devices);
                }
            }
            if (count($devices)) {
                $this->devices = $devices;
            } else {
                $this->devices = Null;
            }
        }
        return $this->devices;
    }

    function get_homes() {
        $this->check_gateway();
        $url = $this->api_root . "/service/homes";
        $data = array();
        $result = $this->lgedm_get($url, $data);
        $homes = $result->item ?? Null;
        if (!is_array($homes)) {
            $homes = Null;
            $this->log("В аккаунте LG не найдено ни одного дома");
        }
        return $homes;
    }

    function get_user_number(){
        return $this->user_number;
    }
    function signature($url, $date){
        $message = $url."\n".$date;
        $secret = $this->OAUTH_SECRET_KEY;
        $secret_bytes = $secret;
        $message_bytes = $message;
        $result = hash_hmac('sha1', $message_bytes, $secret_bytes, true);
        $result = base64_encode($result);
        return $result;
    }


    function set_api_property($property, $value)
    {
        if (($property === 'country' || $property === 'language') && $this->$property !== $value) {
            $this->auth_base = $this->api_root = $this->api_devices_root = $this->oauth_root = Null;
        }
        $this->$property = $value;
    }

    function gen_uuid()
    {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            // 32 bits for "time_low"
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),

            // 16 bits for "time_mid"
            mt_rand(0, 0xffff),

            // 16 bits for "time_hi_and_version",
            // four most significant bits holds version number 4
            mt_rand(0, 0x0fff) | 0x4000,

            // 16 bits, 8 bits for "clk_seq_hi_res",
            // 8 bits for "clk_seq_low",
            // two most significant bits holds zero and one for variant DCE1.1
            mt_rand(0, 0x3fff) | 0x8000,

            // 48 bits for "node"
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    function monitor_start($device_id)
    {
        $this->check_gateway();
        $url = $this->api_devices_root . "/rti/rtiMon";
        $data = array(
            'cmd' => 'Mon',
            'cmdOpt' => 'Start',
            'deviceId' => $device_id,
            'workId' => $this->gen_uuid(),
        );
        $result = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        $work_id = $result->workId ?? Null;
        $this->workId[$device_id] = $work_id;
        return $work_id;
    }

    function get_device_work_id($device_id)
    {
        $result = $this->workId[$device_id];
        if (!$result) {
            $result = $this->gen_uuid();
        }
        return $result;
    }

    /**
     * Трассировка для отладки (только при включённой отладке): ответ API целиком по полям, без токенов и заголовков.
     * В отличие от log_request пишется и для кода 0000: по ней видно, что именно ответил LG на команду управления.
     */
    function trace_response($label, $response)
    {
        if (!$this->debug) {
            return;
        }
        if (!is_object($response)) {
            $this->log("$label -> пустой ответ (нет JSON/XML от шлюза LG)");
            return;
        }
        $parts = array();
        foreach (array('returnCd', 'returnMsg', 'stateCode', 'deviceState', 'workId', 'format', 'timestamp') as $key) {
            if (isset($response->$key)) {
                $parts[] = "$key=" . $response->$key;
            }
        }
        $parts[] = 'returnData=' . (empty($response->returnData) ? 'нет' : bin2hex((string)base64_decode($response->returnData)));
        $this->log("$label -> " . implode(' ', $parts));
    }

    /**
     * Запрос управления для отладочного лога: тело JSON ровно как уходит в LG (без заголовков и токенов), data в hex и
     * по именам слотов, у courseUpdate - XML курса. Только при включённой отладке.
     */
    function trace_request($label, $device, $data)
    {
        if (!$this->debug) {
            return;
        }
        $this->log("$label -> тело запроса: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!empty($data['data'])) {
            $this->log("$label -> data: hex=" . bin2hex((string)base64_decode($data['data'])) . ' ' . $this->describe_data($device, $data['data']));
        }
        if (!empty($data['courseData'])) {
            $this->log("$label -> courseData (XML): " . base64_decode($data['courseData']));
            if (preg_match('~<DATA>([^<]*)</DATA>~', (string)base64_decode($data['courseData']), $m)) {
                $this->log("$label -> данные курса: hex=" . bin2hex((string)base64_decode($m[1])) . ' ' . $this->describe_data($device, $m[1]));
            }
        }
    }

    # Расшифровка битового слота (Value.<слот>.type = Bit, например Option1/Option2): "[RemoteStart,DoorLock]" - какие биты
    # взведены, "[-]" - ни одного; для небитовых слотов пустая строка
    function bit_names($config, $slot, $value)
    {
        if (($config->Value->$slot->type ?? Null) != 'Bit') {
            return '';
        }
        $set = array();
        foreach (($config->Value->$slot->option ?? array()) as $bit) {
            if (((int)$value >> (int)$bit->startbit) & 1) {
                $set[] = $bit->value;
            }
        }
        return '[' . ($set ? implode(',', $set) : '-') . ']';
    }

    # data по байтам с именами слотов шаблона OperationStart.data (у всех команд с данными раскладка одна)
    function describe_data($device, $encoded)
    {
        $config = $this->get_device_configuration($device);
        $template = (string)($config->ControlWifi->action->OperationStart->data ?? '');
        $names = $template === '' ? array() : explode(',', trim($template, '[]'));
        $bytes = array_values(unpack('C*', (string)base64_decode($encoded)) ?: array());
        $parts = array();
        foreach ($bytes as $i => $byte) {
            $name = isset($names[$i]) && preg_match('/^\{\{(\w+)\}\}$/', trim($names[$i]), $m) ? $m[1] : '#' . $i;
            $parts[] = "$name=$byte" . $this->bit_names($config, $name, $byte);
        }
        return '(' . implode(' ', $parts) . ')';
    }

    /**
     * Строка для лога: ключевые поля мониторинга и сырые байты (hex). Байты нужны, чтобы увидеть то, что модуль
     * не расшифровывает (PreState, Error, неизвестные коды State).
     */
    function state_summary($device, $encoded)
    {
        if (!$encoded) {
            return 'нет данных мониторинга';
        }
        $state = $this->decode_data($device, $encoded);
        $parts = array();
        foreach (array('State', 'PreState', 'Standby', 'ChildLock', 'RemoteStart', 'DoorLock', 'InitialBit', 'Error', 'Course', 'SmartCourse', 'Remain_Time_H', 'Remain_Time_M') as $key) {
            if (isset($state[$key])) {
                $parts[] = "$key=" . $state[$key];
            }
        }
        $config = $this->get_device_configuration($device);
        foreach (array('Option1', 'Option2') as $key) {
            if (isset($state[$key])) {
                $parts[] = "$key=" . $state[$key] . $this->bit_names($config, $key, $state[$key]);
            }
        }
        return implode(' ', $parts) . ' bytes=' . bin2hex((string)base64_decode($encoded));
    }

    function monitor_result($device_id)
    {
        $this->check_gateway();
        $url = $this->api_devices_root . '/rti/rtiResult';
        $data = array(
            'workList' => array(
                array(
                    'deviceId' => $device_id,
                    'workId' => $this->get_device_work_id($device_id),
                ),
            ),
        );
        $response = $this->lgedm_post($url, $data,Null, 'lgedmRoot');
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000' && !empty($response->workList)) {
            $result = $response->workList;
        }
        return $result;
    }

    function monitor_stop($device_id)
    {
        $this->check_gateway();
        $url = $this->api_devices_root . "/rti/rtiMon";
        $data = array(
            'cmd' => 'Mon',
            'cmdOpt' => 'Stop',
            'deviceId' => $device_id,
            'workId' => $this->get_device_work_id($device_id),
        );
        $result = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        return $result;
    }

    function get_device_config($device, $category = Null, $command='Get', $value='')
    {
        # params can be:
        # $category     $command        $value              $data
        # Config        Get             "<something>"       ''
        # Control       Operation       Start               'DAECAgEAAAAAAAAAAAA=' bit program
        # Control       Operation       Stop                ''
        # Control       Set
        $this->check_gateway();
        $url = $this->api_devices_root . "/rti/rtiControl";

        $data = array(
            'cmd' => $category,
            'cmdOpt' => $command,
            'value' => $value,
            'deviceId' => $device->deviceId,
            'workId' => $this->gen_uuid(),
            'data' => '',
        );

        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        //print_r($response);
        //echo "\n";
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000') {
            $result = $response;
        }
        return $result;
    }

    function send_command($device, $category = Null, $command = 'Get', $value = Null, $params = Null, $raw_data = Null)
    {
        # params can be:
        # $category     $command        $value              $data
        # Config        Get             "<something>"       ''
        # Control       Operation       Start               'DAECAgEAAAAAAAAAAAA=' bit program
        # Control       Operation       Stop                ''
        # Control       Set
        $this->check_gateway();
        $url = $this->api_devices_root . "/rti/rtiControl";

        $data = array(
            'cmd' => $category,
            'cmdOpt' => $command,
            'value' => $value,
            'deviceId' => $device->deviceId,
            'workId' => $this->gen_uuid(),
            'data' => '',
            "format" => "B64",
        );

        if ($raw_data !== Null) {
            $data['data'] = $raw_data; # готовые данные (base64), например из SmartMode
        } else if (!empty($device->Programm)) {
            $send_data = $this->make_start_programm($device, $device->Programm, $params);
            $data['data'] = $send_data;
        }

        $this->log("rtiControl $category/$command/$value -> отправка: workId=" . $data['workId'] . ' data='
            . ($data['data'] === '' ? 'нет' : bin2hex((string)base64_decode($data['data']))));
        $this->trace_request("rtiControl $category/$command/$value", $device, $data);
        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot', false);
        $this->trace_response("rtiControl $category/$command/$value", $response);
        $code = $response->returnCd ?? Null;
        $result = Null;
        # 0111 - машинка не успела подтвердить, но команду облако отправило (приложение LG в этом случае проверяет состояние)
        if ($code == '0000' || $code == '0111') {
            $result = $response;
            if (($result->format ?? Null) == 'B64' && !empty($result->returnData)) {
                $result->decoded_data = $this->decode_data($device, $result->returnData);
            }
        }
        return $result;
    }

    function start_command($device, $category, $command, $value, $params, $raw_data = Null)
    {
        $result = Null;
        $workId = $this->monitor_start($device->deviceId);
        if ($workId) {
            $this->log("start_command $category/$command/$value: мониторинг запущен, workId=$workId");
            $this->monitor_result($device->deviceId);
            $result = $this->send_command($device, $category, $command, $value, $params, $raw_data);
            $this->monitor_stop($device->deviceId);
        } else {
            $this->log("start_command $category/$command/$value: мониторинг не запустился (код " . ($this->last_error_code ?? 'нет ответа') . '), команда не отправлена');
        }
        return $result;
    }

    /**
     * Запуск "умного режима" из SmartMode конфига модели: SmartMode->$mode->control[0]->command
     * указывает на действие в ControlWifi->action (там же cmd/cmdOpt/value и готовые data).
     * Без $mode берётся первый режим из конфига.
     */
    function start_smart_mode($device, $mode = Null)
    {
        $config = $this->get_device_configuration($device);
        $modes = (array)($config->SmartMode ?? array());
        if ($mode === Null) {
            $mode = key($modes);
        }
        $command = isset($modes[$mode]->control[0]->command) ? $modes[$mode]->control[0]->command : Null;
        $action = $command ? ($config->ControlWifi->action->$command ?? Null) : Null;
        if (!$action || !isset($action->cmd, $action->cmdOpt, $action->value)) {
            $this->log("start_smart_mode: нет режима '$mode' или его действия в конфиге модели");
            return Null;
        }
        $raw_data = isset($action->data) ? $this->pack_bytes($action->data) : '';
        return $this->start_command($device, $action->cmd, $action->cmdOpt, $action->value, Null, $raw_data);
    }

    function pause($seconds)
    {
        sleep($seconds);
    }

    /**
     * Текущее состояние устройства: monitor_start -> monitor_result -> decode_data -> monitor_stop.
     * Возвращает массив свойств или Null. Причина неудачи на старте мониторинга (0009/0106/0011...)
     * доступна через get_state_error_code().
     */
    function read_device_state($device, $tries = 5)
    {
        $encoded = $this->read_device_bytes($device, $tries);
        return $encoded === Null ? Null : $this->decode_data($device, $encoded);
    }

    # То же, но сырые данные мониторинга (base64) без расшифровки
    function read_device_bytes($device, $tries = 5)
    {
        $this->state_error_code = Null;
        $work_id = $this->monitor_start($device->deviceId);
        if (!$work_id) {
            $this->state_error_code = $this->last_error_code;
            return Null;
        }
        $encoded = Null;
        for ($i = 0; $i < $tries; $i++) {
            $data = $this->monitor_result($device->deviceId);
            $encoded = $data->returnData ?? Null;
            if ($encoded) {
                break;
            }
            $encoded = Null;
            $this->pause(1);
        }
        $this->monitor_stop($device->deviceId);
        return $encoded;
    }

    /**
     * Продолжить программу после паузы. В приложении LG это Start в состоянии PAUSE с параметрами текущего курса
     * и InitialBit=0 (InitialBit=1 - начало нового цикла). Параметры берутся из того, что машинка сама сообщает
     * в мониторинге (байты по Monitoring.protocol -> слоты шаблона OperationStart.data). Только из состояния PAUSE.
     */
    function resume_program($device)
    {
        return $this->start_from_monitoring($device, array('InitialBit' => 0), self::STATE_PAUSE);
    }

    /**
     * Значения слотов {{Слот}} шаблона data по текущему мониторингу ($encoded, base64): байт по Monitoring.protocol,
     * у битовых слотов (Value.<слот>.type = Bit) биты из $bits (имя => 0/1) принудительно выставляются/сбрасываются.
     */
    function slot_values($config, $template, $encoded, $bits = array())
    {
        $offsets = array();
        foreach (($config->Monitoring->protocol ?? array()) as $field) {
            $offsets[$field->value] = (int)$field->startByte;
        }
        $bytes = base64_decode($encoded);
        $values = array();
        preg_match_all('/\{\{(\w+)\}\}/', $template, $matches);
        foreach (array_unique($matches[1]) as $slot) {
            $values[$slot] = isset($offsets[$slot]) && isset($bytes[$offsets[$slot]]) ? ord($bytes[$offsets[$slot]]) : 0;
            if (($config->Value->$slot->type ?? Null) == 'Bit') {
                foreach ($config->Value->$slot->option as $bit) {
                    if (isset($bits[$bit->value])) {
                        $mask = 1 << $bit->startbit;
                        $values[$slot] = $bits[$bit->value] ? ($values[$slot] | $mask) : ($values[$slot] & ~$mask);
                    }
                }
            }
        }
        return $values;
    }

    /**
     * Start с параметрами текущей программы из мониторинга; $bits - биты Option1/Option2, которые надо принудительно
     * выставить (имя => 0/1); $only_state - выполнять только в этом состоянии (Null - в любом).
     */
    function start_from_monitoring($device, $bits, $only_state)
    {
        $encoded = $this->read_device_bytes($device, 8);
        if ($encoded === Null) {
            $this->log("start_from_monitoring: нет данных мониторинга устройства deviceId='$device->deviceId'");
            return Null;
        }
        $state = $this->decode_data($device, $encoded);
        if ($only_state !== Null && ($state['State'] ?? Null) !== $only_state) {
            $this->log("start_from_monitoring: устройство не на паузе (State=" . ($state['State'] ?? '?') . ", нужно $only_state), Start не отправляется");
            return Null;
        }
        $config = $this->get_device_configuration($device);
        $values = $this->slot_values($config, $config->ControlWifi->action->OperationStart->data ?? '', $encoded, $bits);
        return $this->start_command($device, 'Control', 'Operation', 'Start', Null, $this->pack_course($device, $values));
    }

    function get_state_error_code()
    {
        return $this->state_error_code;
    }

    /**
     * После WakeUp машинке нужно время: ждём, пока Standby выключится (как приложение, которое в режиме
     * ожидания только будит устройство и просит повторить). false - не проснулась за $timeout секунд
     * или устройство недоступно.
     */
    function wait_until_awake($device, $timeout = 20, $interval = 3)
    {
        $attempts = (int)ceil($timeout / $interval) + 1;
        for ($i = 0; $i < $attempts; $i++) {
            $state = $this->read_device_state($device, 3);
            if (is_array($state) && (string)($state['Standby'] ?? '') !== self::STANDBY_ON) {
                return true;
            }
            if ($this->state_error_code !== Null) {
                return false;
            }
            $this->pause($interval);
        }
        return false;
    }

    /**
     * Ждём, пока State устройства станет отличным от $from (например, после Stop/Pause); без $from (Null) просто
     * опрашивает все попытки и пишет состояния в лог. Возвращает последнее
     * прочитанное состояние (массив) или Null, если прочитать не удалось. Если State не изменился за $timeout
     * секунд, вернётся то же состояние, что и было.
     */
    function wait_state_change($device, $from, $timeout = 15, $interval = 3)
    {
        $state = Null;
        $attempts = (int)ceil($timeout / $interval);
        for ($i = 0; $i < $attempts; $i++) {
            $this->pause($interval);
            $encoded = $this->read_device_bytes($device, 3);
            $this->log('wait_state_change: опрос ' . ($i + 1) . '/' . $attempts . ': ' . ($encoded === Null
                    ? 'состояние не прочитано (код ' . ($this->state_error_code ?? 'нет данных') . ')'
                    : $this->state_summary($device, $encoded)));
            if ($encoded !== Null) {
                $state = $this->decode_data($device, $encoded);
                if ($from !== Null && ($state['State'] ?? Null) !== $from) {
                    break;
                }
            }
        }
        return $state;
    }

    function is_active_state($state)
    {
        return in_array($state, self::$ACTIVE_STATES, true);
    }

    function is_smart_course($device, $id)
    {
        $config = $this->get_device_configuration($device);
        return !isset($config->Course->$id) && isset($config->SmartCourse->$id);
    }

    /**
     * Умный курс в приложении LG сначала "скачивается" в машинку (washer/courseUpdate, в машинке хранится один
     * скачанный курс), приложение ждёт завершения по washer/workList и только потом запускает (см. docs).
     * true - курс скачан, можно слать Start.
     */
    function download_smart_course($device, $id, $params = Null)
    {
        $config = $this->get_device_configuration($device);
        $entry = $config->SmartCourse->$id ?? Null;
        $values = $entry ? $this->build_course_params($device, $id, $params) : Null;
        if ($values === Null) {
            $this->log("download_smart_course: нет умного курса '$id' в конфиге модели");
            return false;
        }
        $name = (string)($entry->_comment ?? "SmartCourse $id");
        $xml = $this->course_xml($id, $this->pack_course($device, $values), $name, $name);
        $this->check_gateway();
        $request = array(
            'deviceId' => $device->deviceId,
            'courseData' => base64_encode($xml),
            'selectedCd' => $id,
        );
        $this->trace_request('washer/courseUpdate', $device, $request);
        $response = $this->lgedm_post($this->api_devices_root . "/washer/courseUpdate", $request, Null, 'lgedmRoot');
        $this->trace_response('washer/courseUpdate', $response);
        if (($response->returnCd ?? Null) != '0000') {
            $this->log("download_smart_course: courseUpdate вернул " . ($response->returnCd ?? 'пустой ответ'));
            return false;
        }
        $work_id = $response->workId ?? '';
        if ($work_id === '') {
            $this->log("download_smart_course: в ответе нет workId, жду 5 с без проверки");
            $this->pause(5);
            return true;
        }
        return $this->wait_work($device, $work_id);
    }

    # washer/workList: item.status 'C' - выполнено, 'A'/'E'/'O' - ошибка, иначе ждём
    function wait_work($device, $work_id, $timeout = 30)
    {
        $this->check_gateway();
        for ($i = 0; $i < $timeout; $i++) {
            $response = $this->lgedm_post($this->api_devices_root . "/washer/workList",
                array('deviceId' => $device->deviceId, 'workId' => $work_id), Null, 'lgedmRoot');
            $status = $response->item->status ?? Null;
            if ($status == 'C') {
                return true;
            }
            if (in_array($status, array('A', 'E', 'O'), true)) {
                $this->log("wait_work: задача $work_id завершилась со статусом $status");
                return false;
            }
            $this->pause(1);
        }
        $this->log("wait_work: задача $work_id не завершилась за $timeout с");
        return false;
    }

    # Дополнительные данные ThinQ2 (как в приложении LG). Формат ответа в документации не раскрыт, поэтому
    # возвращается как есть; одна попытка без повторов.
    function get_network_status($device)
    {
        $this->check_gateway();
        $id = rawurlencode((string)$device->deviceId);
        return $this->lgedm_get($this->api_root . "/service/devices/$id/network-status", array('deviceId' => $device->deviceId), Null, 1);
    }

    function get_energy_history($device, $count = 10)
    {
        $this->check_gateway();
        $id = rawurlencode((string)$device->deviceId);
        $url = $this->api_root . "/service/laundry/$id/energy-history?type=count&count=" . (int)$count . "&washerType=0&sorting=1";
        return $this->lgedm_get($url, array('deviceId' => $device->deviceId), Null, 1);
    }

    function delete_permission_command($device)
    {
        $this->check_gateway();
        $url = $this->api_devices_root . "/rti/delControlPermission";

        $data = array(
            'deviceId' => $device->deviceId,
        );

        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000') {
            $result = $response;
        }
        return $result;
    }

    function update_course_command($device, $params = array())
    {
        /*Values can get from json config
                $params = array(
                    'Course'            => 0,
                    'Wash'              => 0,
                    'SpinSpeed'         => 0,
                    'WaterTemp'         => 0,
                    'RinseOption'       => 0,
                    'Reserve_Time_H'    => 0,
                    'Reserve_Time_M'    => 0,
                    'LoadItem'          => 0,
                    'Option1'           => 0,
                    'Option2'           => 0,
                    'SmartCourse'       => 0,
                );
        */
        $this->check_gateway();
        $url = $this->api_devices_root . "/washer/courseUpdate";

        $data = array(
            'deviceId' => $device->deviceId,
            'courseData' => $this->gen_custom_course($device, $params),
            'selectedCd' => $device->Course,
        );

        $this->trace_request('washer/courseUpdate', $device, $data);
        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        $this->trace_response('washer/courseUpdate', $response);
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000') {
            $result = $response;
        }
        return $data;
    }

    function gen_custom_course($device, $params)
    { # course = 3 is 'My programm'
        $values = $this->build_course_params($device, $device->Course, $params);
        $data = $this->pack_course($device, $values ?? (array)$params);
        if (!$data) {
            $this->log('can not create custom programm');
        }
        return base64_encode($this->course_xml($device->Course, $data, 'My programm', 'Custom programm'));
    }

    # XML COURSE для washer/courseUpdate (теги из ControlWifi.action.CourseDownload.tag)
    function course_xml($id, $data, $name, $description)
    {
        $esc = function ($value) {
            return htmlspecialchars((string)$value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        };
        return '<?xml version="1.0"?>' . "\n" . '<COURSE><DATA>' . $esc($data) . '</DATA><ID>' . $esc($id) . '</ID>'
            . '<NAME><EN>' . $esc($name) . '</EN></NAME><DESCRIPTION><EN>' . $esc($description) . '</EN></DESCRIPTION></COURSE>' . "\n";
    }

    /**
     * Разбор данных мониторинга по Monitoring.protocol и Value конфигурации модели.
     * Enum - текст значения (ключ локализации), Range - число, Reference - имя из списка (Course, Error...),
     * Bit - байт целиком в свойстве самого поля (Option1/Option2) и каждый флаг отдельным свойством
     * (Enum on/off - ключ локализации, иначе 0/1). Неизвестные значения отдаются как есть, без предупреждений.
     */
    function decode_data($device, $data)
    {
        $configuration = $this->get_device_configuration($device);
        $data = base64_decode($data);
        $params = $configuration->Monitoring->protocol ?? array();
        $decoded = array();
        foreach ($params as $param) {
            $key = $param->value;
            $start_byte = $param->startByte;
            $len = $param->length;
            $value = ord(substr($data, $start_byte, $len));
            $decoded[$key] = (string)$value;
        }
        $result = array();
        foreach ($decoded as $key => $decoded_value) {
            $value = $decoded_value;
            $item = $configuration->Value->$key ?? Null;
            $type = $item->type ?? Null;
            if ($type == 'Enum') {
                $value = $item->option->$decoded_value ?? $decoded_value;
            } else if ($type == 'Reference') {
                $new_key = $item->option[0] ?? Null;
                $new_item = $new_key ? ($configuration->$new_key->$decoded_value ?? Null) : Null;
                $value = ($new_item->name ?? Null) ?: (($new_item->label ?? Null) ?: $decoded_value);
            } else if ($type == 'Bit') {
                $byte = (int)$decoded_value;
                foreach ($item->option as $option) {
                    $bit_key = $option->value;
                    $bit = ($byte >> $option->startbit) & 1;
                    $result[$bit_key] = ($configuration->Value->$bit_key->option->$bit ?? Null) ?: $bit;
                }
            }
            if ($key) {
                $result[$key] = $value;
            }
        }
        return $result;
    }


    # Конфигурация модели (LGAPI_configuration_<deviceType>.json): скачивается по modelJsonUrl, кешируется на
    # сутки; при сбое скачивания берётся прежний файл. В пределах процесса держится 5 минут, чтобы не читать
    # и не разбирать файл при каждом из нескольких обращений за одну команду.
    function get_device_configuration($device)
    {
        $type = (string)($device->deviceType ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $type)) {
            return Null;
        }
        $now = time();
        if (isset($this->config_memo[$type]) && ($now - $this->config_memo[$type][0]) < 300) {
            return $this->config_memo[$type][1];
        }
        $filename = __DIR__ . "/LGAPI_configuration_$type.json";
        $result = Null;
        clearstatcache(true, $filename);
        $fresh = is_readable($filename) && ($now - filemtime($filename)) <= (24 * 60 * 60);
        $url = $device->modelJsonUrl ?? Null;
        if ($url && !$fresh) {
            $response = $this->http_get($url);
            if ($response) {
                $response = preg_replace('/^\x{feff}/u', '', $response);
                $json = json_decode($response);
                if (is_object($json)) {
                    $this->write_file_atomic($filename, $response);
                    $result = $json;
                }
            }
        }
        if ($result === Null && is_readable($filename)) {
            $json = json_decode(preg_replace('/^\x{feff}/u', '', file_get_contents($filename)));
            $result = is_object($json) ? $json : Null;
        }
        if ($result !== Null) {
            $this->config_memo[$type] = array($now, $result);
        }
        return $result;
    }

    # Единственная точка обращения к API LG (lgedm_get/lgedm_post); отдельным методом, чтобы тесты подменяли сеть
    function http_request($method, $url, $headers, $body)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10); # без таймаутов недоступный сервер подвешивал страницу и демон
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        curl_close($ch);
        return $response;
    }

    function http_get($url)
    {
        if (!$url) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        $response = curl_exec($ch);
        curl_close($ch);
        return $response;
    }

    function write_file_atomic($filename, $content)
    {
        $tmp = $filename . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $filename)) { # без предупреждений на страницу: каталог может быть не доступен веб-серверу на запись
            @unlink($tmp);
            $this->log("не удалось записать $filename (нет прав на запись в каталог модуля?)");
            return false;
        }
        return true;
    }

    function localization_file($device)
    {
        $type = (string)($device->deviceType ?? '');
        return preg_match('/^[A-Za-z0-9_-]+$/', $type) ? __DIR__ . "/LGAPI_localization_$type.json" : Null;
    }

    function http_get_json($url)
    {
        $response = $this->http_get($url);
        if (!$response) {
            return Null;
        }
        $json = json_decode(preg_replace('/^\x{feff}/u', '', $response));
        return is_object($json) ? $json : Null;
    }

    /**
     * Языковой пакет устройства (pack: ключ @WM_... => текст). Скачивается по langPackProductTypeUri и
     * langPackModelUri, сохраняется в LGAPI_localization_<deviceType>.json (кеш на сутки). Если скачать не
     * удалось - отдаётся устаревший файл, если он есть.
     */
    function get_device_localization($device)
    {
        $filename = $this->localization_file($device);
        if (!$filename) {
            return Null;
        }
        $cached = Null;
        clearstatcache(true, $filename);
        if (is_readable($filename)) {
            $decoded = json_decode(file_get_contents($filename));
            if (is_object($decoded)) {
                $cached = $decoded;
                if ((time() - filemtime($filename)) <= (24 * 60 * 60)) {
                    return $cached;
                }
            }
        }

        $product_url = $device->langPackProductTypeUri ?? Null;
        $model_url = $device->langPackModelUri ?? Null;
        $product = $this->http_get_json($product_url);
        $model = $this->http_get_json($model_url);
        if (!$product && !$model) {
            $this->log("localization: не удалось скачать языковой пакет deviceType=" . $device->deviceType);
            return $cached;
        }
        $pack = new stdClass;
        foreach (array($product, $model) as $source) {
            foreach ((array)($source->pack ?? array()) as $key => $value) {
                $pack->$key = $value;
            }
        }
        $result = $product ? $product : new stdClass;
        $result->pack = $pack;
        $result->_language = $this->language;
        if (($product_url && !$product) || ($model_url && !$model)) {
            # один из пакетов не скачался: неполный результат не кешируем на сутки
            $this->log("localization: скачан не весь языковой пакет deviceType=" . $device->deviceType . ", файл не записан");
            return $cached ? $cached : $result;
        }

        $this->write_file_atomic($filename, json_encode($result, JSON_UNESCAPED_UNICODE));
        return $result;
    }

    # Для цикла опроса: убедиться, что файл локализации сохранён и свежий; при сбое повтор не чаще раза в час.
    function save_device_localization($device)
    {
        $filename = $this->localization_file($device);
        if (!$filename) {
            return false;
        }
        clearstatcache(true, $filename);
        if (is_readable($filename) && (time() - filemtime($filename)) <= (24 * 60 * 60)) {
            return true;
        }
        $type = (string)$device->deviceType;
        if (time() - ($this->localization_tried[$type] ?? 0) < 3600) {
            return false;
        }
        $this->localization_tried[$type] = time();
        return $this->get_device_localization($device) !== Null;
    }

    function get_api_error()
    {
        return $this->error;
    }

    function set_api_error($error)
    {
        $this->error = $error;
        return $this->error;
    }

    function return_code_message($code)
    {
        return isset($this->RETURN_CODE_MESSAGES[$code]) ? $this->RETURN_CODE_MESSAGES[$code] : "неизвестный код ответа LG API";
    }

    function get_last_error_code()
    {
        return $this->last_error_code;
    }

    function get_last_error_message()
    {
        return $this->last_error_message;
    }

    function make_start_programm($device, $course, $params)
    { #course=program
        $values = $this->build_course_params($device, $course, $params);
        if ($values === Null) {
            $this->log("make_programm: No course = $course");
            return Null;
        }
        return $this->pack_course($device, $values);
    }

    /**
     * Значения для всех плейсхолдеров {{...}} шаблона ControlWifi->action->OperationStart->data.
     * Источники для слота, по приоритету: явный $params -> default из Course/SmartCourse->function -> 0.
     * Course/SmartCourse: по id курса. Обычный курс: Course=id, SmartCourse=0.
     * Умный курс: Course=поле "Course" записи SmartCourse (базовый курс), SmartCourse=id.
     * Option1/Option2 (type Bit): если явно не заданы, собираются из флагов по Value->OptionN->option.
     */
    function build_course_params($device, $course, $params = Null)
    {
        $config = $this->get_device_configuration($device);
        $template = $config->ControlWifi->action->OperationStart->data ?? '';
        preg_match_all('/\{\{(\w+)\}\}/', $template, $matches);
        $slots = array_unique($matches[1]);

        $entry = $config->Course->$course ?? Null;
        $is_smart = false;
        if (!$entry) {
            $entry = $config->SmartCourse->$course ?? Null;
            $is_smart = (bool)$entry;
        }
        if (!$entry || !$slots) {
            return Null;
        }

        $params = (array)$params;
        $defaults = array();
        foreach (($entry->function ?? array()) as $item) {
            $defaults[$item->value] = $item->default;
        }
        # Option2: бит RemoteStart нужен для удалённого старта, InitialBit - служебный
        $flag_defaults = array('InitialBit' => 1, 'RemoteStart' => 1);

        $values = array();
        foreach ($slots as $slot) {
            if ($slot == 'Course') {
                $values[$slot] = $is_smart ? ($entry->Course ?? 0) : $course;
            } else if ($slot == 'SmartCourse') {
                $values[$slot] = $is_smart ? $course : 0;
            } else if (isset($params[$slot])) {
                $values[$slot] = $params[$slot];
            } else if (($config->Value->$slot->type ?? Null) == 'Bit') {
                $byte = 0;
                foreach ($config->Value->$slot->option as $bit) {
                    $name = $bit->value;
                    $flag = $params[$name] ?? $defaults[$name] ?? $flag_defaults[$name] ?? $bit->default ?? 0;
                    if ($flag) {
                        $byte |= 1 << $bit->startbit;
                    }
                }
                $values[$slot] = $byte;
            } else {
                $values[$slot] = $defaults[$slot] ?? 0;
            }
        }
        return $values;
    }

    function pack_course($device, $course_params = array())
    {
        $config = $this->get_device_configuration($device);
        $template = $config->ControlWifi->action->OperationStart->data;
        $result = Null;
        foreach ($course_params as $key => $value) {
            if (!$value) {
                $value = 0;
            }
            $template = preg_replace("/\{\{$key\}\}/", "$value", $template);
        }
        return $this->pack_bytes($template);
    }

    # "[1,3,255,...]" (оставшиеся {{...}} = 0) -> base64 из байт
    function pack_bytes($template)
    {
        $result = Null;
        $template = preg_replace("/\{\{\w+\}\}/", 0, $template);
        $template = preg_replace("/^\[|\]$/", '', $template);
        $array = preg_split("/,/", $template);
        foreach ($array as $byte_number => $byte) {
            $result = $result . pack("C*", $byte);
        }

        if ($result) {
            $result = base64_encode($result);
        }
        return $result;
    }

    function check_device_online_status($device)
    {
        $type = $device->deviceType;
        if ($type == 201) { # washer

        }
    }

}

?>