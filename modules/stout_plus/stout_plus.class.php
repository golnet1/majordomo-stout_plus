<?php
/**
 * Majordomo: Stout Plus — обмен с веб-интерфейсом котла по HTTP.
 *
 * Чтение: GET JSON с устройства (проверено на LAN: /main_params, /other_params, /additional_params,
 * /get_iweek_schedule без пароля). При ответе 401 — повтор с сессией по Login/Password из объекта.
 *
 * Запись по LAN: POST JSON на корень котла, например http://192.168.88.6/change_rmtrg с телом [21.5]
 * (как ThermostatController: Content-Type application/json, тело "[".$data."]").
 * ГВС: уставка — POST http://IP/change_dhwtrg; вкл/выкл — POST http://IP/switch_dhw с телом [1] или [0].
 *
 * Изменение writable-свойств объекта в MD должно вызывать этот же модуль через LINKED_MODULES в pvalues
 * (функция ядра addLinkedProperty); после записи и при опросе котла значения в объект пишутся с
 * setProperty(..., array('stout_plus'=>1)), чтобы не зациклить modulePropertySet и не дёргать котёл при poll.
 *
 * @package MajorDoMo
 */

class stout_plus extends module
{
    /**
     * Свойства, изменение которых в MD отправляется на котёл.
     * На каждое — метод handleWritable* и запись в writablePropertyHandlerMap().
     */
    protected static $writableProps = array(
        'settedTemperatureOfDHW', // уставка ГВС
        'SetTempCarrier',         // уставка теплоносителя
        'setTempRoom',            // уставка комнаты (на устройство уходит как setTempRoomMode)
        'setMode',                // режим (число, как в JSON main_params); на котёл: POST JSON switch_mode
        'SetDepNumber',           // уличный режим: JSON change_outtrg
        'settedDHWmode',          // ГВС вкл 1 / выкл 0 → JSON switch_dhw
        'iweekSchedule',          // недельное расписание → POST JSON set_iweek_schedule
        'amountActiveLevelsAtNight', // макс. мощность ночью → форма /apply_power_day
        'amountActiveLevelsPerDay',  // макс. мощность днём → форма /apply_power_day
        'dayTime',                   // время режима «день» → форма /apply_power_day
        'nightTime',                 // время режима «ночь» → форма /apply_power_day
        'Antil_trn',                 // антилегионелла вкл/выкл → форма /apply_alig_page
        'Antil_temp',                // температура антилегионеллы → форма /apply_alig_page
        'Antil_wday_str',            // день недели антилегионеллы → форма /apply_alig_page
        'set_time_legionella',       // час включения антилегионеллы → форма /apply_alig_page
        'SetMaxTempCarrier',         // макс. температура теплоносителя → форма /apply_other_page
        'PumpLag',                   // выбег насоса → форма /apply_other_page
        'DHWLevel',                  // мощность ГВС → POST JSON change_pwrlst
    );

    public function __construct()
    {
        $this->name = 'stout_plus';
        $this->title = 'Stout Plus';
        $this->module_category = '<#LANG_SECTION_DEVICES#>';
        $this->checkInstalled();
    }

    public function install($data = '')
    {
        $this->installDatabase();
        parent::install($data);
    }

    /**
     * Снятие с проекта: ядро удаляет только project_modules и .installed.
     * Объект, класс и шаблоны на диске ядро само не удаляет — см. uninstallDatabase().
     */
    public function uninstall($data = '')
    {
        $this->uninstallDatabase();
        parent::uninstall();
    }

    public function getConfig()
    {
        parent::getConfig();
        if (!isset($this->config['LINKED_OBJECT']) || $this->config['LINKED_OBJECT'] === '') {
            $this->config['LINKED_OBJECT'] = 'stout_boiler';
        }
        if (!isset($this->config['BOILER_IP'])) {
            $this->config['BOILER_IP'] = '';
        }
        if (!isset($this->config['BOILER_LOGIN'])) {
            $this->config['BOILER_LOGIN'] = '';
        }
        if (!isset($this->config['BOILER_PASSWORD'])) {
            $this->config['BOILER_PASSWORD'] = '';
        }
        if (!array_key_exists('FULL_UNINSTALL_ON_REMOVE', $this->config)) {
            $this->config['FULL_UNINSTALL_ON_REMOVE'] = '0';
        }
    }

    /** IP из настроек модуля или, если пусто, из объекта */
    protected function connIp($obj = null)
    {
        $this->getConfig();
        $ip = isset($this->config['BOILER_IP']) ? trim($this->config['BOILER_IP']) : '';
        if ($ip !== '') {
            return $ip;
        }
        if ($obj) {
            return trim((string)$obj->getProperty('IP'));
        }
        return '';
    }

    protected function connLogin($obj = null)
    {
        $this->getConfig();
        $v = isset($this->config['BOILER_LOGIN']) ? trim($this->config['BOILER_LOGIN']) : '';
        if ($v !== '') {
            return $v;
        }
        if ($obj) {
            return trim((string)$obj->getProperty('Login'));
        }
        return '';
    }

    protected function connPassword($obj = null)
    {
        $this->getConfig();
        $v = isset($this->config['BOILER_PASSWORD']) ? (string)$this->config['BOILER_PASSWORD'] : '';
        if ($v !== '') {
            return $v;
        }
        if ($obj) {
            return (string)$obj->getProperty('Password');
        }
        return '';
    }

    /** Записать учётные данные из конфига в свойства объекта (для сценариев и истории). */
    protected function pushCredentialsToObject()
    {
        $obj = $this->boilerObject();
        if (!$obj) {
            return;
        }
        $this->getConfig();
        if (isset($this->config['BOILER_IP']) && $this->config['BOILER_IP'] !== '') {
            $this->objectSetPropertyNoStoutLink($obj, 'IP', $this->config['BOILER_IP']);
        }
        if (array_key_exists('BOILER_LOGIN', $this->config)) {
            $this->objectSetPropertyNoStoutLink($obj, 'Login', $this->config['BOILER_LOGIN']);
        }
        if (array_key_exists('BOILER_PASSWORD', $this->config) && $this->config['BOILER_PASSWORD'] !== '') {
            $this->objectSetPropertyNoStoutLink($obj, 'Password', $this->config['BOILER_PASSWORD']);
        }
    }

    /**
     * Запись свойства объекта без вызова этого модуля по LINKED_MODULES (вызов modulePropertySet идёт отдельным HTTP-запросом).
     */
    protected function objectSetPropertyNoStoutLink($obj, $property, $value)
    {
        if (!$obj || !is_object($obj)) {
            return;
        }
        $obj->setProperty($property, $value, array($this->name => 1));
    }

    /**
     * Привязка writable-свойств к модулю: смена из сценария/панели объектов → propertySetHandle.
     */
    protected function linkWritableBoilerPropertiesToModule()
    {
        if (!function_exists('addLinkedProperty')) {
            return;
        }
        $this->getConfig();
        $ot = $this->getLinkedTitle();
        foreach (self::$writableProps as $prop) {
            addLinkedProperty($ot, $prop, $this->name);
        }
    }

    /**
     * Подписи и история значений 30 суток для ключевых свойств класса StoutBoiler (запись в `properties`, OBJECT_ID=0).
     *
     * @param int|null $classId ID класса; если null — берётся StoutBoiler из БД.
     */
    protected function applyStoutBoilerPropertyHistoryAndLabels($classId = null)
    {
        if ($classId === null) {
            $row = SQLSelectOne("SELECT ID FROM classes WHERE TITLE='StoutBoiler'");
            if (!isset($row['ID'])) {
                return;
            }
            $classId = (int)$row['ID'];
        } else {
            $classId = (int)$classId;
        }
        if ($classId <= 0) {
            return;
        }
        $map = array(
            'SensTemp0' => 'Первый датчик температуры',
            'ActValTempCarrier' => 'Температура теплоносителя',
            'ActPress' => 'Давление в системе',
            'CurrPwr_str' => 'Потребляемая мощность',
            'SensTemp1' => 'Второй датчик температуры',
            'temperatureOfDHW' => 'Температура ГВС',
        );
        $days = 30;
        foreach ($map as $title => $desc) {
            $p = SQLSelectOne(
                "SELECT * FROM properties WHERE CLASS_ID=" . $classId . " AND OBJECT_ID=0 AND TITLE='" . DBSafe($title) . "'"
            );
            if (!isset($p['ID'])) {
                continue;
            }
            $p['KEEP_HISTORY'] = $days;
            $p['DESCRIPTION'] = $desc;
            SQLUpdate('properties', $p);
        }
    }

    protected function getLinkedTitle()
    {
        $this->getConfig();
        $t = isset($this->config['LINKED_OBJECT']) ? trim($this->config['LINKED_OBJECT']) : '';
        return $t === '' ? 'stout_boiler' : $t;
    }

    /** @return object|null */
    protected function boilerObject()
    {
        return getObject($this->getLinkedTitle());
    }

    protected function cookiePath($ip, $login)
    {
        return sys_get_temp_dir() . '/stout_plus_' . md5($ip . '|' . $login) . '.cookie';
    }

    /**
     * Отладочный журнал отправки/проверки записи на котёл (DebMes, раздел stout_plus_write_dbg).
     */
    protected function writeDebug($line)
    {
        DebMes($line, 'stout_plus_write_dbg');
    }

    /**
     * Краткое представление POST для лога (* — поля из запроса пользователя).
     */
    protected function debugFormatPostBody(array $post, array $highlightKeys, $maxPairs = 45)
    {
        $lines = array();
        $aq = (isset($post['action']) ? $post['action'] : '') . ' / ' . (isset($post['query']) ? $post['query'] : '');
        $lines[] = 'action/query: ' . $aq;
        $keys = array_keys($post);
        sort($keys, SORT_STRING);
        $hi = array_flip($highlightKeys);
        $n = 0;
        foreach ($keys as $k) {
            if ($n >= $maxPairs) {
                $lines[] = '… всего пар в POST: ' . count($post);
                break;
            }
            $mark = isset($hi[$k]) ? '*' : ' ';
            $v = isset($post[$k]) ? (string)$post[$k] : '';
            $v = str_replace(array("\r", "\n"), ' ', $v);
            if (strlen($v) > 80) {
                $v = substr($v, 0, 80) . '…';
            }
            $lines[] = $mark . $k . '=' . $v;
            $n++;
        }
        return implode("\n", $lines);
    }

    /**
     * Фрагмент ответа устройства для лога (без мегабайт текста).
     */
    protected function debugHttpBodySnippet($body, $maxLen = 450)
    {
        if (!is_string($body) || $body === '') {
            return '(пустой ответ)';
        }
        $s = preg_replace('/\s+/u', ' ', $body);
        if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') > $maxLen) {
            return mb_substr($s, 0, $maxLen, 'UTF-8') . '…';
        }
        if (strlen($s) > $maxLen) {
            return substr($s, 0, $maxLen) . '…';
        }
        return $s;
    }

    /**
     * Сессия для записи + HTML /boiler_data (разбор скрытых полей формы).
     * @return array ok, html, code
     */
    protected function authenticateForWrite($obj, $cookieFile, $writePath)
    {
        $ip = $this->connIp($obj);
        $login = $this->connLogin($obj);
        $pass = $this->connPassword($obj);
        if ($ip === '') {
            return array('ok' => false, 'html' => '', 'code' => 0);
        }
        if ($login === '' || $pass === '') {
            DebMes('stout_plus_write: для записи укажите и логин, и пароль в настройках модуля', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => 0);
        }
        $body = http_build_query(array(
            'action' => 'auth',
            'query' => 'login',
            'login' => $login,
            'psw' => $pass,
        ));
        $loginUrls = array(
            'http://' . $ip . '/_ac',
            'http://' . $ip . '/',
            'http://' . $ip . $writePath,
        );
        $loginRespAc = '';
        $loginCodeAc = 0;
        $acUrl = 'http://' . $ip . '/_ac';
        foreach ($loginUrls as $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIEJAR => $cookieFile,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER => array('Content-Type: application/x-www-form-urlencoded'),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; rv:120.0) Gecko/20100101 Firefox/120.0',
            ));
            $loginRespLast = curl_exec($ch);
            $loginCodeLast = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($url === $acUrl) {
                $loginRespAc = is_string($loginRespLast) ? $loginRespLast : '';
                $loginCodeAc = $loginCodeLast;
            }
        }
        if ($loginCodeAc === 401) {
            DebMes('stout_plus_write: неверные логин или пароль (HTTP 401 при входе на /_ac)', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => 401);
        }
        if ($loginRespAc !== '' && $this->responseLooksLikeWrongCredentials($loginRespAc)) {
            DebMes('stout_plus_write: неверные логин или пароль (ответ /_ac на попытку входа)', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => 0);
        }
        $warm = 'http://' . $ip . $writePath;
        $doGet = function ($useBasic) use ($warm, $cookieFile, $ip, $login, $pass) {
            $ch = curl_init($warm);
            $opt = array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIEJAR => $cookieFile,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 18,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => array(
                    'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                    'Referer: http://' . $ip . '/_ac',
                ),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; rv:120.0) Gecko/20100101 Firefox/120.0',
            );
            if ($useBasic && $login !== '' && $pass !== '') {
                $opt[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
                $opt[CURLOPT_USERPWD] = $login . ':' . $pass;
            }
            curl_setopt_array($ch, $opt);
            $html = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return array($code, $html);
        };
        list($warmCode, $warmHtml) = $doGet(false);
        $warmUsedBasic = false;
        if ($warmCode === 401 && $login !== '' && $pass !== '') {
            list($warmCode, $warmHtml) = $doGet(true);
            $warmUsedBasic = true;
        }
        $warmStr = is_string($warmHtml) ? $warmHtml : '';
        $nForm = count($this->parseFormInputsFromBoilerHtml($warmStr));
        if ($login !== '' && $pass !== '' && $nForm === 0 && !$warmUsedBasic) {
            list($basicCode, $basicHtml) = $doGet(true);
            if ($basicCode === 200 && is_string($basicHtml) && $basicHtml !== '') {
                $n1 = count($this->parseFormInputsFromBoilerHtml($basicHtml));
                if ($n1 > $nForm) {
                    $warmHtml = $basicHtml;
                    $warmCode = 200;
                    DebMes('stout_plus_write: полей из HTML после GET с Basic: ' . $n1, 'stout_plus');
                }
            }
        }
        $warmStrFinal = is_string($warmHtml) ? $warmHtml : '';
        if ($warmCode === 401) {
            DebMes('stout_plus_write: неверные логин или пароль — нет доступа к ' . $writePath . ' после входа (HTTP 401)', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => 401);
        }
        if ($warmCode !== 200) {
            DebMes('stout_plus_write: нет доступа к ' . $writePath . ' после входа (HTTP ' . $warmCode . ')', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => $warmCode);
        }
        if ($this->responseLooksLikeWrongCredentials($warmStrFinal)) {
            DebMes('stout_plus_write: неверные логин или пароль (страница похожа на ошибку входа)', 'stout_plus');
            return array('ok' => false, 'html' => '', 'code' => 0);
        }
        return array(
            'ok' => true,
            'html' => $warmStrFinal,
            'code' => $warmCode,
        );
    }

    /**
     * Текст ответа похож на отказ в авторизации (язык интерфейса котла может быть разным).
     */
    protected function responseLooksLikeWrongCredentials($html)
    {
        if ($html === '' || !is_string($html)) {
            return false;
        }
        $needles = array(
            'ошибка аутентификации',
            'ошибка авторизации',
            'неверн',
            'неверный пароль',
            'неверный логин',
            'неверное имя',
            'доступ запрещён',
            'access denied',
            'wrong password',
            'invalid password',
            'login failed',
            'authentication failed',
            'bad credentials',
        );
        foreach ($needles as $n) {
            if (function_exists('mb_stripos')) {
                if (mb_stripos($html, $n, 0, 'UTF-8') !== false) {
                    return true;
                }
            } elseif (stripos($html, $n) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Поля input/button из HTML: сначала первая form, затем любые input по всему документу
     * (у Stout часто нет классической form — только разбросанные input).
     */
    protected function parseFormInputsFromBoilerHtml($html)
    {
        $out = array();
        if ($html === '') {
            return $out;
        }
        $attrName = function ($attrs) {
            if (preg_match('/\bname\s*=\s*("|\')([^"\']*)\1/i', $attrs, $nm)) {
                return $nm[2];
            }
            if (preg_match('/\bname\s*=\s*([^\s\/>]+)/i', $attrs, $nm)) {
                return $nm[1];
            }
            return null;
        };
        $attrValue = function ($attrs) {
            if (preg_match('/\bvalue\s*=\s*("|\')([^"\']*)\1/i', $attrs, $vm)) {
                return html_entity_decode($vm[2], ENT_QUOTES | ENT_HTML401, 'UTF-8');
            }
            if (preg_match('/\bvalue\s*=\s*([^\s\/>]+)/i', $attrs, $vm)) {
                return html_entity_decode($vm[1], ENT_QUOTES | ENT_HTML401, 'UTF-8');
            }
            return '';
        };
        $parseInputAttrs = function ($attrs) use ($attrName, $attrValue) {
            $name = $attrName($attrs);
            if ($name === null || $name === '') {
                return null;
            }
            if (preg_match('/\btype\s*=\s*["\']file["\']/i', $attrs)) {
                return null;
            }
            if (preg_match('/\btype\s*=\s*["\']button["\']/i', $attrs) || preg_match('/\btype\s*=\s*["\']image["\']/i', $attrs)) {
                return null;
            }
            if (preg_match('/\btype\s*=\s*["\']submit["\']/i', $attrs)) {
                return array($name, $attrValue($attrs));
            }
            if (preg_match('/\btype\s*=\s*["\']checkbox["\']/i', $attrs) && !preg_match('/\bchecked\b/i', $attrs)) {
                return null;
            }
            return array($name, $attrValue($attrs));
        };
        if (preg_match('/<form[^>]*>(.*?)<\/form>/is', $html, $fm)) {
            if (preg_match_all('/<input\b[^>]*>/i', $fm[1], $blocks)) {
                foreach ($blocks[0] as $full) {
                    if (!preg_match('/<input\b([^>]*)>/i', $full, $m)) {
                        continue;
                    }
                    $pair = $parseInputAttrs($m[1]);
                    if ($pair !== null) {
                        $out[$pair[0]] = $pair[1];
                    }
                }
            }
            if (preg_match_all('/<button\b[^>]+>([^<]*)<\/button>/i', $fm[1], $bm, PREG_SET_ORDER)) {
                foreach ($bm as $row) {
                    if (!preg_match('/<button\b([^>]*)>/i', $row[0], $bm2)) {
                        continue;
                    }
                    if (!preg_match('/\btype\s*=\s*["\']submit["\']/i', $bm2[1])) {
                        continue;
                    }
                    $nmName = $attrName($bm2[1]);
                    if ($nmName === null || $nmName === '') {
                        continue;
                    }
                    $out[$nmName] = trim(html_entity_decode(strip_tags($row[1]), ENT_QUOTES | ENT_HTML401, 'UTF-8'));
                }
            }
        }
        if (preg_match_all('/<input\b[^>]*>/i', $html, $blocks)) {
            foreach ($blocks[0] as $full) {
                if (!preg_match('/<input\b([^>]*)>/i', $full, $m)) {
                    continue;
                }
                $pair = $parseInputAttrs($m[1]);
                if ($pair === null) {
                    continue;
                }
                if (!array_key_exists($pair[0], $out)) {
                    $out[$pair[0]] = $pair[1];
                }
            }
        }
        if (preg_match_all('/<textarea\b([^>]*)>([^<]*)<\/textarea>/is', $html, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $row) {
                $nmName = $attrName($row[1]);
                if ($nmName === null || $nmName === '') {
                    continue;
                }
                if (!array_key_exists($nmName, $out)) {
                    $out[$nmName] = trim(html_entity_decode($row[2], ENT_QUOTES | ENT_HTML401, 'UTF-8'));
                }
            }
        }
        if (preg_match_all('/<select\b([^>]*)>(.*?)<\/select>/is', $html, $sm, PREG_SET_ORDER)) {
            foreach ($sm as $row) {
                $nmName = $attrName($row[1]);
                if ($nmName === null || $nmName === '') {
                    continue;
                }
                if (array_key_exists($nmName, $out)) {
                    continue;
                }
                $inner = $row[2];
                $val = '';
                if (preg_match('/<option\b[^>]*\bselected\b[^>]*\bvalue\s*=\s*("|\')([^"\']*)\1/i', $inner, $om)) {
                    $val = html_entity_decode($om[2], ENT_QUOTES | ENT_HTML401, 'UTF-8');
                } elseif (preg_match('/<option\b[^>]*\bvalue\s*=\s*("|\')([^"\']*)\1[^>]*\bselected\b/i', $inner, $om)) {
                    $val = html_entity_decode($om[2], ENT_QUOTES | ENT_HTML401, 'UTF-8');
                } elseif (preg_match('/<option\b[^>]*\bvalue\s*=\s*([^\s>]+)/i', $inner, $om)) {
                    $val = html_entity_decode($om[1], ENT_QUOTES | ENT_HTML401, 'UTF-8');
                }
                $out[$nmName] = $val;
            }
        }
        return $out;
    }

    /**
     * Текущие значения main_params как плоский массив для POST (подмес к форме).
     */
    protected function mainParamsAsPostArray($obj)
    {
        $j = $this->httpGetJson($obj, '/main_params', true);
        if (!$j || !is_object($j)) {
            return array();
        }
        $out = array();
        foreach (get_object_vars($j) as $k => $v) {
            if (is_object($v) || is_array($v)) {
                continue;
            }
            if ($v === null) {
                $out[$k] = '';
                continue;
            }
            $s = (string)$v;
            if (strpos($s, '<') !== false && strpos($s, '>') !== false) {
                $s = trim(strip_tags($s));
            }
            $out[$k] = $s;
        }
        return $out;
    }

    /**
     * Сбор тела POST: подсказки из HTML + снимок /main_params + наши поля (главные).
     */
    protected function mergeWritePayload($obj, $writePath, $pageHtml, array $userFields)
    {
        $fromForm = $this->parseFormInputsFromBoilerHtml($pageHtml);
        $fromJson = array();
        if (count($fromForm) < 5) {
            $fromJson = $this->mainParamsAsPostArray($obj);
        }
        $base = array_merge($fromJson, $fromForm);
        $post = array_merge($base, $userFields);
        $hasFullCmd = isset($post['action']) && $post['action'] !== '' && isset($post['query']) && $post['query'] !== '';
        if (!$hasFullCmd) {
            $post['action'] = 'save';
            $post['query'] = 'post_boiler_data';
        }
        DebMes('stout_plus_write: полей в POST: ' . count($post) . ', из формы HTML: ' . count($fromForm), 'stout_plus');
        $this->writeDebug(
            "mergeWritePayload:\n" . $this->debugFormatPostBody($post, array_keys($userFields))
        );
        return $post;
    }

    /**
     * Повторить POST-логина как в браузере (сохранение cookie) — для чтения JSON.
     */
    protected function authenticateSession($obj, $cookieFile)
    {
        $ip = $this->connIp($obj);
        $login = $this->connLogin($obj);
        $pass = $this->connPassword($obj);
        if ($ip === '' || $login === '' || $pass === '') {
            return false;
        }
        $body = http_build_query(array(
            'action' => 'auth',
            'query' => 'login',
            'login' => $login,
            'psw' => $pass,
        ));
        foreach (array('http://' . $ip . '/_ac', 'http://' . $ip . '/') as $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIEJAR => $cookieFile,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER => array('Content-Type: application/x-www-form-urlencoded'),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (MajorDoMo Stout Plus)',
            ));
            curl_exec($ch);
            curl_close($ch);
        }
        return true;
    }

    /**
     * GET JSON; при 401 — залогиниться и повторить один раз.
     */
    protected function httpGetJson($obj, $path, $tryAuth = true)
    {
        $ip = $this->connIp($obj);
        if ($ip === '') {
            return null;
        }
        $cookieFile = $this->cookiePath($ip, $this->connLogin($obj));

        $exec = function ($useCookie) use ($ip, $path, $cookieFile, $obj) {
            $url = 'http://' . $ip . $path;
            $ch = curl_init($url);
            $opt = array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => array(
                    'Accept: application/json, */*',
                    'X-Requested-With: XMLHttpRequest',
                ),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (MajorDoMo Stout Plus)',
            );
            if ($useCookie) {
                $opt[CURLOPT_COOKIEJAR] = $cookieFile;
                $opt[CURLOPT_COOKIEFILE] = $cookieFile;
            }
            curl_setopt_array($ch, $opt);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return array($code, $raw);
        };

        list($code, $raw) = $exec(false);
        if ($code === 401 && $tryAuth && $this->authenticateSession($obj, $cookieFile)) {
            list($code, $raw) = $exec(true);
        }
        if ($code === 401 && $tryAuth) {
            DebMes('stout_plus: неверные логин или пароль — HTTP 401 при ' . $path, 'stout_plus');
        }
        if ($code !== 200 || $raw === false || $raw === '') {
            if ($code !== 200) {
                DebMes('stout_plus: HTTP ' . $code . ' ' . $path, 'stout_plus');
            }
            return null;
        }
        $data = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            DebMes('stout_plus: JSON ' . json_last_error_msg() . ' ' . $path, 'stout_plus');
            return null;
        }
        return $data;
    }

    /**
     * Сверка записанных полей с /main_params (уставки и режим на котле могут применяться с задержкой).
     * Для setMode делаются несколько опросов: сверка сразу после POST часто даёт ложный отказ.
     *
     * @param array $requested поля, которые пользователь хотел изменить (имена как в JSON main_params).
     */
    protected function verifyWriteAgainstMainParams($obj, array $requested)
    {
        if (empty($requested)) {
            return true;
        }
        $hasSetMode = isset($requested['setMode']);
        $retryField = $hasSetMode ? 'setMode' : (isset($requested['settedTemperatureOfDHW']) ? 'settedTemperatureOfDHW' : null);
        $maxAttempts = $retryField !== null ? 4 : 1;
        $bad = array();
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            if ($attempt === 0) {
                $this->writeDebug('verify: ждём 0,9 с и запрашиваем /main_params (попытка ' . ($attempt + 1) . '/' . $maxAttempts . '): ' . implode(', ', array_keys($requested)));
                usleep(900000);
            } else {
                $this->writeDebug('verify: задержка перед повторной сверкой ' . $retryField . ', 1,2 с (попытка ' . ($attempt + 1) . '/' . $maxAttempts . ')');
                usleep(1200000);
            }
            $j = $this->httpGetJson($obj, '/main_params', true);
            if (!$j || !is_object($j)) {
                if ($attempt === 0) {
                    DebMes('stout_plus_write: проверка записи пропущена — нет /main_params после POST', 'stout_plus');
                    $this->writeDebug('verify: /main_params не получен (null или не JSON) — числовая сверка не делалась');
                    return true;
                }
                break;
            }
            $bad = $this->compareMainParamsToRequested($j, $requested);
            if (empty($bad)) {
                $this->writeDebug('verify: ИТОГ — проверяемые поля совпали с /main_params (в пределах допуска)');
                return true;
            }
            if ($retryField === null) {
                break;
            }
            $onlyRetryForField = false;
            foreach ($bad as $line) {
                if (strpos($line, $retryField . ':') === 0) {
                    $onlyRetryForField = true;
                    break;
                }
            }
            if (!$onlyRetryForField) {
                break;
            }
        }
        if (!empty($bad)) {
            DebMes('stout_plus_write: данные на котле не совпали после POST: ' . implode('; ', $bad), 'stout_plus');
            $this->writeDebug('verify: ИТОГ — не совпало: ' . implode('; ', $bad));
            return false;
        }
        return true;
    }

    /**
     * @param object $j decoded /main_params
     * @param array $requested имена полей JSON => ожидаемое значение
     * @return array список сообщений о несовпадениях
     */
    protected function compareMainParamsToRequested($j, array $requested)
    {
        $bad = array();
        foreach ($requested as $field => $wantRaw) {
            $wantStr = trim((string)$wantRaw);
            if (!property_exists($j, $field)) {
                $this->writeDebug('verify: поле «' . $field . '» отсутствует в ответе /main_params (ожидали установить «' . $wantStr . '»)');
                continue;
            }
            $got = $j->$field;
            $gotType = gettype($got);
            $gotStr = is_string($got) ? trim(strip_tags($got)) : (string)$got;
            $gotSnippet = strlen($gotStr) > 100 ? (substr($gotStr, 0, 100) . '…') : $gotStr;
            $this->writeDebug('verify: ' . $field . ' — отправляли «' . $wantStr . '», на котле сейчас «' . $gotSnippet . '» (тип ' . $gotType . ')');
            if ($field === 'setMode' || $field === 'settedDHWmode' || $field === 'SetDepNumber') {
                if ((string)(int)$gotStr !== (string)(int)$wantStr) {
                    $bad[] = $field . ': ожидали ' . $wantStr . ', на котле ' . $gotStr;
                }
                continue;
            }
            $wantF = (float)str_replace(',', '.', $wantStr);
            $gotF = (float)str_replace(',', '.', $gotStr);
            $diff = abs($wantF - $gotF);
            $this->writeDebug('verify: ' . $field . ' численно |ожидание−факт|=' . $diff);
            if ($diff > 0.51) {
                $bad[] = $field . ': ожидали ' . $wantStr . ', на котле ' . $gotStr;
            }
        }
        return $bad;
    }

    /**
     * Тело POST как в ThermostatController: "[" . значение . "]" (один скаляр в «массиве»).
     * URL: http://IP/change_rmtrg, http://IP/switch_mode и т.д.
     */
    protected function formatJsonBracketBody($endpoint, $value)
    {
        $endpoint = ltrim($endpoint, '/');
        $s = str_replace(',', '.', trim((string)$value));
        if ($endpoint === 'switch_mode') {
            return '[' . (int)(float)$s . ']';
        }
        if ($endpoint === 'switch_dhw') {
            return '[' . (((int)(float)$s) !== 0 ? 1 : 0) . ']';
        }
        if ($s !== '' && is_numeric($s)) {
            return '[' . $s . ']';
        }
        $payload = json_encode(array($value));
        return $payload !== false ? $payload : '[]';
    }

    /**
     * POST JSON на http://IP/имя_обработчика (тело [значение]), как у контроллера котла Stout в LAN.
     * Если передан $rawBody, он отправляется как есть (например, расписание целиком).
     */
    protected function httpPostJsonBracket($obj, $endpoint, $value, $rawBody = null)
    {
        $ip = $this->connIp($obj);
        if ($ip === '') {
            return false;
        }
        $login = $this->connLogin($obj);
        $pass = $this->connPassword($obj);
        $endpoint = ltrim((string)$endpoint, '/');
        $url = 'http://' . $ip . '/' . $endpoint;
        $body = $rawBody === null ? $this->formatJsonBracketBody($endpoint, $value) : (string)$rawBody;
        $this->writeDebug('jsonApi POST ' . $url . ' body=' . $body);

        $cookieFile = $this->cookiePath($ip, $login);
        $attempt = function ($useCookie, $useBasic) use ($url, $body, $cookieFile, $login, $pass) {
            $opt = array(
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 18,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (MajorDoMo Stout Plus JSON)',
            );
            if ($useCookie) {
                $opt[CURLOPT_COOKIEJAR] = $cookieFile;
                $opt[CURLOPT_COOKIEFILE] = $cookieFile;
            }
            if ($useBasic && $login !== '' && $pass !== '') {
                $opt[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
                $opt[CURLOPT_USERPWD] = $login . ':' . $pass;
            }
            $ch = curl_init();
            curl_setopt_array($ch, $opt);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return array($code, $resp, $err);
        };

        list($code, $resp, $err) = $attempt(false, false);
        if ($code === 401 && $login !== '' && $pass !== '') {
            $this->authenticateSession($obj, $cookieFile);
            list($code, $resp, $err) = $attempt(true, false);
        }
        if ($code === 401 && $login !== '' && $pass !== '') {
            list($code, $resp, $err) = $attempt(true, true);
        }
        if ($code === 401 && $login !== '' && $pass !== '') {
            list($code, $resp, $err) = $attempt(false, true);
        }

        if ($err !== '') {
            DebMes('stout_plus_write: JSON ' . $endpoint . ' curl ' . $err, 'stout_plus');
            return false;
        }
        if ($code < 200 || $code >= 300) {
            DebMes('stout_plus_write: JSON ' . $endpoint . ' HTTP ' . $code, 'stout_plus');
            $this->writeDebug('jsonApi HTTP ' . $code . ' fragment: ' . $this->debugHttpBodySnippet(is_string($resp) ? $resp : ''));
            return false;
        }
        $this->writeDebug('jsonApi OK HTTP ' . $code . ' fragment: ' . $this->debugHttpBodySnippet(is_string($resp) ? $resp : ''));
        return true;
    }

    /**
     * Не слать JSON, если значение совпадает с привязанным объектом (форма всегда подставляет текущий setMode и т.д.).
     */
    protected function filterMdWritablesUnchangedRelativeToObject($obj, array $mdPropValues)
    {
        if (!$obj || empty($mdPropValues)) {
            return $mdPropValues;
        }
        foreach ($mdPropValues as $key => $val) {
            $cur = $obj->getProperty($key);
            if ($cur === null || $cur === '') {
                continue;
            }
            $valStr = trim((string)$val);
            if ($key === 'setMode' || $key === 'settedDHWmode' || $key === 'SetDepNumber') {
                if ((string)(int)$cur === (string)(int)$valStr) {
                    unset($mdPropValues[$key]);
                }
                continue;
            }
            if (in_array($key, array('SetTempCarrier', 'setTempRoom', 'settedTemperatureOfDHW'), true)) {
                $want = (float)str_replace(',', '.', $valStr);
                $have = (float)str_replace(',', '.', trim((string)$cur));
                if (abs($want - $have) < 0.051) {
                    unset($mdPropValues[$key]);
                }
            }
        }
        return $mdPropValues;
    }

    protected function verifyDeviceFieldsFromMdProps(array $mdPropValues)
    {
        $verify = array();
        foreach ($mdPropValues as $md => $val) {
            $verify[$this->deviceFieldForProperty($md)] = $val;
        }
        return $verify;
    }

    /**
     * Набор уставок: только JSON-эндпоинты на корне котла; затем сверка с /main_params.
     */
    protected function sendWritablesToDevice($obj, array $mdPropValues)
    {
        if (empty($mdPropValues)) {
            return true;
        }
        $mdPropValues = $this->filterMdWritablesUnchangedRelativeToObject($obj, $mdPropValues);
        if (empty($mdPropValues)) {
            $this->writeDebug('sendWritablesToDevice: после фильтра совпадений с объектом отправлять нечего');
            return true;
        }
        $jsonOrder = array(
            'setMode' => 'switch_mode',
            'SetTempCarrier' => 'change_crrtrg',
            'setTempRoom' => 'change_rmtrg',
            'settedTemperatureOfDHW' => 'change_dhwtrg',
            'settedDHWmode' => 'switch_dhw',
            'SetDepNumber' => 'change_outtrg',
        );
        foreach ($jsonOrder as $mdProp => $pathSeg) {
            if (!isset($mdPropValues[$mdProp])) {
                continue;
            }
            if (!$this->httpPostJsonBracket($obj, $pathSeg, $mdPropValues[$mdProp])) {
                return false;
            }
        }
        return $this->verifyWriteAgainstMainParams($obj, $this->verifyDeviceFieldsFromMdProps($mdPropValues));
    }

    /**
     * POST application/x-www-form-urlencoded (сессия + merge) без финальной сверки /main_params.
     */
    protected function httpPostMergedForm($obj, $path, array $fields)
    {
        $ip = $this->connIp($obj);
        if ($ip === '') {
            return false;
        }
        $login = $this->connLogin($obj);
        $pass = $this->connPassword($obj);
        $cookieFile = $this->cookiePath($ip, $login);
        $auth = $this->authenticateForWrite($obj, $cookieFile, $path);
        if (empty($auth['ok'])) {
            return false;
        }
        $post = $this->mergeWritePayload($obj, $path, isset($auth['html']) ? $auth['html'] : '', $fields);
        $this->writeDebug('httpPostMergedForm: поля пользователя: ' . json_encode($fields, JSON_UNESCAPED_UNICODE));
        $url = 'http://' . $ip . $path;
        $refererPath = $path;

        $doPost = function ($targetUrl, $useBasic, $useCookie) use ($ip, $refererPath, $post, $cookieFile, $login, $pass) {
            $headers = array(
                'Content-Type: application/x-www-form-urlencoded',
                'Referer: http://' . $ip . $refererPath,
                'Origin: http://' . $ip,
            );
            $opt = array(
                CURLOPT_URL => $targetUrl,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($post),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; rv:120.0) Gecko/20100101 Firefox/120.0',
            );
            if ($useCookie) {
                $opt[CURLOPT_COOKIEJAR] = $cookieFile;
                $opt[CURLOPT_COOKIEFILE] = $cookieFile;
            }
            if ($useBasic && $login !== '' && $pass !== '') {
                $opt[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
                $opt[CURLOPT_USERPWD] = $login . ':' . $pass;
            }
            $ch = curl_init();
            curl_setopt_array($ch, $opt);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return array($code, $resp, $err);
        };

        $postWithRetries = function ($targetUrl) use ($doPost, $login, $pass) {
            list($code, $resp, $err) = $doPost($targetUrl, false, true);
            if ($code === 401 && $login !== '' && $pass !== '') {
                DebMes('stout_plus_write: POST 401 без Basic — повтор с HTTP Basic (с cookie)', 'stout_plus');
                list($code, $resp, $err) = $doPost($targetUrl, true, true);
            }
            if ($code === 401 && $login !== '' && $pass !== '') {
                DebMes('stout_plus_write: POST 401 cookie+Basic — повтор только Basic без cookie', 'stout_plus');
                list($code, $resp, $err) = $doPost($targetUrl, true, false);
            }
            return array($code, $resp, $err);
        };

        $urlAc = 'http://' . $ip . '/_ac';
        $postEffectiveUrl = '';
        if ($path === '/_ac') {
            list($code, $resp, $err) = $postWithRetries($url);
            $postEffectiveUrl = $url;
        } else {
            list($code, $resp, $err) = $postWithRetries($urlAc);
            $postEffectiveUrl = $urlAc;
            if ($code !== 200) {
                DebMes('stout_plus_write: POST /_ac код ' . $code . ', повтор на ' . $path, 'stout_plus');
                list($code, $resp, $err) = $postWithRetries($url);
                $postEffectiveUrl = $url;
            }
        }

        $this->writeDebug('httpPostMergedForm: URL ' . $postEffectiveUrl . ', HTTP ' . $code . ', len ' . (is_string($resp) ? strlen($resp) : 0));
        if ($code === 200 && $resp !== false) {
            $this->writeDebug('httpPostMergedForm: фрагмент ответа: ' . $this->debugHttpBodySnippet($resp));
        }
        if ($err !== '') {
            DebMes('stout_plus_write: curl ' . $err, 'stout_plus');
            return false;
        }
        if ($code !== 200) {
            DebMes('stout_plus_write: HTTP ' . $code . ' при POST', 'stout_plus');
            return false;
        }
        if ($resp !== false && stripos($resp, 'Ошибка аутентификации') !== false) {
            DebMes('stout_plus_write: ответ содержит «Ошибка аутентификации» (неверные логин или пароль)', 'stout_plus');
            return false;
        }
        return true;
    }

    /**
     * POST формы на котёл и сверка изменённых полей с /main_params.
     */
    protected function httpPostForm($obj, $path, array $fields)
    {
        if (!$this->httpPostMergedForm($obj, $path, $fields)) {
            return false;
        }
        return $this->verifyWriteAgainstMainParams($obj, $fields);
    }

    /** Имя поля на устройстве для POST формы и для сверки с main_params */
    protected function deviceFieldForProperty($prop)
    {
        if ($prop === 'setTempRoom') {
            return 'setTempRoomMode';
        }
        return $prop;
    }

    /** Путь JSON API (от корня котла) для свойства объекта Majordomo */
    protected function jsonEndpointForMdProperty($mdProp)
    {
        $m = array(
            'setMode' => 'switch_mode',
            'SetTempCarrier' => 'change_crrtrg',
            'setTempRoom' => 'change_rmtrg',
            'settedTemperatureOfDHW' => 'change_dhwtrg',
            'settedDHWmode' => 'switch_dhw',
            'SetDepNumber' => 'change_outtrg',
        );
        return isset($m[$mdProp]) ? $m[$mdProp] : null;
    }

    /** Имена режимов в форме ↔ код switch_mode (как в ThermostatController). */
    protected function setModeFormTextToCodeMap()
    {
        return array(
            'Отопление' => 0,
            'Недельный' => 1,
            'Комнатный' => 2,
            'Уличный' => 3,
            'Антизамерзание' => 4,
        );
    }

    /**
     * Значение setMode из формы или сценария: русское имя или 0–4 → код для API.
     * @return int|null
     */
    protected function normalizeSetModeForApi($raw)
    {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return null;
        }
        $map = $this->setModeFormTextToCodeMap();
        if (isset($map[$raw])) {
            return $map[$raw];
        }
        if (is_numeric($raw)) {
            $n = (int)(float)$raw;
            if ($n >= 0 && $n <= 4) {
                return $n;
            }
        }
        return null;
    }

    /**
     * Общая отправка JSON writable-свойства, сверка с main_params и запись в объект.
     *
     * @param object $obj объект Majordomo
     * @param string $mdProp одно из self::$writableProps
     * @param mixed $apiValue значение в запросе к котлу (для verify — с учётом deviceFieldForProperty)
     * @return bool
     */
    protected function commitWritableJsonProperty($obj, $mdProp, $apiValue)
    {
        $endpoint = $this->jsonEndpointForMdProperty($mdProp);
        if ($endpoint === null) {
            DebMes('stout_plus_write: нет JSON endpoint для свойства ' . $mdProp, 'stout_plus');
            return false;
        }
        if (!$this->httpPostJsonBracket($obj, $endpoint, $apiValue)) {
            return false;
        }
        $vf = $this->verifyDeviceFieldsFromMdProps(array($mdProp => $apiValue));
        if (!$this->verifyWriteAgainstMainParams($obj, $vf)) {
            /* Уставка ГВС при выключенном ГВС: пока уставка на котле пустая,
               POST /change_dhwtrg принимается (HTTP 201), но значение не
               сохраняется. Не теряем введённое число — держим его в объекте
               до включения ГВС, а при включении отправим на котёл
               (см. handleWritableSettedDHWmode). */
            if ($mdProp === 'settedTemperatureOfDHW' && $this->deviceDhwTargetIsEmptyWhileOff($obj)) {
                $this->objectSetPropertyNoStoutLink($obj, $mdProp, $apiValue);
                DebMes('stout_plus_write: уставка ГВС удержана в объекте (ГВС выключен, котёл пуст): ' . $apiValue, 'stout_plus');
                return true;
            }
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, $mdProp, $apiValue);
        if ($mdProp === 'settedDHWmode') {
            $this->objectSetPropertyNoStoutLink($obj, 'settedDHWmodeText', (int)$apiValue ? 'Вкл' : 'Выкл');
        }
        DebMes('stout_plus_write: JSON ' . $endpoint . ' ← ' . $mdProp . '=' . $apiValue, 'stout_plus');
        return true;
    }

    /**
     * Котёл держит пустую уставку ГВС, если ГВС выключен и уставка ещё не
     * задавалась; в этом состоянии он игнорирует /change_dhwtrg.
     */
    protected function deviceDhwTargetIsEmptyWhileOff($obj)
    {
        $j = $this->httpGetJson($obj, '/main_params', true);
        if (!is_object($j)) {
            return false;
        }
        if (isset($j->settedDHWmode) && (int)$j->settedDHWmode !== 0) {
            return false;
        }
        return !isset($j->settedTemperatureOfDHW)
            || trim((string)$j->settedTemperatureOfDHW) === '';
    }

    /** @return array имя свойства объекта => handleWritable* */
    protected static function writablePropertyHandlerMap()
    {
        return array(
            'setMode' => 'handleWritableSetMode',
            'SetTempCarrier' => 'handleWritableSetTempCarrier',
            'setTempRoom' => 'handleWritableSetTempRoom',
            'settedTemperatureOfDHW' => 'handleWritableSettedTemperatureOfDHW',
            'SetDepNumber' => 'handleWritableSetDepNumber',
            'settedDHWmode' => 'handleWritableSettedDHWmode',
            'iweekSchedule' => 'handleWritableIweekSchedule',
            'amountActiveLevelsAtNight' => 'handleWritableAmountActiveLevelsAtNight',
            'amountActiveLevelsPerDay' => 'handleWritableAmountActiveLevelsPerDay',
            'dayTime' => 'handleWritableDayTime',
            'nightTime' => 'handleWritableNightTime',
            'Antil_trn' => 'handleWritableAntilTrn',
            'Antil_temp' => 'handleWritableAntilTemp',
            'Antil_wday_str' => 'handleWritableAntilWday',
            'set_time_legionella' => 'handleWritableLegionellaTime',
            'SetMaxTempCarrier' => 'handleWritableSetMaxTempCarrier',
            'PumpLag' => 'handleWritablePumpLag',
            'DHWLevel' => 'handleWritableDHWLevel',
        );
    }

    /** Режим: switch_mode [0–4]; значение — русское имя из формы или 0–4. */
    protected function handleWritableSetMode($obj, $value)
    {
        $modeCode = $this->normalizeSetModeForApi($value);
        if ($modeCode === null) {
            DebMes('stout_plus_write: неизвестное значение setMode: ' . $value, 'stout_plus');
            return false;
        }
        return $this->commitWritableJsonProperty($obj, 'setMode', $modeCode);
    }

    /** Уставка теплоносителя: change_crrtrg */
    protected function handleWritableSetTempCarrier($obj, $value)
    {
        return $this->commitWritableJsonProperty($obj, 'SetTempCarrier', $value);
    }

    /** Уставка комнаты: change_rmtrg (в main_params — setTempRoomMode). */
    protected function handleWritableSetTempRoom($obj, $value)
    {
        return $this->commitWritableJsonProperty($obj, 'setTempRoom', $value);
    }

    /** Уставка ГВС: change_dhwtrg */
    protected function handleWritableSettedTemperatureOfDHW($obj, $value)
    {
        return $this->commitWritableJsonProperty($obj, 'settedTemperatureOfDHW', $value);
    }

    /** Уличная зависимость: change_outtrg */
    protected function handleWritableSetDepNumber($obj, $value)
    {
        return $this->commitWritableJsonProperty($obj, 'SetDepNumber', $value);
    }

    /** ГВС вкл/выкл: switch_dhw [1|0] */
    protected function handleWritableSettedDHWmode($obj, $value)
    {
        $on = (int)(float)$value !== 0;
        if (!$this->commitWritableJsonProperty($obj, 'settedDHWmode', $value)) {
            return false;
        }
        /* При включении ГВС отправляем уставку, сохранённую в объекте: пока
           ГВС был выключен и уставка на котле пустая, он её не принимал. */
        if ($on) {
            $wanted = trim((string)$obj->getProperty('settedTemperatureOfDHW'));
            if ($wanted !== '' && is_numeric(str_replace(',', '.', $wanted))) {
                $this->commitWritableJsonProperty($obj, 'settedTemperatureOfDHW', $wanted);
            }
        }
        return true;
    }

    /**
     * Недельное расписание: значение — JSON-массив строк устройства Stout
     * [дни Пн–Вс, начало, конец, температура×10, активен]. Собираем тело
     * {"scheds":[...],"week":[...]} и POSTим на /set_iweek_schedule.
     */
    protected function handleWritableIweekSchedule($obj, $value)
    {
        $rows = $value;
        if (is_string($rows)) {
            $dec = json_decode($rows, true);
            $rows = is_array($dec) ? $dec : null;
        }
        if (!is_array($rows)) {
            DebMes('stout_plus_write: iweekSchedule — ожидался JSON-массив', 'stout_plus');
            return false;
        }

        $scheds = array();
        /* Как и страница /all_iweek_sched: по умолчанию 22.0 °C, активные
           строки перекрывают часы своих дней. Температура в десятых долях. */
        $arr = array_fill(0, 7, array_fill(0, 24, 220));
        $snum = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) < 11) {
                continue;
            }
            $days = array();
            for ($j = 0; $j < 7; $j++) {
                $days[$j] = !empty($row[$j]) ? 1 : 0;
            }
            $start = max(0, min(23, (int)$row[7]));
            $end = max($start + 1, min(24, (int)$row[8]));
            $temp = max(0, min(400, (int)round((float)$row[9])));
            $active = !empty($row[10]) ? 1 : 0;

            $sched = array('SchedNum' => (string)$snum);
            for ($j = 0; $j < 7; $j++) {
                $sched[(string)$j] = $days[$j];
            }
            $sched['7'] = $start;
            $sched['8'] = $end;
            $sched['9'] = $temp;
            $sched['10'] = $active;
            $scheds[] = $sched;

            if ($active) {
                for ($j = 0; $j < 7; $j++) {
                    if (!$days[$j]) {
                        continue;
                    }
                    for ($h = $start; $h < $end; $h++) {
                        $arr[$j][$h] = $temp;
                    }
                }
            }
            $snum++;
        }

        $week = array();
        $names = array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun');
        foreach ($names as $i => $day) {
            $w = array('day' => $day);
            for ($h = 0; $h < 24; $h++) {
                $w[str_pad((string)$h, 2, '0', STR_PAD_LEFT)] = (int)$arr[$i][$h];
            }
            $week[] = $w;
        }

        $payload = json_encode(array('scheds' => $scheds, 'week' => $week), JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return false;
        }
        if (!$this->httpPostJsonBracket($obj, 'set_iweek_schedule', null, $payload)) {
            return false;
        }

        $this->objectSetPropertyNoStoutLink($obj, 'iweekSchedule', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->applySchedule($obj, $rows);
        DebMes('stout_plus_write: iweekSchedule ← ' . count($scheds) . ' строк', 'stout_plus');
        return true;
    }

    /**
     * Значение option по индексу из HTML страницы /set_add_data. Берём именно
     * value из разметки котла (в его кодировке), а не свою подпись: так форма
     * принимает выбор независимо от языка и кодировки страницы.
     *
     * @return string|null
     */
    protected function selectOptionValueByIndex($html, $name, $index)
    {
        if ($html === '' || !is_string($html)) {
            return null;
        }
        $re = '/<select\b[^>]*\bname\s*=\s*("|\')' . preg_quote($name, '/') . '\1[^>]*>(.*?)<\/select>/is';
        if (!preg_match($re, $html, $sm)) {
            return null;
        }
        if (!preg_match_all('/<option\b[^>]*\bvalue\s*=\s*("|\')([^"\']*)\1/i', $sm[2], $om, PREG_SET_ORDER)) {
            return null;
        }
        $vals = array();
        foreach ($om as $o) {
            $vals[] = html_entity_decode($o[2], ENT_QUOTES | ENT_HTML401, 'UTF-8');
        }
        $index = (int)$index;
        return isset($vals[$index]) ? $vals[$index] : null;
    }

    /**
     * POST формы /set_add_data на один из её обработчиков (/apply_power_day,
     * /apply_alig_page, /apply_other_page). В отличие от httpPostMergedForm
     * страницу берём у /set_add_data, а не у обработчика: иначе в POST не
     * попадут текущие значения остальных полей и можно затереть настройки.
     *
     * @param array $fields        поля формы => значения (строки)
     * @param array $selectIndexes select => индекс выбранного option
     */
    protected function httpPostSetAddDataForm($obj, $applyPath, array $fields, array $selectIndexes = array())
    {
        $ip = $this->connIp($obj);
        if ($ip === '') {
            return false;
        }
        $login = $this->connLogin($obj);
        $pass = $this->connPassword($obj);
        $cookieFile = $this->cookiePath($ip, $login);
        $auth = $this->authenticateForWrite($obj, $cookieFile, '/set_add_data');
        if (empty($auth['ok'])) {
            return false;
        }
        $html = isset($auth['html']) ? $auth['html'] : '';
        $post = $this->parseFormInputsFromBoilerHtml($html);
        foreach ($selectIndexes as $name => $idx) {
            $val = $this->selectOptionValueByIndex($html, $name, $idx);
            if ($val === null) {
                DebMes('stout_plus_write: на /set_add_data нет списка ' . $name . '[' . (int)$idx . ']', 'stout_plus');
                return false;
            }
            $post[$name] = $val;
        }
        $post = array_merge($post, $fields);
        $post['_acuri'] = '/set_add_data';

        $url = 'http://' . $ip . '/' . ltrim($applyPath, '/');
        $referer = 'http://' . $ip . '/set_add_data';
        $this->writeDebug('setAddData POST ' . $url . ' (полей ' . count($post) . ')');

        $doPost = function ($useBasic, $useCookie) use ($url, $ip, $referer, $post, $cookieFile, $login, $pass) {
            $opt = array(
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($post),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => array(
                    'Content-Type: application/x-www-form-urlencoded',
                    'Referer: ' . $referer,
                    'Origin: http://' . $ip,
                ),
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; rv:120.0) Gecko/20100101 Firefox/120.0',
            );
            if ($useCookie) {
                $opt[CURLOPT_COOKIEJAR] = $cookieFile;
                $opt[CURLOPT_COOKIEFILE] = $cookieFile;
            }
            if ($useBasic && $login !== '' && $pass !== '') {
                $opt[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
                $opt[CURLOPT_USERPWD] = $login . ':' . $pass;
            }
            $ch = curl_init();
            curl_setopt_array($ch, $opt);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            return array($code, $resp, $err);
        };

        list($code, $resp, $err) = $doPost(false, true);
        if ($code === 401 && $login !== '' && $pass !== '') {
            list($code, $resp, $err) = $doPost(true, true);
        }
        if ($code === 401 && $login !== '' && $pass !== '') {
            list($code, $resp, $err) = $doPost(true, false);
        }
        if ($err !== '') {
            DebMes('stout_plus_write: set_add_data curl ' . $err, 'stout_plus');
            return false;
        }
        if ($code < 200 || $code >= 300) {
            DebMes('stout_plus_write: set_add_data HTTP ' . $code . ' ' . $applyPath, 'stout_plus');
            $this->writeDebug('setAddData HTTP ' . $code . ' fragment: ' . $this->debugHttpBodySnippet(is_string($resp) ? $resp : ''));
            return false;
        }
        $this->writeDebug('setAddData OK HTTP ' . $code . ' fragment: ' . $this->debugHttpBodySnippet(is_string($resp) ? $resp : ''));
        return true;
    }

    /** Максимальная мощность день/ночь: код 1–6 → option 0–5 на /apply_power_day. */
    protected function writePowerDayField($obj, $field, $code)
    {
        $code = (int)$code;
        if ($code < 1 || $code > 6) {
            DebMes('stout_plus_write: ' . $field . ' — ожидался код 1–6, пришло ' . $code, 'stout_plus');
            return false;
        }
        if (!$this->httpPostSetAddDataForm($obj, '/apply_power_day', array(), array($field => $code - 1))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, $field, $code);
        DebMes('stout_plus_write: /apply_power_day ← ' . $field . '=' . $code, 'stout_plus');
        return true;
    }

    protected function handleWritableAmountActiveLevelsAtNight($obj, $value)
    {
        return $this->writePowerDayField($obj, 'amountActiveLevelsAtNight', $value);
    }

    protected function handleWritableAmountActiveLevelsPerDay($obj, $value)
    {
        return $this->writePowerDayField($obj, 'amountActiveLevelsPerDay', $value);
    }

    /** Время режима «день»/«ночь»: ЧЧ:ММ → /apply_power_day. */
    protected function writePowerTimeField($obj, $field, $value)
    {
        $v = trim((string)$value);
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
            DebMes('stout_plus_write: ' . $field . ' — ожидалось ЧЧ:ММ, пришло «' . $v . '»', 'stout_plus');
            return false;
        }
        $h = (int)$m[1];
        $mi = (int)$m[2];
        if ($h < 0 || $h > 23 || $mi < 0 || $mi > 59) {
            return false;
        }
        $v = str_pad((string)$h, 2, '0', STR_PAD_LEFT) . ':' . str_pad((string)$mi, 2, '0', STR_PAD_LEFT);
        if (!$this->httpPostSetAddDataForm($obj, '/apply_power_day', array($field => $v))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, $field, $v);
        DebMes('stout_plus_write: /apply_power_day ← ' . $field . '=' . $v, 'stout_plus');
        return true;
    }

    protected function handleWritableDayTime($obj, $value)
    {
        return $this->writePowerTimeField($obj, 'dayTime', $value);
    }

    protected function handleWritableNightTime($obj, $value)
    {
        return $this->writePowerTimeField($obj, 'nightTime', $value);
    }

    /** Антилегионелла: вкл/выкл, температура, день недели → /apply_alig_page. */
    protected function writeAntilField($obj, $field, $index, $prop, $storeValue)
    {
        if (!$this->httpPostSetAddDataForm($obj, '/apply_alig_page', array(), array($field => (int)$index))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, $prop, $storeValue);
        DebMes('stout_plus_write: /apply_alig_page ← ' . $field . '[' . (int)$index . ']', 'stout_plus');
        return true;
    }

    protected function handleWritableAntilTrn($obj, $value)
    {
        $v = (int)(float)$value !== 0 ? 1 : 0;
        return $this->writeAntilField($obj, 'Antil_trn', $v, 'Antil_trn', $v);
    }

    protected function handleWritableAntilTemp($obj, $value)
    {
        $v = (int)(float)$value !== 0 ? 1 : 0;
        return $this->writeAntilField($obj, 'Antil_temp', $v, 'Antil_temp', $v);
    }

    protected function handleWritableAntilWday($obj, $value)
    {
        $v = (int)$value;
        if ($v < 0 || $v > 6) {
            DebMes('stout_plus_write: Antil_wday_str — ожидался 0–6, пришло ' . $value, 'stout_plus');
            return false;
        }
        return $this->writeAntilField($obj, 'Antil_wday_str', $v, 'Antil_wday_str', $v);
    }

    protected function handleWritableLegionellaTime($obj, $value)
    {
        $v = (int)$value;
        if ($v < 0 || $v > 23) {
            DebMes('stout_plus_write: set_time_legionella — ожидался час 0–23, пришло ' . $value, 'stout_plus');
            return false;
        }
        if (!$this->httpPostSetAddDataForm($obj, '/apply_alig_page', array('set_time_legionella' => (string)$v))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'set_time_legionella', $v);
        DebMes('stout_plus_write: /apply_alig_page ← set_time_legionella=' . $v, 'stout_plus');
        return true;
    }

    /** Макс. температура теплоносителя → /apply_other_page. */
    protected function handleWritableSetMaxTempCarrier($obj, $value)
    {
        $v = (float)str_replace(',', '.', trim((string)$value));
        if ($v < 20 || $v > 85) {
            DebMes('stout_plus_write: SetMaxTempCarrier — ожидалось 20–85, пришло ' . $value, 'stout_plus');
            return false;
        }
        $txt = number_format($v, 1, '.', '');
        if (!$this->httpPostSetAddDataForm($obj, '/apply_other_page', array('SetMaxTempCarrier' => $txt))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'SetMaxTempCarrier', $v);
        DebMes('stout_plus_write: /apply_other_page ← SetMaxTempCarrier=' . $txt, 'stout_plus');
        return true;
    }

    /** Выбег насоса: 0–3 → /apply_other_page (поле формы PmpLag). */
    protected function handleWritablePumpLag($obj, $value)
    {
        $v = ((int)$value) & 0x7F;
        if ($v < 0 || $v > 3) {
            DebMes('stout_plus_write: PumpLag — ожидался 0–3, пришло ' . $value, 'stout_plus');
            return false;
        }
        if (!$this->httpPostSetAddDataForm($obj, '/apply_other_page', array(), array('PmpLag' => $v))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'PumpLag', $v);
        DebMes('stout_plus_write: /apply_other_page ← PmpLag=' . $v, 'stout_plus');
        return true;
    }

    /** Мощность ГВС: код 1–6 → POST /change_pwrlst [код-1]. */
    protected function handleWritableDHWLevel($obj, $value)
    {
        $level = (int)$value;
        if ($level < 1 || $level > 6) {
            DebMes('stout_plus_write: DHWLevel — ожидался 1–6, пришло ' . $value, 'stout_plus');
            return false;
        }
        if (!$this->httpPostJsonBracket($obj, 'change_pwrlst', $level - 1)) {
            return false;
        }
        if (!$this->verifyWriteAgainstMainParams($obj, array('DHWLevel' => $level))) {
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'DHWLevel', $level);
        DebMes('stout_plus_write: change_pwrlst ← DHWLevel=' . $level, 'stout_plus');
        return true;
    }

    /**
     * Если пользователь меняет свойство в MD — отправка на котёл.
     */
    public function propertySetHandle($object_title, $property, $value)
    {
        $this->getConfig();
        if ($this->getLinkedTitle() !== $object_title) {
            return;
        }
        $handlers = self::writablePropertyHandlerMap();
        if (!isset($handlers[$property])) {
            return;
        }

        $obj = getObject($object_title);
        if (!$obj) {
            return;
        }

        $method = $handlers[$property];
        $this->$method($obj, $value);
    }

    /**
     * Запись уставок с формы модуля (один POST со всеми непустыми полями).
     */
    protected function processApplyBoilerControls()
    {
        $obj = $this->boilerObject();
        if (!$obj) {
            setGlobal('stout_plus_control_msg', 'Объект не найден — проверьте привязку в настройках.');
            return;
        }
        $this->pushCredentialsToObject();
        $this->getConfig();
        $mdPropValues = array();
        $store = array();
        foreach (self::$writableProps as $prop) {
            $raw = gr($prop);
            if ($raw === null || $raw === '') {
                continue;
            }
            $raw = trim((string)$raw);
            if ($raw === '') {
                continue;
            }
            if ($prop === 'setMode') {
                $modeCode = $this->normalizeSetModeForApi($raw);
                if ($modeCode === null) {
                    setGlobal('stout_plus_control_msg', 'Режим: укажите код от 0 до 4 (см. список в форме или справку).');
                    return;
                }
                $raw = (string)$modeCode;
            }
            $mdPropValues[$prop] = $raw;
            if ($prop === 'setMode' || $prop === 'settedDHWmode' || $prop === 'SetDepNumber') {
                $store[$prop] = (int)$raw;
            } elseif (in_array($prop, array('settedTemperatureOfDHW', 'SetTempCarrier', 'setTempRoom'), true)) {
                $store[$prop] = (float)str_replace(',', '.', $raw);
            } else {
                $store[$prop] = $raw;
            }
        }
        if (empty($mdPropValues)) {
            setGlobal('stout_plus_control_msg', 'Заполните хотя бы одно поле «Задать на котле».');
            return;
        }
        if (!$this->sendWritablesToDevice($obj, $mdPropValues)) {
            setGlobal('stout_plus_control_msg', 'Запись не выполнена: неверный логин/пароль, сеть, или котёл не принял данные. См. DebMes (stout_plus).');
            return;
        }
        foreach ($store as $p => $v) {
            $this->objectSetPropertyNoStoutLink($obj, $p, $v);
            if ($p === 'settedDHWmode') {
                $this->objectSetPropertyNoStoutLink($obj, 'settedDHWmodeText', $v ? 'Вкл' : 'Выкл');
            }
        }
        $this->pollDevice();
        setGlobal('stout_plus_control_msg', 'Параметры отправлены на котёл.');
    }

    protected function stripNum($html)
    {
        if ($html === '' || $html === null) {
            return 0;
        }
        $t = strip_tags((string)$html);
        if (preg_match('/[0-9]+[\.,]?[0-9]*/', $t, $m)) {
            return (float)str_replace(',', '.', $m[0]);
        }
        return 0;
    }

    protected function applyMainParams($obj, $j)
    {
        if (!is_object($j)) {
            return;
        }
        if (isset($j->Err_str)) {
            $this->objectSetPropertyNoStoutLink($obj, 'Err_str', strip_tags($j->Err_str));
        }
        foreach (array('ActValTempCarrier', 'TempInRoom', 'TempOutAir', 'temperatureOfDHW', 'settedTemperatureOfDHW', 'SetTempCarrier', 'SetDepNumber') as $k) {
            if (!isset($j->$k)) {
                continue;
            }
            /* Пока ГВС выключен и уставка ни разу не задавалась, котёл отдаёт
               пустые temperatureOfDHW/settedTemperatureOfDHW. Пустым значением
               не затираем последнее известное: иначе экран «Задано ГВС» гаснет
               при каждом опросе и кажется, что уставка сбрасывается. */
            if (($k === 'temperatureOfDHW' || $k === 'settedTemperatureOfDHW')
                && trim((string)$j->$k) === '') {
                continue;
            }
            $this->objectSetPropertyNoStoutLink($obj, $k, is_string($j->$k) ? $j->$k : $j->$k);
        }
        if (isset($j->DHWLevel)) {
            $this->objectSetPropertyNoStoutLink($obj, 'DHWLevel', (int)$j->DHWLevel);
        }
        if (isset($j->settedDHWmode)) {
            $m = (int)$j->settedDHWmode;
            $this->objectSetPropertyNoStoutLink($obj, 'settedDHWmode', $m);
            $this->objectSetPropertyNoStoutLink($obj, 'settedDHWmodeText', $m ? 'Вкл' : 'Выкл');
        }
        if (isset($j->ModeStat)) {
            $txt = strip_tags((string)$j->ModeStat);
            $txt = str_replace('Текущий режим: ', '', $txt);
            $this->objectSetPropertyNoStoutLink($obj, 'ModeStat', $txt);
        }
        // в JSON поле называется setTempRoomMode — в объекте храним как setTempRoom (уставка)
        if (isset($j->setTempRoomMode)) {
            $this->objectSetPropertyNoStoutLink($obj, 'setTempRoom', round((float)$j->setTempRoomMode, 2));
        }
        if (isset($j->setMode)) {
            $this->objectSetPropertyNoStoutLink($obj, 'setMode', (int)$j->setMode);
        }
    }

    protected function applyOtherParams($obj, $j)
    {
        if (!is_object($j)) {
            return;
        }
        foreach (array('CurrPwr_str', 'FullPwr_str', 'PowerLevels_str', 'dayTime', 'nightTime') as $k) {
            if (isset($j->$k)) {
                $this->objectSetPropertyNoStoutLink($obj, $k, $j->$k);
            }
        }
        if (isset($j->ActPress)) {
            $this->objectSetPropertyNoStoutLink($obj, 'ActPress', $this->stripNum($j->ActPress));
        }
        foreach (array('OutAirSensor', 'InAirSensor', 'DomHotWatSensor') as $k) {
            if (isset($j->$k)) {
                $this->objectSetPropertyNoStoutLink($obj, $k, strip_tags((string)$j->$k));
            }
        }
        if (isset($j->PmpStat)) {
            $this->objectSetPropertyNoStoutLink($obj, 'PmpStat', (int)$j->PmpStat);
        }
        /* Параметры из формы /set_add_data, которые котёл отдаёт в /other_params:
           мощность день/ночь, время день/ночь, антилегионелла, макс. температура
           теплоносителя и выбег насоса. Храним коды (0..N), чтобы виджет мог
           показать их списком. */
        foreach (array('amountActiveLevelsAtNight', 'amountActiveLevelsPerDay', 'Antil_trn', 'Antil_temp', 'Antil_wday_str', 'set_time_legionella') as $k) {
            if (isset($j->$k)) {
                $this->objectSetPropertyNoStoutLink($obj, $k, (int)$j->$k);
            }
        }
        if (isset($j->SetMaxTempCarrier)) {
            $this->objectSetPropertyNoStoutLink($obj, 'SetMaxTempCarrier', (float)str_replace(',', '.', (string)$j->SetMaxTempCarrier));
        }
        if (isset($j->PumpLag)) {
            /* Младшие 7 бит — выбег (0..3), 0x80 — доступность настройки. */
            $this->objectSetPropertyNoStoutLink($obj, 'PumpLag', ((int)$j->PumpLag) & 0x7F);
        }
    }

    protected function applyAdditionalParams($obj, $j)
    {
        if (!is_object($j)) {
            return;
        }
        foreach (array('MinPress', 'MaxPress', 'MinWarmCarrier', 'MaxWarmCarrier', 'minDHWTemp', 'maxDHWTemp', 'MinTempInRoom', 'MaxTempInRoom') as $k) {
            if (isset($j->$k)) {
                $this->objectSetPropertyNoStoutLink($obj, $k, $this->stripNum($j->$k));
            }
        }
        foreach (array('boilerControllerSoft', 'boilerRemoteSoft', 'PressureSensor', 'OverHeatSensor') as $k) {
            if (isset($j->$k)) {
                $this->objectSetPropertyNoStoutLink($obj, $k, strip_tags((string)$j->$k));
            }
        }
        for ($i = 0; $i <= 3; $i++) {
            $sn = 'Sens' . $i;
            if (isset($j->$sn)) {
                $this->objectSetPropertyNoStoutLink($obj, $sn, $j->$sn);
            }
            $sm = 'SensMode' . $i;
            if (isset($j->$sm)) {
                $this->objectSetPropertyNoStoutLink($obj, $sm, strip_tags((string)$j->$sm));
            }
            $st = 'SensTemp' . $i;
            if (isset($j->$st)) {
                $this->objectSetPropertyNoStoutLink($obj, $st, $this->stripNum($j->$st));
            }
        }
    }

    protected function applySchedule($obj, $arr)
    {
        if (!is_array($arr)) {
            $this->objectSetPropertyNoStoutLink($obj, 'iweekSchedule', '');
            $this->objectSetPropertyNoStoutLink($obj, 'scheduleActive', 0);
            return;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'iweekSchedule', json_encode($arr, JSON_UNESCAPED_UNICODE));
        $hour = (int)date('G');
        $dow = (int)date('N') - 1;
        $active = 0;
        foreach ($arr as $row) {
            if (!is_array($row) || count($row) < 11) {
                continue;
            }
            if (empty($row[10])) {
                continue;
            }
            if (empty($row[$dow])) {
                continue;
            }
            $h0 = (int)$row[7];
            $h1 = (int)$row[8];
            if ($hour >= $h0 && $hour < $h1) {
                $active = 1;
                break;
            }
        }
        $this->objectSetPropertyNoStoutLink($obj, 'scheduleActive', $active);
    }

    public function pollDevice()
    {
        $obj = $this->boilerObject();
        if (!$obj) {
            DebMes('stout_plus: объект не найден: ' . $this->getLinkedTitle(), 'stout_plus');
            return false;
        }
        $this->pushCredentialsToObject();
        $ip = $this->connIp($obj);
        if ($ip === '') {
            $this->objectSetPropertyNoStoutLink($obj, 'alive', 0);
            return false;
        }

        $ping = $this->pingMs($ip);

        if ($ping < 0) {
            $this->objectSetPropertyNoStoutLink($obj, 'alive', 0);
            return false;
        }
        $this->objectSetPropertyNoStoutLink($obj, 'alive', 1);
        $this->objectSetPropertyNoStoutLink($obj, 'responseTime', $ping);

        $main = $this->httpGetJson($obj, '/main_params');
        $other = $this->httpGetJson($obj, '/other_params');
        $add = $this->httpGetJson($obj, '/additional_params');
        $schedRaw = $this->httpGetJson($obj, '/get_iweek_schedule');

        if ($main) {
            $this->applyMainParams($obj, $main);
        }
        if ($other) {
            $this->applyOtherParams($obj, $other);
        }
        if ($add) {
            $this->applyAdditionalParams($obj, $add);
        }
        if ($schedRaw !== null) {
            if (is_array($schedRaw)) {
                $this->applySchedule($obj, $schedRaw);
            } elseif (is_string($schedRaw)) {
                $dec = json_decode($schedRaw, true);
                $this->applySchedule($obj, is_array($dec) ? $dec : array());
            }
        }

        return true;
    }

    protected function pingMs($host)
    {
        $t0 = microtime(true);
        $f = @fsockopen($host, 80, $errno, $errstr, 4);
        if (!$f) {
            return -1;
        }
        fclose($f);
        return (int)floor((microtime(true) - $t0) * 1000);
    }

    public function cycle()
    {
        $this->pollDevice();
    }

    public function installDatabase()
    {
        $row = SQLSelect("SELECT ID FROM classes WHERE TITLE='StoutBoiler'");
        if (empty($row)) {
            addClass('StoutBoiler');
        }
        $row = SQLSelect("SELECT ID FROM classes WHERE TITLE='StoutBoiler'");
        if (empty($row)) {
            return;
        }
        $cid = (int)$row[0]['ID'];

        $props = array(
            'IP' => 'IP котла в LAN',
            'Login' => 'Логин веб-интерфейса (для записи)',
            'Password' => 'Пароль веб-интерфейса (для записи)',
            'alive' => 'Связь (1/0)',
            'responseTime' => 'Пинг, мс',
            'Err_str' => 'Сообщения котла',
            'ModeStat' => 'Текущий режим (текст)',
            'setMode' => 'Режим (код, как на котле)',
            'ActValTempCarrier' => 'Температура теплоносителя',
            'SetTempCarrier' => 'Уставка теплоносителя',
            'setTempRoom' => 'Уставка комнаты (зеркало setTempRoomMode)',
            'TempInRoom' => 'Темп. в помещении',
            'TempOutAir' => 'Темп. улицы',
            'temperatureOfDHW' => 'Температура ГВС',
            'settedTemperatureOfDHW' => 'Уставка ГВС',
            'settedDHWmode' => 'ГВС вкл (1/0)',
            'settedDHWmodeText' => 'ГВС текст',
            'CurrPwr_str' => 'Потребляемая мощность',
            'FullPwr_str' => 'Макс мощность',
            'PowerLevels_str' => 'Уровни мощности',
            'ActPress' => 'Давление в системе',
            'DHWLevel' => 'Уровень ГВС',
            'amountActiveLevelsAtNight' => 'Максимальная мощность, ночь',
            'amountActiveLevelsPerDay' => 'Максимальная мощность, день',
            'dayTime' => 'День с',
            'nightTime' => 'Ночь с',
            'Antil_trn' => 'Антилегионелла вкл (1/0)',
            'Antil_temp' => 'Температура антилегионеллы (0=60, 1=70)',
            'Antil_wday_str' => 'День антилегионеллы (0=Пн…6=Вс)',
            'set_time_legionella' => 'Час включения антилегионеллы (0–23)',
            'SetMaxTempCarrier' => 'Макс. температура теплоносителя',
            'PumpLag' => 'Выбег насоса (0–3)',
            'PmpStat' => 'Насос',
            'scheduleActive' => 'Сейчас по расписанию (1/0)',
            'iweekSchedule' => 'Расписание (JSON)',
            'MinPress' => 'Мин давление',
            'MaxPress' => 'Макс давление',
            'MinWarmCarrier' => 'Мин т носителя',
            'MaxWarmCarrier' => 'Макс т носителя',
            'minDHWTemp' => 'Мин ГВС',
            'maxDHWTemp' => 'Макс ГВС',
            'MinTempInRoom' => 'Мин комн',
            'MaxTempInRoom' => 'Макс комн',
            'boilerControllerSoft' => 'ПО контроллера',
            'boilerRemoteSoft' => 'ПО пульта',
            'OutAirSensor' => 'Уличный датчик',
            'InAirSensor' => 'Комнатный датчик',
            'DomHotWatSensor' => 'ГВС датчик',
            'PressureSensor' => 'Датчик давления',
            'OverHeatSensor' => 'Перегрев',
            'SetDepNumber' => 'Зависимость',
            'Sens0' => 'Датчик 0',
            'Sens1' => 'Датчик 1',
            'Sens2' => 'Датчик 2',
            'Sens3' => 'Датчик 3',
            'SensMode0' => 'Режим датчика 0',
            'SensMode1' => 'Режим датчика 1',
            'SensMode2' => 'Режим датчика 2',
            'SensMode3' => 'Режим датчика 3',
            'SensTemp0' => 'Первый датчик температуры',
            'SensTemp1' => 'Второй датчик температуры',
            'SensTemp2' => 'Темп датчика 2',
            'SensTemp3' => 'Темп датчика 3',
        );

        foreach ($props as $name => $desc) {
            $ex = SQLSelect("SELECT ID FROM properties WHERE TITLE='" . DBSafe($name) . "' AND CLASS_ID=" . $cid);
            if (empty($ex)) {
                addClassProperty('StoutBoiler', $name, 0);
                if ($desc !== '') {
                    $p = SQLSelectOne(
                        "SELECT * FROM properties WHERE TITLE='" . DBSafe($name) . "' AND CLASS_ID=" . $cid .
                        " AND OBJECT_ID=0"
                    );
                    if (isset($p['ID'])) {
                        $p['DESCRIPTION'] = $desc;
                        SQLUpdate('properties', $p);
                    }
                }
            }
        }

        $o = SQLSelect("SELECT ID FROM objects WHERE TITLE='stout_boiler' AND CLASS_ID=" . $cid);
        if (empty($o)) {
            $oid = addClassObject('StoutBoiler', 'stout_boiler', '');
            if (isset($oid) && (int)$oid > 0) {
                $objRec = SQLSelectOne("SELECT * FROM objects WHERE ID=" . (int)$oid);
                if (isset($objRec['ID'])) {
                    $objRec['DESCRIPTION'] = 'Stout Plus';
                    SQLUpdate('objects', $objRec);
                }
            }
        }

        $this->linkWritableBoilerPropertiesToModule();
        $this->applyStoutBoilerPropertyHistoryAndLabels($cid);
    }

    /**
     * Снимает LINKED_MODULES и удаляет данные котла в БД.
     * Если в настройках включено «полное удаление», удаляет класс StoutBoiler, все его свойства и все объекты этого класса.
     */
    protected function uninstallDatabase()
    {
        $this->getConfig();
        $full = isset($this->config['FULL_UNINSTALL_ON_REMOVE'])
            && (string)$this->config['FULL_UNINSTALL_ON_REMOVE'] === '1';
        if ($full) {
            $this->purgeStoutBoilerClassFromDatabase();
            return;
        }
        $linkedTitle = isset($this->config['LINKED_OBJECT']) ? trim($this->config['LINKED_OBJECT']) : '';
        if ($linkedTitle === '') {
            $linkedTitle = 'stout_boiler';
        }
        $objectTitles = array_values(array_unique(array($linkedTitle, 'stout_boiler')));
        if (function_exists('removeLinkedProperty')) {
            foreach ($objectTitles as $ot) {
                foreach (self::$writableProps as $prop) {
                    removeLinkedProperty($ot, $prop, $this->name);
                }
            }
        }
        if (!function_exists('deleteObject')) {
            return;
        }
        foreach ($objectTitles as $ot) {
            $row = SQLSelectOne(
                "SELECT objects.ID FROM objects " .
                "INNER JOIN classes ON objects.CLASS_ID = classes.ID " .
                "WHERE objects.TITLE='" . DBSafe($ot) . "' AND classes.TITLE='StoutBoiler'"
            );
            if (isset($row['ID'])) {
                deleteObject((int)$row['ID']);
            }
        }
    }

    /**
     * Удаление класса StoutBoiler: объекты, значения свойств, история по value_id, определения свойств, методы класса, запись classes.
     */
    protected function purgeStoutBoilerClassFromDatabase()
    {
        $class = SQLSelectOne("SELECT ID FROM classes WHERE TITLE='StoutBoiler'");
        if (!isset($class['ID'])) {
            return;
        }
        $cid = (int)$class['ID'];
        $objs = SQLSelect("SELECT TITLE FROM objects WHERE CLASS_ID=" . $cid);
        if (function_exists('removeLinkedProperty')) {
            foreach ($objs as $or) {
                if (empty($or['TITLE'])) {
                    continue;
                }
                $ot = $or['TITLE'];
                foreach (self::$writableProps as $prop) {
                    removeLinkedProperty($ot, $prop, $this->name);
                }
            }
        }
        foreach ($objs as $or) {
            if (empty($or['TITLE'])) {
                continue;
            }
            $row = SQLSelectOne(
                "SELECT objects.ID FROM objects " .
                "INNER JOIN classes ON objects.CLASS_ID = classes.ID " .
                "WHERE objects.TITLE='" . DBSafe($or['TITLE']) . "' AND classes.TITLE='StoutBoiler'"
            );
            if (isset($row['ID']) && function_exists('deleteObject')) {
                deleteObject((int)$row['ID']);
            }
        }
        if (function_exists('SQLExec')) {
            SQLExec("DELETE FROM methods WHERE CLASS_ID=" . $cid . " AND OBJECT_ID=0");
        }
        $propIds = SQLSelect("SELECT ID FROM properties WHERE CLASS_ID=" . $cid);
        foreach ($propIds as $pr) {
            if (empty($pr['ID'])) {
                continue;
            }
            $pid = (int)$pr['ID'];
            $pvals = SQLSelect("SELECT ID FROM pvalues WHERE PROPERTY_ID=" . $pid);
            foreach ($pvals as $pv) {
                if (empty($pv['ID']) || !function_exists('SQLExec')) {
                    continue;
                }
                $vid = (int)$pv['ID'];
                SQLExec("DELETE FROM phistory WHERE VALUE_ID=" . $vid);
                SQLExec("DELETE FROM phistory_queue WHERE VALUE_ID=" . $vid);
            }
            if (function_exists('SQLExec')) {
                SQLExec("DELETE FROM pvalues WHERE PROPERTY_ID=" . $pid);
            }
        }
        if (function_exists('SQLExec')) {
            SQLExec("DELETE FROM properties WHERE CLASS_ID=" . $cid);
            SQLExec("DELETE FROM classes WHERE ID=" . $cid);
        }
    }

    public function saveParams($data = 0)
    {
        $p = array();
        if (isset($this->id)) {
            $p['id'] = $this->id;
        }
        if (isset($this->view_mode)) {
            $p['view_mode'] = $this->view_mode;
        }
        if (isset($this->edit_mode)) {
            $p['edit_mode'] = $this->edit_mode;
        }
        return parent::saveParams($p);
    }

    public function getParams()
    {
        global $id, $mode, $view_mode, $edit_mode, $action;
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
        if (isset($action)) {
            $this->action = $action;
        }
    }

    public function run()
    {
        $out = array();
        if ($this->action == 'admin') {
            $this->admin($out);
        } else {
            $this->usual($out);
        }
        if (isset($this->owner->action)) {
            $out['PARENT_ACTION'] = $this->owner->action;
        }
        if (isset($this->owner->name)) {
            $out['PARENT_NAME'] = $this->owner->name;
        }
        $out['VIEW_MODE'] = $this->view_mode;
        $out['EDIT_MODE'] = $this->edit_mode;
        $out['MODE'] = $this->mode;
        $out['ACTION'] = $this->action;
        $this->data = $out;
        $p = new parser(DIR_TEMPLATES . $this->name . '/' . $this->name . '.html', $this->data, $this);
        $this->result = $p->result;
    }

    public function admin(&$out)
    {
        $this->getConfig();
        $this->linkWritableBoilerPropertiesToModule();
        $out['VERSION'] = '1.0.3';
        $out['DATA_V'] = '05-12-26';
        if ($this->view_mode === 'show_help') {
            return;
        }
        if (gr('ajax') === 'boiler_status') {
            $this->respondBoilerStatusAjax();
            return;
        }
        $this->applyStoutBoilerPropertyHistoryAndLabels();
        $flash = getGlobal('stout_plus_control_msg');
        if ($flash !== '' && $flash !== null && (string)$flash !== '') {
            $out['CONTROL_MESSAGE'] = $flash;
            setGlobal('stout_plus_control_msg', '');
        } else {
            $out['CONTROL_MESSAGE'] = '';
        }
        if ($this->view_mode == 'apply_boiler_controls') {
            $this->processApplyBoilerControls();
            $this->redirect('?');
        }
        if ($this->view_mode == 'update_settings') {
            $this->config['LINKED_OBJECT'] = gr('linked_object');
            $this->config['BOILER_IP'] = trim(gr('boiler_ip'));
            $this->config['BOILER_LOGIN'] = gr('boiler_login');
            $pw = gr('boiler_password');
            if ($pw !== '') {
                $this->config['BOILER_PASSWORD'] = $pw;
            }
            $this->config['FULL_UNINSTALL_ON_REMOVE'] = gr('full_uninstall_on_remove') === '1'
                ? '1'
                : '0';
            $this->saveConfig();
            $this->pushCredentialsToObject();
            $this->pollDevice();
            $this->redirect('?');
        }
        if ($this->connIp($this->boilerObject()) !== '') {
            $this->pollDevice();
        }
        $out['OBJECTS'] = SQLSelect('SELECT ID, TITLE FROM objects ORDER BY TITLE');
        $out['LINKED_OBJECT'] = $this->config['LINKED_OBJECT'];
        $out['BOILER_IP'] = isset($this->config['BOILER_IP']) ? $this->config['BOILER_IP'] : '';
        $out['BOILER_LOGIN'] = isset($this->config['BOILER_LOGIN']) ? $this->config['BOILER_LOGIN'] : '';
        $out['FULL_UNINSTALL_ON_REMOVE'] = isset($this->config['FULL_UNINSTALL_ON_REMOVE'])
            && (string)$this->config['FULL_UNINSTALL_ON_REMOVE'] === '1'
            ? '1'
            : '0';
        $this->fillObjectProps($out);
        $this->decorateOutForDisplay($out);
        $this->decorateBoilerReachableStatus($out);
    }

    /** Подпись «доступен / нет» в шапке админки (по свойству alive после poll). */
    protected function decorateBoilerReachableStatus(&$out)
    {
        $obj = $this->boilerObject();
        if (!$obj) {
            $out['BOILER_STATUS_CLASS'] = 'text-muted';
            $out['BOILER_STATUS_TEXT'] = 'Объект не найден';
            return;
        }
        $ip = $this->connIp($obj);
        if ($ip === '') {
            $out['BOILER_STATUS_CLASS'] = 'text-muted';
            $out['BOILER_STATUS_TEXT'] = 'Нет IP котла';
            return;
        }
        $alive = isset($out['alive']) ? (int)$out['alive'] : 0;
        if ($alive === 1) {
            $out['BOILER_STATUS_CLASS'] = 'text-success';
            $out['BOILER_STATUS_TEXT'] = 'Доступен';
        } else {
            $out['BOILER_STATUS_CLASS'] = 'text-danger';
            $out['BOILER_STATUS_TEXT'] = 'Недоступен';
        }
    }

    /** JSON для периодической проверки по ping (без полного опроса JSON котла). */
    protected function respondBoilerStatusAjax()
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        if (!headers_sent()) {
            header('Cache-Control: no-store');
        }
        $this->getConfig();
        $obj = $this->boilerObject();
        $ip = $this->connIp($obj);
        if (!$obj) {
            echo json_encode(array('alive' => null, 'no_object' => true));
            exit;
        }
        if ($ip === '') {
            echo json_encode(array('alive' => null, 'no_ip' => true));
            exit;
        }
        $ping = $this->pingMs($ip);
        $alive = $ping >= 0 ? 1 : 0;
        $this->objectSetPropertyNoStoutLink($obj, 'alive', $alive);
        if ($alive === 1) {
            $this->objectSetPropertyNoStoutLink($obj, 'responseTime', $ping);
        } else {
            $this->objectSetPropertyNoStoutLink($obj, 'responseTime', 0);
        }
        echo json_encode(array('alive' => $alive, 'ping_ms' => $alive === 1 ? $ping : null));
        exit;
    }

    public function usual(&$out)
    {
        $this->getConfig();
        $this->fillObjectProps($out);
        $this->decorateOutForDisplay($out);
    }

    /** Числа для шаблона: не «склеивать» с °C */
    protected function decorateOutForDisplay(&$out)
    {
        $num = array('ActValTempCarrier', 'SetTempCarrier', 'TempInRoom', 'setTempRoom', 'temperatureOfDHW', 'settedTemperatureOfDHW', 'ActPress');
        foreach ($num as $k) {
            if (!isset($out[$k]) || $out[$k] === '' || $out[$k] === null) {
                $out[$k . '_d'] = '—';
                continue;
            }
            if (is_numeric($out[$k])) {
                $out[$k . '_d'] = round((float)$out[$k], 1);
            } else {
                $out[$k . '_d'] = htmlspecialchars((string)$out[$k], ENT_QUOTES, 'UTF-8');
            }
        }
    }

    protected function fillObjectProps(&$out)
    {
        $obj = $this->boilerObject();
        if (!$obj) {
            return;
        }
        $cid = (int)$obj->class_id;
        if ($cid <= 0) {
            return;
        }
        // В Majordomo поля класса в `properties`: CLASS_ID = класс объекта, OBJECT_ID = 0
        $q = SQLSelect('SELECT TITLE FROM properties WHERE CLASS_ID=' . $cid . ' AND OBJECT_ID=0');
        foreach ($q as $r) {
            $k = $r['TITLE'];
            $out[$k] = $obj->getProperty($k);
        }
    }
}
