<?php
/**
 * converts a web request to a disconnected cmdShortPixelOptimize.php call
 * User: simon
 * Date: 02.08.2018
 *
 * The apiKey has to be the one saved in the settings of the tool. Only the options listed below are passed on.
 *
 * Example:
 * shortpixel-web/webroot/web2cmd.php?apiKey=BCOGLCznxUECmVeOH2zR&folder=/home/simon/ShortPixel/DEV/WRAPERS/TEST/TEST1&verbose=&backupBase=/home/simon/ShortPixel/DEV/WRAPERS/TEST/TEST1/ShortPixelBackups&cacheTime=3600
 */

require_once dirname(__DIR__) . '/lib/ShortPixelWeb/Access.php';

use ShortPixelWeb\Access;

function web2cmdError($message, $httpCode = 400) {
    http_response_code($httpCode);
    header('Content-Type: text/plain; charset=utf-8');
    die("\n\n" . $message . "\n\n");
}

if(!isset($_REQUEST['apiKey'])) {
    web2cmdError("--key parameter missing");
}
$access = new Access(dirname(__DIR__));
if(!Access::isValidKey($_REQUEST['apiKey']) || !$access->login($_REQUEST['apiKey'])) {
    web2cmdError("--key parameter is not the API Key saved in the ShortPixel Website Optimizer settings", 403);
}
$apiKey = $_REQUEST['apiKey'];

$folder = isset($_REQUEST['folder']) && is_string($_REQUEST['folder']) && strpos($_REQUEST['folder'], "\0") === false
    ? realpath($_REQUEST['folder']) : false;
if($folder === false || !is_dir($folder)) {
    web2cmdError("--folder parameter missing or invalid");
}

//the options of cmdShortpixelOptimize.php, except apiKey and folder which are handled above
$valueOptions = array('targetFolder', 'webPath', 'compression', 'resize', 'bgRemove', 'speed', 'backupBase', 'exclude', 'recurseDepth', 'logLevel', 'cacheTime');
$flagOptions = array('createWebP', 'createAVIF', 'keepExif', 'verbose', 'clearLock', 'retrySkipped');

$options = array('--apiKey=' . $apiKey, '--folder=' . $folder);
foreach($valueOptions as $name) {
    if(!isset($_REQUEST[$name])) continue;
    $value = $_REQUEST[$name];
    if(!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        web2cmdError("--" . $name . " parameter invalid");
    }
    $options[] = '--' . $name . (strlen($value) ? '=' . $value : '');
}
foreach($flagOptions as $name) {
    if(isset($_REQUEST[$name])) {
        $options[] = '--' . $name;
    }
}

//escapeshellarg drops the non-ASCII characters when the locale is C
setlocale(LC_CTYPE, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8', 'en_US.utf8');
putenv("SHELL=/bin/bash");

$log = $folder . '/shortpixel_log';
//the log is in a folder of the site, so keep the API Key out of it
$job = '/usr/bin/php ' . escapeshellarg(dirname(__DIR__) . '/vendor/shortpixel/shortpixel-php/lib/cmdShortpixelOptimize.php')
    . ' ' . implode(' ', array_map('escapeshellarg', $options))
    . ' 2>&1 | sed -u ' . escapeshellarg('s/' . $apiKey . '/[API Key]/g') . ' >> ' . escapeshellarg($log);
file_put_contents($log, str_replace($apiKey, '[API Key]', $job) . "\n", FILE_APPEND);
exec("printf '%s\\n' " . escapeshellarg($job) . ' | at now 2>&1', $ret, $stat);

if($stat) {
    web2cmdError(implode("\n", $ret), 500);
}

header('Location: tail.php?file=' . urlencode($log) . '#' . urlencode($log));
