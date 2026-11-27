<?php
/**
 * ChargeHub.pk - Authentication & Security Helpers
 * Protects admin routes, prevents CSRF, sanitizes outputs, and validates uploads.
 */

if (session_status() === PHP_SESSION_NONE) {
    // Secure session cookies across entire domain and all paths
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) ? '1' : '0');
    ini_set('session.cookie_samesite', 'Lax');

    if (!headers_sent()) {
        session_set_cookie_params([
            'path' => '/',
            'httponly' => true,
            'secure' => isset($_SERVER['HTTPS']),
            'samesite' => 'Lax'
        ]);
    }
    session_start();

    // Regenerate session ID periodically to prevent session fixation
    if (!isset($_SESSION['_created'])) {
        $_SESSION['_created'] = time();
    } elseif (time() - $_SESSION['_created'] > 1800) { // Regenerate every 30 minutes
        session_regenerate_id(true);
        $_SESSION['_created'] = time();
    }

    // Session timeout: destroy if inactive for 30 minutes
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 1800)) {
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = time();
}

/**
 * Escapes output to prevent Cross-Site Scripting (XSS)
 */
function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitize input data to prevent injection attacks
 * @param string $input Input string to sanitize
 * @param string $type Type of sanitization ('email', 'phone', 'text', 'all')
 * @return string Sanitized string
 */
function sanitize_input($input, $type = 'all') {
    $input = trim($input);

    if ($type === 'email' || $type === 'all') {
        // Remove anything that's not a valid email character
        $input = preg_replace('/[^a-zA-Z0-9._+-]+@/', '@', $input);
        $input = preg_replace('/[^a-zA-Z0-9@._+-]/', '', $input);
    }

    if ($type === 'phone' || $type === 'all') {
        // Remove all non-digit characters except leading +
        $input = preg_replace('/[^0-9+]/', '', $input);
    }

    if ($type === 'text' || $type === 'all') {
        // Limit length to prevent database issues
        $input = substr($input, 0, 500);
        // Remove potential SQL injection characters (last resort defense)
        $input = str_replace(["'", '"', ";", "--", "/*", "*/"], '', $input);
    }

    return $input;
}

/**
 * Generates URL-friendly slug
 */
function slugify($text) {
    $text = preg_replace('~[^\pL\d]+~u', '-', (string)$text);
    $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
    $text = preg_replace('~[^-\w]+~', '', $text);
    $text = trim($text, '-');
    $text = preg_replace('~-+~', '-', $text);
    $text = strtolower($text);
    return empty($text) ? 'item-' . time() : $text;
}

/**
 * Checks if admin is logged in
 */
function is_admin_logged_in() {
    return !empty($_SESSION['admin_logged_in']) && !empty($_SESSION['admin_id']);
}

/**
 * Logs failed login attempts for rate limiting
 */
function log_failed_login($username) {
    if (!isset($_SESSION['failed_logins'])) {
        $_SESSION['failed_logins'] = [];
    }

    $now = time();
    // Clean old attempts (older than 15 minutes)
    $_SESSION['failed_logins'] = array_filter($_SESSION['failed_logins'], function($attempt) use ($now) {
        return $now - $attempt['timestamp'] < 900;
    });

    $_SESSION['failed_logins'][] = [
        'username' => $username,
        'timestamp' => $now,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
    ];
}

/**
 * Checks if login is rate limited
 */
function is_login_rate_limited() {
    if (!isset($_SESSION['failed_logins'])) {
        return false;
    }

    $now = time();
    $recent_failures = array_filter($_SESSION['failed_logins'], function($attempt) use ($now) {
        return $now - $attempt['timestamp'] < 900; // Last 15 minutes
    });

    return count($recent_failures) >= 5; // Max 5 attempts per 15 minutes
}

/**
 * Requires admin login or redirects to login page
 */
function require_admin_login() {
    if (!is_admin_logged_in()) {
        // Store intended destination for post-login redirect
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '/admin/';
        header('Location: login.php');
        exit;
    }
}

/**
 * Generates CSRF Token
 */
function generate_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validates CSRF Token
 */
function validate_csrf_token($token) {
    if (empty($_SESSION['csrf_token']) || empty($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        return false;
    }
    return true;
}

/**
 * Sets a flash message in session
 */
function set_flash_message($type, $message) {
    if (!isset($_SESSION['flash_messages'])) {
        $_SESSION['flash_messages'] = [];
    }
    $_SESSION['flash_messages'][] = ['type' => $type, 'text' => $message];
}

/**
 * Retrieves and clears flash messages
 */
function get_flash_messages() {
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return $messages;
}

/**
 * Validates and handles safe image uploads
 * Returns array with ['success' => bool, 'filename' => string, 'filepath' => string, 'relative_url' => string, 'error' => string]
 */
function handle_image_upload($file, $target_dir, $prefix = 'img_') {
    if (!isset($file) || $file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'No file uploaded or upload error code: ' . ($file['error'] ?? 'missing')];
    }

    // Size limit: 12MB
    if ($file['size'] > 12 * 1024 * 1024) {
        return ['success' => false, 'error' => 'File exceeds 12MB limit'];
    }

    // Secure filename - prevent double extensions and path traversal
    $originalName = basename($file['name']); // Strip any directory components
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    // Validate extension against whitelist
    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'svg'];
    if (!in_array($ext, $allowed_exts)) {
        return ['success' => false, 'error' => 'Invalid file extension. Only JPG, PNG, WebP, and SVG are allowed.'];
    }

    // Prevent double extensions (e.g., shell.jpg.php, image.png.php)
    $nameWithoutExt = pathinfo($originalName, PATHINFO_FILENAME);
    $dangerous_extensions = ['php', 'phtml', 'tpl', 'js', 'html', 'htm', 'sh', 'bash', 'py', 'pl', 'cgi', 'exe', 'bat', 'cmd'];
    foreach ($dangerous_extensions as $dangerous) {
        if (str_ends_with(strtolower($nameWithoutExt), '.' . $dangerous)) {
            return ['success' => false, 'error' => 'File name contains a dangerous extension pattern. Upload rejected.'];
        }
    }

    // Verify MIME Type using finfo
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'];

    // For standard images, require real image mime type
    if (!in_array($mime, $allowed_mimes)) {
        return ['success' => false, 'error' => 'Invalid image MIME type: ' . $mime . ' Upload rejected for security.'];
    }

    // Additional check: Read first few bytes and verify it's a valid image
    $finfoContent = finfo_open(FILEINFO_MIME);
    $mimeFull = finfo_file($finfoContent, $file['tmp_name']);
    finfo_close($finfoContent);

    if (strpos($mimeFull, 'image/') === false) {
        return ['success' => false, 'error' => 'File is not a valid image. Upload rejected for security.'];
    }

    // Generate secure filename with random component to prevent overwrites and collisions
    $safe_name = $prefix . bin2hex(random_bytes(12)) . '.' . $ext;
    $destination = rtrim($target_dir, '/') . '/' . $safe_name;

    if (move_uploaded_file($file['tmp_name'], $destination)) {
        // Ensure file is not executable by setting restrictive permissions
        chmod($destination, 0644);

        // Compute web-accessible path relative to v7
        $web_path = str_replace([dirname(__DIR__) . '/', dirname(__DIR__)], '', $destination);
        $web_path = ltrim($web_path, '/');

        return [
            'success' => true,
            'filename' => $safe_name,
            'filepath' => $destination,
            'relative_url' => $web_path
        ];
    }

    return ['success' => false, 'error' => 'Failed to move uploaded file. Check folder permissions.'];
}

/**
 * Safe redirect helper for admin actions.
 * Cleans all active output buffers, sends Location header if headers have not yet been sent,
 * or outputs fallback JS/meta redirect if headers were already sent.
 */
function admin_redirect($url) {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        header('Location: ' . $url);
        exit;
    }
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
    echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
    echo '<script>window.location.replace(' . json_encode($url) . ');</script>';
    echo '</head><body><p>Redirecting to <a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '</a>...</p></body></html>';
    exit;
}
