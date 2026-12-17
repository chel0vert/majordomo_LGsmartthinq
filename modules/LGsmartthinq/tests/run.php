<?php
# Запуск: php modules/LGsmartthinq/tests/run.php [подстрока имени теста]
# Без зависимостей (PHPUnit не нужен). Любое предупреждение/deprecated PHP считается падением теста.

require __DIR__ . '/bootstrap.php';

set_error_handler(function ($errno, $message, $file, $line) {
    if (!(error_reporting() & $errno)) {
        return false;
    }
    throw new ErrorException($message, 0, $errno, $file, $line);
});

$TESTS = array();
function test($name, $fn)
{
    $GLOBALS['TESTS'][$name] = $fn;
}

function check($condition, $message)
{
    if (!$condition) {
        throw new Exception($message);
    }
}

function same($actual, $expected, $message)
{
    if ($actual !== $expected) {
        throw new Exception($message . "\n    ожидалось: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n    получено:  " . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function bytes($b64)
{
    return $b64 === null || $b64 === '' ? $b64 : array_values(unpack('C*', base64_decode($b64)));
}

function monitor_ok($api, $state = 0, $standby = 0)
{
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['rtiResult'] = array(array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes($state, $standby))));
}

function control_calls($api)
{
    $calls = array();
    foreach ($api->requests_to('rtiControl') as $r) {
        $calls[] = array($r[1]['value'], isset($r[1]['data']) && $r[1]['data'] !== '' ? bytes($r[1]['data']) : null);
    }
    return $calls;
}

function segments($api)
{
    return array_map(function ($r) {
        return $r[0];
    }, $api->requests);
}

# ------------------------------------------------------------ данные курсов по шаблону

test('build_course_params: обычные курсы и флаги курса -> Option1', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $dev = test_device();
    same(bytes($api->make_start_programm($dev, 7, null)), array(7, 3, 7, 4, 1, 0, 0, 0, 0, 0, 3, 0, 0, 0), 'курс 7');
    same(bytes($api->make_start_programm($dev, 6, null)), array(6, 3, 7, 6, 1, 0, 0, 0, 0, 64, 3, 0, 0, 0), 'курс 6: PreWash=1 -> бит 6');
    same(bytes($api->make_start_programm($dev, 10, null)), array(10, 3, 255, 6, 1, 0, 0, 0, 0, 128, 3, 0, 0, 0), 'курс 10: Steam=1 -> бит 7');
});

test('build_course_params: умный курс - Course=базовый, SmartCourse=id', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $dev = test_device();
    same(bytes($api->make_start_programm($dev, 75, null)), array(27, 3, 5, 4, 1, 0, 0, 0, 0, 0, 3, 0, 75, 0), 'Wool');
    same(bytes($api->make_start_programm($dev, 51, null)), array(17, 3, 7, 6, 1, 0, 0, 0, 0, 80, 3, 0, 51, 0), 'Baby: PreWash+MedicRinse');
});

test('build_course_params: явные параметры и неизвестный курс', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $dev = test_device();
    same(bytes($api->make_start_programm($dev, 75, array('Course' => 75, 'SmartCourse' => 0, 'SpinSpeed' => 9))),
        array(27, 3, 9, 4, 1, 0, 0, 0, 0, 0, 3, 0, 75, 0), 'Course/SmartCourse из params игнорируются, SpinSpeed переопределён');
    same(bytes($api->make_start_programm($dev, 7, array('Option1' => 3)))[9], 3, 'Option1 байтом');
    same(bytes($api->make_start_programm($dev, 7, array('Steam' => 1, 'TurboWash' => 1)))[9], 129, 'флаги по именам');
    same(bytes($api->make_start_programm($dev, 7, array('Option2' => 0)))[10], 0, 'явный Option2=0');
    same($api->make_start_programm($dev, 7, array('Reserve_Time_H' => 5, 'Reserve_Time_M' => 30)) !== null, true, 'отложенный старт собирается');
    same($api->make_start_programm($dev, 99, null), null, 'неизвестный курс');
});

test('start_smart_mode: данные берутся из ControlWifi по SmartMode', function () {
    $api = new TestAPI('RU', 'ru-RU');
    monitor_ok($api);
    $api->start_smart_mode(test_device());
    same(control_calls($api), array(array('Start', array(1, 3, 255, 4, 1, 0, 0, 0, 0, 0, 1, 0, 0, 0))), 'MODE020Start');
    $api->requests = array();
    same($api->start_smart_mode(test_device(), 'NOPE'), null, 'нет режима');
    same(count($api->requests), 0, 'неизвестный режим ничего не отправляет');
});

# ------------------------------------------------------------ шлюз LG: не ходить за адресами перед каждым запросом

function gateway_api($cleanup = true)
{
    if ($cleanup) {
        gateway_cache_cleanup();
    }
    $api = new RealGatewayAPI('RU', 'ru-RU');
    $api->routes['gateway-uri'] = array(gateway_reply());
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['rtiResult'] = array(array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(0, 0))));
    $api->routes['rtiControl'] = array(array('returnCd' => '0000'));
    return $api;
}

test('шлюз: на опрос и на start_wash уходит один запрос к шлюзу (а не по одному перед каждым вызовом API)', function () {
    try {
        $api = gateway_api();
        $api->read_device_state(test_device());
        same($api->gateway_requests(), 1, 'опрос: monitor start/result/stop - один запрос к шлюзу');
        $api->read_device_state(test_device());
        same($api->gateway_requests(), 1, 'повторный опрос в том же процессе - без запросов к шлюзу');

        $module = test_module(gateway_api());
        $id = test_seed_device();
        $module->start_wash($id, 7);
        same($module->api->gateway_requests(), 1, 'start_wash: один запрос к шлюзу (раньше было 11 из 22)');
        check(count($module->api->requests) <= 14, 'всего запросов: ' . count($module->api->requests));
    } finally {
        gateway_cache_cleanup();
    }
});

test('шлюз: суточный файловый кеш общий для процессов, учитывает страну и язык, устаревший обновляется', function () {
    try {
        $first = gateway_api();
        $first->check_gateway();
        same($first->gateway_requests(), 1, 'холодный кеш - запрос');
        $files = glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_*.json');
        same(count($files), 1, 'файл кеша создан');
        same(basename($files[0]), 'LGAPI_gateway_RU_ru-RU.json', 'ключ - страна и язык');

        $second = gateway_api(false); # новый процесс (страница админки) при свежем кеше
        $second->check_gateway();
        same($second->gateway_requests(), 0, 'свежий кеш - открытие страницы без запроса к LG');
        check(strpos($second->oauth_url(), 'https://emp/spx/login/signIn?') === 0, 'адреса применены из кеша: ' . $second->oauth_url());

        $other = gateway_api(false);
        $other->set_api_property('country', 'DE');
        $other->set_api_property('language', 'de-DE');
        $other->check_gateway();
        same($other->gateway_requests(), 1, 'другая страна - свой запрос и свой файл');
        same(count(glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_*.json')), 2, 'два файла кеша');

        $switch = gateway_api(false);
        $switch->check_gateway();
        $switch->set_api_property('country', 'DE');
        $switch->set_api_property('language', 'de-DE');
        $switch->check_gateway();
        same($switch->gateway_requests(), 0, 'смена страны сбросила адреса и они взяты из кеша новой страны (файл уже есть)');

        touch(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_RU_ru-RU.json', time() - 2 * 86400);
        $stale = gateway_api(false);
        $stale->routes['gateway-uri'] = array(gateway_reply('https://t1/new'));
        $stale->check_gateway();
        same($stale->gateway_requests(), 1, 'устаревший кеш обновляется');
        same(json_decode(file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_RU_ru-RU.json'), true)['thinq1Uri'], 'https://t1/new', 'новые адреса записаны');
    } finally {
        gateway_cache_cleanup();
    }
});

test('шлюз: при сбое две попытки, пауза до повторного обращения, битый ответ и кеш не принимаются', function () {
    try {
        $api = gateway_api();
        $api->routes['gateway-uri'] = array(array('_raw' => array('resultCode' => '9999')));
        $api->check_gateway();
        same($api->gateway_requests(), 2, 'две попытки вместо десяти');
        $api->check_gateway();
        $api->read_device_state(test_device());
        same($api->gateway_requests(), 2, 'следующие вызовы API не долбят недоступный шлюз (пауза 60 с)');
        same(glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_*.json'), array(), 'неудача не кешируется');

        $api = gateway_api();
        $api->routes['gateway-uri'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array('empUri' => 'https://emp/'))));
        $api->check_gateway();
        same(glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_*.json'), array(), 'ответ без адресов сервисов не кешируется');

        file_put_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_RU_ru-RU.json', '{ мусор');
        $api = gateway_api(false);
        $api->check_gateway();
        same($api->gateway_requests(), 1, 'битый файл кеша - идём в сеть');
        check(is_array(json_decode(file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_gateway_RU_ru-RU.json'), true)), 'и файл перезаписан корректно');
    } finally {
        gateway_cache_cleanup();
    }
});

test('сеть: у curl есть таймауты (недоступный сервер не должен подвешивать страницу и демон)', function () {
    $source = file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI.php');
    foreach (array('http_request', 'http_get') as $function) {
        $start = strpos($source, "function $function(");
        $body = substr($source, $start, strpos($source, "\n    }\n", $start) - $start);
        check(strpos($body, 'CURLOPT_TIMEOUT') !== false, "$function: нет CURLOPT_TIMEOUT");
    }
    check(strpos($source, 'CURLOPT_CONNECTTIMEOUT') !== false, 'нет CURLOPT_CONNECTTIMEOUT в http_request');
});

# ------------------------------------------------------------ вкладка "Описание работы": заранее собранный кеш, выдача без генерации

function help_cache_files()
{
    return glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_help_*.json');
}

test('справка: HTML собирается один раз на тип, дальше выдаётся из файла-кеша без разбора конфигурации', function () {
    $before = LGHelp::$builds;
    same(LGHelp::ensure_cache('201'), true, 'кеш создан');
    same(LGHelp::$builds, $before + 1, 'одна сборка');
    same(count(help_cache_files()), 1, 'файл кеша');
    for ($i = 0; $i < 5; $i++) {
        LGHelp::render_cached(7, '201');
        LGHelp::page(7, 'Стиралка', '201');
        LGHelp::course_options('201');
        LGHelp::has_smart_mode('201');
        LGHelp::ensure_cache('201');
    }
    same(LGHelp::$builds, $before + 1, 'при свежем кеше ничего не пересобирается (ни render_cached, ни page, ни карточка)');
    same(LGHelp::render_cached(7, '201'), LGHelp::render(7, '201'), 'кеш даёт тот же HTML, что и прямая сборка');
    same(LGHelp::ensure_cache('12345'), false, 'для неизвестного типа кеша нет');
    same(LGHelp::ensure_cache('../x'), false, 'небезопасный тип');
    same(count(help_cache_files()), 1, 'лишних файлов нет');
});

test('справка: кеш пересобирается, когда источник новее (пакет локализации) или файл повреждён', function () {
    LGHelp::ensure_cache('201');
    $cache = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_help_201.json';
    touch($cache, time() - 3 * 86400); # кеш старше конфигурации и словаря
    $before = LGHelp::$builds;
    LGHelp::ensure_cache('201');
    same(LGHelp::$builds, $before + 1, 'устаревший по времени кеш пересобран');
    LGHelp::ensure_cache('201');
    same(LGHelp::$builds, $before + 1, 'и снова считается свежим');

    $pack = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_localization_201.json';
    check(!file_exists($pack), 'локального пакета в репозитории быть не должно');
    sleep(1); # mtime файлов - секунды
    file_put_contents($pack, json_encode(array('_language' => 'ru-RU', 'pack' => array('@WM_WW_FL_TITAN2_COURSE_MIX_W' => 'Микс из нового пакета')), JSON_UNESCAPED_UNICODE));
    try {
        check(strpos(LGHelp::render_cached(7, '201'), 'Микс из нового пакета') !== false, 'новый пакет локализации сразу попал в справку');
        same(LGHelp::$builds, $before + 2, 'сборка по факту появления более нового пакета');
    } finally {
        unlink($pack);
    }
    file_put_contents($cache, '{ мусор');
    $builds = LGHelp::$builds;
    check(strpos(LGHelp::render_cached(7, '201'), '>7 — Смешанные ткани<') !== false, 'после порчи файла справка собирается заново');
    same(LGHelp::$builds, $builds + 1, 'и кеш восстановлен');
    check(is_array(json_decode(file_get_contents($cache), true)), 'файл кеша снова корректен');
});

test('справка: страница целиком (заголовок, вкладки, общая часть, справка) без шаблонизатора', function () {
    $page = LGHelp::page(7, 'Стиралка <b>', '201');
    check(strpos($page, '<h4>Стиралка &lt;b&gt;</h4>') === 0, 'заголовок с экранированием');
    check(strpos($page, 'tab=help">Описание работы</a></li></ul>') !== false && strpos($page, '<li class="active"><a href="?data_source=lgsmarthinq_devices&amp;view_mode=edit_lgsmarthinq_devices&amp;id=7&amp;tab=help"') !== false, 'вкладки карточки, активна "Описание работы"');
    check(strpos($page, 'ID этого устройства') !== false && strpos($page, '<b>&laquo;7&raquo;</b>') !== false, 'общая часть шаблона с id устройства');
    check(strpos($page, '>7 — Смешанные ткани<') !== false, 'справка по модели');
    check(strpos($page, 'start_wash&quot;, array(7, 1)') !== false, 'id устройства в примерах вызова');
    check(strpos($page, LGHelp::TOKEN) === false, 'служебный токен id не остался');
    check(strpos($page, '[#') === false && strpos($page, '<#') === false, 'не осталось тегов шаблонизатора');
    check(strpos(LGHelp::page(7, '', '12345'), 'нет корректного файла') !== false, 'нет конфигурации - предупреждение внутри страницы');
});

test('вкладка: run() отдаёт готовую справку без admin() (нет запросов к LG) и без шаблонизатора', function () {
    LGHelp::ensure_cache('201'); # как после цикла демона
    $module = test_module();
    $id = test_seed_device(array(), array('TITLE' => 'Моя стиралка'));
    $module->view_mode = 'edit_lgsmarthinq_devices';
    $module->tab = 'help';
    $module->id = (string)$id;
    $builds = LGHelp::$builds;
    $module->run(); # без обхода это упало бы на отсутствующем классе parser
    check(strpos($module->result, 'Моя стиралка') !== false && strpos($module->result, '>7 — Смешанные ткани<') !== false, 'в результате вкладка целиком');
    same(count($module->api->requests), 0, 'ни одного запроса к LG: admin() и check_gateway не вызывались');
    same(LGHelp::$builds, $builds, 'справка не собиралась при открытии вкладки');

    foreach (array(array('', (string)$id), array('help', '99999'), array('data', (string)$id), array('help', '')) as $case) {
        $module->tab = $case[0];
        $module->id = $case[1];
        same($module->help_page_if_requested(), null, "tab='{$case[0]}', id='{$case[1]}': обычный путь через шаблон");
    }
});

test('демон: справка собирается заранее в processCycle (один раз на тип), а не при открытии вкладки', function () {
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('A'), api_device('B'));
    $module = test_module($api, true);
    $builds = LGHelp::$builds;
    $module->processCycle();
    same(LGHelp::$builds, $builds + 1, 'два устройства одного типа - одна сборка');
    same(count(help_cache_files()), 1, 'файл кеша создан демоном');
    $module->processCycle();
    same(LGHelp::$builds, $builds + 1, 'следующие циклы не пересобирают');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'кеш для типа 201 собран за') !== false, 'в режиме отладки сборка записана в лог');

    $unknown = test_device(array('deviceType' => '12345', 'deviceId' => 'Z', 'deviceState' => 'D'));
    $module = test_module($api);
    $module->refresh_help_cache($unknown); # нет конфигурации для типа: тихо, без исключений
    same(count(help_cache_files()), 1, 'для неизвестного типа ничего не создаётся');
});

test('справка: файлы кеша не попадают в git', function () {
    $ignore = file_get_contents(ROOT_DIR . '/.gitignore');
    check(strpos($ignore, 'modules/LGsmartthinq/LGAPI_help_*.json') !== false, 'LGAPI_help_*.json в .gitignore');
});

# ------------------------------------------------------------ разбор данных мониторинга

function decode_bytes($api, $set)
{
    $bytes = array_fill(0, 28, 0);
    foreach ($set as $index => $value) {
        $bytes[$index] = $value;
    }
    return $api->decode_data(test_device(), base64_encode(call_user_func_array('pack', array_merge(array('C*'), $bytes))));
}

test('decode_data: флаги Option1/Option2 берутся из байта, ChildLock определяется', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $r = decode_bytes($api, array(15 => 128, 14 => 65)); # раньше: ord("128") = код символа "1"
    same($r['ChildLock'], '@CP_ON_EN_W', 'Option2=128 -> ChildLock включён');
    same($r['RemoteStart'], '@CP_OFF_EN_W', 'RemoteStart выключен');
    same($r['TurboWash'], '@CP_ON_EN_W', 'Option1=65 -> TurboWash (бит 0)');
    same($r['PreWash'], '@CP_ON_EN_W', 'Option1=65 -> PreWash (бит 6)');
    same($r['Steam'], '@CP_OFF_EN_W', 'Steam выключен');
    same($r['Option1'], '65', 'само поле хранит байт');
    same($r['Option2'], '128', 'и Option2 тоже');
    $r = decode_bytes($api, array(15 => 3));
    same(array($r['InitialBit'], $r['RemoteStart'], $r['ChildLock']), array(1, '@CP_ON_EN_W', '@CP_OFF_EN_W'), 'Option2=3: InitialBit(без Enum) и RemoteStart');
});

test('decode_data: состояния, курсы и неизвестные значения без предупреждений', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $r = decode_bytes($api, array(0 => 6, 5 => 7, 20 => 75, 27 => 1, 8 => 255)); # любое предупреждение PHP = падение теста
    same($r['State'], '@WM_STATE_RUNNING_W', 'State');
    same($r['Course'], '@WM_WW_FL_TITAN2_COURSE_MIX_W', 'Course - имя из списка');
    same($r['SmartCourse'], '@WM_WW_FL_SMARTCOURSE_WOOL_W', 'SmartCourse - имя из списка');
    same($r['Standby'], '@CP_ON_EN_W', 'Standby');
    same($r['SpinSpeed'], '@WM_TITAN2_OPTION_SPIN_MAX_W', 'SpinSpeed=255');
    $r = decode_bytes($api, array()); # курс 0 и умный курс 0 есть при каждом обычном опросе
    same($r['SmartCourse'], '0', 'SmartCourse=0 (нет в списке)');
    same($r['DryLevel'], '0', 'поле без описания Value отдаётся как есть');
    $r = decode_bytes($api, array(5 => 200, 8 => 99));
    same(array($r['Course'], $r['SpinSpeed']), array('200', '99'), 'неизвестные коды - как есть');
});

# ------------------------------------------------------------ коды ответов и повторы

test('lgedm_post: 0009 и 0011 не повторяются, обычная ошибка - 10 раз', function () {
    foreach (array('0009', '0011') as $code) {
        $api = new TestAPI('RU', 'ru-RU');
        $api->routes['rtiControl'] = array(array('returnCd' => $code));
        $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot');
        same(count($api->requests_to('rtiControl')), 1, "$code: одна попытка");
        same($api->get_last_error_code(), $code, "$code: код запомнен");
        check(strlen($api->get_last_error_message()) > 10, "$code: есть описание");
    }
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['rtiControl'] = array(array('returnCd' => '0777'));
    $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot');
    same(count($api->requests_to('rtiControl')), 10, 'неизвестный код - 10 попыток');
    same($api->get_last_error_message(), 'неизвестный код ответа LG API', 'описание неизвестного кода');
});

test('команды управления не повторяются после 0111/9999 (повтор = лишняя команда машинке и двойной сигнал)', function () {
    foreach (array(array('returnCd' => '0111'), array('_raw' => '<lgedmRoot><returnCd>9999</returnCd></lgedmRoot>'), array('returnCd' => '0100')) as $reply) {
        $api = new TestAPI('RU', 'ru-RU');
        $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
        $api->routes['rtiControl'] = array($reply);
        $api->start_command(test_device(), 'Control', 'Operation', 'Stop', null);
        same(count($api->requests_to('rtiControl')), 1, 'Stop отправлен один раз: ' . json_encode($reply));
    }
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['rtiControl'] = array(array('returnCd' => '0111'));
    $result = $api->send_command(test_device(), 'Control', 'Operation', 'Stop');
    same($result->returnCd ?? null, '0111', '0111: команда доставлена, ответ возвращается (не Null)');
});

test('lgedm_post: успех сбрасывает ошибку, 0106 запоминается, ответ без кодов не даёт warning', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['rtiControl'] = array(array('returnCd' => '0009'));
    $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot');
    $api->routes['rtiControl'] = array(array('returnCd' => '0000'));
    $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot');
    same($api->get_last_error_code(), null, '0000 сбрасывает ошибку');
    same($api->get_api_error(), null, 'и set_api_error(null)');
    $api->routes['rtiControl'] = array(array('returnCd' => '0106'));
    $api->requests = array();
    $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot');
    same(count($api->requests), 1, '0106 - успех, без повторов');
    same($api->get_last_error_code(), '0106', '0106 запомнен для вызывающего');
    $api->routes['rtiControl'] = array(array('_raw' => array()));
    $api->requests = array();
    $api->lgedm_post('https://x/rti/rtiControl', array(), null, 'lgedmRoot'); # раньше: Undefined property resultCode
    check(true, '');
});

# ------------------------------------------------------------ кеш конфигурации и локализации

test('get_device_configuration: скачивание, суточный кеш, устаревший файл при сбое', function () {
    $file = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_configuration_9991.json';
    @unlink($file);
    $content = file_get_contents(MODULE_DIR . '/docs/LGAPI_configuration_201.json');
    $dev = test_device(array('deviceType' => '9991', 'modelJsonUrl' => 'https://x/model.json'));
    try {
        $api = new TestAPI('RU', 'ru-RU');
        $api->real_config = true;
        $api->http['https://x/model.json'] = $content;
        check(is_object($api->get_device_configuration($dev)), 'скачался');
        same(count($api->http_calls), 1, 'одно скачивание');
        $api->get_device_configuration($dev);
        same(count($api->http_calls), 1, 'повтор из памяти процесса');

        $api2 = new TestAPI('RU', 'ru-RU');
        $api2->real_config = true;
        check(is_object($api2->get_device_configuration($dev)), 'из свежего файла');
        same(count($api2->http_calls), 0, 'свежий файл - без сети');

        touch($file, time() - 3 * 86400);
        $api3 = new TestAPI('RU', 'ru-RU');
        $api3->real_config = true;
        $api3->http['https://x/model.json'] = '{ битый json';
        $result = $api3->get_device_configuration($dev);
        check(is_object($result) && isset($result->Course), 'битый ответ -> прежний файл');
        same(json_decode(file_get_contents($file)) !== null, true, 'файл не затёрт мусором');
        same(count($api3->http_calls), 1, 'устаревший файл -> была попытка скачать');

        same($api3->get_device_configuration(test_device(array('deviceType' => '../x'))), null, 'небезопасный тип');
        same(count(glob($file . '.tmp*')), 0, 'временных файлов нет');
    } finally {
        @unlink($file);
    }
});

test('локализация: сохранение, кеш, сбои, частичный пакет, небезопасный тип', function () {
    $file = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_localization_9991.json';
    @unlink($file);
    $dev = test_device(array('deviceType' => '9991', 'langPackProductTypeUri' => 'https://x/product', 'langPackModelUri' => 'https://x/model'));
    $product = json_encode(array('version' => 3, 'pack' => array('@A' => 'продукт A', '@B' => 'продукт B')));
    $model = json_encode(array('pack' => array('@B' => 'модель B', '@C' => 'модель C')));
    try {
        $api = new TestAPI('RU', 'ru-RU');
        $api->http = array('https://x/product' => $product, 'https://x/model' => $model);
        same($api->save_device_localization($dev), true, 'скачан и сохранён');
        $saved = json_decode(file_get_contents($file), true);
        same($saved['pack'], array('@A' => 'продукт A', '@B' => 'модель B', '@C' => 'модель C'), 'пакеты слиты, модель приоритетнее');
        same($saved['_language'], 'ru-RU', 'язык записан');
        same(count(glob($file . '.tmp*')), 0, 'без временных файлов');

        $api->http_calls = array();
        same($api->save_device_localization($dev), true, 'свежий кеш');
        same(count($api->http_calls), 0, 'без сети');

        touch($file, time() - 3 * 86400);
        $api2 = new TestAPI('RU', 'ru-RU');
        same(json_decode(json_encode($api2->get_device_localization($dev)), true)['pack']['@A'], 'продукт A', 'сеть недоступна -> старый файл');

        @unlink($file);
        $api3 = new TestAPI('RU', 'ru-RU');
        same($api3->save_device_localization($dev), false, 'нет кеша и сети');
        $calls = count($api3->http_calls);
        same($api3->save_device_localization($dev), false, 'повтор');
        same(count($api3->http_calls), $calls, 'повтор при сбое не чаще раза в час');
        same(file_exists($file), false, 'файл не создан');

        $api4 = new TestAPI('RU', 'ru-RU');
        $api4->http = array('https://x/model' => $model);
        $api4->get_device_localization($dev);
        same(file_exists($file), false, 'неполный пакет не кешируется');

        same($api4->get_device_localization(test_device(array('deviceType' => '../../x'))), null, 'небезопасный тип');
    } finally {
        @unlink($file);
    }
});

# ------------------------------------------------------------ пробуждение, скачивание умного курса, доп. данные

test('wait_until_awake: ждёт выхода из Standby, не ждёт при недоступном устройстве', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['rtiResult'] = array(
        array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(0, 1))),
        array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(0, 1))),
        array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(1, 0))),
    );
    same($api->wait_until_awake(test_device()), true, 'проснулась');
    same(array_values(array_filter($api->pauses, function ($p) { return $p == 3; })), array(3, 3), 'две паузы по 3 с');

    $api = new TestAPI('RU', 'ru-RU');
    monitor_ok($api, 0, 1);
    same($api->wait_until_awake(test_device()), false, 'не проснулась за таймаут');
    same(count(array_filter($api->pauses, function ($p) { return $p == 3; })), 8, '8 попыток по 3 с');

    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['rtiMon'] = array(array('returnCd' => '0106'));
    same($api->wait_until_awake(test_device()), false, 'нет в сети - не ждём');
    same(count($api->pauses), 0, 'без пауз');
    same($api->get_state_error_code(), '0106', 'причина доступна');
});

test('download_smart_course: courseUpdate -> workList -> успех/ошибка', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['courseUpdate'] = array(array('returnCd' => '0000', 'workId' => 'W1'));
    $api->routes['workList'] = array(array('returnCd' => '0000', 'item' => array('status' => 'P')), array('returnCd' => '0000', 'item' => array('status' => 'P')), array('returnCd' => '0000', 'item' => array('status' => 'C')));
    same($api->download_smart_course(test_device(), 75), true, 'скачан');
    $update = $api->requests_to('courseUpdate')[0][1];
    same($update['selectedCd'], 75, 'selectedCd = id умного курса');
    $xml = base64_decode($update['courseData']);
    check(strpos($xml, '<?xml version="1.0"?>') === 0, 'XML-заголовок');
    preg_match('#<ID>(.*?)</ID>#', $xml, $id);
    preg_match('#<NAME><EN>(.*?)</EN></NAME>#', $xml, $name);
    preg_match('#<DATA>(.*?)</DATA>#', $xml, $data);
    same($id[1], '75', 'ID в XML');
    same($name[1], 'Wool', 'имя из _comment конфига');
    same(bytes($data[1]), array(27, 3, 5, 4, 1, 0, 0, 0, 0, 0, 3, 0, 75, 0), 'DATA по шаблону');
    same(count($api->requests_to('workList')), 3, 'опрос статуса до C');
    same($api->requests_to('workList')[0][1]['workId'], 'W1', 'workId передан');

    foreach (array('E', 'A', 'O') as $status) {
        $api = new TestAPI('RU', 'ru-RU');
        $api->routes['courseUpdate'] = array(array('returnCd' => '0000', 'workId' => 'W1'));
        $api->routes['workList'] = array(array('returnCd' => '0000', 'item' => array('status' => $status)));
        same($api->download_smart_course(test_device(), 75), false, "статус $status - ошибка");
    }
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['courseUpdate'] = array(array('returnCd' => '9999'));
    same($api->download_smart_course(test_device(), 75), false, 'courseUpdate вернул ошибку');
    same(count($api->requests_to('workList')), 0, 'статус не опрашивается');
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['courseUpdate'] = array(array('returnCd' => '0000'));
    same($api->download_smart_course(test_device(), 75), true, 'без workId - пауза и дальше');
    same(in_array(5, $api->pauses, true), true, 'пауза 5 с');
    same($api->download_smart_course(test_device(), 7), false, 'обычный курс - не умный');
    same($api->is_smart_course(test_device(), 75), true, 'is_smart_course 75');
    same($api->is_smart_course(test_device(), 7), false, 'is_smart_course 7');
});

test('ThinQ2: network-status и energy-history, одна попытка', function () {
    $api = new TestAPI('RU', 'ru-RU');
    $api->routes['network-status'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array('networkStatus' => 'ON'))));
    $result = $api->get_network_status(test_device());
    same($result->networkStatus ?? null, 'ON', 'ответ возвращается как есть');
    $api->routes['energy-history'] = array(array('_raw' => array('resultCode' => '9999')));
    $api->get_energy_history(test_device(), 5);
    same(count($api->requests_to('energy-history')), 1, 'ошибка - без повторов');
});

# ------------------------------------------------------------ вкладка "Описание работы" и локализация подписей

test('course_xml: экранирование и формат SimpleXML (без зависимости от php-xml)', function () {
    $api = new TestAPI('RU', 'ru-RU');
    same($api->course_xml(3, 'QUJD', 'My <prog> & "co"', 'd'),
        "<?xml version=\"1.0\"?>\n<COURSE><DATA>QUJD</DATA><ID>3</ID><NAME><EN>My &lt;prog&gt; &amp; &quot;co&quot;</EN></NAME><DESCRIPTION><EN>d</EN></DESCRIPTION></COURSE>\n", 'XML');
    if (class_exists('SimpleXMLElement')) {
        $x = new SimpleXMLElement('<COURSE/>');
        $x->addChild('DATA', 'QUJD');
        $x->addChild('ID', 3);
        $x->addChild('NAME', '')->addChild('EN', 'n');
        $x->addChild('DESCRIPTION', '')->addChild('EN', 'd');
        same($api->course_xml(3, 'QUJD', 'n', 'd'), $x->asXML(), 'побайтно как SimpleXMLElement::asXML()');
    }
});

test('LGHelp: подписи - словарь LG, двойники букв, приоритет пакета', function () {
    same(LGHelp::fix_homoglyphs('Tиxая / Блoкиpoвкa oт дeтeй / Wash+Dry / 20℃'), 'Тихая / Блокировка от детей / Wash+Dry / 20℃', 'нормализация двойников');
    $html = LGHelp::render(7, '201');
    foreach (array('>7 — Смешанные ткани<', '>6 — Удаление пятен<', '>9 — Тихая<', '>2 — 400 об/мин<', '>75 — Шерсть<',
        'ChildLock</code> — Защита от детей', '0 = Выключена', '<code>Wash</code> — Тип стирки') as $needle) {
        check(strpos($html, $needle) !== false, "в справке нет: $needle");
    }
    check(strpos($html, '[#') === false && strpos($html, '<#') === false, 'в HTML нет тегов шаблонизатора');
    foreach (array('select', 'table', 'div', 'pre', 'p') as $tag) {
        same(preg_match_all("/<{$tag}[ >]/", $html), preg_match_all("#</{$tag}>#", $html), "теги <{$tag}> сбалансированы");
    }
    check(strpos(LGHelp::render(7, '../etc'), 'ещё неизвестен') !== false, 'небезопасный тип отсечён');
    check(strpos(LGHelp::render(7, '12345'), 'нет корректного файла') !== false, 'нет файла для типа');
});

test('LGHelp: умные курсы по категориям, список для карточки, умный режим, примеры', function () {
    $html = LGHelp::render(7, '201');
    foreach (array('<optgroup label="Дом и семья">', '<optgroup label="Спорт и досуг">', '<optgroup label="Уход за тканью">',
        'курс по умолчанию: <b>1</b>', 'Отдельных действий &laquo;пауза&raquo;', 'машинка переходит в состояние <code>PAUSE</code>', 'start_smart_mode&quot;, array(7, &#039;MODE020&#039;)', 'start_wash&quot;, array(7, 1)') as $needle) {
        check(strpos($html, $needle) !== false, "в справке нет: $needle");
    }
    $options = LGHelp::course_options('201');
    check(strpos($options, '<option value="1" selected>1 — Хлопок</option>') !== false, 'курс по умолчанию выбран');
    check(strpos($options, '<optgroup label="Уход за тканью"><option value="74"') !== false, 'умные курсы сгруппированы');
    same(LGHelp::course_options('12345'), '', 'нет конфига - пустой список');
    same(LGHelp::has_smart_mode('201'), true, 'у 201 есть SmartMode');
    same(LGHelp::has_smart_mode('12345'), false, 'у неизвестного типа нет');
});

test('LGHelp: официальные названия LG из словаря, свой текст для статуса, описания курсов, чистка двойников и точки', function () {
    $html = LGHelp::render(7, '201');
    foreach (array('>6 — Удаление пятен<', '>11 — Бережная<', '>59 — Пятна пота<', '>51 — Одежда малыша<', '>54 — Купальники<',
        '0 = Выключена', '2 = Приостановлено', '10 = Завершено', 'Программа стирки для шерстяных вещей') as $needle) {
        check(strpos($html, $needle) !== false, "в справке нет: $needle");
    }
    check(strpos($html, 'Выключить питание') === false, 'команда "Выключить питание" не показывается как состояние (override)');
    check(strpos($html, 'Пятна пота.<') === false, 'лишняя точка в конце подписи убрана');
    same(LGHelp::tidy_label('Пятна пота.'), 'Пятна пота', 'tidy_label: точка');
    same(LGHelp::tidy_label('Tиxая'), 'Тихая', 'tidy_label: двойники');
    same(LGHelp::tidy_label('Стирка. Затем сушка.'), 'Стирка. Затем сушка.', 'предложения не трогаем');
    # словарь: ни одного слова с латиницей и кириллицей вперемешку
    $dictionary = json_decode(file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGHelp_ru.json'), true);
    $mixed = array();
    foreach ($dictionary['keys'] as $key => $text) {
        foreach (preg_split('/\s+/u', $text) as $word) {
            if (preg_match('/[A-Za-z]/', $word) && preg_match('/\p{Cyrillic}/u', $word)) {
                $mixed[] = "$key: $word";
            }
        }
    }
    same($mixed, array(), 'смешанные слова в словаре');
    foreach ($dictionary['lg_keys'] as $key) {
        check(isset($dictionary['keys'][$key]), "lg_keys указывает на несуществующий ключ $key");
    }
});

test('LGHelp: override важнее и словаря, и сохранённого пакета (на сервере в пакете "Выключить питание")', function () {
    $file = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_localization_201.json';
    check(!file_exists($file), 'в репозитории не должно быть локального кеша 201');
    file_put_contents($file, json_encode(array('_language' => 'ru-RU', 'pack' => array(
        '@WM_STATE_POWER_OFF_W' => 'Выключить питание',
        '@WM_STATE_PAUSE_W' => 'Пауза из пакета',
        '@WM_WW_FL_SMARTCOURSE_WOOL_SCRIPT_S' => 'Описание из пакета',
    )), JSON_UNESCAPED_UNICODE));
    try {
        $html = LGHelp::render(7, '201');
        check(strpos($html, '0 = Выключена') !== false, 'override: статус остался "Выключена"');
        check(strpos($html, '2 = Пауза из пакета') !== false, 'без override русский текст пакета приоритетнее словаря');
        check(strpos($html, 'Описание из пакета') !== false && strpos($html, 'Программа стирки для шерстяных вещей') === false, 'описание курса: пакет приоритетнее словаря');
    } finally {
        unlink($file);
    }
});

test('LGHelp: сохранённый пакет LG перебивает словарь только русским текстом', function () {
    $file = ROOT_DIR . '/modules/LGsmartthinq/LGAPI_localization_201.json';
    check(!file_exists($file), 'в репозитории не должно быть локального кеша 201 (мешает тесту)');
    file_put_contents($file, json_encode(array('_language' => 'ru-RU', 'pack' => array(
        '@WM_WW_FL_TITAN2_COURSE_MIX_W' => 'Mикс',
        '@WM_WW_FL_SMARTCOURSE_WOOL_W' => 'Wool (English)',
        '@WM_WW_FL_SMARTCOURSE_WOOL_SCRIPT_S' => 'Бережная стирка шерсти',
    )), JSON_UNESCAPED_UNICODE));
    try {
        $html = LGHelp::render(7, '201');
        check(strpos($html, '>7 — Микс<') !== false, 'русский текст пакета (после нормализации) приоритетнее словаря');
        check(strpos($html, '>75 — Шерсть<') !== false, 'английский текст пакета не перебивает словарь');
        check(strpos($html, 'Бережная стирка шерсти') !== false, 'описание курса из пакета попало в подсказку');
        check(strpos($html, 'язык ru-RU') !== false, 'в справке указан язык пакета');
    } finally {
        unlink($file);
    }
});

# ------------------------------------------------------------ запуск стирки в модуле

test('start_wash: ChildLock блокирует всё', function () {
    $module = test_module(null, true);
    $id = test_seed_device(array('ChildLock' => '@CP_ON_EN_W'));
    $module->start_wash($id, 7);
    same(count($module->api->requests), 0, 'ни одного запроса к LG');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'защита от детей') !== false, 'причина в логе');
});

test('start_wash: WakeUp -> ожидание -> Start, данные курса', function () {
    $module = test_module();
    $id = test_seed_device();
    $api = $module->api;
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    # первый ответ съедает сам start_command(WakeUp) (он читает монитор), дальше начинается ожидание
    $standby = array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(0, 1)));
    $api->routes['rtiResult'] = array($standby, $standby,
        array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::state_bytes(1, 0))));
    $module->start_wash($id, 7);
    $calls = control_calls($api);
    same($calls[0], array('WakeUp', null), 'сначала WakeUp');
    same($calls[count($calls) - 1], array('Start', array(7, 3, 7, 4, 1, 0, 0, 0, 0, 0, 3, 0, 0, 0)), 'потом Start с данными курса');
    check(in_array(3, $api->pauses, true), 'машинка была в Standby - была пауза ожидания');
    same(count($api->requests_to('courseUpdate')), 0, 'обычный курс без params не скачивается');
});

test('start_wash: умный курс скачивается перед Start, при ошибке Start не уходит', function () {
    $module = test_module();
    $id = test_seed_device();
    $api = $module->api;
    monitor_ok($api);
    $api->routes['courseUpdate'] = array(array('returnCd' => '0000', 'workId' => 'W1'));
    $api->routes['workList'] = array(array('returnCd' => '0000', 'item' => array('status' => 'C')));
    $module->start_wash($id, 75);
    $order = array_values(array_filter(segments($api), function ($s) {
        return in_array($s, array('rtiControl', 'courseUpdate', 'workList'), true);
    }));
    same($order, array('rtiControl', 'courseUpdate', 'workList', 'rtiControl'), 'WakeUp, скачивание, ожидание, Start');
    $calls = control_calls($api);
    same($calls[count($calls) - 1], array('Start', array(27, 3, 5, 4, 1, 0, 0, 0, 0, 0, 3, 0, 75, 0)), 'Start с Course=27, SmartCourse=75');

    $module = test_module(null, true);
    $id = test_seed_device();
    $api = $module->api;
    monitor_ok($api);
    $api->routes['courseUpdate'] = array(array('returnCd' => '9999'));
    $module->start_wash($id, 75);
    same(array_column(control_calls($api), 0), array('WakeUp'), 'Start не отправлен');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'не скачался') !== false, 'причина в логе');
});

test('start_wash: params у встроенного курса по-прежнему идут через courseUpdate (поведение зафиксировано)', function () {
    $module = test_module();
    $id = test_seed_device();
    monitor_ok($module->api);
    $module->start_wash($id, 7, array('SpinSpeed' => 9));
    same($module->api->requests_to('courseUpdate')[0][1]['selectedCd'], 7, 'selectedCd=7');
});

test('start_smart_mode и команда StartSmartMode / Start через связанное свойство', function () {
    $module = test_module();
    $id = test_seed_device();
    monitor_ok($module->api);
    $module->start_smart_mode($id);
    $calls = control_calls($module->api);
    same(array_column($calls, 0), array('WakeUp', 'Start'), 'WakeUp и Start');
    same($calls[1][1], array(1, 3, 255, 4, 1, 0, 0, 0, 0, 0, 1, 0, 0, 0), 'данные MODE020Start');

    foreach (array('StartSmartMode' => array(1, 3, 255, 4, 1, 0, 0, 0, 0, 0, 1, 0, 0, 0), 'Start' => array(7, 3, 7, 4, 1, 0, 0, 0, 0, 0, 3, 0, 0, 0)) as $command => $expected) {
        $module = test_module();
        $id = test_seed_device();
        SQLInsert('lgsmarthinq_values', array('TITLE' => 'command', 'DEVICE_ID' => $id, 'LINKED_OBJECT' => 'washer', 'LINKED_PROPERTY' => 'command', 'LINKED_METHOD' => ''));
        sg('washer.Programm', 7);
        monitor_ok($module->api);
        $module->propertySetHandle('washer', 'command', $command);
        $calls = control_calls($module->api);
        same($calls[count($calls) - 1], array('Start', $expected), "команда $command");
    }
});

# мониторинг машинки на паузе: State=2, Course=7, Wash=3, Spin=7, Temp=4, Rinse=1, Option1=64, Option2=3
function paused_monitor($api, $overrides = array())
{
    $map = $overrides + array(0 => 2, 5 => 7, 7 => 3, 8 => 7, 9 => 4, 10 => 1, 14 => 64, 15 => 3); # слева приоритет
    $api->routes['rtiMon'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['rtiResult'] = array(array('returnCd' => '0000', 'workList' => array('returnData' => TestAPI::bytes_from($map))));
}

test('pause_wash / resume_wash: пауза = Stop, продолжение = Start из мониторинга с InitialBit=0', function () {
    $module = test_module();
    $id = test_seed_device();
    monitor_ok($module->api);
    $module->pause_wash($id);
    same(control_calls($module->api), array(array('Stop', null)), 'pause_wash шлёт OperationStop');

    $module = test_module();
    $id = test_seed_device(array('ChildLock' => '@CP_ON_EN_W'));
    $module->pause_wash($id);
    same(count($module->api->requests), 0, 'защита от детей: как в приложении, ничего не шлём');

    $module = test_module();
    $id = test_seed_device();
    paused_monitor($module->api);
    $module->resume_wash($id);
    same(control_calls($module->api), array(array('Start', array(7, 3, 7, 4, 1, 0, 0, 0, 0, 64, 2, 0, 0, 0))),
        'Start с параметрами текущей программы; Option2 3 -> 2 (InitialBit сброшен, RemoteStart сохранён); WakeUp не нужен');

    $module = test_module();
    $id = test_seed_device();
    paused_monitor($module->api, array(5 => 0, 20 => 75, 15 => 131, 12 => 4, 13 => 30));
    $module->resume_wash($id);
    same(control_calls($module->api)[0][1], array(0, 3, 7, 4, 1, 0, 4, 30, 0, 64, 130, 0, 75, 0), 'умный курс и отложенное время копируются как есть, Option2 131 -> 130');
});

test('stop_wash / pause_wash: как в приложении (защита от детей, будим из Standby), результат сверяется по State', function () {
    $module = test_module(null, true);
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 6, 15 => 0x42)); # идёт стирка, удалённое управление включено
    $module->stop_wash($id);
    same(control_calls($module->api), array(array('Stop', null)), 'stop_wash шлёт OperationStop');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'State не изменился') !== false, 'State остался прежним - это видно в логе');

    $module = test_module(null, true);
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 6, 15 => 0x42, 27 => 1));
    $module->stop_wash($id);
    same(array_column(control_calls($module->api), 0), array('WakeUp', 'Stop'), 'из Standby сначала WakeUp, потом Stop');

    $module = test_module();
    $id = test_seed_device(array('ChildLock' => '@CP_ON_EN_W'));
    $module->stop_wash($id);
    same(count($module->api->requests), 0, 'защита от детей: Stop не отправляется (как в приложении)');
});

test('stop_wash: подробный лог для разбора (состояние до/после, отправка и ответ LG), без токенов', function () {
    $module = test_module(null, true);
    $module->config['API_ACCESS_TOKEN'] = 'SECRET-ACCESS-TOKEN';
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 6, 15 => 0x42)); # идёт стирка, удалённое управление включено
    $module->api->routes['rtiControl'] = array(array('returnCd' => '0000', 'returnMsg' => 'OK', 'workId' => 'W', 'format' => 'B64'));
    $module->stop_wash($id);
    $log = implode("\n", $GLOBALS['TEST_LOG']);
    foreach (array('stop_wash: старт', 'состояние до команды: State=', 'bytes=', 'rtiControl Control/Operation/Stop -> отправка', 'rtiControl Control/Operation/Stop -> returnCd=0000', 'wait_state_change: опрос 1/5', 'итог', 'State не изменился') as $needle) {
        check(strpos($log, $needle) !== false, "в логе есть: $needle");
    }
    check(strpos($log, 'SECRET-ACCESS-TOKEN') === false, 'токена в логе нет');
    check(strpos($log, 'rtiControl Control/Operation/Stop -> тело запроса: {"cmd":"Control","cmdOpt":"Operation","value":"Stop","deviceId":"DEV1","workId":"') !== false, 'в логе тело запроса Stop');

    $module = test_module(null, true);
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 2, 15 => 0x42));
    $module->api->routes['rtiControl'] = array(array('returnCd' => '0000'));
    $module->resume_wash($id);
    $log = implode("\n", $GLOBALS['TEST_LOG']);
    check(strpos($log, 'rtiControl Control/Operation/Start -> тело запроса: {') !== false, 'в логе тело запроса Start');
    check(strpos($log, 'data: hex=0703070401000000004042000000 (Course=7 Wash=3 SpinSpeed=7 WaterTemp=4 RinseOption=1 #5=0 Reserve_Time_H=0 Reserve_Time_M=0 LoadItem=0 Option1=64[PreWash] Option2=66[RemoteStart,DoorLock] #11=0 SmartCourse=0 #13=0)') !== false, 'data Start раскрыта по именам слотов и битам Option1/Option2');
    check(strpos($log, 'состояние до команды: State=') !== false && strpos($log, 'Option2=66[RemoteStart,DoorLock]') !== false, 'в строке состояния Option2 расшифрован по битам');

    $module = test_module(null, true);
    $id = test_seed_device();
    $module->api->routes['rtiMon'] = array(array('returnCd' => '0106'));
    $module->stop_wash($id);
    $log = implode("\n", $GLOBALS['TEST_LOG']);
    check(strpos($log, 'состояние до команды не прочитано, код LG: 0106') !== false, 'причина: код 0106');
    check(strpos($log, 'мониторинг не запустился (код 0106), команда не отправлена') !== false, 'Stop не отправлен из-за мониторинга');
    check(strpos($log, 'команда до машинки не дошла') !== false, 'итог в логе');
});

test('stop_wash: при выключенном RemoteStart Stop всё равно уходит, но выставляется предупреждение для карточки', function () {
    $module = test_module(null, true);
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 7, 15 => 0x40)); # идёт полоскание, удалённый запуск на панели выключен
    $module->stop_wash($id);
    same(array_column(control_calls($module->api), 0), array('Stop'), 'только Stop: Start с RemoteStart=1 удалённое управление не включает (проверено на машинке)');
    same($module->wash_warning, 'remote_off', 'предупреждение выставлено');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'удалённый запуск') !== false, 'в логе причина');

    foreach (array('RemoteStart включён' => array(0 => 7, 15 => 0x42), 'пауза' => array(0 => 2, 15 => 0x40)) as $why => $override) {
        $module = test_module();
        $id = test_seed_device();
        paused_monitor($module->api, $override);
        $module->stop_wash($id);
        same($module->wash_warning, null, "$why: предупреждения нет");
    }
});

test('stop_wash: Stop уходит без data (опыт с data от Start результата не дал)', function () {
    $module = test_module();
    $id = test_seed_device();
    paused_monitor($module->api, array(0 => 7, 15 => 0x40));
    $module->stop_wash($id);
    same(control_calls($module->api), array(array('Stop', null)), 'только Stop, data нет');
});

test('карточка устройства: команды вызываются без загруженных настроек, лог отладки всё равно пишется', function () {
    foreach (array('stop_wash', 'pause_wash') as $method) {
        $module = test_module(null, true);
        $module->stored_config = $module->config;
        $module->config = array();
        $id = test_seed_device();
        monitor_ok($module->api, 6, 0);
        $module->$method($id);
        check(strpos(implode("\n", $GLOBALS['TEST_LOG']), "$method: старт") !== false, "$method: лог есть при пустом config на входе");
    }
    $GLOBALS['TEST_LOG'] = array();
    $module = test_module(null, false);
    $module->stored_config = $module->config;
    $module->config = array();
    $id = test_seed_device();
    monitor_ok($module->api, 6, 0);
    $module->stop_wash($id);
    same(count($GLOBALS['TEST_LOG']), 0, 'отладка выключена в настройках - лога нет');
});

test('resume_wash: не на паузе, нет данных, ChildLock - ничего не отправляется', function () {
    foreach (array(6 => 'идёт стирка', 1 => 'начальное состояние', 0 => 'выключена') as $state => $why) {
        $module = test_module(null, true);
        $id = test_seed_device();
        paused_monitor($module->api, array(0 => $state));
        $module->resume_wash($id);
        same(count($module->api->requests_to('rtiControl')), 0, "State=$state ($why): Start не отправляется");
        check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'не на паузе') !== false, 'причина в логе');
    }
    $module = test_module();
    $id = test_seed_device();
    $module->api->routes['rtiMon'] = array(array('returnCd' => '0106'));
    $module->resume_wash($id);
    same(count($module->api->requests_to('rtiControl')), 0, 'устройство не в сети');
    $module = test_module();
    $id = test_seed_device(array('ChildLock' => '@CP_ON_EN_W'));
    paused_monitor($module->api);
    $module->resume_wash($id);
    same(count($module->api->requests), 0, 'ChildLock: запросов нет вообще');
});

test('команды Pause и Resume через связанное свойство', function () {
    foreach (array('Pause' => 'Stop', 'Resume' => 'Start') as $command => $expected) {
        $module = test_module();
        $id = test_seed_device();
        SQLInsert('lgsmarthinq_values', array('TITLE' => 'command', 'DEVICE_ID' => $id, 'LINKED_OBJECT' => 'washer', 'LINKED_PROPERTY' => 'command', 'LINKED_METHOD' => ''));
        paused_monitor($module->api);
        $module->propertySetHandle('washer', 'command', $command);
        same(control_calls($module->api)[0][0], $expected, "$command -> $expected");
    }
});

test('probe_device: сырые ответы сохраняются в файлы', function () {
    $module = test_module();
    $id = test_seed_device();
    $module->api->routes['network-status'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array('networkStatus' => 'ON'))));
    $module->api->routes['energy-history'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array('items' => array(1, 2)))));
    $files = glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_probe_201_*.json');
    check(!$files, 'в репозитории не должно быть probe-файлов (мешают тесту)');
    try {
        $result = $module->probe_device($id);
        same(array_keys($result), array('network', 'energy'), 'обе части');
        same(json_decode(file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_probe_201_network.json'))->networkStatus, 'ON', 'network записан');
        same(json_decode(file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_probe_201_energy.json'))->items, array(1, 2), 'energy записан');
    } finally {
        array_map('unlink', glob(ROOT_DIR . '/modules/LGsmartthinq/LGAPI_probe_201_*.json'));
    }
});

# ------------------------------------------------------------ цикл опроса

class CycleAPI extends TestAPI
{
    public $listed = array();
    public $localized = 0;

    function set_devices()
    {
        return $this->listed ? $this->listed : Null;
    }

    function get_devices()
    {
        return $this->listed;
    }

    function save_device_localization($device)
    {
        $this->localized++;
        return true;
    }
}

function api_device($id, $alias = 'Стиралка')
{
    $device = test_device(array('deviceId' => $id, 'alias' => $alias, 'deviceState' => 'E'));
    $device->snapshot = (object)array('washerDryer' => (object)array('state' => 'POWEROFF'));
    return $device;
}

function db_value($device_id, $title)
{
    $row = SQLSelectOne("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='$device_id' AND TITLE='$title'");
    return $row ? (string)$row['VALUE'] : null; # в настоящей БД значения - строки
}

function db_count($title)
{
    return count(SQLSelect("SELECT * FROM lgsmarthinq_values WHERE TITLE='$title'"));
}

test('processCycle: свойства пишутся без дублей и без перетекания между устройствами', function () {
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('A', 'Первая'), api_device('B', 'Вторая'));
    $module = test_module($api);
    $module->processCycle();
    $module->processCycle();
    $a = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE DEVICE_ID='A'")['ID'];
    $b = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE DEVICE_ID='B'")['ID'];
    same(db_value($a, 'alias'), 'Первая', 'alias первого');
    same(db_value($b, 'alias'), 'Вторая', 'alias второго (раньше $prop первого перетекал во второе)');
    same(db_count('alias'), 2, 'по одной строке на устройство после двух циклов');
    same(db_value($a, 'State'), '@WM_STATE_RUNNING_W', 'состояние расшифровано');
    same(db_value($a, 'ApiError'), '', 'ошибок нет');
    same($api->localized, 4, 'локализация проверяется для каждого устройства каждый цикл');
});

test('processCycle: 0009/0106 -> ApiError без опроса состояния', function () {
    foreach (array('0009' => 'Device does not exist', '0106' => 'не в сети') as $code => $text) {
        $api = new CycleAPI('RU', 'ru-RU');
        $api->routes['rtiMon'] = array(array('returnCd' => $code));
        $api->listed = array(api_device('A'));
        $module = test_module($api);
        $module->processCycle();
        $id = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE DEVICE_ID='A'")['ID'];
        $error = db_value($id, 'ApiError');
        check(strpos($error, "[$code]") === 0 && strpos($error, $text) !== false, "ApiError для $code: $error");
        same(count($api->requests_to('rtiResult')), 0, "$code: состояние не опрашивается");
    }
});

test('processCycle: пропавшее из аккаунта устройство помечается после 3 опросов и снимается', function () {
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('A'));
    $module = test_module($api);
    $old = test_seed_device(array('deviceType' => '9999'), array('DEVICE_ID' => 'OLD', 'TITLE' => 'Старая')); # другого типа, чем A: не слияние
    $module->processCycle();
    $module->processCycle();
    same(db_value($old, 'MissingCount'), '2', 'после 2 опросов - счётчик 2');
    same(db_value($old, 'ApiError'), null, 'пока не помечено');
    $module->processCycle();
    check(strpos((string)db_value($old, 'ApiError'), 'отсутствует в аккаунте LG') !== false, 'после 3 - ApiError');

    $api->listed = array(api_device('A'), api_device('OLD'));
    $module->processCycle();
    same(db_value($old, 'MissingCount'), '0', 'вернулось - счётчик сброшен');
    same(db_value($old, 'ApiError'), '', 'и ошибка снята');

    $api->listed = array();
    $before = db_value($old, 'MissingCount');
    $module->processCycle();
    same(db_value($old, 'MissingCount'), $before, 'пустой список (сбой API) ничего не помечает');
});

test('processCycle: перепривязанное в ThinQ устройство (новый deviceId) забирает привязки старой записи, дубль удаляется', function () {
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('NEW'));
    $module = test_module($api, true);
    $old = test_seed_device(array(), array('DEVICE_ID' => 'OLD', 'TITLE' => 'Стиралка', 'LINKED_OBJECT' => 'washer'));
    SQLInsert('lgsmarthinq_values', array('TITLE' => 'command', 'VALUE' => '', 'DEVICE_ID' => $old, 'LINKED_OBJECT' => 'washer', 'LINKED_PROPERTY' => 'command'));
    for ($i = 0; $i < 3; $i++) {
        $module->processCycle();
        same(count(SQLSelect("SELECT * FROM lgsmarthinq_devices")), $i < 2 ? 2 : 1, "опрос " . ($i + 1) . ($i < 2 ? ': пока две записи (старая ещё не считается пропавшей)' : ': дубль слит'));
    }
    $rows = SQLSelect("SELECT * FROM lgsmarthinq_devices");
    same($rows[0]['ID'], $old, 'осталась старая запись (на неё ссылаются сценарии)');
    same($rows[0]['DEVICE_ID'], 'NEW', 'с новым deviceId');
    same($rows[0]['LINKED_OBJECT'], 'washer', 'привязка устройства сохранена');
    same(db_value($old, 'deviceId'), 'NEW', 'значение deviceId обновлено');
    same(db_value($old, 'MissingCount'), '0', 'счётчик пропаж сброшен');
    $command = SQLSelectOne("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='$old' AND TITLE='command'");
    same($command['LINKED_OBJECT'], 'washer', 'привязанное свойство command на месте');
    same(count(SQLSelect("SELECT * FROM lgsmarthinq_values WHERE DEVICE_ID='2'")), 0, 'значения дубля удалены');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), 'перепривязано в ThinQ') !== false, 'в логе есть');
    $api->listed = array(api_device('NEW'));
    $module->processCycle();
    same(count(SQLSelect("SELECT * FROM lgsmarthinq_devices")), 1, 'следующий опрос: запись одна, без новых дублей');
});

test('слияние перепривязанных устройств: неоднозначные случаи не трогаем', function () {
    # 1. у новой записи есть привязки - это уже настроенное устройство
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('NEW'));
    $module = test_module($api);
    test_seed_device(array(), array('DEVICE_ID' => 'OLD'));
    test_seed_device(array('deviceId' => 'NEW'), array('DEVICE_ID' => 'NEW', 'LINKED_OBJECT' => 'washer2'));
    for ($i = 0; $i < 4; $i++) {
        $module->processCycle();
    }
    same(count(SQLSelect("SELECT * FROM lgsmarthinq_devices")), 2, 'новая запись с привязкой: не сливаем');

    # 2. две пропавшие записи того же типа - непонятно, какая из них заменена
    $api = new CycleAPI('RU', 'ru-RU');
    monitor_ok($api, 6, 0);
    $api->listed = array(api_device('NEW'));
    $module = test_module($api);
    test_seed_device(array(), array('DEVICE_ID' => 'OLD1'));
    test_seed_device(array('deviceId' => 'OLD2'), array('DEVICE_ID' => 'OLD2'));
    for ($i = 0; $i < 4; $i++) {
        $module->processCycle();
    }
    same(count(SQLSelect("SELECT * FROM lgsmarthinq_devices")), 3, 'две пропавшие: не сливаем');
});

# ------------------------------------------------------------ scripts/thinq_connect.php (официальный ThinQ Connect API по PAT)

require_once ROOT_DIR . '/scripts/thinq_connect.php';

# Подставной HTTP: $routes - 'METHOD /путь' => array(код, тело); все запросы пишутся в $log
function thinq_fake_http(&$log, $routes)
{
    return function ($method, $url, $headers, $body, $timeout) use (&$log, $routes) {
        $log[] = array('method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body);
        $key = $method . ' ' . parse_url($url, PHP_URL_PATH);
        $host = parse_url($url, PHP_URL_HOST);
        $reply = $routes["$host $key"] ?? $routes[$key] ?? array(404, '{}');
        return array($reply[0], $reply[1], $reply[2] ?? null);
    };
}

test('thinq_connect: x-message-id 22 символа url-safe base64, заголовки по openapi.json', function () {
    $id = thinq_message_id();
    check(preg_match('~^[A-Za-z0-9_-]{22}$~', $id) === 1, "x-message-id: $id");
    check(thinq_message_id() !== $id, 'каждый раз новый');
    $headers = thinq_headers('PAT123', 'ru', 'cid', true);
    same($headers['Authorization'], 'Bearer PAT123', 'токен в Authorization');
    same($headers['x-country'], 'RU', 'страна в верхнем регистре');
    same($headers['x-api-key'], 'v6GFvkweNo7DK7yD3ylIZ9w52aKBU0eJ7wLXkSR3', 'фиксированный ключ из openapi.json');
    same($headers['x-conditional-control'], 'true', 'условное управление');
    check(!isset(thinq_headers(null, 'RU', 'cid')['Authorization']), 'без токена Authorization нет (GET /route)');
    check(!isset(thinq_headers('PAT', 'RU', 'cid')['x-conditional-control']), 'по умолчанию безусловное');
});

test('thinq_connect: devices - адрес берётся из /route, потом GET /devices с токеном', function () {
    $log = array();
    $http = thinq_fake_http($log, array(
        'GET /route' => array(200, json_encode(array('response' => array('apiServer' => 'https://api-eic.lgthinq.com')))),
        'GET /devices' => array(200, json_encode(array('response' => array(
            array('deviceId' => 'D1', 'deviceInfo' => array('deviceType' => 'DEVICE_WASHER', 'modelName' => 'WTWS3', 'alias' => 'Стиралка')),
        )))),
    ));
    list($code, $out, $err) = thinq_run(array('t', 'devices', '--country=ru'), array('THINQ_PAT' => 'SECRET-PAT'), $http);
    same($code, 0, 'успех');
    check(strpos($out, "D1\tDEVICE_WASHER\tWTWS3\tСтиралка") !== false, 'строка устройства в таблице');
    same($log[0]['url'], 'https://api-kic.lgthinq.com/route', 'сначала /route');
    check(!isset($log[0]['headers']['Authorization']), '/route без токена');
    same($log[count($log) - 1]['url'], 'https://api-eic.lgthinq.com/devices', 'GET /devices уходит на apiServer из ответа /route');
});

test('thinq_connect: адрес API из /route применяется к следующим запросам', function () {
    $log = array();
    $http = thinq_fake_http($log, array(
        'GET /route' => array(200, json_encode(array('response' => array('apiServer' => 'https://api-eic.lgthinq.com/')))),
        'GET /devices' => array(200, json_encode(array('response' => array()))),
    ));
    list($code) = thinq_run(array('t', 'devices', '--country=RU'), array('THINQ_PAT' => 'P'), $http);
    same($code, 0, 'успех');
    same($log[1]['url'], 'https://api-eic.lgthinq.com/devices', 'устройства запрашиваются у apiServer из /route (слэш в конце убран)');
    same($log[1]['headers']['Authorization'], 'Bearer P', 'с токеном');
    $log = array();
    list($code) = thinq_run(array('t', 'devices', '--country=RU', '--base-url=https://api-aic.lgthinq.com'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, array('GET /devices' => array(200, '{"response":[]}'))));
    same(array_column($log, 'url'), array('https://api-aic.lgthinq.com/devices'), '--base-url: /route не вызывается');
});

test('thinq_connect: команды стиральной машины и произвольная control', function () {
    $routes = array('POST /devices/D1/control' => array(200, '{"response":{}}'));
    foreach (array('start' => 'START', 'stop' => 'STOP', 'power-off' => 'POWER_OFF', 'wake-up' => 'WAKE_UP') as $command => $mode) {
        $log = array();
        list($code, $out) = thinq_run(array('t', $command, 'D1', '--country=RU', '--base-url=https://x.test', '--conditional'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, $routes));
        same($code, 0, "$command: успех");
        same(json_decode($log[0]['body'], true), array('location' => array('locationName' => 'MAIN'), 'operation' => array('washerOperationMode' => $mode)), "$command: тело по openapi.json");
        same($log[0]['headers']['x-conditional-control'], 'true', "$command: x-conditional-control");
        same($log[0]['method'] . ' ' . $log[0]['url'], 'POST https://x.test/devices/D1/control', "$command: POST /devices/{id}/control");
    }
    $log = array();
    list($code) = thinq_run(array('t', 'control', 'D1', '{"timer":{"relativeHourToStart":3}}', '--country=RU', '--base-url=https://x.test'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, $routes));
    same(json_decode($log[0]['body'], true), array('timer' => array('relativeHourToStart' => 3)), 'произвольная команда уходит как есть');
    check(!isset($log[0]['headers']['x-conditional-control']), 'без --conditional заголовка нет');
    $log = array();
    thinq_run(array('t', 'stop', 'D1', '--country=RU', '--base-url=https://x.test', '--location=SUB'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, $routes));
    same(json_decode($log[0]['body'], true)['location']['locationName'], 'SUB', '--location');
});

test('thinq_connect: ошибки - неверные параметры, ответы 401, сбой /route; токен нигде не печатается', function () {
    $log = array();
    $http = thinq_fake_http($log, array());
    list($code) = thinq_run(array('t', 'devices'), array('THINQ_PAT' => 'P'), $http);
    same($code, 64, 'нет страны');
    list($code, $out, $err) = thinq_run(array('t', 'devices', '--country=RU', '--base-url=https://x.test'), array(), $http);
    same($code, 64, 'нет токена');
    list($code) = thinq_run(array('t', 'stop', '--country=RU', '--base-url=https://x.test'), array('THINQ_PAT' => 'P'), $http);
    same($code, 64, 'нет deviceId');
    list($code) = thinq_run(array('t', 'control', 'D1', 'не json', '--country=RU', '--base-url=https://x.test'), array('THINQ_PAT' => 'P'), $http);
    same($code, 64, 'тело control не JSON');
    list($code) = thinq_run(array('t', 'бред'), array(), $http);
    same($code, 64, 'неизвестная команда');
    check(count($log) === 0, 'при неверных параметрах запросов нет');

    $log = array();
    $http = thinq_fake_http($log, array('GET /devices' => array(401, '{"error":{"code":"1101","message":"Not authorized"}}')));
    list($code, $out, $err) = thinq_run(array('t', 'devices', '--country=RU', '--base-url=https://x.test'), array('THINQ_PAT' => 'SECRET-PAT'), $http);
    same($code, 1, '401 -> код 1');
    check(strpos($err, '401') !== false && strpos($err, 'Not authorized') !== false, 'в сообщении код и ошибка LG');
    check(strpos($out . $err, 'SECRET-PAT') === false, 'токена в выводе нет');

    $log = array();
    $http = thinq_fake_http($log, array('GET /route' => array(400, '{}')));
    list($code, $out, $err) = thinq_run(array('t', 'devices', '--country=RU'), array('THINQ_PAT' => 'P'), $http);
    same($code, 1, 'ни один шлюз не дал адрес -> код 1');
    same(count($log), 3, 'опрошены все три региональных шлюза');
    check(strpos($err, '--base-url') !== false, 'подсказка про --base-url');
});

# Пара сокетов: $server - "брокер" (в него заранее кладём ответы), $client - то, что получает thinq_mqtt_listen
function mqtt_pair()
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    return array($pair[0], $pair[1]);
}

function mqtt_publish_packet($topic, $payload, $qos = 0, $packet_id = 7)
{
    return mqtt_packet(0x30 | ($qos << 1), mqtt_string($topic) . ($qos ? pack('n', $packet_id) : '') . $payload);
}

test('thinq_connect: MQTT - кодирование пакетов и длины', function () {
    same(bin2hex(mqtt_length(0)), '00', 'длина 0');
    same(bin2hex(mqtt_length(127)), '7f', 'длина 127');
    same(bin2hex(mqtt_length(128)), '8001', 'длина 128 - два байта');
    same(bin2hex(mqtt_length(321)), 'c102', 'длина 321');
    same(bin2hex(mqtt_connect_packet('cid', 60)), '100f' . '00044d515454' . '04' . '02' . '003c' . '0003' . bin2hex('cid'), 'CONNECT 3.1.1, clean session, keepalive 60');
    same(bin2hex(mqtt_subscribe_packet(1, array('a/b'))), '820800010003' . bin2hex('a/b') . '01', 'SUBSCRIBE QoS 1');
    list($topic, $payload, $id) = mqtt_parse_publish(0x02, mqtt_string('t/x') . pack('n', 9) . '{"a":1}');
    same(array($topic, $payload, $id), array('t/x', '{"a":1}', 9), 'PUBLISH QoS 1 разобран вместе с packet id');
});

test('thinq_connect: MQTT - подписка, приём push и событий, PUBACK, разрыв соединения', function () {
    list($server, $client) = mqtt_pair();
    $event = json_encode(array('event' => array('deviceId' => 'D1', 'pushType' => 'DEVICE_STATUS', 'report' => array('runState' => array('currentState' => 'PAUSE')))));
    fwrite($server, mqtt_packet(0x20, chr(0) . chr(0)));                  # CONNACK ok
    fwrite($server, mqtt_packet(0x90, pack('n', 1) . chr(1)));            # SUBACK QoS 1
    fwrite($server, mqtt_publish_packet('app/clients/cid/push', $event, 1, 7));
    fwrite($server, mqtt_publish_packet('app/clients/cid/push', '{"push":"WASHING_IS_COMPLETE"}'));
    stream_socket_shutdown($server, STREAM_SHUT_WR);                      # брокер закрыл соединение: после данных клиент читает EOF
    $lines = array();
    list($ok, $message) = thinq_mqtt_listen($client, 'cid', array('app/clients/cid/push'), function ($text) use (&$lines) {
        $lines[] = $text;
    });
    same($ok, false, 'закрытие соединения - не успех');
    same($message, 'соединение с брокером закрыто', 'сообщение');
    same(count($lines), 3, 'подписка + два сообщения');
    check(strpos($lines[0], 'подписка оформлена: app/clients/cid/push') !== false, 'подписка оформлена');
    check(strpos($lines[1], 'app/clients/cid/push {"event"') !== false && strpos($lines[1], 'PAUSE') !== false, 'событие дошло как есть');
    check(strpos($lines[2], '{"push":"WASHING_IS_COMPLETE"}') !== false, 'push дошёл');
    fclose($client);
});

test('thinq_connect: MQTT - отказы брокера: CONNACK с ошибкой, SUBACK 0x80, тишина', function () {
    list($server, $client) = mqtt_pair();
    fwrite($server, mqtt_packet(0x20, chr(0) . chr(5)));                  # not authorized
    list($ok, $message) = thinq_mqtt_listen($client, 'cid', array('t'), function () {
    });
    check(!$ok && strpos($message, 'код 5') !== false, 'отказ в подключении: ' . $message);

    list($server, $client) = mqtt_pair();
    fwrite($server, mqtt_packet(0x20, chr(0) . chr(0)));
    fwrite($server, mqtt_packet(0x90, pack('n', 1) . chr(0x80)));
    list($ok, $message) = thinq_mqtt_listen($client, 'cid', array('app/other'), function () {
    });
    check(!$ok && strpos($message, 'app/other') !== false, 'отказ в подписке: ' . $message);

    list($server, $client) = mqtt_pair();
    fwrite($server, mqtt_packet(0x20, chr(0) . chr(0)));
    fwrite($server, mqtt_packet(0x90, pack('n', 1) . chr(1)));
    $lines = array();
    list($ok) = thinq_mqtt_listen($client, 'cid', array('t'), function ($text) use (&$lines) {
        $lines[] = $text;
    }, microtime(true) + 1.5);
    same($ok, true, 'до --duration слушали без сообщений - это успех');
    stream_set_blocking($server, false); # клиент соединение не закрывал: читаем то, что уже отправлено
    $sent = stream_get_contents($server, -1);
    check(substr($sent, -2) === chr(0xE0) . chr(0), 'в конце клиент отправил DISCONNECT');
});

test('thinq_connect: listen - регистрация, сертификат (CSR без заголовков), подписки на push и события, MQTT', function () {
    $dir = sys_get_temp_dir() . '/thinq_state_' . getmypid();
    $log = array();
    $http = thinq_fake_http($log, array(
        'GET /route' => array(200, json_encode(array('response' => array('apiServer' => 'https://api-eic.lgthinq.com', 'mqttServer' => 'mqtts://broker.test:8883')))),
        'GET /devices' => array(200, json_encode(array('response' => array(array('deviceId' => 'D1', 'deviceInfo' => array()))))),
        'POST /client' => array(200, '{"response":{}}'),
        'POST /client/certificate' => array(200, json_encode(array('response' => array('resultCode' => '0000', 'result' => array(
            'certificatePem' => "-----BEGIN CERTIFICATE-----\nMIIFAKE\n-----END CERTIFICATE-----\n",
            'subscriptions' => array('app/clients/test-cid/push'),
        ))))),
        'POST /push/devices' => array(200, '{"response":{}}'),
        'POST /push/D1/subscribe' => array(200, '{"response":{}}'),
        'POST /event/D1/subscribe' => array(200, '{"response":{}}'),
    ));
    $broker = null;
    $connect = function ($url, $pem) use (&$broker) {
        list($server, $client) = mqtt_pair();
        fwrite($server, mqtt_packet(0x20, chr(0) . chr(0)));
        fwrite($server, mqtt_packet(0x90, pack('n', 1) . chr(1)));
        fwrite($server, mqtt_publish_packet('app/clients/test-cid/push', '{"push":"ERROR_DURING_WASHING"}'));
        stream_socket_shutdown($server, STREAM_SHUT_WR);
        $GLOBALS['MQTT_TEST_SERVER'] = $server;
        $broker = array($url, $pem);
        return array($client, null);
    };
    $lines = array();
    list($code, $out, $err) = thinq_run(array('t', 'listen', '--country=RU', '--base-url=https://api-eic.lgthinq.com', '--client-id=test-cid', "--state-dir=$dir", '--hours=5'),
        array('THINQ_PAT' => 'SECRET-PAT'), $http, function ($text) use (&$lines) {
            $lines[] = $text;
        }, $connect);
    $text = implode('', $lines);
    same($code, 1, 'после закрытия брокером - ошибка соединения: ' . $err);
    $requests = array_map(function ($r) {
        return $r['method'] . ' ' . parse_url($r['url'], PHP_URL_PATH);
    }, $log);
    same($requests, array('POST /client', 'POST /client/certificate', 'GET /route', 'GET /devices', 'POST /push/devices', 'POST /push/D1/subscribe', 'POST /event/D1/subscribe'), 'порядок запросов к LG');
    $csr = json_decode($log[1]['body'], true)['body'];
    same($csr['service-code'], 'SVC202', 'service-code в запросе сертификата');
    check($csr['csr'] !== '' && strpos($csr['csr'], 'BEGIN') === false && strpos($csr['csr'], 'MII') === 0 && !preg_match('~\s~', $csr['csr']), 'CSR одной строкой без BEGIN/END, как в SDK LG');
    same(json_decode($log[0]['body'], true), array('body' => array('type' => 'MQTT', 'service-code' => 'SVC202', 'device-type' => '607', 'allowExist' => true)), 'регистрация клиента (allowExist - повторный запуск)');
    same(json_decode($log[6]['body'], true), array('expire' => array('unit' => 'HOUR', 'timer' => 5)), 'подписка на события на --hours');
    same($broker[0], 'mqtts://broker.test:8883', 'брокер из /route');
    $pem = file_get_contents($broker[1]);
    check(strpos($pem, 'BEGIN CERTIFICATE') !== false && strpos($pem, 'PRIVATE KEY') !== false, 'в PEM клиента сертификат и ключ');
    same(substr(sprintf('%o', fileperms($broker[1])), -4), '0600', 'права файла с ключом 0600');
    check(strpos($text, 'D1: push подписан, события подписан на 5 ч') !== false, 'итог по устройству');
    check(strpos($text, 'ERROR_DURING_WASHING') !== false, 'push из брокера напечатан');
    check(strpos($text . $err, 'SECRET-PAT') === false && strpos($text . $err, 'PRIVATE KEY') === false, 'ни токена, ни ключа в выводе');

    # второй запуск: ключ и сертификат переиспользуются, /client/certificate не вызывается
    $log = array();
    thinq_run(array('t', 'listen', 'D1', '--country=RU', '--base-url=https://api-eic.lgthinq.com', '--client-id=test-cid', "--state-dir=$dir"), array('THINQ_PAT' => 'P'), $http, function () {
    }, $connect);
    check(!in_array('POST /client/certificate', array_map(function ($r) {
        return $r['method'] . ' ' . parse_url($r['url'], PHP_URL_PATH);
    }, $log), true), 'повторно сертификат не запрашивается');
    check(!in_array('GET /devices', array_map(function ($r) {
        return parse_url($r['url'], PHP_URL_PATH) === '/devices' ? 'GET /devices' : '';
    }, $log), true), 'с явным deviceId список устройств не нужен');
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
});

test('thinq_connect: push-/event- команды и списки', function () {
    $routes = array(
        'POST /push/D1/subscribe' => array(200, '{"response":{}}'),
        'DELETE /push/D1/unsubscribe' => array(200, '{"response":{}}'),
        'POST /event/D1/subscribe' => array(200, '{"response":{}}'),
        'DELETE /event/D1/unsubscribe' => array(200, '{"response":{}}'),
        'GET /push' => array(200, '{"response":[{"deviceId":"D1"}]}'),
        'GET /event' => array(200, '{"response":[]}'),
        'GET /push/devices' => array(200, '{"response":["cid"]}'),
    );
    foreach (array('push-subscribe' => 'POST /push/D1/subscribe', 'push-unsubscribe' => 'DELETE /push/D1/unsubscribe', 'event-subscribe' => 'POST /event/D1/subscribe', 'event-unsubscribe' => 'DELETE /event/D1/unsubscribe') as $command => $expected) {
        $log = array();
        list($code) = thinq_run(array('t', $command, 'D1', '--country=RU', '--base-url=https://x.test', '--hours=3'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, $routes));
        same($code, 0, "$command: успех");
        same($log[0]['method'] . ' ' . parse_url($log[0]['url'], PHP_URL_PATH), $expected, "$command: запрос");
        same($command === 'event-subscribe' ? json_decode($log[0]['body'], true) : $log[0]['body'], $command === 'event-subscribe' ? array('expire' => array('unit' => 'HOUR', 'timer' => 3)) : null, "$command: тело");
    }
    foreach (array('push-list' => 'D1', 'event-list' => '[]', 'clients' => 'cid') as $command => $needle) {
        $log = array();
        list($code, $out) = thinq_run(array('t', $command, '--country=RU', '--base-url=https://x.test'), array('THINQ_PAT' => 'P'), thinq_fake_http($log, $routes));
        check($code === 0 && strpos($out, $needle) !== false, "$command: вывод содержит $needle");
    }
});

# ------------------------------------------------------------ режим отладки: без него ничего не выводится

# Прямые вызовы debmes/echo/print и т.п. допустимы только внутри обёрток log() (LGAPI) и debug_log() (модуль)
function output_outside_wrappers($file)
{
    $banned = array('debmes', 'print_r', 'var_dump', 'var_export', 'error_log', 'printf', 'vprintf');
    $tokens = token_get_all(file_get_contents($file));
    $violations = array();
    $stack = array();
    $depth = 0;
    $pending = null;
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token)) {
            list($id, $text, $line) = $token;
            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                $pending = is_array($tokens[$j]) ? $tokens[$j][1] : '{closure}';
            }
            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            }
            $current = $stack ? end($stack)[0] : '';
            $allowed = in_array($current, array('log', 'debug_log'), true);
            $is_output = in_array($id, array(T_ECHO, T_PRINT, T_INLINE_HTML), true);
            if ($id === T_STRING && in_array(strtolower($text), $banned, true)) {
                $prev = $tokens[$i - 1];
                $j = $i + 1;
                while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                $is_call = $tokens[$j] === '(' && !(is_array($prev) && in_array($prev[0], array(T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION), true));
                $is_output = $is_output || $is_call;
            }
            if ($is_output && !$allowed) {
                $violations[] = basename($file) . ':' . $line . ' ' . trim($text) . ($current !== '' ? " (в $current)" : '');
            }
        } else if ($token === '{') {
            $depth++;
            if ($pending !== null) {
                $stack[] = array($pending, $depth);
                $pending = null;
            }
        } else if ($token === '}') {
            if ($stack && end($stack)[1] === $depth) {
                array_pop($stack);
            }
            $depth--;
        }
    }
    return $violations;
}

test('отладка: прямых debmes/echo/print нет нигде, кроме обёрток log() и debug_log()', function () {
    $violations = array();
    foreach (array_merge(glob(ROOT_DIR . '/modules/LGsmartthinq/*.php'), glob(ROOT_DIR . '/scripts/*.php')) as $file) {
        if (basename($file) === 'thinq_connect.php') {
            continue; # отдельная консольная утилита: вывод в консоль - её назначение, в Majordomo она не подключается
        }
        $violations = array_merge($violations, output_outside_wrappers($file));
    }
    same($violations, array(), 'вывод мимо режима отладки');
    # сама проверка рабочая: на заведомо плохом коде находит нарушения
    $bad = tempnam(sys_get_temp_dir(), 'lg') . '.php';
    file_put_contents($bad, "<?php\nfunction ok(){ echo 'x'; }\nfunction log(\$m){ debmes(\$m); echo \$m; }\n");
    try {
        same(count(output_outside_wrappers($bad)), 1, 'находит echo вне обёртки и пропускает обёртку');
    } finally {
        unlink($bad);
    }
});

# сценарии, в которых модуль раньше что-то писал: ошибки LG, сбои, пропуски команд
function noisy_scenarios($debug)
{
    # 1. API: ошибки LG, повторы, сбой токенов
    $api = new TestAPI('RU', 'ru-RU');
    $api->set_debug($debug);
    $api->set_api_property('refresh_token', 'SECRET-REFRESH-TOKEN');
    $api->set_api_property('access_token', 'SECRET-ACCESS-TOKEN');
    foreach (array('0009', '0011', '0106', '9999', '0000') as $code) {
        $api->routes['rtiControl'] = array(array('returnCd' => $code));
        $api->lgedm_post('https://x/rti/rtiControl', array('cmd' => 'Control', 'cmdOpt' => 'Operation', 'value' => 'Start'), null, 'lgedmRoot');
    }
    $api->routes['network-status'] = array(array('_raw' => array('resultCode' => '9999')));
    $api->get_network_status(test_device());
    $api->routes['gateway-uri'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array('empUri' => 'https://emp/', 'thinq1Uri' => 'https://t1/', 'thinq2Uri' => 'https://t2/', 'uris' => array('empOauthBaseUri' => 'https://oauth/')))));
    $api->routes['token'] = array(array('_raw' => array('error' => 'invalid_grant')));
    $api->get_new_access_token('SECRET-REFRESH-TOKEN');
    $api->parse_redirected_url('https://x/?code=C&user_number=U&oauth2_backend_url=https%3A%2F%2Fb%2F');
    $api->login();
    $api->set_api_property('refresh_token', null);
    $api->update_access_token();
    # 2. умные курсы, продолжение, локализация, отсутствующий курс
    $api = new TestAPI('RU', 'ru-RU');
    $api->set_debug($debug);
    $api->routes['courseUpdate'] = array(array('returnCd' => '9999'));
    $api->download_smart_course(test_device(), 75);
    $api->download_smart_course(test_device(), 7);
    $api->routes['courseUpdate'] = array(array('returnCd' => '0000'));
    $api->download_smart_course(test_device(), 75);
    $api->routes['courseUpdate'] = array(array('returnCd' => '0000', 'workId' => 'W'));
    $api->routes['workList'] = array(array('returnCd' => '0000', 'item' => array('status' => 'E')));
    $api->download_smart_course(test_device(), 75);
    $api->start_smart_mode(test_device(), 'NOPE');
    $api->make_start_programm(test_device(), 99, null);
    paused_monitor($api, array(0 => 6));
    $api->resume_program(test_device());
    $api->routes['rtiMon'] = array(array('returnCd' => '0000'));
    $api->resume_program(test_device());
    $dev = test_device(array('deviceType' => '9991', 'langPackProductTypeUri' => 'https://x/p'));
    $api->get_device_localization($dev);
    $api->get_device_localization(test_device(array('deviceType' => '9991', 'langPackProductTypeUri' => 'https://x/p', 'langPackModelUri' => 'https://x/m')));
    # 3. модуль: пропуски команд, ChildLock, сбои, цикл опроса
    $module = test_module(null, $debug);
    $module->config['API_ACCESS_TOKEN'] = 'SECRET-ACCESS-TOKEN';
    $module->config['API_REFRESH_TOKEN'] = 'SECRET-REFRESH-TOKEN';
    $id = test_seed_device(array('ChildLock' => '@CP_ON_EN_W'));
    $module->start_wash($id, 7);
    $module->start_wash(9999, 7);
    $module->start_smart_mode($id);
    $module->pause_wash($id);
    $module->resume_wash($id);
    $module->resume_wash(9999);
    $module->stop_wash(9999);
    $module->wake_up_device(9999);
    $module->set_custom_program(9999, 7, array());
    $module->wake_up_and_wait(test_device()); # не просыпается
    $capi = new CycleAPI('RU', 'ru-RU');
    $capi->routes['rtiMon'] = array(array('returnCd' => '0009'));
    $capi->listed = array(api_device('A'));
    $module = test_module($capi, $debug);
    $old = test_seed_device(array(), array('DEVICE_ID' => 'OLD'));
    for ($i = 0; $i < 3; $i++) {
        $module->processCycle();
    }
}

test('отладка выключена: ни строки в лог и ни байта в консоль', function () {
    $GLOBALS['TEST_LOG'] = array();
    ob_start();
    try {
        noisy_scenarios(false);
    } finally {
        $console = ob_get_clean();
    }
    same($GLOBALS['TEST_LOG'], array(), 'лог (debmes)');
    same($console, '', 'консоль (stdout)');
});

test('отладка включена: пишет и в лог, и в консоль, но без токенов, заголовков и дампов ответов', function () {
    $GLOBALS['TEST_LOG'] = array();
    ob_start();
    try {
        noisy_scenarios(true);
    } finally {
        $console = ob_get_clean();
    }
    $log = implode("\n", $GLOBALS['TEST_LOG']);
    check(count($GLOBALS['TEST_LOG']) > 30, 'лог не пустой: ' . count($GLOBALS['TEST_LOG']));
    foreach (array('LG API ошибка 0009', 'LG API ошибка 0011', 'POST rtiControl', 'download_smart_course:', 'не на паузе', 'защита от детей', 'отсутствует в аккаунте LG') as $expected) {
        check(strpos($log, $expected) !== false, "в логе отладки нет записи: $expected");
    }
    check($console !== '', 'в консоль (CLI) выводятся сообщения, помеченные как консольные');
    foreach (array('SECRET-ACCESS-TOKEN', 'SECRET-REFRESH-TOKEN', 'x-emp-token', 'x-api-key', 'Bearer', 'lgemp-x-signature', 'x-lge-oauth-signature') as $secret) {
        check(strpos($log . $console, $secret) === false, "в логе/консоли не должно быть: $secret");
    }
});

test('отладка по умолчанию выключена: новый API, настройки без ключа API_DEBUG (после обновления), пустое значение', function () {
    same((new LGAPI('RU', 'ru-RU'))->is_debug(), false, 'новый объект LGAPI');
    foreach (array('нет ключа' => null, 'пустая строка' => '', 'ноль' => 0, 'строка "0"' => '0') as $name => $value) {
        $module = test_module(null, false);
        if ($value === null) {
            unset($module->config['API_DEBUG']);
        } else {
            $module->config['API_DEBUG'] = $value;
        }
        $module->set_tokens_to_api();
        same($module->api->is_debug(), false, "API_DEBUG: $name -> выключено");
        $GLOBALS['TEST_LOG'] = array();
        ob_start();
        $module->debug_log('x', true);
        $module->api->log('y', true);
        same(array(ob_get_clean(), $GLOBALS['TEST_LOG']), array('', array()), "API_DEBUG: $name -> тишина");
    }
});

test('форма настроек: галочка отладки - ключ в шаблон только когда включено (0 в [#if#] на PHP 8 считается заданным)', function () {
    foreach (array('включено' => array(1, true), 'выключено' => array(0, false), 'нет ключа' => array(null, false), 'пусто' => array('', false)) as $name => $case) {
        $module = test_module(null, false);
        if ($case[0] === null) {
            unset($module->config['API_DEBUG']);
        } else {
            $module->config['API_DEBUG'] = $case[0];
        }
        $out = array('API_DEBUG' => 'осталось от прошлого');
        $module->debug_flag_to_out($out);
        same(array_key_exists('API_DEBUG', $out), $case[1], "$name: ключ API_DEBUG в шаблон " . ($case[1] ? 'передаётся' : 'не передаётся'));
        if ($case[1]) {
            same($out['API_DEBUG'], 1, "$name: значение 1");
        }
    }
});

function run_admin($module, $view_mode, $globals = array())
{
    foreach (array('api_debug', 'api_country', 'api_language', 'api_refresh_period', 'api_redirected_url') as $name) {
        unset($GLOBALS[$name]);
    }
    foreach ($globals as $name => $value) {
        $GLOBALS[$name] = $value;
    }
    $module->view_mode = $view_mode;
    $module->redirected = null;
    $module->saved = 0;
    $out = array();
    try {
        $module->admin($out);
    } catch (RedirectSignal $e) {
    }
    return $out;
}

test('настройки: режим отладки - отдельный запрос update_debug, токены и остальные настройки не затрагиваются', function () {
    $module = test_module(null, false);
    $before = $module->config;
    unset($before['API_DEBUG']);
    run_admin($module, 'update_debug', array('api_debug' => '1'));
    same($module->config['API_DEBUG'], 1, 'включено');
    same($module->saved, 1, 'настройки сохранены');
    same($module->redirected, '?', 'redirect после сохранения');
    same(count($module->api->requests), 0, 'ни одного запроса к LG (вход не выполняется)');
    $after = $module->config;
    unset($after['API_DEBUG']);
    same($after, $before, 'токены, страна, язык, период и прочее не изменились');

    run_admin($module, 'update_debug', array()); # неотмеченная галочка в запросе отсутствует
    same($module->config['API_DEBUG'], 0, 'выключено');
    $after = $module->config;
    unset($after['API_DEBUG']);
    same($after, $before, 'и при выключении настройки не затронуты');
});

test('настройки: кнопка "Обновить" (update_settings) режим отладки не меняет', function () {
    foreach (array(1, 0) as $debug) {
        $module = test_module(null, (bool)$debug);
        run_admin($module, 'update_settings', array('api_country' => 'RU', 'api_language' => 'ru-RU', 'api_refresh_period' => '30', 'api_redirected_url' => ''));
        same($module->config['API_DEBUG'], $debug, "API_DEBUG=$debug сохранился как был");
        same($module->config['API_REFRESH_PERIOD'], '30', 'остальные настройки обновились');
        same($module->config['API_ACCESS_TOKEN'], 'a', 'токен на месте');
        same($module->saved, 1, 'сохранено');
    }
});

test('форма настроек: галочка отладки в отдельной форме после основной, а не внутри неё', function () {
    $html = file_get_contents(ROOT_DIR . '/templates/LGsmartthinq/action_admin.html');
    same(substr_count($html, 'name="api_debug"'), 1, 'галочка одна');
    $main_end = strpos($html, '</form>');
    $checkbox = strpos($html, 'name="api_debug"');
    check($main_end !== false && $checkbox > $main_end, 'галочка стоит после закрытия основной формы');
    check(strpos(substr($html, 0, $main_end), 'update_settings') !== false, 'основная форма - update_settings');
    $own_form = substr($html, $main_end, $checkbox - $main_end);
    check(strpos($own_form, '<form') !== false && strpos($own_form, 'value="update_debug"') !== false, 'у галочки своя форма с view_mode=update_debug');
    same(substr_count(substr($html, 0, $main_end), 'api_debug'), 0, 'в основной форме про api_debug ничего нет');
});

test('отладка: ответ 0000 в лог не пишется, остальные коды - одной компактной строкой без тел и заголовков', function () {
    $GLOBALS['TEST_LOG'] = array();
    $api = new TestAPI('RU', 'ru-RU');
    $api->set_debug(true);
    $api->routes['rtiControl'] = array(array('returnCd' => '0000', 'secretField' => 'тело ответа'));
    $api->lgedm_post('https://x/rti/rtiControl', array('cmd' => 'Control', 'cmdOpt' => 'Operation', 'value' => 'Start', 'data' => 'ДАННЫЕ'), null, 'lgedmRoot');
    $api->routes['network-status'] = array(array('_raw' => array('resultCode' => '0000', 'result' => array())));
    $api->get_network_status(test_device());
    same($GLOBALS['TEST_LOG'], array(), 'успешные запросы (POST и GET с кодом 0000) не логируются');

    $api->routes['rtiControl'] = array(array('returnCd' => '0106'));
    $api->lgedm_post('https://x/rti/rtiControl', array('cmd' => 'Control', 'cmdOpt' => 'Operation', 'value' => 'Start'), null, 'lgedmRoot');
    same($GLOBALS['TEST_LOG'], array('POST rtiControl Control/Operation/Start -> 0106'), '0106 (не в сети) - одна строка');

    $GLOBALS['TEST_LOG'] = array();
    $api->routes['rtiControl'] = array(array('returnCd' => '0009'));
    $api->lgedm_post('https://x/rti/rtiControl', array('cmd' => 'Control', 'cmdOpt' => 'Operation', 'value' => 'Start'), null, 'lgedmRoot');
    same(count($GLOBALS['TEST_LOG']), 2, 'ошибка: строка запроса и строка с причиной (повторов нет)');
    check(strpos($GLOBALS['TEST_LOG'][1], 'Device does not exist') !== false, 'причина понятна');

    $GLOBALS['TEST_LOG'] = array();
    $api->routes['rtiControl'] = array(array('returnCd' => '9999'), array('returnCd' => '9999'), array('returnCd' => '0000'));
    $api->lgedm_post('https://x/rti/rtiControl', array('cmd' => 'Control', 'cmdOpt' => 'Operation', 'value' => 'Start'), null, 'lgedmRoot');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), '-> 0000') === false, 'успешная попытка после неудачных тоже не пишется');
    check(strpos(implode("\n", $GLOBALS['TEST_LOG']), '(попытка 2)') !== false, 'неудачные попытки видны');
});

test('отладка: флаг из настройки модуля доходит до LGAPI, форма настроек содержит галочку', function () {
    $module = test_module(null, false);
    $module->set_tokens_to_api();
    same($module->api->is_debug(), false, 'выключено в настройках - выключено в API');
    $module = test_module(null, true);
    $module->set_tokens_to_api();
    same($module->api->is_debug(), true, 'включено в настройках - включено в API');
    $module->config['API_DEBUG'] = 0;
    $GLOBALS['TEST_LOG'] = array();
    $module->debug_log('не должно попасть в лог');
    same($GLOBALS['TEST_LOG'], array(), 'debug_log уважает настройку');
    $form = file_get_contents(ROOT_DIR . '/templates/LGsmartthinq/action_admin.html');
    check(strpos($form, 'name="api_debug"') !== false && strpos($form, '[#if API_DEBUG#] checked[#endif#]') !== false, 'галочка в форме настроек');
    $class = file_get_contents(ROOT_DIR . '/modules/LGsmartthinq/LGsmartthinq.class.php');
    foreach (array("global \$api_debug;", "\$this->config['API_DEBUG'] = \$api_debug ? 1 : 0;", "\$out['API_DEBUG']") as $needle) {
        check(strpos($class, $needle) !== false, "admin() не обрабатывает флаг: $needle");
    }
});

# ------------------------------------------------------------ карточка устройства (lgsmarthinq_devices_edit.inc.php)

function run_card($module, $id, $post, $wash_action = '', $mode = 'update')
{
    $GLOBALS['TEST_POST'] = $post;
    $GLOBALS['wash_action'] = $wash_action;
    $GLOBALS['wash_course'] = $post['wash_course'] ?? '';
    $module->owner = (object)array('name' => 'LGsmartthinq');
    $module->mode = $mode;
    $module->tab = '';
    $out = array();
    $runner = Closure::bind(function () use (&$out, $id) {
        require ROOT_DIR . '/modules/LGsmartthinq/lgsmarthinq_devices_edit.inc.php';
    }, $module, 'LGsmartthinq');
    $runner();
    return $out;
}

test('карточка: сохранение без полей даты не пишет 00-00-00 (SQL 1292 на проде)', function () {
    $module = test_module();
    $id = test_seed_device(array(), array('TITLE' => 'Старое имя'));
    $out = run_card($module, $id, array('title' => 'Новое имя', 'linked_object' => 'washer'));
    $row = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE ID='$id'");
    same($row['TITLE'], 'Новое имя', 'запись сохранена');
    check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['UPDATED']) === 1, "UPDATED - корректная дата, а не '" . $row['UPDATED'] . "'");
    check(!isset($out['ERR']), 'без ошибок формы');
    run_card($module, $id, array('title' => 'С датой', 'updated_date' => '16/12/2026'));
});

test('кнопка "Выключить": PowerOff = Control/Power/Off без data', function () {
    $module = test_module();
    $id = test_seed_device();
    monitor_ok($module->api);
    run_card($module, $id, array(), 'off');
    $control = $module->api->requests_to('rtiControl');
    same(count($control), 1, 'одна команда');
    same(array($control[0][1]['cmd'], $control[0][1]['cmdOpt'], $control[0][1]['value'], $control[0][1]['data']), array('Control', 'Power', 'Off', ''), 'Control/Power/Off, data пустая');
});

test('карточка: кнопки управления не сохраняют запись, но выполняют команду', function () {
    foreach (array('stop' => 'stopped', 'pause' => 'paused', 'wake' => 'woken', 'off' => 'off') as $action => $result) {
        $module = test_module();
        $id = test_seed_device(array(), array('TITLE' => 'Старое имя'));
        monitor_ok($module->api);
        $out = run_card($module, $id, array('title' => 'Не должно сохраниться'), $action);
        $row = SQLSelectOne("SELECT * FROM lgsmarthinq_devices WHERE ID='$id'");
        same($row['TITLE'], 'Старое имя', "$action: запись устройства не тронута");
        same($out['WASH_RESULT'], $result, "$action: команда обработана");
        same(array_key_exists('HAS_SMART_MODE', $out), true, 'у 201 есть умный режим -> кнопка показывается');
        check(count($module->api->requests_to('rtiControl')) >= 1, "$action: команда ушла в LG");
    }
});

# ------------------------------------------------------------ прогон

# файлы-кеши, которые код модуля создаёт рядом с собой (справка, шлюз LG): не должны переживать тест и попадать в репозиторий
function cleanup_module_caches()
{
    foreach (array('LGAPI_help_*.json*', 'LGAPI_gateway_*.json*') as $pattern) {
        foreach (glob(ROOT_DIR . '/modules/LGsmartthinq/' . $pattern) as $leftover) {
            unlink($leftover);
        }
    }
}

$filter = $argv[1] ?? '';
$failed = 0;
$run = 0;
foreach ($TESTS as $name => $fn) {
    if ($filter !== '' && stripos($name, $filter) === false) {
        continue;
    }
    $run++;
    $GLOBALS['TEST_LOG'] = array();
    cleanup_module_caches();
    try {
        $fn();
        echo "PASS  $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  $name\n    " . str_replace("\n", "\n    ", $e->getMessage()) . "\n    (" . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
cleanup_module_caches();
echo "\n$run тест(ов), провалено: $failed\n";
exit($failed ? 1 : 0);
