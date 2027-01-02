<?php
namespace MCPI;

/**
 * Login Helper Class
 */
class Login_Helper extends Core_Helper_Abstract
{

    protected static $user_session_data = null;
    protected static $user_session_file =  SESSION_FILE;

    /**
     * Generate a cryptographically secure session token.
     */
    public static function generateToken()
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Hash a raw session token for server-side storage.
     */
    public static function hashToken($token)
    {
        return hash('sha256', (string) $token);
    }

    /**
     * Find the stored session key matching a raw cookie token using constant-time comparison.
     */
    public static function findSessionKey($sessions, $raw_token)
    {
        if (!is_array($sessions) || !is_string($raw_token) || $raw_token === '')
        {
            return null;
        }
        $hashed = self::hashToken($raw_token);
        foreach ($sessions as $stored_key => $expire)
        {
            if (is_string($stored_key) && hash_equals($stored_key, $hashed))
            {
                return $stored_key;
            }
        }
        return null;
    }

    /**
     * Derive a per-session CSRF token from the active session token.
     */
    public static function getCsrfToken()
    {
        $token = '';
        if (!empty($_COOKIE['money_token']) && is_string($_COOKIE['money_token']))
        {
            $token = $_COOKIE['money_token'];
        }
        elseif (is_array(self::$user_session_data) && !empty(self::$user_session_data['login_token']))
        {
            $token = (string) self::$user_session_data['login_token'];
        }
        if ($token === '')
        {
            return '';
        }
        return hash_hmac('sha256', 'money-csrf-v1', $token);
    }

    /**
     * Verify a submitted CSRF token against the active session.
     */
    public static function verifyCsrfToken($submitted_token)
    {
        $expected = self::getCsrfToken();
        if ($expected === '' || !is_string($submitted_token) || $submitted_token === '')
        {
            return false;
        }
        return hash_equals($expected, $submitted_token);
    }

    /**
     * Build secure cookie options.
     */
    public static function cookieOptions($expires)
    {
        return [
            'expires' => (int) $expires,
            'path' => '/',
            'domain' => defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Try to login with given username/password
     */
    public static function login($username, $password, $hash='hash', $remember=false)
    {
        if (!is_string($username) || !is_string($password) || $username === '' || $password === '')
        {
            return false;
        }
        require_once DIR_CONFIG . 'users.php';
        foreach ($_USERS as $id => $user)
        {
            if ($username === $user['name'])
            {
                if (self::verify($password, $user[$hash]))
                {
                    $request = self::getRequest();
                    $is_api = $request->api_request;
                    if (!$is_api)
                    {
                        self::saveUserSession(
                            $username,
                            [
                                'remember' => $remember
                            ]
                        );
                    }
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Keep session active
     */
    public static function freshenSession()
    {
        $session_data = self::getUserSessionData();
        $token = $session_data['login_token'];
        $session_key = self::findSessionKey($session_data['sessions'], $token);
        if (!is_null($session_key))
        {
            $expire = $session_data['sessions'][$session_key];
            /*
                4 Days:
                4 * 24 * 60 * 60 = 345600
            */
            if ($expire - time() < 345600) // If expiring in less than 4 days, extend
            {
                // Remove current token and generate fresh one
                self::saveUserSession($session_data['username'], $session_data, true, $session_key);
            }
        }
    }

    /**
     * Log the current user out - remove current token & cookies
     */
    public static function logout()
    {
        $session_data = self::getUserSessionData();
        $username = $session_data['username'];
        $token = $session_data['login_token'];

        $expired = self::cookieOptions(1);
        setcookie('money_token', "", $expired);
        setcookie('money_username', "", $expired);
        setcookie('money_remember', "", $expired);

        $all_sessions = self::getAllSessionData();
        $session_key = isset($all_sessions[$username]) ? self::findSessionKey($all_sessions[$username], $token) : null;
        if (!is_null($session_key))
        {
            unset($all_sessions[$username][$session_key]);
        }
        self::saveAllSessionData($all_sessions);
    }

    /**
     * Check if session user has privilege level
     *  * - any privilege, just checks logged_in
     */
    public static function check($privilege="*")
    {
        $session_data = self::getUserSessionData();

        $token = $session_data['login_token'];
        $session_key = self::findSessionKey($session_data['sessions'], $token);
        if (!is_null($session_key))
        {
            $expire = $session_data['sessions'][$session_key];
            if ($expire > time())
            {
                if ($privilege == "*")
                {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get all session tokens, pre-filtering expired data
     */
    public static function getAllSessionData()
    {
        $all_sessions_json = file_get_contents(self::$user_session_file);
        $all_sessions = json_decode($all_sessions_json, true);

        $clean_sessions = [];

        if (is_array($all_sessions))
        {
            foreach ($all_sessions as $username => $sessions)
            {

                // Clean up data
                $sessions = array_filter($sessions, function ($_expire) {
                    return ($_expire >= time());
                });

                $clean_sessions[$username] = $sessions;

            }
        }

        return $clean_sessions;
    }

    /**
     * Save all session tokens
     */
    public static function saveAllSessionData($all_sessions)
    {
        $all_sessions_json = json_encode($all_sessions, JSON_PRETTY_PRINT);

        $success = file_put_contents(self::$user_session_file, $all_sessions_json, LOCK_EX);
        if (!$success)
        {
            throw new \Exception("Failed to save updated session data to '".self::$user_session_file."'");
        }

        return $success;
    }

    /**
     * Get All User Session Data
     */
    public static function getUserSessionData($username=null)
    {
        if (is_null(self::$user_session_data))
        {
            $all_sessions = self::getAllSessionData();

            if (is_null($username))
            {
                $username = empty($_COOKIE['money_username']) ? '' : $_COOKIE['money_username'];
            }
            $login_token = empty($_COOKIE['money_token']) ? '' : $_COOKIE['money_token'];
            $remember = !empty($_COOKIE['money_remember']);

            $user_sessions = [];
            if (!empty($all_sessions[$username]) and is_array($all_sessions[$username]))
            {
                $user_sessions = $all_sessions[$username];
            }

            self::$user_session_data = [
                'username' => $username,
                'login_token' => $login_token,
                'remember' => $remember,
                'sessions' => $user_sessions,
            ];
        }

        return self::$user_session_data;
    }

    /**
     * Save user session
     */
    public static function saveUserSession($username, $new_data, $save_fresh_token=true, $remove_token=false)
    {
        $user_session_data = self::getUserSessionData($username);
        $user_session_data = array_merge($user_session_data, $new_data);

        $remember = empty($user_session_data['remember']) ? "" : $user_session_data['remember'];

        /*
            5 Days:
                60 * 60 * 24 * 5 = 432000
            1 Hour:
                60 * 60 = 3600
         */
        $now = time();
        $expire = $remember
            ? ($now + 432000) // 5 days in the future
            : ($now + 3600); // 1 Hour
        $cookie_expire = $remember ? $expire : 0; // end of session of not set to remember

        if ($save_fresh_token or ($remove_token !== false))
        {
            if (empty($username))
            {
                throw new \Exception('Missing username, this is odd...');
            }

            $user_sessions = $user_session_data['sessions'];

            if ($save_fresh_token)
            {
                $new_login_token = self::generateToken();
                $user_sessions[self::hashToken($new_login_token)] = $expire;
            }

            if ($remove_token !== false and isset($user_sessions[$remove_token]))
            {
                unset($user_sessions[$remove_token]);
            }

            self::$user_session_data = [
                'username' => $username,
                'login_token' => isset($new_login_token) ? $new_login_token : $user_session_data['login_token'],
                'remember' => (bool) $remember,
                'sessions' => $user_sessions,
            ];

            // Store hashed login token in json
            $all_sessions = self::getAllSessionData();
            $all_sessions[$username] = $user_sessions;
            self::saveAllSessionData($all_sessions);

        }

        // Set Cookies
        $cookie_opts = self::cookieOptions($cookie_expire);
        if (isset($new_login_token))
        {
            setcookie('money_token', $new_login_token, $cookie_opts);
        }
        setcookie('money_username', $username, $cookie_opts);
        if ($remember)
        {
            setcookie('money_remember', '1', $cookie_opts);
        }

    }

    /**
     * Get current user info
     */
    public static function getCurrentUser()
    {

        $user_session_data = self::getUserSessionData();

        $username = empty($user_session_data['username']) ? false : $user_session_data['username'];

        if (empty($username))
        {
            die('Something is wrong with your login');
        }

        $api_key = "";

        require_once DIR_CONFIG . 'users.php';
        foreach ($_USERS as $id => $user)
        {
            if (is_string($username) && $username === $user['name'])
            {
                $api_key = $user['api_key'];
            }
        }

        $data = [
            'name' => $username,
            'api_key' => $api_key,
        ];

        return $data;
    }

    public static function hash($password)
    {
       return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verify($password, $hash)
    {
        return password_verify($password, $hash);
    }

}
