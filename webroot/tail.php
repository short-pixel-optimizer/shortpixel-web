<?php
/**
 * User: simon
 * Date: 03.08.2018
 */

require dirname(__DIR__) . '/lib/ShortPixelWeb/Access.php';
require dirname(__DIR__) . '/lib/ShortPixelWeb/PhpTail.php';

$access = new ShortPixelWeb\Access(dirname(__DIR__));
if(!$access->isLoggedIn()) {
    http_response_code(403);
    die('Please open index.php and enter the API Key first.');
}

/**
 * Only the logs written by web2cmd.php can be displayed. The realpath makes sure that it's not a link to another file.
 */
$file = isset($_GET['file']) && is_string($_GET['file']) && strpos($_GET['file'], "\0") === false ? realpath($_GET['file']) : false;
if($file === false || basename($file) !== 'shortpixel_log' || !is_file($file)) {
    http_response_code(404);
    die('Log file not found.');
}

/**
 * Initilize a new instance of PHPTail
 * @var PHPTail
 */
$tail = new ShortPixelWeb\PhpTail(array("ShortPixel CLI" => $file));

/**
 * We're getting an AJAX call
 */
if(isset($_GET['ajax']))  {
    header('Content-Type: application/json; charset=utf-8');
    echo $tail->getNewLines("ShortPixel CLI", $_GET['lastsize'], $_GET['grep'], $_GET['invert']);
    die();
}
/**
 * Regular GET/POST call, print out the GUI
 */
$tail->generateGUI();
