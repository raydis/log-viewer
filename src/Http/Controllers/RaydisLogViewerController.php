<?php

namespace Raydis\LogViewer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Raydis\LogViewer\Services\LogFileManager;
use Raydis\LogViewer\Services\LogParser;
use Raydis\LogViewer\RaydisLogViewer;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class RaydisLogViewerController extends Controller
{
    /**
     * @var LogFileManager
     */
    protected LogFileManager $fileManager;

    /**
     * @var LogParser
     */
    protected LogParser $parser;

    /**
     * Create a new controller instance and register middleware.
     */
    public function __construct(LogFileManager $fileManager, LogParser $parser)
    {
        $this->fileManager = $fileManager;
        $this->parser = $parser;

        // 1. IP Whitelisting Check (when allowed_ips is null/empty, access is allowed to all)
        $this->middleware(function ($request, $next) {
            if (!$this->isIpAllowed($request)) {
                if ($request->ajax() || $request->query('ajax') == '1' || $request->wantsJson()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized: Your IP (' . ($request->ip() ?? 'unknown') . ') is not in the allowed whitelist.',
                    ], 403);
                }
                abort(403, 'Access denied: Your IP (' . ($request->ip() ?? 'unknown') . ') is not authorized to access the log viewer.');
            }
            return $next($request);
        })->except(['asset']);

        // 2. HTTP Security Headers (Clickjacking, MIME-sniffing, and Referrer leakage protection)
        $this->middleware(function ($request, $next) {
            $response = $next($request);
            if ($response instanceof SymfonyResponse) {
                $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
                $response->headers->set('X-Content-Type-Options', 'nosniff');
                $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
            }
            return $response;
        })->except(['asset']);

        // 3. Custom route middlewares / callbacks
        $rawMiddlewares = $this->middlewareHandler();
        $middlewares = $this->parseMiddlewares($rawMiddlewares);

        // When null or empty, page & functions are allowed to all
        if (empty($middlewares)) {
            return;
        }

        foreach ($middlewares as $mw) {
            if ($mw === null || $mw === '') {
                continue;
            }

            if (is_callable($mw)) {
                $this->middleware(function ($request, $next) use ($mw) {
                    if ($mw instanceof \Closure) {
                        $reflection = new \ReflectionFunction($mw);
                        if ($reflection->getNumberOfParameters() >= 2) {
                            return $mw($request, $next);
                        }
                    }

                    $response = $mw($request, $next);

                    // If a redirect or JSON response is returned, pass it through
                    if ($response instanceof SymfonyResponse) {
                        return $response;
                    }

                    // If explicit false is returned, abort with 403 Forbidden
                    if ($response === false) {
                        abort(403, 'Unauthorized access to server logs.');
                    }

                    return $next($request);
                })->except(['asset']);
            } elseif (is_string($mw)) {
                $this->middleware($mw)->except(['asset']);
            }
        }
    }

    /**
     * Retrieve a configuration value with backwards compatibility fallback.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    protected function getConfig(string $key, mixed $default = null): mixed
    {
        return config('raydis-log-viewer.' . $key, config('raytech-log-viewer.' . $key, $default));
    }

    /**
     * Parse raw middlewares from comma-separated string, array, callable, or null.
     * Automatically splits comma-separated strings (e.g. "adminGard,web,UserGuest").
     *
     * @param mixed $raw
     * @return array
     */
    protected function parseMiddlewares($raw): array
    {
        if ($raw === null || $raw === false || $raw === '' || $raw === []) {
            return [];
        }

        if (is_callable($raw)) {
            return [$raw];
        }

        $items = is_array($raw) ? $raw : [$raw];
        $parsed = [];

        foreach ($items as $item) {
            if ($item === null || $item === false || $item === '') {
                continue;
            }

            if (is_callable($item)) {
                $parsed[] = $item;
            } elseif (is_string($item)) {
                $tokens = explode(',', $item);
                foreach ($tokens as $token) {
                    $token = trim($token);
                    if ($token !== '') {
                        $parsed[] = $token;
                    }
                }
            }
        }

        return $parsed;
    }

    /**
     * Retrieve access restriction middlewares or callback.
     *
     * @return callable|string|array|null
     */
    protected function middlewareHandler()
    {
        // 1. Check if set programmatically via RaydisLogViewer::auth(...)
        $restriction = RaydisLogViewer::getAccessRestriction();
        if ($restriction !== null) {
            return $restriction;
        }

        // 2. Configured middleware in config/raydis-log-viewer.php or environment
        $configMw = $this->getConfig('route.middleware')
            ?: env('RAYDIS_LOG_VIEWER_MIDDLEWARE')
            ?: env('RAYTECH_LOG_VIEWER_MIDDLEWARE')
            ?: config('logging.error_log_middleware')
            ?: env('ERROR_LOG_MIDDLEWARE');

        if (!empty($configMw)) {
            return $configMw;
        }

        return null;
    }

    /**
     * Determine whether the client IP address is permitted by the whitelist.
     * When LOG_VIEWER_ALLOWED_IPS is null, empty string, or empty array, access is allowed to all.
     *
     * Supports:
     * - Single IP strings: '127.0.0.1', '::1', '192.168.1.100'
     * - Comma-separated strings: '127.0.0.1, 10.0.0.1, 192.168.1.50'
     * - Arrays: ['127.0.0.1', '10.0.0.0/8', '192.168.1.*']
     * - CIDR subnet notations: '192.168.1.0/24', '10.0.0.0/8'
     * - Wildcard patterns: '192.168.1.*', '10.0.*'
     *
     * @param Request $request
     * @return bool
     */
    protected function isIpAllowed(Request $request): bool
    {
        $allowed = $this->getConfig('security.allowed_ips');

        // null, false, empty string, or empty array means NO IP restrictions (allow all)
        if ($allowed === null || $allowed === false || $allowed === '' || $allowed === []) {
            return true;
        }

        // Normalize string entries (e.g. from .env: "127.0.0.1, 192.168.1.50, 10.0.0.0/24")
        if (is_string($allowed)) {
            $allowed = array_map('trim', explode(',', $allowed));
        }

        if (!is_array($allowed) || empty($allowed)) {
            return true;
        }

        $clientIp = $request->ip();
        if (!$clientIp) {
            return false;
        }

        foreach ($allowed as $rule) {
            $rule = trim((string) $rule);
            if ($rule === '') {
                continue;
            }

            // Universal allow wildcard
            if ($rule === '*') {
                return true;
            }

            // Exact match (IPv4 or IPv6)
            if ($clientIp === $rule) {
                return true;
            }

            // Localhost normalization (::1 vs 127.0.0.1)
            if (($rule === '127.0.0.1' && $clientIp === '::1') || ($rule === '::1' && $clientIp === '127.0.0.1')) {
                return true;
            }

            // CIDR subnet notation check (e.g. 192.168.1.0/24 or 10.0.0.0/8)
            if (str_contains($rule, '/')) {
                if ($this->ipMatchesCidr($clientIp, $rule)) {
                    return true;
                }
                continue;
            }

            // Wildcard pattern check (e.g. 192.168.1.*)
            if (str_contains($rule, '*')) {
                if (fnmatch($rule, $clientIp)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Test whether an IPv4 address belongs to a CIDR block.
     *
     * @param string $ip
     * @param string $cidr
     * @return bool
     */
    protected function ipMatchesCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$subnet, $mask] = $parts;
        $mask = (int) $mask;

        // Only validate IPv4 CIDR ranges
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if ($mask < 0 || $mask > 32) {
                return false;
            }
            $ipLong = ip2long($ip);
            $subnetLong = ip2long($subnet);
            if ($ipLong === false || $subnetLong === false) {
                return false;
            }
            $netmask = $mask === 0 ? 0 : (~0 << (32 - $mask));
            return ($ipLong & $netmask) === ($subnetLong & $netmask);
        }

        // IPv6 CIDR subnet comparison
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if ($mask < 0 || $mask > 128) {
                return false;
            }
            $ipBin = inet_pton($ip);
            $subnetBin = inet_pton($subnet);
            if ($ipBin === false || $subnetBin === false) {
                return false;
            }
            $bytes = (int) ($mask / 8);
            $bits = $mask % 8;
            if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
                return false;
            }
            if ($bits > 0) {
                $ipByte = ord($ipBin[$bytes]);
                $subnetByte = ord($subnetBin[$bytes]);
                $netmask = 0xFF << (8 - $bits);
                return ($ipByte & $netmask) === ($subnetByte & $netmask);
            }
            return true;
        }

        return false;
    }

    /**
     * Check if security password protection is enabled.
     *
     * @return bool
     */
    protected function isSecurityEnabled(): bool
    {
        return (bool) $this->getConfig('security.enabled', false);
    }

    /**
     * Check if the current session is verified and authenticated.
     *
     * @param Request $request
     * @return bool
     */
    protected function isSessionAuthenticated(Request $request): bool
    {
        if (!$this->isSecurityEnabled()) {
            return true;
        }

        $sessionKey = (string) $this->getConfig('security.session_key', 'log_viewer_authenticated');
        return (bool) $request->session()->get($sessionKey, false);
    }

    /**
     * Render the password prompt authentication screen.
     *
     * @param Request $request
     * @return \Illuminate\Contracts\View\View|\Illuminate\Http\RedirectResponse
     */
    protected function renderPasswordPrompt(Request $request)
    {
        $lockoutKey = (string) $this->getConfig('security.lockout_key', 'log_viewer_locked_until');
        $lockoutUntil = (int) $request->session()->get($lockoutKey, 0);

        if ($lockoutUntil > time()) {
            $remaining = $lockoutUntil - time();
            $lockoutRedirect = $this->getConfig('security.lockout_redirect', '/');
            return redirect($lockoutRedirect)->with('error', "Too many failed password attempts. Access is locked for {$remaining} more second(s).");
        }

        $attemptsKey = (string) $this->getConfig('security.attempts_key', 'log_viewer_failed_attempts');
        $attempts = (int) $request->session()->get($attemptsKey, 0);
        $maxAttempts = (int) $this->getConfig('security.max_attempts', 3);

        $namePrefix = $this->getConfig('route.name', 'log-viewer.');

        $viewName = view()->exists('raydis-log-viewer::auth') ? 'raydis-log-viewer::auth' : 'raytech-log-viewer::auth';

        return view($viewName, [
            'themeConfig' => $this->getConfig('theme', []),
            'assets' => $this->resolveConfiguredAssets(),
            'logoUrl' => $this->resolveLogoUrl(),
            'version' => RaydisLogViewer::VERSION,
            'attempts' => $attempts,
            'maxAttempts' => $maxAttempts,
            'authRoute' => $namePrefix . 'auth',
            'assetRoute' => $namePrefix . 'asset',
        ]);
    }

    /**
     * Main display handler for logs page.
     *
     * @param Request $request
     * @return \Illuminate\Contracts\View\View|\Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function index(Request $request)
    {
        if ($this->isSecurityEnabled() && !$this->isSessionAuthenticated($request)) {
            if ($request->ajax() || $request->query('ajax') == '1' || $request->wantsJson()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized. Password verification required.',
                    'auth_required' => true,
                ], 401);
            }
            return $this->renderPasswordPrompt($request);
        }

        $allFiles = $this->fileManager->getAllLogFiles();
        $fileKey = $request->query('key');
        $fileName = $request->query('file');
        $selectedFile = $this->fileManager->resolveLogFile($fileKey, $fileName, $allFiles);

        $defaultLines = (int) $this->getConfig('features.default_lines', 500);
        $allowedLines = $this->getConfig('features.lines_options', [100, 250, 500, 1000, 2500, 5000]);

        // Active session persistent line limit
        if ($request->has('lines')) {
            $lineLimit = (int) $request->query('lines');
            if (in_array($lineLimit, $allowedLines, true)) {
                $request->session()->put('log_viewer_line_limit', $lineLimit);
            }
        } else {
            $lineLimit = (int) $request->session()->get('log_viewer_line_limit', $defaultLines);
        }

        if (!in_array($lineLimit, $allowedLines, true)) {
            $lineLimit = $defaultLines;
        }

        // Active session persistent auto-refresh interval
        $defaultAutoRefresh = (int) $this->getConfig('features.auto_refresh_default', 10000);
        if ($request->has('auto_refresh')) {
            $autoInterval = (int) $request->input('auto_refresh');
            $request->session()->put('log_viewer_auto_refresh', $autoInterval);
        } else {
            $autoInterval = (int) $request->session()->get('log_viewer_auto_refresh', $defaultAutoRefresh);
        }

        // Active session persistent order
        $defaultOrder = $this->getConfig('features.default_order', 'desc');
        if ($request->has('order')) {
            $order = $request->query('order');
            if (in_array($order, ['desc', 'asc'], true)) {
                $request->session()->put('log_viewer_order', $order);
            }
        } else {
            $order = $request->session()->get('log_viewer_order', $defaultOrder);
        }
        if (!in_array($order, ['desc', 'asc'], true)) {
            $order = 'desc';
        }

        $parsedLines = [];
        $dateGroups = [];
        $stats = [
            'total' => 0,
            'error' => 0,
            'warning' => 0,
            'info' => 0,
            'debug' => 0,
            'trace' => 0,
        ];

        if ($selectedFile && file_exists($selectedFile['path'])) {
            $maxBytes = (int) $this->getConfig('features.max_read_bytes', 4194304);
            $rawLines = $this->fileManager->readTail($selectedFile['path'], $lineLimit, $maxBytes);
            $parsedData = $this->parser->parseLines($rawLines, $order);
            $parsedLines = $parsedData['lines'];
            $dateGroups = $parsedData['date_groups'] ?? [];
            $stats = $parsedData['stats'];
        }

        // Group files by category
        $laravelLogs = array_filter($allFiles, fn($f) => $f['type'] === 'laravel');
        $serverLogs = array_filter($allFiles, fn($f) => $f['type'] === 'server');

        // Check if AJAX request for live updating / file switching
        if ($request->ajax() || $request->query('ajax') == '1' || $request->wantsJson()) {
            return $this->compressJsonResponse([
                'status' => true,
                'file' => $selectedFile,
                'stats' => $stats,
                'lines' => $parsedLines,
                'date_groups' => $dateGroups,
                'total_lines' => count($parsedLines),
                'order' => $order,
            ], $request);
        }

        $namePrefix = $this->getConfig('route.name', 'log-viewer.');
        $totalSizeBytes = $this->fileManager->getTotalSize($allFiles);
        $totalSizeFormatted = $this->fileManager->formatBytes($totalSizeBytes);

        $viewName = view()->exists('raydis-log-viewer::index') ? 'raydis-log-viewer::index' : 'raytech-log-viewer::index';

        return view($viewName, [
            'allFiles' => $allFiles,
            'totalSizeBytes' => $totalSizeBytes,
            'totalSizeFormatted' => $totalSizeFormatted,
            'laravelLogs' => $laravelLogs,
            'serverLogs' => $serverLogs,
            'showServerLogs' => $this->fileManager->isServerLogsEnabled(),
            'selectedFile' => $selectedFile,
            'parsedLines' => $parsedLines,
            'dateGroups' => $dateGroups,
            'stats' => $stats,
            'lineLimit' => $lineLimit,
            'allowedLines' => $allowedLines,
            'autoInterval' => $autoInterval,
            'order' => $order,
            'themeConfig' => $this->getConfig('theme', []),
            'features' => $this->getConfig('features', []),
            'security' => $this->getConfig('security', []),
            'isSecurityEnabled' => $this->isSecurityEnabled(),
            'logoutRoute' => $namePrefix . 'logout',
            'assets' => $this->resolveConfiguredAssets(),
            'logoUrl' => $this->resolveLogoUrl(),
            'version' => RaydisLogViewer::VERSION,
        ]);
    }

    /**
     * Process password authentication.
     *
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function authenticate(Request $request)
    {
        if (!$this->isSecurityEnabled()) {
            $namePrefix = $this->getConfig('route.name', 'log-viewer.');
            return redirect()->route($namePrefix . 'index');
        }

        $throttleKey = 'raydis_log_viewer_auth:' . ($request->ip() ?? 'unknown');
        $maxAttempts = (int) $this->getConfig('security.max_attempts', 3);
        $lockoutDuration = (int) $this->getConfig('security.lockout_duration', 60);

        // 1. IP-level rate limiting check (prevents cookie-dropping brute force scripts)
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($throttleKey);
            $lockoutRedirect = $this->getConfig('security.lockout_redirect', '/');
            return redirect($lockoutRedirect)->with('error', "Too many failed attempts from your IP. Access is locked for {$seconds} more second(s).");
        }

        // 2. Session-level lockout check
        $lockoutKey = (string) $this->getConfig('security.lockout_key', 'log_viewer_locked_until');
        $lockoutUntil = (int) $request->session()->get($lockoutKey, 0);

        if ($lockoutUntil > time()) {
            $remaining = $lockoutUntil - time();
            $lockoutRedirect = $this->getConfig('security.lockout_redirect', '/');
            return redirect($lockoutRedirect)->with('error', "Too many failed attempts. Access is locked for {$remaining} more second(s).");
        }

        $inputPassword = (string) $request->input('password', '');
        $configuredPassword = (string) $this->getConfig('security.password', '');
        $sessionKey = (string) $this->getConfig('security.session_key', 'log_viewer_authenticated');
        $attemptsKey = (string) $this->getConfig('security.attempts_key', 'log_viewer_failed_attempts');
        $namePrefix = $this->getConfig('route.name', 'log-viewer.');

        // Validate strictly using cryptographic hash methods (never plain string comparison)
        $isMatch = $this->verifyPassword($inputPassword, $configuredPassword);

        if ($isMatch) {
            \Illuminate\Support\Facades\RateLimiter::clear($throttleKey);
            $request->session()->forget($attemptsKey);
            $request->session()->forget($lockoutKey);
            $request->session()->regenerate();
            $request->session()->put($sessionKey, true);

            return redirect()->route($namePrefix . 'index');
        }

        // Hit IP-based rate limiter
        \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, $lockoutDuration);

        // Increment failed attempts in session
        $attempts = (int) $request->session()->get($attemptsKey, 0) + 1;
        $request->session()->put($attemptsKey, $attempts);

        if ($attempts >= $maxAttempts) {
            $request->session()->put($lockoutKey, time() + $lockoutDuration);
            $request->session()->forget($attemptsKey);
            $request->session()->forget($sessionKey);

            $lockoutRedirect = $this->getConfig('security.lockout_redirect', '/');
            return redirect($lockoutRedirect)->with('error', "Authentication failed {$maxAttempts} times. Access denied.");
        }

        $remaining = $maxAttempts - $attempts;
        return redirect()->back()->with('error', "Incorrect password. {$remaining} attempt(s) remaining.");
    }

    /**
     * Safely verify an input password against the configured password.
     * Supports Bcrypt ($2y$), SHA-256, SHA-512, Laravel Crypt::encryptString, and fallback plaintext.
     *
     * @param string $input
     * @param string $configured
     * @return bool
     */
    protected function verifyPassword(string $input, string $configured): bool
    {
        if ($input === '' || $configured === '') {
            return false;
        }

        // 1. Bcrypt / Argon2 ($2y$, $2a$, $2b$, $argon2i$, $argon2id$)
        if (str_starts_with($configured, '$2y$') || str_starts_with($configured, '$2a$') || str_starts_with($configured, '$2b$') || str_starts_with($configured, '$argon2')) {
            try {
                return \Illuminate\Support\Facades\Hash::check($input, $configured);
            } catch (\Throwable $e) {
                return false;
            }
        }

        // 2. SHA-256 (64 hex characters)
        if (strlen($configured) === 64 && ctype_xdigit($configured)) {
            return hash_equals(strtolower($configured), hash('sha256', $input));
        }

        // 3. SHA-512 (128 hex characters)
        if (strlen($configured) === 128 && ctype_xdigit($configured)) {
            return hash_equals(strtolower($configured), hash('sha512', $input));
        }

        // 4. Encrypted string via Crypt::encryptString
        try {
            $decrypted = \Illuminate\Support\Facades\Crypt::decryptString($configured);
            return hash_equals($decrypted, $input);
        } catch (\Throwable $e) {
            // Not a Laravel encrypted payload, proceed to fallback
        }

        // 5. Fallback: constant-time plaintext comparison
        return hash_equals($configured, $input);
    }

    /**
     * Terminate the authenticated session.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function logout(Request $request)
    {
        $sessionKey = (string) $this->getConfig('security.session_key', 'log_viewer_authenticated');
        $request->session()->forget($sessionKey);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'status' => true,
                'message' => 'Log viewer session terminated successfully.',
            ]);
        }

        $namePrefix = $this->getConfig('route.name', 'log-viewer.');
        return redirect()->route($namePrefix . 'index')->with('success', 'Session locked successfully.');
    }

    /**
     * Clear / truncate selected log file.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function clear(Request $request)
    {
        if ($this->isSecurityEnabled() && !$this->isSessionAuthenticated($request)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => false, 'message' => 'Unauthorized. Password verification required.'], 401);
            }
            abort(403, 'Unauthorized.');
        }
        if (!$this->getConfig('features.allow_clear', true)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => false, 'message' => 'Clearing logs is disabled in configuration.'], 403);
            }
            return redirect()->back()->with('error', 'Clearing logs is disabled in configuration.');
        }

        $allFiles = $this->fileManager->getAllLogFiles();
        $fileKey = $request->input('key');
        $fileName = $request->input('file');

        $targetFile = $this->fileManager->resolveLogFile($fileKey, $fileName, $allFiles);

        if (!$targetFile || !file_exists($targetFile['path']) || $this->fileManager->isSensitiveFile($targetFile['path'])) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => false, 'message' => 'Log file not found or invalid.'], 404);
            }
            return redirect()->back()->with('error', 'Log file not found or invalid.');
        }

        $isLaravelLog = ($targetFile['type'] ?? null) === 'laravel';
        $cleared = $this->fileManager->clearFile($targetFile['path'], $isLaravelLog);

        if ($cleared) {
            $msg = "Log file '{$targetFile['name']}' has been cleared successfully.";
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'status' => true,
                    'message' => $msg,
                    'file' => [
                        'key' => $targetFile['key'],
                        'name' => $targetFile['name'],
                        'size' => 0,
                        'size_formatted' => '0 B',
                        'modified' => date('Y-m-d H:i:s'),
                    ]
                ]);
            }

            $routePrefix = $this->getConfig('route.name', 'log-viewer.') . 'index';
            return redirect()->route($routePrefix, ['key' => $targetFile['key']])->with('success', $msg);
        } else {
            $msg = "Unable to clear '{$targetFile['name']}'. File may be locked by a running process or requires write permissions.";
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => false, 'message' => $msg], 403);
            }

            $routePrefix = $this->getConfig('route.name', 'log-viewer.') . 'index';
            return redirect()->route($routePrefix, ['key' => $targetFile['key']])->with('error', $msg);
        }
    }

    /**
     * Download the selected log file.
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function download(Request $request)
    {
        if ($this->isSecurityEnabled() && !$this->isSessionAuthenticated($request)) {
            abort(403, 'Unauthorized. Password verification required.');
        }

        if (!$this->getConfig('features.allow_download', true)) {
            abort(403, 'Downloading log files is disabled in configuration.');
        }

        $allFiles = $this->fileManager->getAllLogFiles();
        $fileKey = $request->query('key');
        $fileName = $request->query('file');

        $targetFile = $this->fileManager->resolveLogFile($fileKey, $fileName, $allFiles);

        if (!$targetFile || !file_exists($targetFile['path']) || $this->fileManager->isSensitiveFile($targetFile['path'])) {
            abort(404, 'Log file not found.');
        }

        return response()->download($targetFile['path'], $targetFile['name'], [
            'Content-Type' => 'text/plain',
        ]);
    }

    /**
     * View raw content of the selected log file.
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function raw(Request $request)
    {
        if ($this->isSecurityEnabled() && !$this->isSessionAuthenticated($request)) {
            abort(403, 'Unauthorized. Password verification required.');
        }

        if (!$this->getConfig('features.allow_raw', true)) {
            abort(403, 'Viewing raw log files is disabled in configuration.');
        }

        $allFiles = $this->fileManager->getAllLogFiles();
        $fileKey = $request->query('key');
        $fileName = $request->query('file');

        $targetFile = $this->fileManager->resolveLogFile($fileKey, $fileName, $allFiles);

        if (!$targetFile || !file_exists($targetFile['path']) || $this->fileManager->isSensitiveFile($targetFile['path'])) {
            abort(404, 'Log file not found.');
        }

        return response()->file($targetFile['path'], [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /**
     * Resolve the configured brand logo URL.
     * Automatically handles absolute URLs, direct public assets, published assets, and internal package fallback.
     *
     * @return string
     */
    protected function resolveLogoUrl(): string
    {
        $rawLogo = $this->getConfig('theme.brand_logo')
            ?: env('RAYDIS_LOG_VIEWER_LOGO')
            ?: env('RAYTECH_LOG_VIEWER_LOGO')
            ?: env('RAYTECH_LOG_LOGOPATH');

        $namePrefix = $this->getConfig('route.name', 'log-viewer.');

        // If no logo specified or empty
        if (empty($rawLogo)) {
            $rawLogo = 'img/default_logo.png';
        }

        // If fully-qualified URL or data URI
        if (preg_match('#^(https?:)?//#i', $rawLogo) || str_starts_with($rawLogo, 'data:image')) {
            return $rawLogo;
        }

        // Clean leading slashes
        $trimmed = ltrim($rawLogo, '/\\');

        // Check if file exists in public/raydis/ or direct public/
        if (function_exists('public_path')) {
            if (file_exists(public_path('raydis/' . $trimmed))) {
                return asset('raydis/' . $trimmed);
            }
            if (($trimmed === 'default_logo.png' || $trimmed === 'img/default_logo.png') && file_exists(public_path('raydis/img/default_logo.png'))) {
                return asset('raydis/img/default_logo.png');
            }
            if (file_exists(public_path($trimmed))) {
                return asset($trimmed);
            }
            if ($trimmed === 'default_logo.png' && file_exists(public_path('img/default_logo.png'))) {
                return asset('img/default_logo.png');
            }
            // Legacy vendor directory check
            if (file_exists(public_path('vendor/raydis-log-viewer/' . $trimmed))) {
                return asset('vendor/raydis-log-viewer/' . $trimmed);
            }
            if (file_exists(public_path('vendor/raytech-log-viewer/' . $trimmed))) {
                return asset('vendor/raytech-log-viewer/' . $trimmed);
            }
            if ($trimmed === 'default_logo.png' && file_exists(public_path('vendor/raydis-log-viewer/img/default_logo.png'))) {
                return asset('vendor/raydis-log-viewer/img/default_logo.png');
            }
            if ($trimmed === 'default_logo.png' && file_exists(public_path('vendor/raytech-log-viewer/img/default_logo.png'))) {
                return asset('vendor/raytech-log-viewer/img/default_logo.png');
            }
        }

        // Standardize logo path for internal package streaming fallback
        if ($trimmed === 'default_logo.png' || $trimmed === 'raydis/img/default_logo.png') {
            $trimmed = 'img/default_logo.png';
        }

        // Serve via internal package asset route fallback
        try {
            return route($namePrefix . 'asset', ['file' => $trimmed]);
        } catch (\Throwable $e) {
            return asset($trimmed);
        }
    }

    /**
     * Resolve an asset relative or remote path to a browser-loadable URL.
     *
     * @param string|null $path
     * @return string|null
     */
    public function resolveAssetUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        // External URLs or protocol-relative URLs
        if (preg_match('#^(https?:)?//#i', $path) || str_starts_with($path, 'data:')) {
            return $path;
        }

        $trimmed = ltrim($path, '/\\');
        $namePrefix = $this->getConfig('route.name', 'log-viewer.');

        // 1. Check direct published asset in public/raydis/ or public/
        if (function_exists('public_path')) {
            if (file_exists(public_path('raydis/' . $trimmed))) {
                return asset('raydis/' . $trimmed);
            }
            if (file_exists(public_path($trimmed))) {
                return asset($trimmed);
            }
            if (file_exists(public_path('vendor/raydis-log-viewer/' . $trimmed))) {
                return asset('vendor/raydis-log-viewer/' . $trimmed);
            }
            if (file_exists(public_path('vendor/raytech-log-viewer/' . $trimmed))) {
                return asset('vendor/raytech-log-viewer/' . $trimmed);
            }
        }

        // 2. Fallback to package asset streaming route (internal vendor fallback)
        try {
            return route($namePrefix . 'asset', ['file' => $trimmed]);
        } catch (\Throwable $e) {
            return asset($trimmed);
        }
    }

    /**
     * Resolve all configured assets (FontAwesome, SweetAlert2, etc.) to valid browser URLs.
     *
     * @return array
     */
    protected function resolveConfiguredAssets(): array
    {
        $raw = (array) $this->getConfig('assets', []);
        $useCdn = (bool) ($raw['use_cdn'] ?? false);

        if ($useCdn) {
            $faCss = $raw['fontawesome_css'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css';
            if ($faCss === 'vendor/fontawesome-free/css/all.min.css') {
                $faCss = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css';
            }

            $swalCss = $raw['sweetalert2_css'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.min.css';
            if ($swalCss === 'vendor/sweetalert2/sweetalert2.min.css') {
                $swalCss = 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.min.css';
            }

            $swalJs = $raw['sweetalert2_js'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.all.min.js';
            if ($swalJs === 'vendor/sweetalert2/sweetalert2.all.min.js') {
                $swalJs = 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.all.min.js';
            }

            return [
                'fontawesome_css' => $faCss,
                'sweetalert2_css' => $swalCss,
                'sweetalert2_js'  => $swalJs,
            ];
        }

        return [
            'fontawesome_css' => $this->resolveAssetUrl($raw['fontawesome_css'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css'),
            'sweetalert2_css' => $this->resolveAssetUrl($raw['sweetalert2_css'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.min.css'),
            'sweetalert2_js'  => $this->resolveAssetUrl($raw['sweetalert2_js'] ?? 'https://cdnjs.cloudflare.com/ajax/libs/limonte-sweetalert2/11.10.5/sweetalert2.all.min.js'),
        ];
    }

    /**
     * Stream internal package assets with security, directory traversal defense, and client-side caching.
     * Checks host public_path (e.g. public/css/, public/js/) first, then falls back to internal vendor assets.
     *
     * @param string $file
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function asset(string $file)
    {
        // 1. Whitelist allowed asset extensions
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $contentTypes = [
            'css'   => 'text/css; charset=utf-8',
            'js'    => 'application/javascript; charset=utf-8',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'ico'   => 'image/x-icon',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'eot'   => 'application/vnd.ms-fontobject',
            'otf'   => 'font/otf',
        ];

        if (!isset($contentTypes[$extension])) {
            abort(404, 'Asset type not permitted.');
        }

        // 2. Reject directory traversal attempts and null bytes
        if (str_contains($file, '..') || str_contains($file, "\0")) {
            abort(404, 'Invalid asset path.');
        }

        $file = ltrim(str_replace('\\', '/', $file), '/');

        // Protect unminified core files: always serve encrypted minified production assets
        if ($file === 'css/raydis-log-viewer.css' || $file === 'css/raytech-log-viewer.css' || $file === 'css/raytech-log-viewer.min.css') {
            $file = 'css/raydis-log-viewer.min.css';
        } elseif ($file === 'js/raydis-log-viewer.js' || $file === 'js/raytech-log-viewer.js' || $file === 'js/raytech-log-viewer.min.js') {
            $file = 'js/raydis-log-viewer.min.js';
        }

        $targetPath = null;

        // 3. Resolve internal package source asset root (vendor internal)
        $packagePublic = realpath(dirname(__DIR__, 3) . '/public');
        $candidate = $packagePublic ? realpath($packagePublic . '/' . $file) : null;
        $packageAsset = ($packagePublic && $candidate && str_starts_with($candidate, $packagePublic) && is_file($candidate))
            ? $candidate
            : null;

        if (!$packageAsset && ($file === 'default_logo.png' || $file === 'img/default_logo.png')) {
            $logoCandidate = $packagePublic ? realpath($packagePublic . '/img/default_logo.png') : null;
            if ($logoCandidate && is_file($logoCandidate)) {
                $packageAsset = $logoCandidate;
            }
        }

        // 4. Check published public/raydis/ first, then direct public/
        if (function_exists('public_path')) {
            $candidates = [
                public_path('raydis/' . $file),
                public_path($file),
                public_path('vendor/raydis-log-viewer/' . $file),
                public_path('vendor/raytech-log-viewer/' . $file),
            ];

            foreach ($candidates as $candidatePath) {
                if (file_exists($candidatePath) && is_file($candidatePath)) {
                    $realCandidate = realpath($candidatePath);
                    $pubBase = realpath(public_path());
                    if ($pubBase && $realCandidate && str_starts_with($realCandidate, $pubBase)) {
                        if ($packageAsset && filemtime($packageAsset) > filemtime($realCandidate)) {
                            if (is_writable($realCandidate)) {
                                @copy($packageAsset, $realCandidate);
                            }
                            $targetPath = $packageAsset;
                        } else {
                            $targetPath = $realCandidate;
                        }
                        break;
                    }
                }
            }
        }

        // 5. Fallback to package source asset directly (internal vendor serving)
        if (!$targetPath && $packageAsset) {
            $targetPath = $packageAsset;
        }

        if (!$targetPath || !file_exists($targetPath)) {
            abort(404, 'Asset not found.');
        }

        $contentType = $contentTypes[$extension];
        $lastModified = filemtime($targetPath);
        $etag = '"' . md5($targetPath . $lastModified) . '"';

        // 6. HTTP 304 Not Modified validation for high performance
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'public, max-age=31536000',
            ]);
        }

        $headers = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=31536000',
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $lastModified) . ' GMT',
        ];

        try {
            if (@is_readable($targetPath)) {
                return response()->file($targetPath, $headers);
            }
        } catch (\Throwable $e) {
        }

        return response(file_get_contents($targetPath), 200, $headers);
    }

    /**
     * Send JSON response with optional gzip/deflate compression if supported by client.
     * Reduces large log response network bandwidth by 80-90%.
     *
     * @param array $data
     * @param Request $request
     * @param int $status
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    protected function compressJsonResponse(array $data, Request $request, int $status = 200)
    {
        $acceptEncoding = (string) $request->header('Accept-Encoding', '');

        if (extension_loaded('zlib') && !ini_get('zlib.output_compression') && !ob_get_length()) {
            $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if (strlen($json) > 1024) {
                if (str_contains($acceptEncoding, 'gzip')) {
                    $compressed = gzencode($json, 6);
                    if ($compressed !== false) {
                        return response($compressed, $status, [
                            'Content-Type' => 'application/json; charset=utf-8',
                            'Content-Encoding' => 'gzip',
                            'Vary' => 'Accept-Encoding',
                        ]);
                    }
                } elseif (str_contains($acceptEncoding, 'deflate')) {
                    $compressed = gzdeflate($json, 6);
                    if ($compressed !== false) {
                        return response($compressed, $status, [
                            'Content-Type' => 'application/json; charset=utf-8',
                            'Content-Encoding' => 'deflate',
                            'Vary' => 'Accept-Encoding',
                        ]);
                    }
                }
            }
        }

        return response()->json($data, $status);
    }
}

// Backwards compatibility alias
if (!class_exists('Raytech\LogViewer\Http\Controllers\RaytechLogViewerController', false)) {
    class_alias(RaydisLogViewerController::class, 'Raytech\LogViewer\Http\Controllers\RaytechLogViewerController');
}
