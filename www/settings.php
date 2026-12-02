<?php
// Settings management for the BCM Family Portal
require_once __DIR__ . '/config.php';

class Settings {
    private static function pdo(): PDO {
        return pdo();
    }

    public static function get(string $key, string $default = ''): string {
        $st = self::pdo()->prepare('SELECT value FROM settings WHERE key_name = ? LIMIT 1');
        $st->execute([$key]);
        $row = $st->fetch();
        return $row ? (string)$row['value'] : $default;
    }

    public static function set(string $key, string $value): bool {
        $st = self::pdo()->prepare(
            'INSERT INTO settings (key_name, value) VALUES (?, ?) 
             ON DUPLICATE KEY UPDATE value = VALUES(value)'
        );
        return $st->execute([$key, $value]);
    }

    public static function siteTitle(): string {
        return self::get('site_title', APP_NAME);
    }

    public static function announcement(): string {
        return self::get('announcement', '');
    }

    public static function timezone(): string {
        return self::get('timezone', date_default_timezone_get());
    }

    /**
     * A full https://host/path URL for somewhere in the portal — what Stripe
     * needs to send a family back after paying. Falls back to the current
     * request's host, which is what makes this work in local development
     * before site_base_url has been set.
     */
    public static function absoluteUrl(string $path): string {
        $base = rtrim(self::get('site_base_url', ''), '/');
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $base . $path;
    }

    // The conservatory's phone number, shown in the footer of every page and
    // prominently on the login/registration pages (warm, not institutional).
    public static function contactPhone(): string {
        return self::get('contact_phone', '(718) 841-7415');
    }

    // The semester the public registration wizard is open for; null means
    // registration is closed (the wizard shows a friendly closed page).
    public static function registrationSemesterId(): ?int {
        $value = self::get('registration_semester_id', '');
        if ($value === '' || !is_numeric($value) || (int)$value <= 0) {
            return null;
        }
        return (int)$value;
    }

    /**
     * The Semester choices on the public information-request form. Stored as a
     * JSON array of labels, but a hand-edited newline-separated list is
     * accepted too so a stray edit in the database cannot empty the form.
     * Never returns an empty list — a radio group with no options would make
     * page 4 unsubmittable.
     */
    public static function inquirySemesterOptions(): array {
        $raw = trim(self::get('inquiry_semester_options', ''));
        $options = [];
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $candidates = is_array($decoded) ? $decoded : preg_split('/\R/', $raw);
            foreach ($candidates as $option) {
                $option = trim((string)$option);
                if ($option !== '') {
                    $options[] = $option;
                }
            }
        }
        return $options ?: ['Upcoming Semester'];
    }

    // Where the information-request staff notification goes. An empty value
    // means "do not send" rather than an error.
    public static function inquiryNotificationEmail(): string {
        return trim(self::get('inquiry_notification_email', ''));
    }


    public static function loginImageUrl(): string {
        $fileId = self::get('login_image_file_id', '');
        if ($fileId === '' || !is_numeric($fileId)) {
            return '';
        }
        
        require_once __DIR__ . '/lib/Files.php';
        return Files::publicFileImageUrl((int)$fileId, 200);
    }

    /**
     * The settings an admin edits on Admin > Settings, by key: 'label',
     * 'hint', and 'type' — text, textarea, timezone, semester (a semesters
     * id, or '' for "registration closed"), lines (stored as a JSON array),
     * email, url, or file (the login image, which is uploaded on the page and
     * is not set through updateFromAdmin).
     */
    public const ADMIN_SETTINGS = [
        'site_title' => [
            'label' => 'Site Title',
            'hint'  => 'Shown in the header and page titles. Defaults to "BCM Family Portal" if empty.',
            'type'  => 'text',
        ],
        'announcement' => [
            'label' => 'Announcement',
            'hint'  => 'Shown on the Home page when non-empty.',
            'type'  => 'textarea',
        ],
        'timezone' => [
            'label' => 'Time zone',
            'hint'  => 'Times are displayed in this time zone.',
            'type'  => 'timezone',
        ],
        'login_image_file_id' => [
            'label' => 'Login Image',
            'hint'  => 'Logo displayed on login, registration, and email-link pages. Recommended size: 200px wide.',
            'type'  => 'file',
        ],
        'site_base_url' => [
            'label' => 'Site URL',
            'hint'  => 'Used for links in emails, e.g. https://portal.bronxconservatory.org',
            'type'  => 'url',
        ],
        'contact_phone' => [
            'label' => 'Contact Phone',
            'hint'  => 'Shown in the footer of every page. Families should always see a way to reach a real person.',
            'type'  => 'text',
        ],
        'registration_semester_id' => [
            'label' => 'Registration open for',
            'hint'  => 'The semester the public Register form signs families up for. "Registration closed" hides the form.',
            'type'  => 'semester',
        ],
        'inquiry_semester_options' => [
            'label' => 'Request Information: term choices',
            'hint'  => 'One term per line. These are the Semester choices on the public Request Information form — free text, not semesters in the system.',
            'type'  => 'lines',
        ],
        'inquiry_notification_email' => [
            'label' => 'Request Information: notify',
            'hint'  => 'Where staff notifications from the public Request Information form are sent. Leave empty to send none.',
            'type'  => 'email',
        ],
    ];

    /**
     * Save settings from Admin > Settings: only the keys in ADMIN_SETTINGS
     * (never a file setting), each checked for its type before anything is
     * written, and logged. $values: [key => string, or a list of strings for
     * a 'lines' setting]. Keys that are absent are left alone. Returns the
     * keys that were saved.
     */
    public static function updateFromAdmin(?UserContext $ctx, array $values): array {
        if (!$ctx || !$ctx->admin) {
            throw new ForbiddenException('Admins only');
        }
        $toSave = [];
        foreach ($values as $key => $value) {
            $definition = self::ADMIN_SETTINGS[$key] ?? null;
            if ($definition === null || $definition['type'] === 'file') {
                throw new InvalidArgumentException('"' . $key . '" is not a setting that can be changed here.');
            }
            $label = $definition['label'];
            if ($definition['type'] === 'lines') {
                $lines = is_array($value) ? $value : (preg_split('/\R/', (string)$value) ?: []);
                $lines = array_values(array_filter(array_map(fn($line) => trim((string)$line), $lines), fn($line) => $line !== ''));
                $toSave[$key] = json_encode($lines);
                continue;
            }
            if (is_array($value)) {
                throw new InvalidArgumentException($label . ' must be text.');
            }
            // A setting keeps the text an admin typed; only the ones that are
            // looked up or mailed to are checked.
            $text = $definition['type'] === 'textarea' ? (string)$value : trim((string)$value);
            switch ($definition['type']) {
                case 'timezone':
                    if ($text !== '' && !in_array($text, DateTimeZone::listIdentifiers(), true)) {
                        throw new InvalidArgumentException($label . ': "' . $text . '" is not a time zone (for example America/New_York).');
                    }
                    break;
                case 'semester':
                    if ($text !== '') {
                        require_once __DIR__ . '/lib/SemesterManagement.php';
                        if (!ctype_digit($text) || !SemesterManagement::find((int)$text)) {
                            throw new InvalidArgumentException($label . ': that semester does not exist. Leave it empty to close registration.');
                        }
                    }
                    break;
                case 'email':
                    if ($text !== '' && !filter_var($text, FILTER_VALIDATE_EMAIL)) {
                        throw new InvalidArgumentException($label . ': that email address does not look right.');
                    }
                    break;
                case 'url':
                    if ($text !== '' && (!filter_var($text, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $text))) {
                        throw new InvalidArgumentException($label . ' must start with http:// or https://');
                    }
                    break;
            }
            $toSave[$key] = $text;
        }
        foreach ($toSave as $key => $text) {
            self::set($key, $text);
        }
        if ($toSave) {
            require_once __DIR__ . '/lib/ActivityLog.php';
            ActivityLog::log($ctx, 'settings.updated', ['keys' => array_keys($toSave)]);
        }
        return array_keys($toSave);
    }
}
