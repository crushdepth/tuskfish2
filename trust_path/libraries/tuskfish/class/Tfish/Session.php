<?php

declare(strict_types=1);

namespace Tfish;

/**
 * \Tfish\Session class file.
 *
 * @copyright   Simon Wilkinson 2013+ (https://tuskfish.biz)
 * @license     https://www.gnu.org/licenses/old-licenses/gpl-2.0.en.html GNU General Public License (GPL) V2
 * @author      Simon Wilkinson <simon@isengard.biz>
 * @version     Release: 21.0
 * @since       1.0
 * @package     security
 */

/**
 * Provides functions for managing user sessions in a security-conscious manner.
 *
 * @copyright   Simon Wilkinson 2013+ (https://tuskfish.biz)
 * @license     https://www.gnu.org/licenses/old-licenses/gpl-2.0.en.html GNU General Public License (GPL) V2
 * @author      Simon Wilkinson <simon@isengard.biz>
 * @version     Release: 2.0
 * @since       1.0
 * @package     security
 * @uses        trait \Tfish\Traits\EmailCheck
 * @uses        trait \Tfish\Traits\Group
 * @uses        trait \Tfish\Traits\UrlCheck
 * @uses        trait \Tfish\Traits\ValidateString
 * @var         \Tfish\Database $db Instance of the Tuskfish database class.
 * @var         \Tfish\Entity\Preference $preference Instance of the Tuskfish site preference class.
 */

class Session
{
    use Traits\EmailCheck;
    use Traits\Group;
    use Traits\UrlCheck;
    use Traits\ValidateString;

    /** Set within the start() method; ideally this should be injected. */
    private $db;
    private $preference;

    /**
     * Constructor.
     *
     * @param   \Tfish\Database $db Database instance.
     * @param   \Tfish\Entity\Preference $preference Instance of Tuskfish preference class.
     */
    public function __construct(Database $db, Entity\Preference $preference)
    {
        $this->db = $db;
        $this->preference = $preference;
    }

    /** No cloning permitted */
    final public function __clone(): void {
        throw new \LogicException('Session cannot be cloned.');
    }

    /** No unserialisation. */
    final public function __unserialize(array $data): void
    {
        throw new \LogicException('Session cannot be unserialised.');
    }

    /**
     * Unset session variables and destroy the session.
     */
    public function destroy()
    {
        $_SESSION = [];
        \session_destroy();
        \session_start();
        $this->setToken();
    }

    /**
     * Returns a login or logout link for insertion in the template.
     *
     * @return string HTML login or logout link.
     */
    public function getLoginLink(): string
    {
        if ($this->isLoggedIn()) {
            return '<a href="' . TFISH_URL . 'logout/">' . TFISH_LOGOUT . '</a>';
        } else {
            return '<a href="' . TFISH_URL . 'login/">' . TFISH_LOGIN . '</a>';
        }
    }

    /**
     * Shorthand admin (super user) privileges check.
     *
     * For added security this could retrieve an encrypted token, preferably the SSL session id,
     * although thats availability seems to depend on server configuration.
     *
     * Tests the G_SUPER bit, consistent with the bitmask checks in the Group trait.
     *
     * @return bool True if admin false if not.
     */
    public function isAdmin(): bool
    {
        return ($this->verifyPrivileges() & self::G_SUPER) !== 0;
    }

    /**
     * Shorthand editor privileges check (admin also qualifies).
     *
     * Tests the G_SUPER and G_EDITOR bits, so a user whose mask combines editor with other groups
     * still qualifies.
     *
     * @return boolean
     */
    public function isEditor(): bool
    {
        return ($this->verifyPrivileges() & (self::G_SUPER | self::G_EDITOR)) !== 0;
    }

    /**
     * Shorthand check if the user is logged in.
     *
     * DO NOT USE FOR AUTH CHECKS, DOES NOT PROVIDE GROUP INFORMATION.
     *
     * @return boolean True if logged in (ID is set), otherwise false.
     */
    public function isLoggedIn(): bool
    {
        if (!empty($_SESSION['id'])) {
            return true;
        }

        return false;
    }

    /**
     * Get the current user ID.
     *
     * @return int|null User ID or null if not logged in.
     */
    public function userId(): ?int
    {
        return isset($_SESSION['id']) ? (int)$_SESSION['id'] : null;
    }

    /**
     * Get the current user email.
     *
     * @return string|null User email or null if not logged in.
     */
    public function userEmail(): ?string
    {
        return $_SESSION['adminEmail'] ?? null;
    }

    /**
     * Return the target URL path for redirection AFTER a successful authentication (user group) challenge.
     *
     * Allows a user to be redirected onwards to their destination after passing an authentication challenge.
     * Note that the user must be a member of a group authorised to access the protected content.
     *
     * Convention: Use a relative URL (path and query string), not an absolute URL for portability.
     * The TFISH_URL constant should be used on the receiving side to construct the full URL.
     *
     * @return string $next URL path.
     */
    public function nextUrl(): ?string
    {
        $next = $_SESSION['nextUrl'] ?? null;
        unset($_SESSION['nextUrl']);

        return $next;
    }

    /**
     * Set the target URL for redirection pending a successful authentication (user group) challenge.
     *
     * Allows the intended destination to be stored for redirection when a user is subjected to
     * an authorisation check, for example to access member-ony content.
     *
     * @param string $path URL path.
     */
    public function setNextUrl(string $path = '')
    {
        $this->ensureStarted();
        $parsed = \parse_url($path);

        if (empty($path) || !\is_array($parsed) || isset($parsed['scheme']) || isset($parsed['host'])) {
            $path = '';
        } else {
            $path = '/' . \ltrim($parsed['path'] ?? '', '/');

            if (isset($parsed['query'])) {
                $path .= '?' . $parsed['query'];
            }
        }

        $_SESSION['nextUrl'] = $path;
    }

    /**
     * Set title of a redirect screen.
     *
     * Single use only.
     */
    public function redirectTitle(): ?string
    {
        $title = $_SESSION['redirectTitle'] ?? null;
        unset($_SESSION['redirectTitle']);

        return $title;
    }

    /**
     * Set a custom title for a redirection page.
     *
     * Use to provide context for login challenges, error messages, and confirmation screens.
     */
    public function setRedirectTitle(string $title = ''): void
    {
        $this->ensureStarted();
        $_SESSION['redirectTitle'] = $this->trimString($title);
    }

    /**
     * Set a context message for a redirect screen.
     */
    public function redirectMessage(): ?string
    {
        $message = $_SESSION['redirectMessage'] ?? null;
        unset($_SESSION['redirectMessage']);

        return $message;
    }

    /**
     * set a custom message for a redirection page.
     *
     * Use to provide context for login challenges, error messages, and confirmation screens.
     */
    public function setRedirectMessage(string $message = ''): void
    {
        $this->ensureStarted();
        $_SESSION['redirectMessage'] = $this->trimString($message);
    }

    /**
     * Verify that the current session is valid and user is enabled and return current user group.
     *
     * If the password has changed since the user logged in, they will be denied access. A user
     * whose privileges are suspended (onlineStatus = 0) will also be denied access.
     *
     * @return int User group.
     */
    public function verifyPrivileges(): int
    {
        if (empty($_SESSION['adminEmail'])) {
            return 0;
        }

        $user = $this->_getUser($_SESSION['adminEmail']);

        if (empty($user)) {
            return 0;
        }

        if ($_SESSION['authHash'] !== \hash('sha256', $user['passwordHash'])) {
            return 0;
        }

        if ((int) $user['onlineStatus'] !== 1) {
            return 0;
        }

        // Fail closed on an invalid stored mask (eg. -1, which has every bit set).
        $userGroup = (int) $user['userGroup'];

        return $this->isValidUserMask($userGroup) ? $userGroup : 0;
    }

    /**
     * Checks if client IP address or user agent has changed.
     *
     * These tests can indicate session hijacking but are by no means definitive; however they do
     * indicate elevated risk and the session should be regenerated as a counter measure.
     *
     * @return bool True if IP/user agent are unchanged, false otherwise.
     */
    public function isClean(): bool
    {
        $browser_profile = '';

        if (isset($_SERVER['REMOTE_ADDR'])) {
            $browser_profile .= $_SERVER['REMOTE_ADDR'];
        }

        if (isset($_SERVER['HTTP_USER_AGENT'])) {
            $browser_profile .= $_SERVER['HTTP_USER_AGENT'];
        }

        $browser_profile = \hash('sha256', $browser_profile);

        if (isset($_SESSION['browser_profile'])) {
            return $_SESSION['browser_profile'] === $browser_profile;
        }

        $_SESSION['browser_profile'] = $browser_profile;

        return true;
    }

    /**
     * Checks if a session has expired and sets last seen activity flag.
     *
     * @return bool True if session has expired, false if not.
     */
    public function isExpired(): bool
    {
        // Check if session carries a destroyed flag and kill it if the grace timer has expired.
        if (isset($_SESSION['destroyed']) && \time() > $_SESSION['destroyed']) {
            return true;
        }

        // Check for "last seen" timestamp.
        $last_seen = isset($_SESSION['last_seen']) ? (int) $_SESSION['last_seen'] : false;

        // Check expiry (but not if sessionLife === 0).
        if ($last_seen && $this->preference->sessionLife() > 0) {
            if ($last_seen && (\time() - $last_seen) > ($this->preference->sessionLife() * 60)) {
                return true;
            }
        }

        // Session not seen before, add an activity timestamp.
        $_SESSION['last_seen'] = \time();

        return false;
    }

    /**
     * Authenticate the user and establish a session.
     *
     * The number of failed login attempts is tracked. Subsequent login attempts will sleep for
     * an equivalent number of seconds before processing, in sort to frustrate brute force attacks.
     * A successful login will reset the counter to zero. Note that the password field is
     * unrestricted content.
     *
     * @param string $email Input email.
     * @param string $password Input password.
     */
    public function login(string $email, string $password): array
    {
        // Check email and password have been supplied. A NUL byte would make password_hash() throw
        // for unknown emails only, revealing which emails have accounts.
        if (empty($email) || empty($password) || \str_contains($password, "\0")) {
            // Issue incomplete form warning and redirect to the login page.
            $this->logout(TFISH_URL . "login/");
            return [];
        }

        // Validate the admin email (which functions as the username in Tuskfish CMS)
        $cleanEmail = $this->trimString($email);

        if ($this->isEmail($cleanEmail)) {
            return $this->_login($cleanEmail, $password);
        }

        // Issue warning - email should follow email format
        $this->logout(TFISH_URL . "login/");
        return [];
    }

    /** @internal */
    private function _login(string $cleanEmail, string $dirtyPassword): array
    {
        // Query the database for a matching user.
        $user = $this->_getUser($cleanEmail);

        // Authenticate user by calculating their password hash and comparing it to the one on file.
        if ($user) {
            return $this->_authenticateUser($user, $dirtyPassword);
        }

        // Spend the same bcrypt time as a known account, so timing does not reveal which emails exist.
        $this->hashPassword($dirtyPassword);

        // Redirect to login page.
        $this->logout(TFISH_URL . "login/");
        exit;
    }

    /** @internal */
    private function _getUser(string $cleanEmail): array
    {
        $user = [];

        $statement = $this->db->preparedStatement("SELECT * FROM `user` WHERE "
                . "`adminEmail` = :cleanEmail");
        $statement->bindParam(':cleanEmail', $cleanEmail, \PDO::PARAM_STR);
        $statement->execute();
        $user = $statement->fetch(\PDO::FETCH_ASSOC);

        return $user ? $user : [];
    }

    /** @internal */
    private function _authenticateUser(array $user, string $dirtyPassword): array
    {
        if (!\is_array($user)) {
            throw new \InvalidArgumentException(TFISH_ERROR_NOT_ARRAY_OR_EMPTY);
        }

        // If the user has previous failed login atttempts sleep to frustrate brute force attacks.
        if ($user['loginErrors']) {
            $this->delayLogin((int) $user['loginErrors']);
        }

        // If this user is suspended, or has an invalid group mask, do not proceed any further.
        if ((int) $user['onlineStatus'] !== 1 || !$this->isValidUserMask((int) $user['userGroup'])) {
            $this->logout(TFISH_URL . "login/");
            exit;
        }

        // If login successful regenerate session due to privilege escalation.
        if (\password_verify($dirtyPassword, $user['passwordHash'])) {
            // Regenerate session immediately after successful password verification
            unset($_SESSION['destroyed']); // Login must always rotate the session ID.
            $this->regenerate();

            // Check if second factor authentication is required
            $webauthnLogin = new \Tfish\Model\WebAuthnLogin($this->db);
            $secondFactorType = $webauthnLogin->requiresSecondFactor((int)$user['id']);

            if ($secondFactorType === 'webauthn') {
                // Store pending user ID for WebAuthn verification
                $challengeModel = new \Tfish\Model\WebAuthnChallenge();
                $challengeModel->storePendingUserId((int)$user['id']);
                $_SESSION['webauthn_pending_auth_hash'] = \hash('sha256', $user['passwordHash']);
                return ['webauthn_required' => true];
            }

            // No second factor required - complete login
            $this->setLoginFlags($user);

            // Reset failed login counter to zero.
            $this->db->update('user', (int) $user['id'], ['loginErrors' => 0]);

            // Send an admin notification email.
            $this->notifyAdminLogin($user['adminEmail']);

            // Redirect onwards (if nextUrl() is set), or to group home page if not. Note that the
            // redirect will still return a login page if privileges are not sufficient to access.
            $next = $this->nextUrl();

            if (!empty($next)) {
                \header('Location: ' . TFISH_LINK . $next, true, 303);
            } else {
                \header('Location: ' . $this->groupHome((int) $user['userGroup']), true, 303);
            }
            exit;
        } else {
            // Increment failed login counter, destroy session and redirect to the login page.
            if ((int) $user['loginErrors'] < 15) {
                $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
            }

            $this->logout(TFISH_URL . "login/");
            exit;
        }
    }

    /**
     * Delay login processing to frustrate brute force attacks.
     *
     * Login is cumulatively delayed by one second for each failed login.
     * Delay is capped at 2 seconds to prevent DOS / abuse of this feature.
     *
     * @param   int $seconds Number of seconds to delay the login attempt.
     */
    private function delayLogin(int $seconds)
    {
        $delay = ($seconds <= 2) ? $seconds : 2;
        \sleep($delay);
    }

    /**
     * Set the User ID and user group in the session.
     *
     * This function must ONLY be called after a successful login, as it is used as the basis for
     * all subsequent authentication checks.
     *
     * To guard against compromised sessions, the pasword hash is not used directly, but is hashed
     * itself.
     *
     * @param array $user User info as an array read from database.
     * @return void
     */
    private function setLoginFlags(array $user)
    {
        $_SESSION['id'] = $user['id'];
        $_SESSION['adminEmail'] = $user['adminEmail'];
        $_SESSION['authHash'] = \hash('sha256', $user['passwordHash']);
        unset($_SESSION['token']); // New CSRF token on login.
        $this->setToken();
    }

    /**
     * Hashes and salts a password to harden it against dictionary attacks.
     *
     * Uses the default password hashing algorithm, which wa bcrypt as of PHP 7.2, with a cost
     * of 11. If logging in is too slow, you could consider reducing this to 10 (the default value).
     * Lowering it further will weaken the security of the hash.
     *
     * @param string $password Input password.
     * @return string Password hash, incorporating algorithm and difficulty information.
     */
    public function hashPassword(string $password): string
    {
        $options = ['cost' => 11];
        $password = \password_hash($password, PASSWORD_DEFAULT, $options);

        return $password;
    }

    /**
     * Check a password against the stored hash of the logged in user.
     *
     * @param string $password Input password.
     * @return bool True if the password matches, otherwise false.
     */
    public function verifyPassword(string $password): bool
    {
        $user = $this->_getUser($_SESSION['adminEmail'] ?? '');

        return !empty($user) && \password_verify($password, $user['passwordHash']);
    }

    /**
     * Destroys the current session on logout
     *
     * @param string $urlRedirect The URL to redirect the user to on logging out.
     */
    public function logout(string $urlRedirect = '')
    {
        $cleanUrl = '';

        if (!empty($urlRedirect)) {
            $urlRedirect = $this->trimString($urlRedirect);
            $cleanUrl = $this->isUrl($urlRedirect) ? $urlRedirect : '';
        }

        $this->_logout($cleanUrl);
    }

    /** @internal */
    private function _logout(string $cleanUrl)
    {
        // Unset all of the session variables.
        $_SESSION = [];

        // Destroy the session cookie, DESTROY IT ISILDUR!
        if (\ini_get("session.use_cookies")) {
            $params = \session_get_cookie_params();
            \setcookie(session_name(), '', \time() - 42000, $params["path"], $params["domain"],
                    $params["secure"], $params["httponly"]);
        }

        // Destroy the session (if there is one) and redirect
        if (\session_status() === PHP_SESSION_ACTIVE) {
            \session_destroy();
        }

        // No-store: avoid caching any personalized logout response
        \header('Cache-Control: no-store', true);
        $target = $cleanUrl ?: TFISH_URL;
        \header('Location: ' . $target, true, 303);
        exit;
    }

    /**
     * Authenticate user with WebAuthn and establish a session.
     *
     * Called after WebAuthn assertion has been cryptographically verified.
     * This method validates the user account is active and creates the session.
     * Does not redirect - returns bool so controller can send JSON response.
     *
     * @param int $userId User ID from verified WebAuthn credential.
     * @return bool True on success, false on failure.
     */
    public function loginWithWebAuthn(int $userId): bool
    {
        // Query database for user record
        $statement = $this->db->preparedStatement("SELECT * FROM `user` WHERE `id` = :userId");
        $statement->bindParam(':userId', $userId, \PDO::PARAM_INT);
        $statement->execute();
        $user = $statement->fetch(\PDO::FETCH_ASSOC);

        if (empty($user)) {
            return false;
        }

        // If user is suspended, do not proceed
        if ((int) $user['onlineStatus'] !== 1) {
            return false;
        }

        // Regenerate session due to privilege escalation
        unset($_SESSION['destroyed']); // Login must always rotate the session ID.
        $this->regenerate();
        $this->setLoginFlags($user);

        // Reset failed login counter to zero
        $this->db->update('user', (int) $user['id'], ['loginErrors' => 0]);

        // Send admin notification email
        $this->notifyAdminLogin($user['adminEmail']);

        return true;
    }

    /**
     * Get WebAuthn authentication options for pending login.
     *
     * @return  object|null Authentication options or null on failure.
     */
    public function getWebAuthnAuthenticationOptions(): ?object
    {
        $challengeModel = new \Tfish\Model\WebAuthnChallenge();
        $userId = $challengeModel->hasPendingUserId();

        if (!$userId) {
            return null;
        }

        // Query credentials
        $sql = "SELECT `credentialId` FROM `webauthn_credentials` WHERE `userId` = :userId";
        $statement = $this->db->preparedStatement($sql);
        $statement->bindValue(':userId', $userId, \PDO::PARAM_INT);
        $statement->execute();
        $credentials = $statement->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($credentials)) {
            return null;
        }

        $credentialIds = \array_column($credentials, 'credentialId');

        // Decode base64 credential IDs to binary for WebAuthn library
        // Use strict mode and filter out any invalid entries
        $credentialIdsBinary = \array_filter(\array_map(function($id) {
            $decoded = \base64_decode($id, true);
            if ($decoded === false) {
                \error_log("SECURITY WARNING: Invalid base64 credential ID in database: " . \preg_replace('/[\x00-\x1F\x7F]/', '', \substr($id, 0, 20)));
            }
            return $decoded;
        }, $credentialIds), function($value) {
            return $value !== false;
        });

        // If all credentials were corrupted, fail gracefully
        if (empty($credentialIdsBinary)) {
            \error_log("SECURITY ALERT: All credentials corrupted for user authentication attempt");
            return null;
        }

        // Generate authentication options
        // Use configured domain from TFISH_URL (not user-controlled headers)
        $rpId = \parse_url(TFISH_URL, PHP_URL_HOST);

        if (!$rpId) {
            throw new \RuntimeException(TFISH_WEBAUTHN_ERROR_INVALID_TFISH_URL);
        }

        $service = new \Tfish\WebAuthnService($this->preference->siteName(), $rpId);
        $options = $service->getAuthenticationOptions($credentialIdsBinary);

        // Store authentication challenge
        $challengeModel->storeAuthentication($service->getChallenge());

        return $options;
    }

    /**
     * Verify WebAuthn authentication assertion.
     *
     * @param   string $clientDataJSON Client data from authenticator.
     * @param   string $authenticatorData Authenticator data.
     * @param   string $signature Signature from authenticator.
     * @param   string $credentialId Credential ID used.
     * @return  bool True on successful authentication.
     */
    public function verifyWebAuthnAssertion(
        string $clientDataJSON,
        string $authenticatorData,
        string $signature,
        string $credentialId
    ): bool
    {
        $challengeModel = new \Tfish\Model\WebAuthnChallenge();
        $challenge = $challengeModel->getAuthentication();
        $userId = $challengeModel->getPendingUserId();

        if (!$challenge || !$userId) {
            $challengeModel->clear();
            return false;
        }

        // Get user record for rate limiting
        $userStatement = $this->db->preparedStatement("SELECT * FROM `user` WHERE `id` = :userId");
        $userStatement->bindValue(':userId', $userId, \PDO::PARAM_INT);
        $userStatement->execute();
        $user = $userStatement->fetch(\PDO::FETCH_ASSOC);

        // Reject if the password has changed since it was verified at the first stage.
        $pendingAuthHash = (string) ($_SESSION['webauthn_pending_auth_hash'] ?? '');

        if (!$user || !\hash_equals($pendingAuthHash, \hash('sha256', $user['passwordHash']))) {
            $challengeModel->clear();
            return false;
        }

        // Apply rate limiting to prevent brute force attacks
        if ($user['loginErrors']) {
            $this->delayLogin((int) $user['loginErrors']);
        }

        // Get credential from database
        $sql = "SELECT * FROM `webauthn_credentials` WHERE `credentialId` = :credentialId LIMIT 1";
        $statement = $this->db->preparedStatement($sql);
        $statement->bindValue(':credentialId', $credentialId, \PDO::PARAM_STR);
        $statement->execute();
        $credential = $statement->fetch(\PDO::FETCH_ASSOC);

        // Perform constant-time-like comparison to prevent timing attacks
        // If credential doesn't exist, perform dummy comparison to normalize timing
        if (!$credential) {
            // Dummy comparison with same operations as the real check
            $dummy = (int)0 !== $userId;

            // Increment login error counter
            if ((int) $user['loginErrors'] < 15) {
                $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
            }

            $challengeModel->clear();
            return false;
        }

        if ((int)$credential['userId'] !== $userId) {
            // Increment login error counter
            if ((int) $user['loginErrors'] < 15) {
                $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
            }

            $challengeModel->clear();
            return false;
        }

        // Verify the assertion
        // Use configured domain from TFISH_URL (not user-controlled headers)
        $rpId = \parse_url(TFISH_URL, PHP_URL_HOST);

        if (!$rpId) {
            throw new \RuntimeException(TFISH_WEBAUTHN_ERROR_INVALID_TFISH_URL);
        }

        $service = new \Tfish\WebAuthnService($this->preference->siteName(), $rpId);

        try {
            $verified = $service->verifyAuthentication(
                $clientDataJSON,
                $authenticatorData,
                $signature,
                $credential['publicKey'],
                $challenge,
                (int)$credential['signCount']
            );
        } catch (\Throwable $e) {
            // The library throws on every failed check; treat it as a failed assertion.
            $verified = false;
        }

        if ($verified) {
            // Update signature counter with clone detection
            $newSignCount = $service->getSignatureCounter();
            $credentialModel = new \Tfish\Model\WebAuthnCredential($this->db, $this->preference);
            $updated = $credentialModel->updateSignCount($credentialId, $newSignCount);

            if (!$updated) {
                // Clone detected or update failed
                \error_log("SECURITY ALERT: WebAuthn signature counter validation failed for credential " . \preg_replace('/[\x00-\x1F\x7F]/', '', $credentialId));

                // Increment login error counter
                if ((int) $user['loginErrors'] < 15) {
                    $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
                }

                $challengeModel->clear();
                return false;
            }

            // Complete login
            if ($this->loginWithWebAuthn($userId)) {
                $challengeModel->clear();
                return true;
            }

            // Login failed after successful verification
            // Increment login error counter
            if ((int) $user['loginErrors'] < 15) {
                $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
            }

            $challengeModel->clear();
            return false;
        }

        // Verification failed - increment login error counter
        if ((int) $user['loginErrors'] < 15) {
            $this->db->updateCounter((int) $user['id'], 'user', 'loginErrors');
        }

        $challengeModel->clear();
        return false;
    }

    /**
     * Notify admin of login.
     *
     * Sends an email to the admin email notifying that an admin login has occurred. This
     * provides an alert if an unsanctioned login occurs.
     */

    private function notifyAdminLogin(string $email)
    {
        $siteEmail = $this->preference->siteEmail();
        $subject = TFISH_LOGIN_NOTED;
        $message = TFISH_LOGIN_NOTED_MESSAGE . xss($email) . '.';

        try {
            $mail = new \Tfish\Mail($this->preference);
            $mail->send($siteEmail, $subject, $message);
        } catch (\Exception $e) {
            \error_log("SECURITY WARNING: Failed to send admin login notification to "
                . \preg_replace('/[\x00-\x1F\x7F]/', '', $siteEmail)
                . ': ' . \preg_replace('/[\x00-\x1F\x7F]/', '', $e->getMessage()));
        }
    }

    /**
     * Regenerates the session ID.
     *
     * Called whenever there is a privilege escalation (login) or at random intervals to reduce
     * risk of session hijacking. Note that the cross-site request forgery validation token remains
     * the same, unless the session is destroyed. This is to prevent the random session ID
     * regeneration events creating false positive CSRF checks.
     *
     * Note that it allows the new and  old sessions to co-exist for a short period, this is to
     * avoid headaches with flaky network connections and asynchronous (AJAX) requests, as explained
     * in the PHP Manual warning: http://php.net/manual/en/function.session-regenerate-id.php
     */
    public function regenerate()
    {
        // If destroyed flag is set, no need to regenerate ID as it has already been done.
        if (isset($_SESSION['destroyed'])) {
            return;
        }

        // Flag old session for destruction in (arbitrary) 10 seconds.
        $_SESSION['destroyed'] = \time() + 10;

        // Create new session. Update ID and keep current session info. Old one is not destroyed.
        \session_regenerate_id(false);
        // Get the (new) session ID.
        $new_session_id = \session_id();
        // Lock the session and close it.
        \session_write_close();
        // Set the session ID to the new value.
        \session_id($new_session_id);
        // Now working with the new session. Note that old one still exists and both carry a
        // 'destroyed' flag.
        \session_start();
        // Set a cross-site request forgery token.
        $this->setToken();
        // Remove the destroyed flag from the new session. Old one will be destroyed next time
        // isExpired() is called on it.
        unset($_SESSION['destroyed']);
    }

    /**
     * Reset session data after a session hijacking check fails. This will force logout.
     */
    public function reset()
    {
        $_SESSION = [];
        $browser_profile = '';

        if (isset($_SERVER['REMOTE_ADDR'])) {
            $browser_profile .= $_SERVER['REMOTE_ADDR'];
        }

        if (isset($_SERVER['HTTP_USER_AGENT'])) {
            $browser_profile .= $_SERVER['HTTP_USER_AGENT'];
        }

        $_SESSION['browser_profile'] = \hash('sha256', $browser_profile);
    }

    /**
     * Start a session if none is active (for public pages that need to store state).
     */
    private function ensureStarted(): void
    {
        if (\session_status() !== PHP_SESSION_ACTIVE) {
            $this->start();
        }
    }

    /**
     * Initialises a session and sets session cookie parameters to security-conscious values.
     *
     * @param bool $required False lets an anonymous visitor without a session cookie skip the
     * session (no session file, no cookie). ensureStarted() opens one later if needed.
     * Public routes may therefore run without a session: code that stores session data on a
     * public route must call ensureStarted() first (as the setters in this class do), otherwise
     * the data is silently lost.
     */
    public function start(bool $required = true)
    {
        // Force session to use cookies to prevent the session ID being passed in the URL.
        \ini_set('session.use_cookies', '1');
        \ini_set('session.use_only_cookies', '1');
        \ini_set('session.use_trans_sid', '0');
        // Reject session IDs the server did not issue (e.g. one planted by an attacker).
        \ini_set('session.use_strict_mode', '1');

        // Session name. If the preference has been messed up it will assign one.
        $sessionName = !empty($this->preference->sessionName()) ? $this->preference->sessionName() : 'tfish';

        // Session life time, in seconds. '0' means until the browser is closed.
        $lifetime = $this->preference->sessionLife() * 60;

        // Path on the domain where the cookie will work. Use a single slash for all paths (default,
        // as there are admin checks in some templates).
        $path = '/';

        // Host-only cookie: no Domain attribute, so subdomains neither receive nor share it.
        $domain = '';

        // If true the cookie will only be sent over secure connections.
        $secure = isset($_SERVER['HTTPS'])
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && \strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

        // If true PHP will *attempt* to send the httponly flag when setting the session cookie.
        $http_only = true;

        // Send the session cookie on same-site requests and on links followed from other sites,
        // but not on cross-site form posts or embedded requests. Options: strict, lax, none.
        $samesite = 'lax';

        // Set the parameters and start the session.
        \session_name($sessionName);
        $options = [
            'lifetime' => $lifetime,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' =>$http_only,
            'samesite' => $samesite,
        ];
        \session_set_cookie_params($options);

        // Anonymous visitors without a session cookie get no session unless the page needs one.
        if (!$required && empty($_COOKIE[$sessionName])) {
            return;
        }

        \session_start();

        // Set a CSRF token.
        $this->setToken();

        // Check if the session has expired.
        if ($this->isExpired())
            $this->destroy();

        // Check for signs of session hijacking and regenerate if at risk. 10% chance of doing it
        // anyway.
        if (!$this->isClean()) {
            $this->reset();
            $this->regenerate();
        } elseif (rand(1, 100) <= 10) {
            $this->regenerate();
        }
    }

    /**
     * Sets a token for use in cross-site request forgery checks on form submissions.
     *
     * A random token is generated and stored in the current session (if not already set). The value
     * of this token is included as a hidden field in forms when they are loaded by the user. This
     * allows forms to be validated via validateToken().
     */
    public function setToken()
    {
        if (empty($_SESSION['token'])) {
            $_SESSION['token'] = \bin2hex(random_bytes(32)) ;
        }
    }
}
