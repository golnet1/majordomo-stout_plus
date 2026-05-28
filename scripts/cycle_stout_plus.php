<?php
chdir(dirname(__FILE__) . '/../');
include_once './config.php';
include_once './lib/loader.php';
set_time_limit(0);
$db = new mysql(DB_HOST, '', DB_USER, DB_PASSWORD, DB_NAME);
include_once './load_settings.php';
include_once DIR_MODULES . 'stout_plus/stout_plus.class.php';

$m = new stout_plus();
$m->getConfig();

$interval = 45;
$last = 0;
$base = str_replace('.php', '', basename(__FILE__));

echo date('c') . " cycle_{$base}\n";

while (1) {
    setGlobal($base . 'Run', time(), 1);
    if (getGlobal($base . 'Exit')) {
        setGlobal($base . 'Exit', 0);
        $db->Disconnect();
        exit;
    }
    if (time() - $last >= $interval) {
        $last = time();
        $m->cycle();
    }
    sleep(1);
}
