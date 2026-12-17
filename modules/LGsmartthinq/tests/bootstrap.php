<?php
# Заглушки окружения Majordomo и сети, чтобы гонять код модуля без сервера и без LG.

error_reporting(E_ALL);
ini_set('display_errors', '1');

define('MODULE_DIR', dirname(__DIR__));   # modules/LGsmartthinq
define('ROOT_DIR', dirname(__DIR__, 3));   # корень репозитория (он же корень Majordomo)
define('DIR_MODULES', ROOT_DIR . '/modules');

$GLOBALS['TEST_LOG'] = array();      # debmes
$GLOBALS['TEST_DB'] = array();       # таблицы: имя => [id => строка]
$GLOBALS['TEST_VARS'] = array();     # gg/sg
$GLOBALS['TEST_METHODS'] = array();  # callMethodSafe

function debmes($message, $category = null)
{
    $GLOBALS['TEST_LOG'][] = is_scalar($message) ? (string)$message : json_encode($message);
}

function DBSafe($value)
{
    return addslashes($value);
}

function gg($name)
{
    return $GLOBALS['TEST_VARS'][$name] ?? null;
}

function sg($name, $value)
{
    $GLOBALS['TEST_VARS'][$name] = $value;
}

function callMethodSafe($name, $params = array())
{
    $GLOBALS['TEST_METHODS'][] = array($name, $params);
}

function test_db_reset()
{
    $GLOBALS['TEST_DB'] = array('lgsmarthinq_values' => array(), 'lgsmarthinq_devices' => array(), 'lgsmarthinq' => array());
}

function test_db_where($sql)
{
    if (!preg_match('/FROM\s+(\w+)(?:\s+WHERE\s+(.*?))?(?:\s+ORDER BY.*)?$/is', $sql, $m)) {
        throw new Exception("SQL не поддержан заглушкой: $sql");
    }
    $rows = $GLOBALS['TEST_DB'][$m[1]] ?? array();
    foreach (preg_split('/\s+AND\s+/i', $m[2] ?? '') as $cond) {
        if ($cond === '') {
            continue;
        }
        if (!preg_match("/^(\w+)\s*(=|LIKE)\s*'?([^']*)'?$/i", trim($cond), $c)) {
            throw new Exception("условие не поддержано заглушкой: $cond");
        }
        $rows = array_filter($rows, function ($row) use ($c) {
            return (string)($row[$c[1]] ?? '') === $c[3];
        });
    }
    return array_values($rows);
}

function SQLSelect($sql)
{
    return test_db_where($sql);
}

function SQLSelectOne($sql)
{
    $rows = test_db_where($sql);
    return $rows ? $rows[0] : false;
}

function SQLInsert($table, $row)
{
    $defaults = array(
        'lgsmarthinq_values' => array('TITLE' => '', 'VALUE' => '', 'DEVICE_ID' => 0, 'LINKED_OBJECT' => '', 'LINKED_PROPERTY' => '', 'LINKED_METHOD' => '', 'UPDATED' => null),
        'lgsmarthinq_devices' => array('DEVICE_ID' => '', 'MAC' => '', 'IMAGE' => '', 'TITLE' => '', 'LINKED_OBJECT' => '', 'LINKED_PROPERTY' => '', 'LINKED_METHOD' => '', 'UPDATED' => null),
    ); # как в настоящей таблице: неуказанные колонки получают значения по умолчанию
    $row = array_merge($defaults[$table] ?? array(), $row);
    $id = ($GLOBALS['TEST_DB'][$table] ? max(array_keys($GLOBALS['TEST_DB'][$table])) : 0) + 1; # как AUTO_INCREMENT: номера удалённых строк не переиспользуются
    $row['ID'] = $id;
    $GLOBALS['TEST_DB'][$table][$id] = $row;
    return $id;
}

function SQLUpdate($table, $row)
{
    # MySQL в строгом режиме отвергает неверные даты целиком (так упал прод: UPDATED='00-00-00 ::00')
    if (isset($row['UPDATED']) && !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['UPDATED'])) {
        throw new Exception("1292: Incorrect datetime value: '" . $row['UPDATED'] . "' for column UPDATED");
    }
    $GLOBALS['TEST_DB'][$table][$row['ID']] = $row;
}

function SQLExec($sql)
{
    if (preg_match('/^\s*DELETE\s+(FROM\s+\w+\s+WHERE\s+.*)$/is', $sql, $m)) {
        preg_match('/FROM\s+(\w+)/i', $m[1], $t);
        foreach (test_db_where('SELECT * ' . $m[1]) as $row) {
            unset($GLOBALS['TEST_DB'][$t[1]][$row['ID']]);
        }
    }
}

# запрос формы и вспомогательные функции фреймворка, которые использует lgsmarthinq_devices_edit.inc.php
$GLOBALS['TEST_POST'] = array();

function gr($name)
{
    return $GLOBALS['TEST_POST'][$name] ?? '';
}

function toDBDate($date)
{
    return $date ? implode('-', array_reverse(explode('/', $date))) : '00-00-00'; # как настоящая: пустое -> '00-00-00'
}

function fromDBDate($date)
{
    return implode('/', array_reverse(explode('-', $date)));
}

function outHash($rec, &$out)
{
    foreach ((array)$rec as $key => $value) {
        $out[$key] = $value;
    }
}

function addLinkedProperty($object, $property, $name)
{
}

function removeLinkedProperty($object, $property, $name)
{
}

class RedirectSignal extends Exception
{
}

class module
{
    public $config = array();
    public $name = 'LGsmartthinq';
    public $title;
    public $module_category;
    public $owner;
    public $mode = '';
    public $tab = '';
    public $view_mode = '';
    public $data_source = '';
    public $id = '';
    public $edit_mode = '';
    public $action = '';
    public $result = '';
    public $data = array();

    public $stored_config = null; # то, что getConfig() "прочитает из БД" (карточка устройства вызывает методы с пустым config)

    function getConfig()
    {
        if ($this->stored_config !== null) {
            $this->config = $this->stored_config;
        }
        return $this->config;
    }

    public $saved = 0;
    public $redirected = null;

    function saveConfig()
    {
        $this->saved++;
    }

    function checkInstalled()
    {
    }

    function redirect($url)
    {
        $this->redirected = $url;
        throw new RedirectSignal($url); # настоящий redirect завершает скрипт
    }
}

require ROOT_DIR . '/modules/LGsmartthinq/LGsmartthinq.class.php'; # подключает LGAPI.php
require ROOT_DIR . '/modules/LGsmartthinq/LGHelp.php';

/**
 * LGAPI без сети. Ответы задаются так:
 *   $api->routes['rtiControl'] = array(ответ1, ответ2, ...)  - по очереди, последний повторяется
 * ключ - последний сегмент URL. Ответ - массив (становится объектом lgedmRoot / result).
 */
class TestAPI extends LGAPI
{
    public $routes = array();
    public $requests = array();   # [сегмент, тело запроса (массив)]
    public $pauses = array();
    public $http = array();       # url => строка для http_get
    public $http_calls = array();
    public $config_file = 'modules/LGsmartthinq/docs/LGAPI_configuration_201.json';
    public $real_config = false;  # true - использовать настоящий get_device_configuration (кеш на диске)

    function pause($seconds)
    {
        $this->pauses[] = $seconds;
    }

    function check_gateway()
    {
    }

    function get_device_configuration($device)
    {
        if ($this->real_config) {
            return parent::get_device_configuration($device);
        }
        return json_decode(preg_replace('/^\x{feff}/u', '', file_get_contents(ROOT_DIR . '/' . $this->config_file)));
    }

    function http_get($url)
    {
        $this->http_calls[] = $url;
        return $this->http[$url] ?? false;
    }

    function http_request($method, $url, $headers, $body)
    {
        $segment = basename(parse_url($url, PHP_URL_PATH));
        $decoded = json_decode($body, true);
        $this->requests[] = array($segment, $decoded['lgedmRoot'] ?? ($decoded['result'] ?? $decoded));
        $queue = &$this->routes[$segment];
        if (!$queue) {
            return json_encode(array('lgedmRoot' => array('returnCd' => '0000'), 'result' => array('returnCd' => '0000')));
        }
        $reply = count($queue) > 1 ? array_shift($queue) : $queue[0];
        if (isset($reply['_raw'])) {
            return json_encode($reply['_raw']); # ответ целиком (ThinQ2: resultCode/result)
        }
        return json_encode(array('lgedmRoot' => $reply));
    }

    # рассчитать данные мониторинга: байты State(0) и Standby(27) в base64
    static function state_bytes($state, $standby)
    {
        $bytes = array_fill(0, 28, 0);
        $bytes[0] = $state;
        $bytes[27] = $standby;
        return base64_encode(call_user_func_array('pack', array_merge(array('C*'), $bytes)));
    }

    # данные мониторинга с заданными байтами (индекс => значение), base64
    static function bytes_from($map, $length = 28)
    {
        $bytes = array_fill(0, $length, 0);
        foreach ($map as $index => $value) {
            $bytes[$index] = $value;
        }
        return base64_encode(call_user_func_array('pack', array_merge(array('C*'), $bytes)));
    }

    function requests_to($segment)
    {
        return array_values(array_filter($this->requests, function ($r) use ($segment) {
            return $r[0] === $segment;
        }));
    }
}

/** TestAPI с настоящей проверкой шлюза LG (check_gateway), сеть по-прежнему подменена */
class RealGatewayAPI extends TestAPI
{
    function check_gateway()
    {
        LGAPI::check_gateway();
    }

    function gateway_requests()
    {
        return count($this->requests_to('gateway-uri'));
    }
}

function gateway_reply($thinq1 = 'https://t1/api')
{
    return array('_raw' => array('resultCode' => '0000', 'result' => array('empUri' => 'https://emp', 'thinq1Uri' => $thinq1,
        'thinq2Uri' => 'https://t2/', 'uris' => array('empOauthBaseUri' => 'https://oauth/'))));
}

function gateway_cache_cleanup()
{
    foreach (glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_*.json*') as $file) {
        unlink($file);
    }
}

function test_device($extra = array())
{
    $device = new stdClass;
    $device->deviceId = 'DEV1';
    $device->deviceType = '201';
    foreach ($extra as $k => $v) {
        $device->$k = $v;
    }
    return $device;
}

function test_module($api = null, $debug = false)
{
    test_db_reset();
    $GLOBALS['TEST_METHODS'] = array();
    $module = new LGsmartthinq();
    $module->config = array('API_REFRESH_PERIOD' => 60, 'API_ACCESS_TOKEN' => 'a', 'API_REFRESH_TOKEN' => 'r',
        'API_USER_NUMBER' => 'u', 'API_COUNTRY' => 'RU', 'API_LANGUAGE' => 'ru-RU', 'API_DEBUG' => $debug ? 1 : 0);
    $module->api = $api ?: new TestAPI('RU', 'ru-RU');
    return $module;
}

# запись устройства в БД вместе с его значениями (как их хранит опрос)
function test_seed_device($values = array(), $row = array())
{
    $id = SQLInsert('lgsmarthinq_devices', array_merge(array('DEVICE_ID' => 'DEV1', 'MAC' => '', 'TITLE' => 'Стиралка'), $row));
    foreach (array_merge(array('deviceId' => 'DEV1', 'deviceType' => '201', 'modelJsonUrl' => ''), $values) as $title => $value) {
        SQLInsert('lgsmarthinq_values', array('TITLE' => $title, 'VALUE' => $value, 'DEVICE_ID' => $id));
    }
    return $id;
}
