<?php

/**
 * Описание работы устройства по конфигурации модели (LGAPI_configuration_<deviceType>.json).
 * Всё, что зависит от модели (команды, курсы, параметры, поля опроса), строится из JSON,
 * а не пишется в шаблон руками. Выдаёт готовый HTML, весь вывод экранируется.
 * Намеренно без синтаксиса новее PHP 7.0 (на Raspberry стоит 7.3).
 */
class LGHelp
{
    # действие из ControlWifi.action => публичный метод модуля LGsmartthinq
    private static $ACTION_METHODS = array(
        'OperationStart' => 'start_wash',
        'OperationStop' => 'stop_wash',
        'OperationWakeUp' => 'wake_up_device',
        'PowerOff' => 'power_off_device',
    );

    const TOKEN = '@@DEVICE_ID@@'; # на его место при выдаче подставляется id устройства (HTML собирается один раз на тип)
    public static $builds = 0;     # сколько раз HTML реально собирался (для тестов и отладки)
    private static $ru = null;     # встроенный русский словарь (LGHelp_ru.json)
    private static $pack = array(); # сохранённый модулем языковой пакет LG: ключ => текст
    private static $pack_lang = '';

    private static function ru()
    {
        if (self::$ru === null) {
            $data = is_readable(__DIR__ . '/LGHelp_ru.json') ? json_decode(file_get_contents(__DIR__ . '/LGHelp_ru.json'), true) : null;
            self::$ru = is_array($data) ? $data : array();
        }
        return self::$ru;
    }

    private static function load_pack($type)
    {
        self::$pack = array();
        self::$pack_lang = '';
        $file = __DIR__ . '/LGAPI_localization_' . $type . '.json';
        if (is_readable($file)) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && isset($data['pack']) && is_array($data['pack'])) {
                self::$pack = $data['pack'];
                self::$pack_lang = (string)($data['_language'] ?? '');
            }
        }
    }

    static function esc($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    # В пакетах LG встречаются русские слова с латинскими буквами-двойниками ("Tиxая", "Блoкиpoвкa"): в слове,
    # где есть кириллица, латинские A B C E H K M O P T X Y a c e o p x y заменяются кириллическими.
    static function fix_homoglyphs($text)
    {
        $map = array('A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О',
            'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У', 'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о',
            'p' => 'р', 'x' => 'х', 'y' => 'у');
        return preg_replace_callback('/\S+/u', function ($m) use ($map) {
            return preg_match('/\p{Cyrillic}/u', $m[0]) ? strtr($m[0], $map) : $m[0];
        }, (string)$text);
    }

    # Короткая подпись из данных LG: латинские двойники букв исправлены, лишняя точка в конце одиночной фразы убрана
    # ("Пятна пота." -> "Пятна пота")
    static function tidy_label($text)
    {
        $text = self::fix_homoglyphs(trim((string)$text)); # длина считается без mbstring (его может не быть)
        if (substr_count($text, '.') === 1 && substr($text, -1) === '.' && preg_match_all('/./us', $text) <= 40) {
            $text = rtrim($text, '.');
        }
        return $text;
    }

    # Описание курса (ключ *_SCRIPT_S): сохранённый пакет LG, затем официальный текст из словаря; иначе ''
    static function script_text($key)
    {
        $key = (string)$key;
        if ($key === '') {
            return '';
        }
        $text = self::fix_homoglyphs(trim((string)(self::$pack[$key] ?? '')));
        if ($text !== '') {
            return $text;
        }
        $ru = self::ru();
        return (string)($ru['keys'][$key] ?? '');
    }

    # Подпись для ключа вида @WM_TITAN2_OPTION_SPIN_800_W: русский текст из сохранённого пакета LG, затем встроенный
    # русский словарь, затем любой текст пакета, затем расшифровка самого ключа ("Spin 800"). Ключ остаётся в title.
    static function label($key)
    {
        $key = (string)$key;
        if ($key === '' || $key[0] !== '@') {
            return $key;
        }
        $ru = self::ru();
        if (in_array($key, (array)($ru['overrides'] ?? array()), true) && !empty($ru['keys'][$key])) {
            return $ru['keys'][$key]; # свой текст важнее текста LG (например, статус вместо команды)
        }
        $official = self::tidy_label((string)(self::$pack[$key] ?? ''));
        if ($official !== '' && preg_match('/\p{Cyrillic}/u', $official)) {
            return $official;
        }
        if (isset($ru['keys'][$key]) && $ru['keys'][$key] !== '') {
            return $ru['keys'][$key];
        }
        if ($official !== '') {
            return $official;
        }
        $s = substr($key, 1);
        if (preg_match('/^CP_(\w+?)_EN_W$/', $s, $m)) {
            return ucfirst(strtolower($m[1]));
        }
        $s = preg_replace('/_W$/', '', $s);
        $s = preg_replace('/^.*?(?:SMARTCOURSE|COURSE|OPTION)_/', '', $s);
        return ucwords(strtolower(str_replace('_', ' ', $s)));
    }

    # Официальная русская подпись LG для ключа (из сохранённого пакета или из списка lg_keys словаря), иначе ''
    static function lg_label($key)
    {
        $key = (string)$key;
        $ru = self::ru();
        if (in_array($key, (array)($ru['overrides'] ?? array()), true)) {
            return '';
        }
        $official = self::tidy_label((string)(self::$pack[$key] ?? ''));
        if ($official !== '' && preg_match('/\p{Cyrillic}/u', $official)) {
            return $official;
        }
        return in_array($key, (array)($ru['lg_keys'] ?? array()), true) ? (string)($ru['keys'][$key] ?? '') : '';
    }

    # Русское название параметра/флага/поля опроса (Wash, ChildLock, State...), иначе $fallback
    static function param_label($name, $fallback = '')
    {
        $ru = self::ru();
        return isset($ru['params'][$name]) ? $ru['params'][$name] : $fallback;
    }

    static function camel_label($name)
    {
        return preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string)$name);
    }

    static function load($type, &$source)
    {
        $files = array(
            'modules/LGsmartthinq/docs/LGAPI_configuration_' . $type . '.json' => __DIR__ . '/docs/LGAPI_configuration_' . $type . '.json',
            'modules/LGsmartthinq/LGAPI_configuration_' . $type . '.json' => __DIR__ . '/LGAPI_configuration_' . $type . '.json',
        );
        foreach ($files as $title => $file) {
            if (!is_readable($file)) {
                continue;
            }
            $raw = preg_replace('/^\x{feff}/u', '', file_get_contents($file));
            $config = json_decode($raw, true);
            if (is_array($config)) {
                $source = $title;
                return $config;
            }
        }
        return null;
    }

    private static function valid_type($type)
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]+$/', (string)$type);
    }

    # Предупреждение вместо справки: тип неизвестен или нет конфигурации модели
    private static function alert($type)
    {
        if (!self::valid_type($type)) {
            return '<div class="alert alert-warning">Тип устройства (<code>deviceType</code>) ещё неизвестен: '
                . 'он записывается на вкладке &laquo;Данные&raquo; после первого опроса устройства демоном '
                . '<code>scripts/cycle_LGsmartthinq.php</code>.</div>';
        }
        return '<div class="alert alert-warning">Для типа устройства <code>' . self::esc($type) . '</code> нет корректного файла '
            . '<code>LGAPI_configuration_' . self::esc($type) . '.json</code> ни в <code>modules/LGsmartthinq/docs/</code>, ни в '
            . '<code>modules/LGsmartthinq/</code> (во второй каталог модуль кладёт его сам после первого '
            . 'обращения к устройству).</div>';
    }

    # Тяжёлая часть: разбор конфигурации и пакета локализации, сборка HTML. Возвращает array(body, options, smart) или null.
    private static function build($type)
    {
        $source = '';
        $config = self::load($type, $source);
        if ($config === null) {
            return null;
        }
        self::$builds++;
        self::load_pack($type);
        return array(
            'body' => self::section_info($config, $type, $source)
                . self::section_config($config)
                . self::section_commands($config)
                . self::section_courses($config)
                . self::section_params($config)
                . self::section_examples($config, self::TOKEN)
                . self::section_monitoring($config),
            'options' => self::options_html($config),
            'smart' => !empty($config['SmartMode']),
        );
    }

    # Без кеша (как раньше): собирается при каждом вызове
    static function render($device_id, $type)
    {
        $type = (string)$type;
        $data = self::valid_type($type) ? self::build($type) : null;
        if ($data === null) {
            return self::alert($type);
        }
        return str_replace(self::TOKEN, (string)(int)$device_id, $data['body']);
    }

    static function cache_file($type)
    {
        return __DIR__ . '/LGAPI_help_' . $type . '.json';
    }

    # Путь к конфигурации модели, из которой строится справка (docs/ рядом с модулем приоритетнее), или null
    static function config_path($type)
    {
        foreach (array(__DIR__ . '/docs/LGAPI_configuration_' . $type . '.json',
                     __DIR__ . '/LGAPI_configuration_' . $type . '.json') as $file) {
            if (is_readable($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Готовая справка для типа устройства из файла-кеша LGAPI_help_<тип>.json: при выдаче читается только он, конфигурация
     * и пакет локализации не разбираются. Кеш пересобирается, если какой-то из исходников (конфигурация, пакет
     * локализации, словарь, этот файл) новее него. null - нет конфигурации для этого типа.
     */
    static function cached($type)
    {
        $type = (string)$type;
        if (!self::valid_type($type) || ($config_path = self::config_path($type)) === null) {
            return null;
        }
        $file = self::cache_file($type);
        $newest = 0;
        foreach (array($config_path, __DIR__ . '/LGAPI_localization_' . $type . '.json', __DIR__ . '/LGHelp_ru.json', __FILE__) as $source) {
            clearstatcache(true, $source);
            if (is_readable($source)) {
                $newest = max($newest, filemtime($source));
            }
        }
        clearstatcache(true, $file);
        if (is_readable($file) && filemtime($file) >= $newest) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data) && isset($data['body'], $data['options'], $data['smart'])) {
                return $data;
            }
        }
        $data = self::build($type);
        if ($data !== null) {
            $tmp = $file . '.tmp' . getmypid();
            if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) { # нет прав на запись - справка просто не кешируется
                @rename($tmp, $file);
            }
            @unlink($tmp);
        }
        return $data;
    }

    # Для демона опроса: заранее собрать кеш справки (на Raspberry сборка тяжёлая, на странице её быть не должно)
    static function ensure_cache($type)
    {
        return self::cached($type) !== null;
    }

    static function render_cached($device_id, $type)
    {
        $data = self::cached($type);
        return $data === null ? self::alert((string)$type) : str_replace(self::TOKEN, (string)(int)$device_id, $data['body']);
    }

    /**
     * Вся вкладка "Описание работы" готовой строкой, без шаблонизатора Majordomo: заголовок, вкладки карточки и
     * справка. Общая часть берётся из templates/LGsmartthinq/lgsmarthinq_devices_help.html простой подстановкой.
     * null - шаблон не найден (тогда вкладку покажет обычный путь через шаблонизатор).
     */
    static function page($device_id, $title, $type, $data_source = 'lgsmarthinq_devices')
    {
        $device_id = (int)$device_id;
        $template = @file_get_contents(dirname(dirname(__DIR__)) . '/templates/LGsmartthinq/lgsmarthinq_devices_help.html');
        if ($template === false) {
            return null;
        }
        $lang = function ($name, $default) {
            return defined($name) ? constant($name) : $default;
        };
        $data = self::cached($type);
        $body = $data === null ? self::alert((string)$type) : str_replace(self::TOKEN, (string)$device_id, $data['body']);
        $general = self::esc($lang('LANG_GENERAL', 'Общие'));
        $intro = str_replace(
            array('<#ID#>', '<#LANG_DATA#>', '<#LANG_GENERAL#>', '[#HELP_HTML#]'),
            array((string)$device_id, self::esc($lang('LANG_DATA', 'Данные')), $general, $body),
            $template
        );
        $href = '?data_source=' . rawurlencode($data_source) . '&view_mode=edit_lgsmarthinq_devices&id=' . $device_id . '&tab=';
        $nav = '<ul class="nav nav-tabs"><li><a href="' . self::esc($href) . '">' . $general . '</a></li>'
            . '<li><a href="' . self::esc($href) . 'data">' . self::esc($lang('LANG_DATA', 'Данные')) . '</a></li>'
            . '<li class="active"><a href="' . self::esc($href) . 'help">Описание работы</a></li></ul>';
        return ((string)$title !== '' ? '<h4>' . self::esc($title) . '</h4>' : '') . $nav . '&nbsp;<br/>' . $intro;
    }

    # действие ControlWifi.action => режим из SmartMode, который его запускает (start_smart_mode)
    private static function smart_actions($config)
    {
        $result = array();
        foreach (($config['SmartMode'] ?? array()) as $mode => $def) {
            foreach (($def['control'] ?? array()) as $control) {
                if (isset($control['command'])) {
                    $result[$control['command']] = $mode;
                }
            }
        }
        return $result;
    }

    private static function start_template($config)
    {
        return $config['ControlWifi']['action']['OperationStart']['data'] ?? null;
    }

    private static function slots($template)
    {
        preg_match_all('/\{\{(\w+)\}\}/', (string)$template, $m);
        return array_values(array_unique($m[1]));
    }

    private static function sorted($items)
    {
        uksort($items, function ($a, $b) {
            return (int)$a - (int)$b;
        });
        return $items;
    }

    private static function section_info($config, $type, $source)
    {
        $html = '<h4>Устройство: тип ' . self::esc($type) . '</h4>';
        $info = $config['Info'] ?? array();
        if ($info) {
            $parts = array();
            foreach ($info as $k => $v) {
                if (is_scalar($v)) {
                    $parts[] = '<b>' . self::esc($k) . ':</b> ' . self::esc($v);
                }
            }
            $html .= '<p>' . implode(' &nbsp;|&nbsp; ', $parts) . '</p>';
        }
        $html .= '<p class="help-block">Всё ниже построено из <code>' . self::esc($source) . '</code>. Подписи: '
            . (self::$pack
                ? 'языковой пакет LG (<code>LGAPI_localization_' . self::esc($type) . '.json</code>'
                    . (self::$pack_lang !== '' ? ', язык ' . self::esc(self::$pack_lang) : '') . ') '
                    . 'и встроенный русский словарь для тех ключей, где в пакете нет русского текста'
                : 'встроенный русский словарь (языковой пакет LG ещё не сохранён — модуль скачивает его при опросе '
                    . 'устройства демоном)')
            . '; перевод словаря сделан по смыслу, не официальный. Исходный ключ LG виден во всплывающей подсказке.</p>';
        return $html;
    }

    private static function section_config($config)
    {
        $cfg = $config['Config'] ?? array();
        $parts = array();
        $names = array('defaultCourseId' => 'курс по умолчанию', 'defaultSmartCourseId' => 'умный курс по умолчанию',
            'tubCleanCourseId' => 'курс очистки барабана', 'maxDownloadCourseNum' => 'умных курсов в памяти машинки одновременно');
        foreach ($names as $key => $title) {
            if (isset($cfg[$key])) {
                $parts[] = $title . ': <b>' . self::esc($cfg[$key]) . '</b>';
            }
        }
        if (isset($cfg['standbyEnable'])) {
            $parts[] = 'режим ожидания (нужен WakeUp перед командой): <b>' . ($cfg['standbyEnable'] ? 'есть' : 'нет') . '</b>';
        }
        return $parts ? '<p>' . implode(' &nbsp;|&nbsp; ', $parts) . '</p>' : '';
    }

    private static function section_commands($config)
    {
        $html = '<h4>Команды, которые умеет это устройство</h4>';
        $actions = $config['ControlWifi']['action'] ?? array();
        if (!$actions) {
            return $html . '<p>В конфиге нет <code>ControlWifi.action</code> — управление этим типом через модуль не описано.</p>';
        }
        $html .= '<table class="table table-striped"><tr><th>Действие</th><th>cmd / cmdOpt / value</th>'
            . '<th>Метод модуля</th><th>С данными</th></tr>';
        $smart = self::smart_actions($config);
        foreach ($actions as $name => $action) {
            $method = self::$ACTION_METHODS[$name] ?? null;
            if (!$method && isset($smart[$name])) {
                $method = 'start_smart_mode (режим ' . $smart[$name] . ')';
            }
            if ($name == 'OperationStop') {
                $method = 'stop_wash = pause_wash (пауза)';
            }
            if ($name == 'OperationStart') {
                $method = 'start_wash; resume_wash (продолжить из PAUSE)';
            }
            $call = array_filter(array($action['cmd'] ?? '', $action['cmdOpt'] ?? '', $action['value'] ?? ''), 'strlen');
            $html .= '<tr><td><code>' . self::esc($name) . '</code></td><td>'
                . ($call ? self::esc(implode(' / ', $call)) : '—')
                . '</td><td>' . ($method ? '<code>' . self::esc($method) . '</code>' : 'нет (модулем напрямую не вызывается)')
                . '</td><td>' . (isset($action['data']) ? 'да' : 'нет') . '</td></tr>';
        }
        $html .= '</table>';
        $has_pause = false;
        foreach (array_keys($actions) as $name) {
            if (preg_match('/pause|resume/i', $name)) {
                $has_pause = true;
            }
        }
        if (!$has_pause) {
            $stop = isset($actions['OperationStop']);
            $html .= '<p class="help-block">Отдельных действий &laquo;пауза&raquo;/&laquo;продолжить&raquo; в <code>ControlWifi.action</code> '
                . 'этой модели нет. ' . ($stop ? 'По коду приложения LG кнопка &laquo;Пауза&raquo; отправляет то же <code>OperationStop</code> '
                . '(в модуле это <code>stop_wash</code> / команда <code>Stop</code>): машинка переходит в состояние <code>PAUSE</code>. '
                . 'Продолжение в приложении — Start при состоянии <code>PAUSE</code> с параметрами текущего курса и <code>InitialBit=0</code>: '
                . 'это <code>resume_wash</code> (параметры берутся из того, что машинка сама сообщает в мониторинге; работает только из <code>PAUSE</code>, '
                . 'на реальной машинке не проверено). <code>start_wash</code> по умолчанию шлёт <code>InitialBit=1</code>, это начало нового цикла.' : '') . '</p>';
        }
        return $html;
    }

    private static function course_option($id, $course, $with_hint, $selected = false)
    {
        $hint = '';
        if ($with_hint) {
            $defaults = array();
            foreach (($course['function'] ?? array()) as $f) {
                $defaults[] = ($f['value'] ?? '?') . '=' . ($f['default'] ?? '');
            }
            $hint = (string)($course['name'] ?? '');
            $script = self::script_text($course['script'] ?? '');
            if ($script !== '') {
                $hint .= ' — ' . $script;
            }
            if (isset($course['Course'])) {
                $hint .= '; базовый Course=' . $course['Course'];
            }
            if ($defaults) {
                $hint .= '; по умолчанию: ' . implode(', ', $defaults);
            }
        }
        return '<option value="' . self::esc($id) . '"' . ($selected ? ' selected' : '')
            . ($hint !== '' ? ' title="' . self::esc($hint) . '"' : '') . '>'
            . self::esc($id) . ' — ' . self::esc(self::label($course['name'] ?? $id)) . '</option>';
    }

    # Умные курсы по категориям из Config.SmartCourseCategory (остальные - в группе "Прочие")
    private static function smart_groups($config)
    {
        $smart = self::sorted((array)($config['SmartCourse'] ?? array()));
        $groups = array();
        $used = array();
        foreach (($config['Config']['SmartCourseCategory'] ?? array()) as $category) {
            $ids = array();
            foreach (($category['courseIdList'] ?? array()) as $id) {
                if (isset($smart[$id])) {
                    $ids[] = $id;
                    $used[$id] = true;
                }
            }
            if ($ids) {
                $groups[self::label($category['label'] ?? '')] = $ids;
            }
        }
        $rest = array_values(array_diff(array_keys($smart), array_keys($used)));
        if ($rest) {
            $groups[$groups ? 'Прочие' : 'Умные курсы'] = $rest;
        }
        return array($smart, $groups);
    }

    static function has_smart_mode($type)
    {
        $data = self::cached($type);
        return $data !== null && $data['smart'];
    }

    # <optgroup>/<option> для выбора курса в карточке устройства; по умолчанию выбран Config.defaultCourseId
    static function course_options($type)
    {
        $data = self::cached($type);
        return $data === null ? '' : $data['options'];
    }

    private static function options_html($config)
    {
        $html = '';
        if (!empty($config['Course']) && is_array($config['Course'])) {
            $html .= '<optgroup label="Курсы">';
            foreach (self::sorted($config['Course']) as $id => $course) {
                $html .= self::course_option($id, $course, false, (string)$id === (string)($config['Config']['defaultCourseId'] ?? ''));
            }
            $html .= '</optgroup>';
        }
        list($smart, $groups) = self::smart_groups($config);
        foreach ($groups as $label => $ids) {
            $html .= '<optgroup label="' . self::esc($label) . '">';
            foreach ($ids as $id) {
                $html .= self::course_option($id, $smart[$id], false);
            }
            $html .= '</optgroup>';
        }
        return $html;
    }

    private static function section_courses($config)
    {
        $html = '';
        if (!empty($config['Course']) && is_array($config['Course'])) {
            $items = self::sorted($config['Course']);
            $html .= '<div class="form-group"><label class="control-label">Course — курсы (программы) (' . count($items) . '):</label>'
                . '<select class="form-control" style="max-width:600px">';
            foreach ($items as $id => $course) {
                $html .= self::course_option($id, $course, true);
            }
            $html .= '</select></div>';
        }
        if (!empty($config['SmartCourse']) && is_array($config['SmartCourse'])) {
            list($smart, $groups) = self::smart_groups($config);
            $html .= '<div class="form-group"><label class="control-label">SmartCourse — &laquo;умные&raquo; курсы ('
                . count($smart) . '):</label><select class="form-control" style="max-width:600px">';
            foreach ($groups as $label => $ids) {
                $html .= '<optgroup label="' . self::esc($label) . '">';
                foreach ($ids as $id) {
                    $html .= self::course_option($id, $smart[$id], true);
                }
                $html .= '</optgroup>';
            }
            $html .= '</select><p class="help-block">Запускается тем же <code>start_wash()</code> — передаётся id умного курса. '
                . 'Как в приложении LG, модуль сначала <b>скачивает</b> курс в машинку (<code>washer/courseUpdate</code>, '
                . 'ждёт завершения по <code>washer/workList</code>) и только потом шлёт Start; слоты <code>Course</code> '
                . '(поле <code>Course</code> записи курса) и <code>SmartCourse</code> (этот id) заполняются сами. '
                . 'Эта цепочка собрана по коду приложения и на машинке не проверялась.</p></div>';
        }
        if ($html === '') {
            return '<h4>Курсы</h4><p>В конфиге этого типа нет списков <code>Course</code>/<code>SmartCourse</code>.</p>';
        }
        return '<h4>Курсы этого устройства</h4>' . $html
            . '<p class="help-block">Отдельного курса &laquo;Моя программа&raquo; в списках может не быть — тогда '
            . 'параметры переопределяются поверх обычного курса. Всплывающая подсказка у пункта показывает '
            . 'значения параметров курса по умолчанию.</p>';
    }

    private static function value_select($name, $def)
    {
        $label = self::param_label($name, self::label($def['label'] ?? ''));
        $html = '<div class="form-group"><label class="control-label"><code>' . self::esc($name) . '</code>'
            . ($label !== '' ? ' — ' . self::esc($label) : '') . ':</label>';
        $options = self::sorted((array)($def['option'] ?? array()));
        $html .= '<select class="form-control" style="max-width:600px">';
        foreach ($options as $code => $text) {
            $text = is_scalar($text) ? (string)$text : '';
            $html .= '<option value="' . self::esc($code) . '" title="' . self::esc($text) . '">'
                . self::esc($code) . ' — ' . self::esc(self::label($text)) . '</option>';
        }
        return $html . '</select></div>';
    }

    private static function bit_table($config, $name, $def)
    {
        $html = '<p><code>' . self::esc($name) . '</code>'
            . (self::param_label($name) !== '' ? ' (' . self::esc(self::param_label($name)) . ')' : '')
            . ' — не одно значение, а биты-флаги, которые складываются '
            . '(передаётся сумма значений включённых бит):</p>'
            . '<table class="table table-striped" style="max-width:600px"><tr><th>Бит</th><th>Значение</th><th>Флаг</th></tr>';
        $names = array();
        foreach ((array)($def['option'] ?? array()) as $bit) {
            $flag = (string)($bit['value'] ?? '');
            $names[] = $flag;
            $flag_label = self::lg_label($config['Value'][$flag]['label'] ?? '');
            if ($flag_label === '') {
                $flag_label = self::param_label($flag, self::label($config['Value'][$flag]['label'] ?? ''));
            }
            if ($flag_label === '') {
                $flag_label = self::camel_label($flag);
            }
            $start = (int)($bit['startbit'] ?? 0);
            $html .= '<tr><td>' . $start . '</td><td>' . (1 << $start) . '</td><td><code>' . self::esc($flag) . '</code> — '
                . self::esc($flag_label) . '</td></tr>';
        }
        $html .= '</table>';
        if (in_array('RemoteStart', $names)) {
            $html .= '<p class="help-block">Модуль по умолчанию включает биты <code>InitialBit</code> и <code>RemoteStart</code> '
                . '(<code>' . self::esc($name) . '=3</code>), остальные — по умолчанию курса или явно в <code>$params</code> '
                . 'именем флага (<code>\'' . self::esc($names[0]) . '\' =&gt; 1</code>) либо байтом целиком.</p>';
        }
        if (in_array('ChildLock', $names)) {
            $html .= '<p class="help-block"><code>ChildLock</code> — защита от детей на панели машинки: это статус для чтения, '
                . 'удалённой команды снятия нет. Если по опросу она включена, <code>start_wash()</code> не шлёт Start.</p>';
        }
        return $html;
    }

    private static function section_params($config)
    {
        $html = '<h4>Параметры программы</h4>';
        $template = self::start_template($config);
        if (!$template) {
            return $html . '<p>В конфиге нет шаблона <code>ControlWifi.action.OperationStart.data</code> — запуск '
                . 'программы с параметрами для этого типа через модуль не описан.</p>';
        }
        $html .= '<p>Данные команды Start собираются по шаблону <code>' . self::esc($template) . '</code>. '
            . 'Каждый слот <code>{{...}}</code> берётся из <code>$params</code>, иначе из значений по умолчанию курса, иначе 0.</p>';
        foreach (self::slots($template) as $slot) {
            if ($slot == 'Course' || $slot == 'SmartCourse') {
                continue;
            }
            $def = $config['Value'][$slot] ?? null;
            $type = is_array($def) ? ($def['type'] ?? '') : '';
            if ($type == 'Enum') {
                $html .= self::value_select($slot, $def);
            } else if ($type == 'Bit') {
                $html .= self::bit_table($config, $slot, $def);
            } else if ($type == 'Range') {
                $html .= '<p><code>' . self::esc($slot) . '</code>'
                    . (self::param_label($slot) !== '' ? ' (' . self::esc(self::param_label($slot)) . ')' : '') . ' — число от ' . self::esc($def['option']['min'] ?? '?')
                    . ' до ' . self::esc($def['option']['max'] ?? '?') . ' (по умолчанию ' . self::esc($def['default'] ?? 0) . ').</p>';
            } else {
                $html .= '<p><code>' . self::esc($slot) . '</code> — число; описания значений в конфиге нет.</p>';
            }
        }
        return $html;
    }

    private static function section_examples($config, $device_id)
    {
        $html = '<h4>Примеры вызова для этого устройства</h4>';
        $lines = array();
        $template = self::start_template($config);
        $slots = $template ? self::slots($template) : array();
        foreach (array('Course', 'SmartCourse') as $key) {
            if (!$slots || empty($config[$key]) || !is_array($config[$key])) {
                continue;
            }
            $items = self::sorted($config[$key]);
            $id = key($items);
            $course = current($items);
            $lines[] = '// ' . $key . ' ' . $id . ': ' . self::label($course['name'] ?? $id);
            $lines[] = 'callMethodSafe("LGsmartthinq.start_wash", array(' . $device_id . ', ' . $id . '));';
            $over = array();
            foreach (($course['function'] ?? array()) as $f) {
                $v = $f['value'] ?? '';
                if (count($over) < 2 && in_array($v, $slots) && ($config['Value'][$v]['type'] ?? '') == 'Enum') {
                    $over[] = "    '" . $v . "' => " . (int)($f['default'] ?? 0) . ',';
                }
            }
            if ($over) {
                $lines[] = '// то же с переопределением параметров (остальное - по умолчанию курса)';
                $lines[] = 'callMethodSafe("LGsmartthinq.start_wash", array(' . $device_id . ', ' . $id . ', array(';
                $lines = array_merge($lines, $over);
                $lines[] = ')));';
            }
            $lines[] = '';
        }
        $smart = self::smart_actions($config);
        $actions_all = $config['ControlWifi']['action'] ?? array();
        foreach ($actions_all as $name => $action) {
            $method = self::$ACTION_METHODS[$name] ?? null;
            if ($name == 'OperationStop') {
                $lines[] = 'callMethodSafe("LGsmartthinq.pause_wash", array(' . $device_id . '));  // пауза (та же команда OperationStop)';
                if (isset($actions_all['OperationStart'])) {
                    $lines[] = 'callMethodSafe("LGsmartthinq.resume_wash", array(' . $device_id . '));  // продолжить из PAUSE (Start с данными из мониторинга)';
                }
            }
            if ($method && $method != 'start_wash') {
                $lines[] = 'callMethodSafe("LGsmartthinq.' . $method . '", array(' . $device_id . '));  // ' . $name;
            } else if (!$method && isset($smart[$name])) {
                $lines[] = 'callMethodSafe("LGsmartthinq.start_smart_mode", array(' . $device_id . ", '" . $smart[$name] . "'));  // " . $name
                    . ' (готовый старт со своими параметрами из конфига модели)';
            }
        }
        if (!$lines) {
            return $html . '<p>Для этого типа в конфиге нет действий, которые вызывает модуль.</p>';
        }
        return $html . '<pre>' . self::esc(implode("\n", $lines)) . '</pre>'
            . '<p class="help-block">Остальные способы запуска (связанное свойство, кнопка на вкладке) — выше.</p>';
    }

    # Допустимые значения поля опроса одной строкой: Enum - "код = текст", Range - диапазон
    private static function value_summary($config, $name)
    {
        $def = $config['Value'][$name] ?? null;
        if (!is_array($def)) {
            return '';
        }
        $type = $def['type'] ?? '';
        if ($type == 'Enum') {
            $parts = array();
            foreach (self::sorted((array)($def['option'] ?? array())) as $code => $text) {
                $parts[] = $code . ' = ' . self::label(is_scalar($text) ? $text : '');
            }
            return implode('; ', $parts);
        }
        if ($type == 'Range') {
            return 'число ' . ($def['option']['min'] ?? '?') . '..' . ($def['option']['max'] ?? '?');
        }
        if ($type == 'Bit') {
            return 'биты-флаги (см. выше)';
        }
        if ($type == 'Reference') {
            return 'код из списка ' . implode(', ', (array)($def['option'] ?? array()));
        }
        return '';
    }

    private static function section_monitoring($config)
    {
        $protocol = $config['Monitoring']['protocol'] ?? null;
        if (!is_array($protocol) || !$protocol) {
            return '';
        }
        $html = '<h4>Что читает опрос устройства (вкладка &laquo;Данные&raquo;)</h4>'
            . '<table class="table table-striped"><tr><th>Свойство</th><th>Байт</th><th>Что это</th><th>Значения</th></tr>';
        foreach ($protocol as $field) {
            if (!is_array($field) || !isset($field['value'])) {
                continue;
            }
            $name = $field['value'];
            $html .= '<tr><td><code>' . self::esc($name) . '</code></td><td>' . self::esc($field['startByte'] ?? '')
                . '</td><td>' . self::esc(self::param_label($name, (string)($field['_comment'] ?? ''))) . '</td><td>'
                . self::esc(self::value_summary($config, $name)) . '</td></tr>';
        }
        return $html . '</table><p class="help-block">Поля-биты (<code>Option1</code>, <code>Option2</code>) '
            . 'раскладываются в отдельные свойства по именам флагов.</p>';
    }
}
