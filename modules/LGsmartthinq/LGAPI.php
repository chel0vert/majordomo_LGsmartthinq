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
        '0106' => 'Устройство не в сети (выключено из розетки или нет Wi-Fi)',
        '9000' => 'Нет питания или связи с устройством',
        '9003' => 'Не удалось создать сессию',
    );
    private $config_memo = array();
    private $state_error_code = Null;
    const STANDBY_ON = '@CP_ON_EN_W';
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


    function lgedm_post($url = '', $data = array(), $add_headers = Null, $data_root = Null)
    {

        $success = false;
        $try = 1;
        $result = Null;

        $json_request = $this->generate_json_request($data, $data_root);
        //debmes($json_request);
        do {

            $headers = $this->headers($add_headers);

            debmes($url, 'lgsmarthinq');
            debmes($headers, 'lgsmarthinq');
            debmes($json_request, 'lgsmarthinq');
            #echo "\n";
            $response = $this->http_request('POST', $url, $headers, $json_request);
            #print_r($headers);
            #echo "\n";
            #print_r($url);
            #echo "\n";
            #print_r($response);
            #echo "\n";
            $result = json_decode($response);
            #debmes($url, 'lgsmarthinq');
            debmes($result, 'lgsmarthinq');
            if (!$data_root) {
                $data_root = $this->DATA_ROOT;
            }
            $code = $result->resultCode ?? Null;
            if (!$code){
                $code = $result->$data_root->returnCd ?? Null;
            }
            #echo $code;
            if ($code == "0102" || $code == "9003" ) {
                if ($code == '9003') {
                    debmes("Session creation failure", 'lgsmarthinq');
                } else {
                    debmes($json_request, 'lgsmarthinq');
                    debmes($response, 'lgsmarthinq');
                    debmes($result->$data_root->returnMsg, 'lgsmarthinq');
                }
                $this->update_access_token();
                #$this->login();
                $this->set_api_error($response);
            } else if ($code == '0000') {
                $success = true;
                $this->set_api_error(Null); # unset error
                $this->last_error_code = Null;
                $this->last_error_message = Null;
            } else if ($code == '0106') {
                $success = true;
                debmes('Is not connected','lgsmarthinq');
                $this->set_api_error(Null); # unset error
                $this->last_error_code = $code;
                $this->last_error_message = $this->return_code_message($code);
            } else {
                $this->set_api_error($response);
                $this->last_error_code = $code;
                $this->last_error_message = $this->return_code_message($code);
                debmes("url: $url", 'lgsmarthinq');
                debmes("Error response: $response", 'lgsmarthinq');
                if (in_array($code, $this->NON_RETRYABLE_RETURN_CODES)) {
                    debmes("LG API вернул код '$code' (".$this->last_error_message."), повторять запрос бессмысленно - прекращаю попытки", 'lgsmarthinq');
                    break;
                }
                debmes("Do request againg. Try: $try", 'lgsmarthinq');
                #echo $response;
                #echo "\n";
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

            #debmes($headers, 'lgsmarthinq');
            #debmes($url, 'lgsmarthinq');
            #debmes($json_request, 'lgsmarthinq');
            $response = $this->http_request('GET', $url, $headers, $json_request);
            #print_r($headers);
            #echo "\n";
            #print_r($url);
            #echo "\n";
            #print_r($response);
            #echo "\n";
            $result = json_decode($response);
            #debmes($url, 'lgsmarthinq');
            #debmes($result, 'lgsmarthinq');
            $data_root = $this->DATA_ROOT;
            $code = $result->resultCode ?? Null;
            if ($code == "0102" || $code == "9003") {
                if ($code == '9003') {
                    debmes("Session creation failure", 'lgsmarthinq');
                } else {
                    debmes($json_request, 'lgsmarthinq');
                    debmes($response, 'lgsmarthinq');
                    debmes($result->$data_root->returnMsg, 'lgsmarthinq');
                }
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
                debmes("url: $url", 'lgsmarthinq');
                debmes("Error response: $response", 'lgsmarthinq');
                if (in_array($code, $this->NON_RETRYABLE_RETURN_CODES)) {
                    debmes("LG API вернул код '$code' (".$this->last_error_message."), повторять запрос бессмысленно - прекращаю попытки", 'lgsmarthinq');
                    break;
                }
                debmes("Do request againg. Try: $try", 'lgsmarthinq');
                #echo $response;
                #echo "\n";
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
            #debmes($this->access_token, 'lgsmarthinq');
            array_push($result, 'x-emp-token: ' . $this->access_token);
        }

        if (isset($this->user_number)) {
            #debmes($this->session_id, 'lgsmarthinq');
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
            debmes('No refresh token', 'lgsmarthinq');
            echo "No refresh token\n";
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
        return $this->lgedm_get($this->GATEWAY_URL, array('x-country-code' => $this->country, 'x-language-code' => $this->language));
    }

    function set_gateway()
    {
        $response = $this->gateway_info();
        $this->auth_base = $response->empUri ?? Null;
        $this->api_devices_root = $response->thinq1Uri ?? Null;
        $this->api_root = $response->thinq2Uri ?? Null;
        $this->oauth_root = $response->uris->empOauthBaseUri ?? Null;
    }

    function check_gateway()
    {
        if (
            !isset($this->auth_base)
            || !isset($this->api_root)
            || !isset($this->oauth2_backend_url)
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

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $query);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $response = curl_exec($ch);
        curl_close($ch);
        $json = json_decode($response);
        if (!$json->access_token || !$json->refresh_token) {
            $message = "Can not get new access token. Please add new redirected url\n$response";
            debmes($message, 'lgsmarthinq');
            echo "$message\n";
        } else {
            $this->set_api_property('access_token', $json->access_token);
            $this->set_api_property('refresh_token', $json->refresh_token);
        }
        return $json;
    }

    function get_new_access_token($refresh_token = Null)
    {
        if (!$refresh_token) {
            debmes('Can not get access token: No refresh token', 'lgsmarthinq');
            echo "Can not get access token: No refresh token\n";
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
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $query);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $response = curl_exec($ch);
        curl_close($ch);
        $json = json_decode($response);
        if ($json->error) {
            debmes("Can not get access token: \n" .
                "headers:\n" . print_r($headers, 1) .
                "\nParams: \"grant_type=refresh_token&refresh_token=$refresh_token\"\n" .
                "\nresponse:\n" . $response,
                'lgsmarthinq');
        }
        $result = $json->access_token;
        if ( $result ) {
            $this->set_api_property('access_token', $result);
        }
        debmes("access_token updated successfully: ".$result, 'lgsmarthinq');
        return $result;
    }

    function oauth2_datetime()
    {
        $result = date($this->DATE_FORMAT, time() - date("Z"));
        #debmes("Date:".$result,'lgsmarthinq');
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
            debmes("No homes found", 'lgsmarthinq');
        }
        return $homes;
    }

    function get_user_number(){
        return $this->user_number;
    }
/*
    function get_user_number(){
        $url = $this->oauth2_backend_url . "/users/profile";
        debmes($url, 'lgsmarthinq');

        $access_token = $this->get_access_token();
        $headers = array(
            #'Authorization: Bearer '.$access_token,
            'Authorization: Bearer a5ba1fb9530b897c86d4b77704622ba0a6f724c0fedab798ce85c51a715818516293aaf9eb677bd631eed4b877aa388b',
            'Accept: application/json',
            #'x-lge-oauth-date: ' . $this->oauth2_datetime(),
            'x-lge-oauth-signature: ',
            'x-lge-oauth-date: ',
            'X-Requested-With: com.lgeha.nuts',
            "x-lge-appkey: LGAO221A02",
            'X-Device-Type: M01',
            'X-Device-Platform:	ADR',
            'X-Application-Key: '.$this->OAUTH_CLIENT_KEY,
            'lgemp-x-app-key: '.$this->OAUTH_CLIENT_KEY,
            'X-Lge-Svccode: '. $this->SVC_CODE,
            'Pragma: no-cache',
            'Cache-Control: no-cache',
            'Content-Type: application/x-www-form-urlencoded',
        );
        #$date = 'Tue, 28 Apr 2020 08:35:47 +0000';#$this->oauth2_datetime();
        $date = $this->oauth2_datetime();
        $signature = $this->signature($url, $date);
        $headers = array(
            #'x-lge-oauth-signature: +gxRvBEtIGaABnrZ32xkE11saWk=',
            #'x-lge-oauth-date: Tue, 28 Apr 2020 08:35:47 +0000',
            'x-lge-oauth-signature: '.$signature,
            'x-lge-oauth-date: '. $date,
            'Authorization: Bearer a5ba1fb9530b897c86d4b77704622ba0a6f724c0fedab798ce85c51a715818516293aaf9eb677bd631eed4b877aa388b',
            'X-Device-Type: M01',
            'X-Device-Platform: ADR',
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
            'X-Lge-Svccode: SVC202',
            'X-Application-Key: LGAO221A02',
            'lgemp-x-app-key: LGAO221A02',
            'User-Agent: Dalvik/2.1.0 (Linux; U; Android 5.1; M3s Build/LMY47I)',
            'Host: ru.lgeapi.com',
            'Connection: Keep-Alive',
            'Accept-Encoding: gzip',
            'Pragma: no-cache',
            'Cache-Control: no-cache',
        );
        debmes($headers, 'lgsmarthinq');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        #curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        #curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        $response = curl_exec($ch);
        #debmes($response, 'lgsmarthinq');
        curl_close($ch);
        $json = json_decode($response);
        debmes($json, 'lgsmarthinq');
        if ($json->error) {
            debmes("Can not get access token: \n" .
                "headers:\n" . print_r($headers, 1) .
                "\nParams: \"grant_type=refresh_token&refresh_token=$refresh_token\"\n" .
                "\nresponse:\n" . $response,
                'lgsmarthinq');
        }
        $result = $json->access_token;
        debmes($result, 'lgsmarthinq');
        debmes($result);
    }
*/
    function signature($url, $date){
        $message = $url."\n".$date;
        $secret = $this->OAUTH_SECRET_KEY;
        $secret_bytes = $secret;
        $message_bytes = $message;
        $result = hash_hmac('sha1', $message_bytes, $secret_bytes, true);
        $result = base64_encode($result);
        debmes($result, 'lgsmarthinq');
        return $result;
    }


    function set_api_property($property, $value)
    {
        $this->$property = $value;
        #debmes("SEt api property '$property' => ".$this->$property, 'lgsmarthinq');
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
        debmes($result, 'lgsmarthinq');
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
            #debmes("Data: ".$send_data,'lgsmarthinq');
            $data['data'] = $send_data;
        }

        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        #print_r($response);
        #echo "\n";
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000') {
            $result = $response;
            if (($result->format ?? Null) == 'B64') {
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
            $this->monitor_result($device->deviceId);
            $result = $this->send_command($device, $category, $command, $value, $params, $raw_data);
            $this->monitor_stop($device->deviceId);
        } else {
            debmes('Can not start monitor', 'lgsmarthinq');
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
            debmes("start_smart_mode: нет режима '$mode' или его действия в конфиге модели", 'lgsmarthinq');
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
        $encoded = $this->read_device_bytes($device);
        if ($encoded === Null) {
            debmes("resume_program: нет данных мониторинга устройства deviceId='$device->deviceId'", 'lgsmarthinq');
            return Null;
        }
        $state = $this->decode_data($device, $encoded);
        if (($state['State'] ?? Null) !== self::STATE_PAUSE) {
            debmes("resume_program: устройство не на паузе (State=" . ($state['State'] ?? '?') . "), продолжение не отправляется", 'lgsmarthinq');
            return Null;
        }
        $config = $this->get_device_configuration($device);
        $template = $config->ControlWifi->action->OperationStart->data ?? '';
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
                    if ($bit->value == 'InitialBit') {
                        $values[$slot] &= ~(1 << $bit->startbit);
                    }
                }
            }
        }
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
            debmes("download_smart_course: нет умного курса '$id' в конфиге модели", 'lgsmarthinq');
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
        $response = $this->lgedm_post($this->api_devices_root . "/washer/courseUpdate", $request, Null, 'lgedmRoot');
        if (($response->returnCd ?? Null) != '0000') {
            debmes("download_smart_course: courseUpdate вернул " . ($response->returnCd ?? 'пустой ответ'), 'lgsmarthinq');
            return false;
        }
        $work_id = $response->workId ?? '';
        if ($work_id === '') {
            debmes("download_smart_course: в ответе нет workId, жду 5 с без проверки", 'lgsmarthinq');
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
                debmes("wait_work: задача $work_id завершилась со статусом $status", 'lgsmarthinq');
                return false;
            }
            $this->pause(1);
        }
        debmes("wait_work: задача $work_id не завершилась за $timeout с", 'lgsmarthinq');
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
        #debmes($response, 'lgsmarthinq');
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

        #debmes($data, 'lgsmarthinq');
        $response = $this->lgedm_post($url, $data, Null, 'lgedmRoot');
        $code = $response->returnCd ?? Null;
        $result = Null;
        if ($code == '0000') {
            $result = $response;
        }
        #debmes($response, 'lgsmarthinq');
        return $data;
    }

    function gen_custom_course($device, $params)
    { # course = 3 is 'My programm'
        $values = $this->build_course_params($device, $device->Course, $params);
        $data = $this->pack_course($device, $values ?? (array)$params);
        if (!$data) {
            debmes('can not create custom programm', 'lgsmarthinq');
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
        if (file_put_contents($tmp, $content) === false || !rename($tmp, $filename)) {
            @unlink($tmp);
            debmes("не удалось записать $filename", 'lgsmarthinq');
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
            debmes("localization: не удалось скачать языковой пакет deviceType=" . $device->deviceType, 'lgsmarthinq');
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
            debmes("localization: скачан не весь языковой пакет deviceType=" . $device->deviceType . ", файл не записан", 'lgsmarthinq');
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
            debmes("make_programm: No course = $course", 'lgsmarthinq');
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
        #debmes($template, 'lgsmarthinq');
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