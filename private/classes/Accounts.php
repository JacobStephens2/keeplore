<?php

require_once dirname(__DIR__) . '/functions.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/People.php';
require_once __DIR__ . '/AgentKeys.php';

/** Invalid account input: every problem found, in the order checked. */
final class AccountInvalid extends InvalidArgumentException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}

/**
 * Keeplore Accounts: the account someone registers and logs in to. Unlike
 * the owner-scoped modules, Accounts looks across every account, because a
 * password reset runs before anyone is logged in; each method names the
 * account it touches.
 *
 * An account is an array of id, first_name, last_name, name (first and last
 * joined), email, username, user_group and person_id (int or null). It never
 * carries the password hash. person_id is People::me(), so reading an
 * account can repair its missing link to the person who represents it.
 *
 * A profile needs a first and last name of 2 to 255 characters, a valid
 * email of at most 255 characters and a username of 8 to 255 characters;
 * usernames and emails share one namespace, so no account's email or
 * username matches another account's email or username, though saving an
 * account's own unchanged is fine. A password must have at least 12 characters, with
 * an uppercase letter, a lowercase letter, a number and a symbol, and a
 * matching confirmation. Invalid input throws
 * AccountInvalid with every problem, and nothing is written.
 *
 * A password reset needs a key emailed to the account's address. A key lasts
 * one day, and a successful reset uses up every key for that address, as
 * does changing the account's email. A successful reset records when the
 * password changed, in the same update as the new password, and revokes
 * the account's active Agent keys in the same transaction. A session or
 * access token authenticates only when it was issued after that time.
 */
final class Accounts
{
    private const COLUMNS = 'id, first_name, last_name, email, username, user_group';
    private const DUPLICATE_KEY = 1062;
    private const RESET_KEY_LIFETIME = '+1 day';
    private const INVALID_RESET_LINK = 'This reset link is invalid or has expired.';
    private const NEW_ACCOUNT = null;
    private const TAKEN_JUST_NOW = 'Another account took that email or username just now. Try again.';

    /** $now is a Y-m-d H:i:s time; the current time when omitted. */
    public function __construct(private mysqli $db, private Mailer $mailer, private ?string $now = null)
    {
    }

    /** The account with this id, or null if there is none. */
    public function find(int $id): ?array
    {
        $row = $this->rows('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', 'i', [$id])[0] ?? null;
        return $row === null ? null : $this->account($row);
    }

    /**
     * The account whose username or email is $usernameOrEmail, if $password
     * is its password. Null alike for an unknown name and a wrong password.
     */
    public function logIn(string $usernameOrEmail, string $password): ?array
    {
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ', hashed_password FROM users WHERE username = ? OR email = ? ORDER BY username = ? DESC, id ASC',
            'sss', [$usernameOrEmail, $usernameOrEmail, $usernameOrEmail]
        );
        foreach ($rows as $row) {
            if (password_verify($password, (string) $row['hashed_password'])) {
                return $this->account($row);
            }
        }
        return null;
    }

    /**
     * Create an account in user group 1 from first_name, last_name, email,
     * username, password and confirm_password, and return it. The developer
     * is sent a new-account notice naming the optional device; a notice that
     * fails is logged and the account is still created.
     *
     * @throws AccountInvalid for a profile or password that breaks the rules.
     */
    public function register(array $input): array
    {
        $profile = self::profile($input);
        $password = self::text($input, 'password', false);
        $errors = [
            ...$this->profileProblems($profile, self::NEW_ACCOUNT),
            ...self::passwordProblems($password, self::text($input, 'confirm_password', false)),
        ];
        if ($errors !== []) {
            throw new AccountInvalid($errors);
        }

        $this->writeProfile(
            'INSERT INTO users (first_name, last_name, email, username, hashed_password, user_group) VALUES (?, ?, ?, ?, ?, 1)',
            'sssss', [...array_values($profile), password_hash($password, PASSWORD_BCRYPT)],
            $profile, self::NEW_ACCOUNT
        );
        $account = $this->find((int) $this->db->insert_id);

        try {
            $this->mailer->send(DEV_EMAIL, APP_NAME . ' — New Account Created', $this->newAccountNotice($account, self::text($input, 'device') ?: 'unknown'));
        } catch (RuntimeException $failure) {
            error_log('Failed to send the new-account notice: ' . $failure->getMessage());
        }
        return $account;
    }

    /**
     * Replace the name, email and username of the account with this id from
     * first_name, last_name, email and username, and return the account.
     *
     * @throws OutOfBoundsException when no account has this id.
     * @throws AccountInvalid for a profile that breaks the rules.
     */
    public function updateProfile(int $id, array $input): array
    {
        $before = $this->find($id);
        if ($before === null) {
            throw new OutOfBoundsException('Account not found.');
        }
        $profile = self::profile($input);
        $errors = $this->profileProblems($profile, $id);
        if ($errors !== []) {
            throw new AccountInvalid($errors);
        }

        $this->writeProfile(
            'UPDATE users SET first_name = ?, last_name = ?, email = ?, username = ? WHERE id = ?',
            'ssssi', [...array_values($profile), $id],
            $profile, $id
        );
        if ($profile['email'] !== $before['email']) {
            // A key emailed to the old address must not reset whoever has it next.
            $this->statement('DELETE FROM password_reset_temp WHERE email = ?', 's', [$before['email']])->close();
        }
        return $this->find($id);
    }

    /**
     * Email a reset link to the account with this email. Nothing visible
     * happens when no account has it, so the caller can answer the same way
     * either way.
     *
     * @throws RuntimeException when the email is not sent.
     */
    public function requestPasswordReset(string $email): void
    {
        $accountEmail = $this->rows('SELECT email FROM users WHERE email = ?', 's', [trim($email)])[0]['email'] ?? null;
        if ($accountEmail === null) {
            return;
        }

        $key = bin2hex(random_bytes(32));
        $expires = strtotime(self::RESET_KEY_LIFETIME, $this->now());
        // selector, token and expires are unused, but production's table has them.
        $this->statement(
            'INSERT INTO password_reset_temp (email, `key`, expDate, selector, token, expires) VALUES (?, ?, ?, ?, ?, ?)',
            'sssssi', [$accountEmail, $key, date('Y-m-d H:i:s', $expires), bin2hex(random_bytes(8)), bin2hex(random_bytes(32)), $expires]
        )->close();

        $this->mailer->send($accountEmail, 'Password Reset — ' . APP_NAME, self::resetEmail($accountEmail, $key));
    }

    /** Whether $key is an unexpired reset key for $email. */
    public function resetLinkIsValid(string $email, string $key): bool
    {
        return $this->keyIsValid($email, $key, false);
    }

    /**
     * Set the password of the account with $email, proving the reset with
     * $key, use up every reset key for that email and revoke the account's
     * active Agent keys, all in one transaction: a failed reset revokes
     * nothing.
     *
     * @throws AccountInvalid for a bad key or a password that breaks the rules.
     */
    public function resetPassword(string $email, string $key, string $password, string $confirm): void
    {
        $this->db->begin_transaction();
        try {
            // Locking the email's keys makes a second reset with the same key wait, then fail.
            $errors = $this->keyIsValid($email, $key, true) ? [] : [self::INVALID_RESET_LINK];
            $errors = [...$errors, ...self::passwordProblems($password, $confirm)];
            if ($errors !== []) {
                throw new AccountInvalid($errors);
            }
            $changedAt = $this->now();
            $this->statement(
                'UPDATE users SET hashed_password = ?, password_changed_at = ? WHERE email = ?',
                'sis', [password_hash($password, PASSWORD_BCRYPT), $changedAt, $email]
            )->close();
            foreach ($this->rows('SELECT id FROM users WHERE email = ?', 's', [$email]) as $account) {
                (new AgentKeys($this->db, (int) $account['id']))->revokeAll();
            }
            $this->statement('DELETE FROM password_reset_temp WHERE email = ?', 's', [$email])->close();
            $this->db->commit();
        } catch (Throwable $failure) {
            $this->db->rollback();
            throw $failure;
        }
    }

    /**
     * Whether a session or access token issued at $issuedAt still
     * authenticates the account. It does only when that time is after the
     * password last changed. The same second does not: the reset request can
     * restore an older token and stamp a last-login in the second the
     * password changes. A missing issued time is not after the change. No
     * recorded change, including a missing account, accepts every issued
     * time: this check is only the password-reset cutoff.
     */
    public static function issuedAtAuthenticates(\mysqli $db, int $userId, mixed $issuedAt): bool
    {
        $stmt = $db->prepare('SELECT password_changed_at FROM users WHERE id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || $row['password_changed_at'] === null) {
            return true;
        }
        return $issuedAt !== null && $issuedAt !== '' && (int) $issuedAt > (int) $row['password_changed_at'];
    }

    /** Whether $key is an unexpired reset key for $email, locking the email's keys when $lock. */
    private function keyIsValid(string $email, string $key, bool $lock): bool
    {
        if ($key === '') {
            return false;
        }
        $keys = $this->rows(
            'SELECT `key` FROM password_reset_temp WHERE email = ? AND expDate >= ?' . ($lock ? ' FOR UPDATE' : ''),
            'ss', [$email, date('Y-m-d H:i:s', $this->now())]
        );
        foreach ($keys as $row) {
            if (hash_equals($row['key'], $key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Run the write of $profile for the account $id, or NEW_ACCOUNT. Another
     * account may take the email or username between the check and the
     * write; that refuses the profile instead of failing.
     */
    private function writeProfile(string $sql, string $types, array $params, array $profile, ?int $id): void
    {
        try {
            $this->statement($sql, $types, $params)->close();
        } catch (mysqli_sql_exception $duplicate) {
            if ($duplicate->getCode() !== self::DUPLICATE_KEY) {
                throw $duplicate;
            }
            // The other account may have let the value go again since.
            throw new AccountInvalid($this->profileProblems($profile, $id) ?: [self::TAKEN_JUST_NOW]);
        }
    }

    /** The profile fields of $input, trimmed, in column order. */
    private static function profile(array $input): array
    {
        $profile = [];
        foreach (['first_name', 'last_name', 'email', 'username'] as $field) {
            $profile[$field] = self::text($input, $field);
        }
        return $profile;
    }

    /** $input[$field] as a string, trimmed unless $trim is false; '' when missing or not text. */
    private static function text(array $input, string $field, bool $trim = true): string
    {
        $value = $input[$field] ?? '';
        $value = is_scalar($value) ? (string) $value : '';
        return $trim ? trim($value) : $value;
    }

    /**
     * Whether $email meets Keeplore's email format rules: valid by
     * FILTER_VALIDATE_EMAIL with a domain name ending in a 2+ letter TLD.
     */
    public static function isValidEmailFormat(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/\A[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\z/i', $email) === 1;
    }

    /** Every profile rule $profile breaks, as the account $id's or NEW_ACCOUNT's. */
    private function profileProblems(array $profile, ?int $id): array
    {
        $errors = [];
        foreach (['first_name' => 'First name', 'last_name' => 'Last name'] as $field => $label) {
            $length = mb_strlen($profile[$field]);
            if ($length === 0) {
                $errors[] = "$label cannot be blank.";
            } elseif ($length < 2 || $length > 255) {
                $errors[] = "$label must be between 2 and 255 characters.";
            }
        }

        $email = $profile['email'];
        if ($email === '') {
            $errors[] = 'Email cannot be blank.';
        } elseif (mb_strlen($email) > 255) {
            $errors[] = 'Email must be at most 255 characters.';
        } elseif (!self::isValidEmailFormat($email)) {
            $errors[] = 'Email must be a valid format.';
        } elseif ($this->identifierTaken($email, $id)) {
            $errors[] = $id === self::NEW_ACCOUNT
                ? 'That email already belongs to an account. Log in or reset your password.'
                : 'That email already belongs to another account.';
        }

        $username = $profile['username'];
        $length = mb_strlen($username);
        if ($length === 0) {
            $errors[] = 'Username cannot be blank.';
        } elseif ($length < 8 || $length > 255) {
            $errors[] = 'Username must be between 8 and 255 characters.';
        } elseif ($this->identifierTaken($username, $id)) {
            $errors[] = 'That username is taken. Try another.';
        }
        return $errors;
    }

    /** Whether an account other than $id uses $value as its email or username; any account for NEW_ACCOUNT. */
    private function identifierTaken(string $value, ?int $id): bool
    {
        if ($id === self::NEW_ACCOUNT) {
            return (bool) $this->rows('SELECT id FROM users WHERE email = ? OR username = ?', 'ss', [$value, $value]);
        }
        return (bool) $this->rows('SELECT id FROM users WHERE (email = ? OR username = ?) AND id <> ?', 'ssi', [$value, $value, $id]);
    }

    /** Every password rule $password and its confirmation break. */
    private static function passwordProblems(string $password, string $confirm): array
    {
        $errors = [];
        if (trim($password) === '') {
            $errors[] = 'Password cannot be blank.';
        } else {
            $rules = [
                'Password must contain 12 or more characters.' => strlen($password) >= 12,
                'Password must contain at least 1 uppercase letter.' => preg_match('/[A-Z]/', $password) === 1,
                'Password must contain at least 1 lowercase letter.' => preg_match('/[a-z]/', $password) === 1,
                'Password must contain at least 1 number.' => preg_match('/[0-9]/', $password) === 1,
                'Password must contain at least 1 symbol.' => preg_match('/[^A-Za-z0-9\s]/', $password) === 1,
            ];
            $errors = array_keys(array_filter($rules, fn (bool $met) => !$met));
        }

        if (trim($confirm) === '') {
            $errors[] = 'Confirm password cannot be blank.';
        } elseif ($password !== $confirm) {
            $errors[] = 'Password and confirm password must match.';
        }
        return $errors;
    }

    private function newAccountNotice(array $account, string $device): string
    {
        $lines = [
            'Name' => $account['name'],
            'Username' => $account['username'],
            'Email' => $account['email'],
            'Date' => gmdate('c', $this->now()),
            'Device' => mb_substr($device, 0, 1024),
        ];
        $html = '<p>A new account was created on ' . h(APP_NAME) . '.</p>';
        foreach ($lines as $label => $value) {
            $html .= '<p>' . $label . ': ' . h($value) . '</p>';
        }
        return $html;
    }

    private static function resetEmail(string $email, string $key): string
    {
        $link = h('https://' . DOMAIN . '/reset-password/reset-password.php?'
            . http_build_query(['key' => $key, 'email' => $email, 'action' => 'reset'], '', '&', PHP_QUERY_RFC3986));
        return '<p>Dear user,</p>'
            . '<p>Please click on the following link to reset your password.</p>'
            . '<p>-------------------------------------------------------------</p>'
            . '<p><a href="' . $link . '" target="_blank">' . $link . '</a></p>'
            . '<p>-------------------------------------------------------------</p>'
            . '<p>Copy the link to your browser. The link will expire after 1 day.</p>'
            . '<p>If you did not request this reset password email, no action is needed. Your password will not be reset.</p>'
            . '<p>Thanks,</p>'
            . '<p>' . h(APP_NAME) . '</p>';
    }

    private function account(array $row): array
    {
        $id = (int) $row['id'];
        return [
            'id' => $id,
            'first_name' => (string) $row['first_name'],
            'last_name' => (string) $row['last_name'],
            'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'email' => (string) $row['email'],
            'username' => (string) $row['username'],
            'user_group' => (int) $row['user_group'],
            'person_id' => (new People($this->db, $id))->me(),
        ];
    }

    private function now(): int
    {
        return $this->now === null ? time() : strtotime($this->now);
    }

    private function statement(string $sql, string $types, array $params): mysqli_stmt
    {
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        return $stmt;
    }

    private function rows(string $sql, string $types, array $params): array
    {
        $stmt = $this->statement($sql, $types, $params);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}
