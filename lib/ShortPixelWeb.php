<?php
/**
 * User: simon
 * Date: 10.12.2016
 * Version: see the const VERSION below
 */
namespace ShortPixelWeb;

//ini_set('display_errors', 1);
//ini_set('display_startup_errors', 1);
//error_reporting(E_ALL);

use ShortPixel\persist\TextPersister;
use ShortPixel\SPLog;
use ShortPixelWeb\XTemplate;

require_once("../vendor/autoload.php");
require_once(__DIR__ . "/ShortPixelWeb/Access.php");

class ShortPixelWeb
{
    const VERSION = "1.4.3";
    const LOG_PRODUCERS = SPLog::PRODUCER_NONE; //SPLog::PRODUCER_WEB | SPLog::PRODUCER_PERSISTER | SPLog::PRODUCER_CLIENT | SPLog::PRODUCER_RESULT | SPLog::PRODUCER_CTRL;

    private $access;
    private $settingsHandler;
    private $xtpl;
    private $basePath;

    function __construct() {
        $this->xtpl = new XTemplate('main.html', __DIR__ . '/ShortPixelWeb/tpl');
        $this->access = new Access(dirname(__DIR__));
        $this->settingsHandler = new \ShortPixel\Settings($this->access->getSettingsPath());
        $this->basePath = str_replace(DIRECTORY_SEPARATOR, '/', dirname(dirname(__DIR__))); // get that damn separator straight on Windows too :))
    }

    function bootstrap() {
        date_default_timezone_set("UTC");
        $settings = array();
        $apiKey = false;
        //die(phpinfo());

        $this->handleRequest();
    }

    function handleRequest() {
        if($this->settingsHandler->get("API_KEY") && !$this->access->isLoggedIn()) {
            $this->handleLogin();
        }
        elseif(isset($_POST['API_KEY'])) {
            $messages = $this->access->saveSettings($_POST);
            if(!isset($messages['error'])) {
                $this->settingsHandler = new \ShortPixel\Settings($this->access->getSettingsPath());
                $this->access->login($_POST['API_KEY']);
            }
            $this->renderStartPage($messages);
        }
        elseif(!$this->settingsHandler->get("API_KEY")) {
            //nothing else is available until the API Key is set
            $this->renderStartPage(array());
        }
        elseif(isset($_POST['action'])) {
            switch($_POST['action']) {
                case 'shortpixel_browse_content':
                    $this->renderBrowseFolderFragment(isset($_POST['dir']) ? $_POST['dir'] : null,
                        isset($_POST['multiSelect']) && $_POST['multiSelect'] == 'true',
                        isset($_POST['onlyFolders']) && $_POST['onlyFolders'] == 'true',
                        isset($_POST['onlyFiles']) && $_POST['onlyFiles'] == 'true',
                        isset($_POST['extended']) && $_POST['extended'] == 'true');
                    break;
                case 'shortpixel_folder_options':
                    $this->renderFolderOptionsData($_POST['folder']);
                    break;
                case 'shortpixel_optimize' :
                    $this->optimizeAction($_POST['folder'], $_POST['unique_id'], isset($_POST['slice']) ? $_POST['slice'] : 0);
            }
        }
        elseif(isset($_GET['folder'])) {
            $this->renderOptimizeNow($_GET);
        }
        else {
            $this->renderStartPage(array());
        }
    }

    /**
     * The API Key is already set, the visitor has to know it in order to use the tool.
     */
    private function handleLogin() {
        if(isset($_POST['API_KEY']) && $this->access->login($_POST['API_KEY'])) {
            $this->renderStartPage(array());
            return;
        }
        if(isset($_POST['action']) && $_POST['action'] == 'shortpixel_optimize') {
            //sp-web.js displays the message and stops retrying when it gets this code
            die(json_encode(array("status" => array("code" => -403, "message" => "Please reload the page and enter the API Key."))));
        }
        http_response_code(403);
        if(isset($_POST['action'])) {
            die();
        }
        $this->displayMessages('main.unlock', isset($_POST['API_KEY']) ? array('error' => "This is not the API Key of this site.") : array());
        $this->xtpl->parse('main.unlock');
        $this->renderMain();
    }

    private function folderFullPath($folder) {
        return rawurldecode($this->basePath . $folder );
    }

    function renderFolderOptionsData($folder) {
        $folderPath = $this->normalizePath($this->folderFullPath($folder));
        $optionsPath = $folderPath . '/' . \ShortPixel\Settings::FOLDER_INI_NAME;
        $options = array();
        if(file_exists($optionsPath)) {
            $options = parse_ini_file($optionsPath);
        }
        if(!isset($options['base_url'])) { //try to detect the base URL
            $myUri = explode('/', $_SERVER["REQUEST_URI"]);
            if(count($myUri) && ($myUri[count($myUri) -1] == 'index.php' || $myUri[count($myUri) -1] == '')) unset($myUri[count($myUri) -1]);
            if(count($myUri) >= 3) { //we have the base folder of shortpixel-web inside the web root so we can determine a corresponding URL for the folder
                unset($myUri[count($myUri) - 1]); //off with webroot
                unset($myUri[count($myUri) - 1]); //off with shortpixel-web
                $options['base_url_detected'] = (isset($_SERVER['HTTPS']) ? "https" : "http") . "://$_SERVER[HTTP_HOST]" . implode('/', $myUri) . $folder;
            }
        }
        die(json_encode($options));
    }

    /**
     *  try to find the options for the folder by searching the parent folders too - used for finding the backup
     * @param $postDir
     */
    function searchBackupFolder($postDir) {
        $optionsDir = $postDir; $optionsParents = $siblings = '';
        while(file_exists($optionsDir . '/' . \ShortPixel\opt("persist_name"))){
            $folderIni = $optionsDir . '/' . \ShortPixel\Settings::FOLDER_INI_NAME;
            if(file_exists($folderIni)) {
                $folderOptions = parse_ini_file($folderIni);
                if(isset($folderOptions['backup_path'])) {
                    $relative = $optionsParents . $folderOptions['backup_path'] . $siblings;
                    $absolute = $this->normalizePath($postDir .  $relative);
                    $url = false;
                    if(isset($folderOptions['base_url']) && strlen($folderOptions['base_url'])) {
                        $baseUrl = explode("://", $folderOptions['base_url']);
                        $url = str_replace($this->normalizePath($optionsDir . '/' . $folderOptions['backup_path']),
                                           $baseUrl[0] . '://' . $this->normalizePath($baseUrl[1] . '/' . $folderOptions['backup_path']),
                                           $absolute);
                    }
                    return  array (
                        "backupPath" => $absolute,
                        "backupDir" => $relative,
                        "backupUrl" => $url
                    );
                }
                break;
            } else {
                $siblings .= "/" . basename($optionsDir);
                $optionsDir = dirname($optionsDir);
                $optionsParents .= "../";
            }
        }
        return array("backupPath" => false, "backupUrl" => false);
    }

    function renderBrowseFolderFragment($folder, $multiSelect, $onlyFolders, $onlyFiles, $extended = false) {
        if(substr($folder, 0, 1) != '/') return; //a bug discovered by Dawid (epoczta.pl) makes the tree control send a request with the file count of the folder, instead of folder name. The specifics are that the folder

        $postDir = $this->folderFullPath($folder);
        $checkbox = $multiSelect ? "<input type='checkbox' />" : null;

        if( file_exists($postDir) ) {

            $files = scandir($postDir);
            if($extended) {
                $this->setupWrapper(false);

                $bkFld = $this->searchBackupFolder($postDir);
                $backupFolder = $bkFld['backupPath']; $backupUrl = $bkFld['backupUrl']; $backupDir = $bkFld["backupDir"];
                $filesStatus = \ShortPixel\folderInfo($postDir, false, true);
                //die(var_dump($filesStatus));
            }

            natcasesort($files);

            if( count($files) > 2 ) { // The 2 accounts for . and ..
                echo "<ul class='jqueryFileTree'>";
                foreach( $files as $file ) {

                    if(in_array($file, TextPersister::IGNORED_BY_DEFAULT())) continue;

                    $htmlRel    = $this->normalizePath(htmlentities($folder . '/' . $file));
                    $htmlName   = htmlentities($file);
                    $ext        = preg_replace('/^.*\./', '', $file);

                    if( file_exists($postDir . $file)) {
                        if( is_dir($postDir . $file) && (!$onlyFiles || $onlyFolders) ) {
                            if($extended) {
                                //echo "<div class='sp-file-status'>25%</div>";
                            }
                            echo "<li class='directory collapsed'>{$checkbox}<a rel='" . $htmlRel . "/'>" . $htmlName . "</a>";
                            echo "</li>";
                        } else if (!$onlyFolders || $onlyFiles) {
                            echo "<li class='file ext_{$ext}'>";
                            if($extended && isset($filesStatus->fileList[$file])) {
                                $info = $filesStatus->fileList[$file];
                                echo "<div class='sp-file-status'>";
                                switch($info->status) {
                                    case 'success':
                                        if($info->percent > 0) {
                                            echo "Optimized by " . $info->percent . "% (" . $info->compressionType . ")";
                                            $backupPath = $backupFolder . '/' . $file;

                                            if($backupFolder && $backupUrl && file_exists($backupPath) && !strpos($file, ".pdf")) {
                                                preg_match_all('#/#', $backupDir,$matches, PREG_OFFSET_CAPTURE);  
                                                if(!empty($matches[0])) { //if a subfolder
                                                    $start = $matches[0][0][1];
                                                    $end = $matches[0][1][1];
                                                    $backupSlug = substr($backupDir,$start, $end-$start);                                                
                                                    $subFolder = substr($backupDir,$end, strlen($backupDir));
                                                    $originalUrl =  $backupUrl . '/' . $file;
                                                    $optimizedUrl = str_replace($backupSlug,'',$backupUrl) . '/'. $file;
                                                } else {
                                                    $optimizedUrl = substr($backupUrl,0,strrpos($backupUrl,"/")) . '/' . $file;
                                                    $originalUrl = $backupUrl .'/' . $file;
                                                }

                                                echo "<a class='optimized-view' href='#' data-original='" . $originalUrl . "' data-optimized='" . $optimizedUrl . "' title='Compare images for " . $file . " (original vs. lossy)' style='display: inline;'>";
                                                echo "<span class='dashicons sp-eye-open' style='cursor:pointer;font-size:1.2em'></span>";
                                                echo "</a>";
                                            }
                                        } else {
                                            echo "Bonus processing";
                                        }
                                        break;
                                    case 'pending':
                                        echo "Pending";
                                        break;
                                    case 'skip':
                                        echo "<span title='" . $info->message . "'>Skipped <span class='info-icon'>ⓘ</span></span>";
                                        break;
                                }
                                echo "</div>";
                            }
                            echo "{$checkbox}<a rel='" . $htmlRel . "/'>" . $htmlName . "</a></li>";
                        }
                    }
                }

                echo "</ul>";
            }
        }
    }

    function renderSettings($type) {
        $this->xtpl->assign('options_type', $type);
        $this->setupWrapper(false);
        $this->xtpl->assign('unique_id', uniqid("WEB"));
        $this->xtpl->assign('lossy_checked', \ShortPixel\ShortPixel::opt('lossy') == 1 ? 'checked' : '');
        $this->xtpl->assign('glossy_checked', \ShortPixel\ShortPixel::opt('lossy') == 2 ? 'checked' : '');
        $this->xtpl->assign('lossless_checked', \ShortPixel\ShortPixel::opt('lossy') == 0 ? 'checked' : '');
        $this->xtpl->assign('cmyk2rgb_checked', \ShortPixel\ShortPixel::opt('cmyk2rgb') == 1 ? 'checked' : '');
        $this->xtpl->assign('remove_exif_checked', \ShortPixel\ShortPixel::opt('keep_exif') == 1 ? '' : 'checked');
        $this->xtpl->assign('resize_checked', \ShortPixel\ShortPixel::opt('resize') ? 'checked' : '');
        $this->xtpl->assign('width', \ShortPixel\ShortPixel::opt('resize_width'));
        $this->xtpl->assign('height', \ShortPixel\ShortPixel::opt('resize_height'));
        $this->xtpl->assign('webp_checked', strpos(\ShortPixel\ShortPixel::opt('convertto'), '+webp') !== false ? 'checked' : '');
        $this->xtpl->assign('avif_checked', strpos(\ShortPixel\ShortPixel::opt('convertto'), '+avif') !== false ? 'checked' : '');
        $this->xtpl->assign('resize_outer_checked', \ShortPixel\ShortPixel::opt('resize') & 2 ? '' : 'checked');
        $this->xtpl->assign('resize_inner_checked', \ShortPixel\ShortPixel::opt('resize') & 2 ? 'checked' : '');
    }

    function initJSConstants($optData = array()) {
        $username = '[WEB SERVER USER]';
        if(function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $pwu_data = posix_getpwuid(posix_geteuid());
            $username = $pwu_data['name'];
        }
        $this->xtpl->assign("current_os_user", $username);
        $this->xtpl->assign("shortpixel_os_path", $this->basePath); // get that damn separator straight on Windows too :))
        $this->xtpl->assign("shortpixel_own_subfolder", basename(dirname(__DIR__)));
        $this->xtpl->assign("shortpixel_api_key", $this->settingsHandler->get("API_KEY"));
        $this->xtpl->assign("shortpixel_unique_id", isset($optData['unique_id']) ? $optData['unique_id'] : '');
    }


    function renderStartPage($messages) {
        $apiKey = $this->settingsHandler->get("API_KEY");
        $this->initJSConstants();
        if( !$apiKey && isset($_SESSION["ShortPixelWebSettings"])) {
            //for interoperability with a main site, for example ShortPixel.com :) - will also pass user home folder.
            $this->settingsHandler->addOptions($_SESSION["ShortPixelWebSettings"]);
        }
        if($apiKey) {
            $this->renderSettings('Folder');
            $this->displayMessages('main.form', $messages);
            $this->xtpl->parse('main.form');
        } else {
            $this->renderSettings('Default');
            $this->displayMessages('main.key', $messages);
            $this->xtpl->parse('main.key');
        }
        $this->renderMain();
    }

    function renderOptimizeNow($optData) {
        $folder = $optData['folder'];
        $exclude = array();
        $folderPath = $this->normalizePath($this->basePath . $folder);
        if(!strlen($folder)) {
            $this->renderStartPage(array('error' => "Please select a folder."));
            return;
        }
        $this->initJSConstants($optData);
        if(isset($optData['type'])) {
            //the action is from the Optimize now button and it has the settings, persist them in the .sp-options file
            if(isset($optData['backup_path'])) {
                $this->xtpl->assign('backup_path', $optData['backup_path']);
            }
            if(isset($optData['exclude'])) {
                $this->xtpl->assign('exclude', $optData['exclude']);
                $exclude = explode(',', $optData['exclude']);
            }
            if(!$this->settingsHandler->persistFolderSettings($optData, $folderPath)){
                $this->xtpl->assign('error', "Could not write options file " . $folderPath . '/' . \ShortPixel\Settings::FOLDER_INI_NAME . ". Please check rights.");
                $this->xtpl->parse('main.progress.error');
            }
        }
        $this->setupWrapper($folderPath);
        $status = \ShortPixel\folderInfo($this->basePath . $folder, true, false, $exclude);
        $this->xtpl->assign('folder', $folder);

        if(   $status->status !== 'error'
           && (   $status->total == $status->succeeded + $status->failed
               || isset($status->todo) && count($status->todo->files) == 0 && count($status->todo->filesPending) == 0)) {
            //success
            $this->xtpl->assign('total_percent', $status->totalSize ? number_format(100.0 * (1 - $status->totalOptimizedSize / $status->totalSize), 2) : 0);
            $this->xtpl->assign('total_files', $status->total);
            $this->xtpl->assign('succeeded_files', $status->succeeded);
            $this->xtpl->assign('failed_files', $status->failed);
            $this->xtpl->parse('main.glyphicons');
            $this->xtpl->parse('main.success');
            $this->xtpl->parse('main.success_js');
            $this->xtpl->parse('main.comparer');
        } else {
            if($status->status == 'error') {
                $this->xtpl->assign('error', $status->message . " (code: " . $status->code . ")");
                $this->xtpl->parse('main.progress.error');
            } else {
                $this->xtpl->assign('total_files', $status->total);
                $this->xtpl->assign('done_files', $status->succeeded + $status->failed);
                $percent = 100.0 * ($status->succeeded + $status->failed) / $status->total;
                $this->xtpl->assign('percent', round($percent));
                $this->xtpl->assign($percent > 30 ? 'percent_before' : 'percent_after', number_format($percent, 1) . "%");
                $this->xtpl->parse('main.optimize_js');
                $this->xtpl->parse('main.progress.bar');
            }
            $this->xtpl->parse('main.progress');
        }
        $this->renderMain();
    }

    function renderMain() {
        $this->xtpl->assign('web_version', self::VERSION . ' (SDK ' . \ShortPixel\ShortPixel::VERSION . ')');
        $this->xtpl->parse('main');
        $this->xtpl->out('main');
    }

    function optimizeAction($folder, $uniqueId, $slice) {
        $timeLimit = ini_get('max_execution_time');
        if($timeLimit) {
            $timeLimit -= 5;
        } else {
            $timeLimit = 60;
        }

        $folderPath = $this->basePath . $folder; // get that damn separator straight on Windows too :))
        $logger = SPLog::Init($uniqueId, self::LOG_PRODUCERS, SPLog::TARGET_FILE, $folderPath . '/.shortpixel.log', SPLog::FLAG_MEMORY);

        $logger->log(SPLog::PRODUCER_WEB, "Optimize AJAX request $uniqueId: FOLDER: $folderPath");

        try {
            $splock = new \ShortPixel\Lock($uniqueId, $folderPath, false, "CLI");
            $splock->lock();
        }
        catch(\Exception $e)
        {
            if($e->getCode() == -19) {
                //already locked by another script, try to get progress from notifier
                $notifier = \ShortPixel\notify\ProgressNotifier::constructNotifier($folderPath);
                $data = $notifier->getData();
                if($data && isset($data->succeededList)) { // there is progress info send it.
                    die(json_encode(array(
                        'status' => array('code' => 1, 'message' => 'pending'),
                        'source' => 'notifier',
                        'succeeded' => $data->succeededList,
                        'pending' => array(),
                        'failed' => array(),
                        'same' => $data->sameList
                    )));
                }
            }
            die(json_encode(array("status" => array("code" => $e->getCode(), "message" => "The folder is locked by a different ShortPixel process but no progress info is yet recorded."))));
        }

        //we're on our own.
        $this->setupWrapper($folderPath);
        $slice = $slice ? $slice : \ShortPixel\ShortPixel::MAX_ALLOWED_FILES_PER_CALL;

        try {
            $exclude = array();
            if(\ShortPixel\opt('exclude')) {
                $exclude = explode(',',\ShortPixel\opt('exclude'));
            }
            if(\ShortPixel\opt('base_url')) {
                $cmd = \ShortPixel\fromWebFolder($folderPath, \ShortPixel\opt('base_url'), $exclude);
            } else {
                $cmd = \ShortPixel\fromFolder($folderPath, $slice, $exclude);
            }
            die(json_encode($cmd->wait($timeLimit)->toFiles($folderPath), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        catch(\Exception $e) {
            die(json_encode(array("status" => array("code" => $e->getCode(), "message" => $e->getMessage()))));
        }

    }

    function displayMessages($xtplPath, $messages) {
        foreach ($messages as $key => $val ) {
            $this->xtpl->assign($key, $val);
            $this->xtpl->parse($xtplPath . "." . $key);
        }
    }

    function setupWrapper($path) {
        //TODO schimba asta cu composer
        \ShortPixel\setKey($this->settingsHandler->get("API_KEY"));
        $opts = $this->settingsHandler->readOptions($path);
        $opts["persist_type"] = "text";
        \ShortPixel\ShortPixel::setOptions($opts);
    }

    function normalizePath($path) {
        $patterns = array('~/{2,}~', '~/(\./)+~', '~([^/\.]+/(?R)*\.{2,}/)~', '~\.\./~');
        $replacements = array('/', '/', '', '');
        return preg_replace($patterns, $replacements, $path);
    }
}
