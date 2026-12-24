<?php

namespace ShortPixelWeb;

/**
 * Only visitors who know the API key saved in the settings file can use the tool.
 * Has no dependency on the SDK, so web2cmd.php and tail.php can use it on their own.
 */
class Access {
    //The settings file is inside the site's root. Being a .php file that starts with this line, it's never served as text.
    const GUARD = ";<?php die(); ?>\n";
    const SESSION_NAME = 'ShortPixelWeb';
    const SESSION_KEY = 'ShortPixelWebAccess';

    private $settingsPath;
    private $legacyPath;

    public function __construct($rootPath) {
        $this->settingsPath = $rootPath . '/shortpixel.ini.php';
        $this->legacyPath = $rootPath . '/shortpixel.ini';
        $this->migrateLegacySettings();
    }

    /**
     * @return string the settings file to read from. It's the old one only if it could not be migrated.
     */
    public function getSettingsPath() {
        return !file_exists($this->settingsPath) && file_exists($this->legacyPath) ? $this->legacyPath : $this->settingsPath;
    }

    public function getApiKey() {
        $path = $this->getSettingsPath();
        $settings = file_exists($path) ? parse_ini_file($path) : false;
        return is_array($settings) && isset($settings['API_KEY']) ? (string)$settings['API_KEY'] : '';
    }

    public static function isValidKey($key) {
        return is_string($key) && strlen($key) == 20 && ctype_alnum($key);
    }

    /**
     * Checks the key against the saved one and, if it matches, remembers the visitor in the session.
     */
    public function login($key) {
        $savedKey = $this->getApiKey();
        if($savedKey === '' || !is_string($key) || !self::sameToken(self::token($savedKey), self::token($key))) {
            return false;
        }
        $this->startSession();
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = self::token($savedKey);
        session_write_close();
        return true;
    }

    public function isLoggedIn() {
        $savedKey = $this->getApiKey();
        if($savedKey === '') {
            return false;
        }
        $this->startSession();
        $token = isset($_SESSION[self::SESSION_KEY]) ? $_SESSION[self::SESSION_KEY] : '';
        session_write_close(); //the optimize requests are long, don't make the others wait for the session lock
        return is_string($token) && self::sameToken(self::token($savedKey), $token);
    }

    /**
     * Lets the SDK write the settings outside of the site's root, then saves them guarded.
     * @return array the messages to display
     */
    public function saveSettings($data) {
        if(!isset($data['API_KEY']) || !self::isValidKey($data['API_KEY'])) {
            return array('error' => 'API Key should be 20 characters long, only letters and digits.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'spw');
        if(!$tmp) {
            return array('error' => 'Could not write to the temporary folder. Please check rights.');
        }
        $handler = new \ShortPixel\Settings($tmp);
        $messages = $handler->persistApiKeyAndSettings($data);
        $settings = file_exists($tmp) ? file_get_contents($tmp) : false;
        @unlink($tmp);
        if(isset($messages['error'])) {
            return $messages;
        }
        if(!$settings || !$this->write($settings)) {
            return array('error' => 'Could not write properties file ' . $this->settingsPath . '. Please check rights.');
        }
        if(file_exists($this->legacyPath)) {
            @unlink($this->legacyPath);
        }
        return $messages;
    }

    private function migrateLegacySettings() {
        if(file_exists($this->settingsPath) || !file_exists($this->legacyPath)) {
            return;
        }
        $settings = @file_get_contents($this->legacyPath);
        if($settings && $this->write($settings)) {
            @unlink($this->legacyPath);
        }
    }

    private function write($settings) {
        $content = self::GUARD . $settings;
        return @file_put_contents($this->settingsPath, $content, LOCK_EX) === strlen($content);
    }

    private function startSession() {
        if(session_status() === PHP_SESSION_ACTIVE) {
            return; //started by a site that embeds the tool
        }
        session_name(self::SESSION_NAME);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
        //SameSite=Strict, so other sites can't send requests on behalf of the logged in visitor
        if(PHP_VERSION_ID >= 70300) {
            session_set_cookie_params(array('lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict'));
        } else {
            session_set_cookie_params(0, '/; samesite=Strict', '', $secure, true);
        }
        session_start();
    }

    private static function token($key) {
        return hash('sha256', $key);
    }

    private static function sameToken($known, $given) {
        return function_exists('hash_equals') ? hash_equals($known, $given) : $known === $given;
    }
}
