<?php

namespace Raydis\LogViewer;

use Raydis\LogViewer\Services\AssetCompiler;
use Raydis\LogViewer\Services\LogFileManager;
use Raydis\LogViewer\Services\LogParser;

class RaydisLogViewer
{
    /** 
     * Current package version.
     */
    public const VERSION = '1.5.3'; 

    /**
     * Optional custom access restriction callback(s) or middleware(s).
     *
     * @var callable|string|array|bool|null
     */
    protected static $accessRestriction = null;

    /**
     * Get the current package version (strict 3-part SemVer: MAJOR.MINOR.PATCH).
     *
     * @return string
     */
    public static function version(): string
    {
        return static::normalizeVersion(self::VERSION);
    }

    /**
     * Normalize any version string (e.g. "v1.5", "1.5.1", "1.5.1.0") into 3-part SemVer (X.Y.Z).
     *
     * @param string $version
     * @return string
     */
    public static function normalizeVersion(string $version): string
    {
        $clean = ltrim(trim($version), 'vV');
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $clean, $matches)) {
            $major = (int) ($matches[1] ?? 0);
            $minor = (int) ($matches[2] ?? 0);
            $patch = (int) ($matches[3] ?? 0);
            return "{$major}.{$minor}.{$patch}";
        }

        return '1.0.0';
    }

    /**
     * Check whether a version string is a strict 3-part SemVer (X.Y.Z or vX.Y.Z).
     *
     * @param string $version
     * @return bool
     */
    public static function isValidSemVer(string $version): bool
    {
        return (bool) preg_match('/^v?\d+\.\d+\.\d+$/', trim($version));
    }

    /**
     * Compare two versions using normalized 3-part SemVer (X.Y.Z).
     * Returns -1 if $v1 < $v2, 0 if equal, 1 if $v1 > $v2.
     *
     * @param string $v1
     * @param string $v2
     * @return int
     */
    public static function compareVersions(string $v1, string $v2): int
    {
        return version_compare(static::normalizeVersion($v1), static::normalizeVersion($v2));
    }

    /**
     * Read the package version from the host application's composer.lock (or Composer runtime).
     * Always returns a normalized 3-part SemVer (X.Y.Z) or null if unavailable.
     *
     * @return string|null
     */
    public static function installedComposerVersion(): ?string
    {
        if (function_exists('base_path')) {
            $lockFile = base_path('composer.lock');
            if (is_file($lockFile)) {
                $rawLock = @file_get_contents($lockFile);
                $data = is_string($rawLock) ? json_decode($rawLock, true) : null;
                if (is_array($data)) {
                    $allPackages = array_merge($data['packages'] ?? [], $data['packages-dev'] ?? []);
                    foreach ($allPackages as $pkg) {
                        $name = $pkg['name'] ?? '';
                        if ($name === 'raydis/raydis-log-viewer' || $name === 'raytech/raytech-log-viewer') {
                            if (!empty($pkg['version']) && preg_match('/^v?\d+/', (string) $pkg['version'])) {
                                return static::normalizeVersion((string) $pkg['version']);
                            }
                        }
                    }
                }
            }
        }

        if (class_exists(\Composer\InstalledVersions::class)) {
            foreach (['raydis/raydis-log-viewer', 'raytech/raytech-log-viewer'] as $pkgName) {
                if (\Composer\InstalledVersions::isInstalled($pkgName)) {
                    $pretty = \Composer\InstalledVersions::getPrettyVersion($pkgName);
                    if (is_string($pretty) && preg_match('/^v?\d+/', $pretty)) {
                        return static::normalizeVersion($pretty);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Read the 3-part version from this package's composer.json if defined.
     *
     * @return string|null
     */
    public static function composerManifestVersion(): ?string
    {
        $manifest = dirname(__DIR__) . '/composer.json';
        if (is_file($manifest)) {
            $rawManifest = @file_get_contents($manifest);
            $data = is_string($rawManifest) ? json_decode($rawManifest, true) : null;
            if (!empty($data['version']) && is_string($data['version'])) {
                return static::normalizeVersion($data['version']);
            }
        }

        return null;
    }

    /**
     * Set access restriction callback or middleware.
     * Can be:
     *  - null: use config or allow all
     *  - false: explicitly allow all without restrictions
     *  - string: single middleware ("auth") or comma-separated ("admin,web")
     *  - array: ['admin', 'web'] or mixed array with closures
     *  - closure: function($request, $next) { ... }
     *
     * @param callable|string|array|bool|null $restriction
     * @return void
     */
    public static function auth($restriction): void
    {
        static::$accessRestriction = $restriction;
    }

    /**
     * Alias for auth().
     *
     * @param callable|string|array|bool|null $restriction
     * @return void
     */
    public static function setAccessRestriction($restriction = null): void
    {
        static::$accessRestriction = $restriction;
    }

    /**
     * Explicit helper to allow access to all without any middleware restrictions.
     *
     * @return void
     */
    public static function allowAll(): void
    {
        static::$accessRestriction = false;
    }

    /**
     * Append one or multiple middlewares to the existing access restrictions.
     *
     * @param callable|string|array $restriction
     * @return void
     */
    public static function addAccessRestriction($restriction): void
    {
        if (static::$accessRestriction === null || static::$accessRestriction === false) {
            static::$accessRestriction = is_array($restriction) ? $restriction : [$restriction];
        } elseif (is_array(static::$accessRestriction)) {
            if (is_array($restriction)) {
                static::$accessRestriction = array_merge(static::$accessRestriction, $restriction);
            } else {
                static::$accessRestriction[] = $restriction;
            }
        } else {
            static::$accessRestriction = [
                static::$accessRestriction,
                ...(is_array($restriction) ? $restriction : [$restriction]),
            ];
        }
    }

    /**
     * Retrieve current programmatic access restriction.
     *
     * @return callable|string|array|bool|null
     */
    public static function getAccessRestriction()
    {
        return static::$accessRestriction;
    }

    /**
     * Register a custom log file dynamically at runtime.
     *
     * @param string $path
     * @return void
     */
    public static function addLogFile(string $path): void
    {
        LogFileManager::registerFile($path);
    }

    /**
     * Register a custom log directory dynamically at runtime.
     *
     * @param string $directory
     * @return void
     */
    public static function addLogDirectory(string $directory): void
    {
        LogFileManager::registerDirectory($directory);
    }

    /**
     * Generate the URL for the log viewer.
     *
     * @param array $parameters
     * @return string
     */
    public static function url(array $parameters = []): string
    {
        $routeName = config('raydis-log-viewer.route.name', 'raydis-log-viewer.') . 'index';
        if (function_exists('route') && \Illuminate\Support\Facades\Route::has($routeName)) {
            return route($routeName, $parameters);
        }

        $prefix = config('raydis-log-viewer.route.prefix', 'raydis-log-viewer');
        $query = !empty($parameters) ? '?' . http_build_query($parameters) : '';
        return url($prefix . $query);
    }

    /**
     * Retrieve all detected log files.
     *
     * @return array
     */
    public static function allFiles(): array
    {
        return (new LogFileManager())->getAllLogFiles();
    }

    /**
     * Generate a cryptographic hash or encrypted string for password protection.
     *
     * @param string $plainText
     * @param string $algo 'bcrypt' (default), 'sha256', 'sha512', or 'encrypt'
     * @return string
     */
    public static function hashPassword(string $plainText, string $algo = 'bcrypt'): string
    {
        return match (strtolower($algo)) {
            'sha256' => hash('sha256', $plainText),
            'sha512' => hash('sha512', $plainText),
            'encrypt' => \Illuminate\Support\Facades\Crypt::encryptString($plainText),
            default => \Illuminate\Support\Facades\Hash::make($plainText),
        };
    }

    /**
     * Render the lightweight global hotkey / shortcut JavaScript snippet.
     *
     * @return string
     */
    public static function renderShortcutScript(): string
    {
        $enabled = (bool) config('raydis-log-viewer.shortcut.enabled', false);
        if (!$enabled) {
            return '';
        }

        $routePrefix = trim((string) config('raydis-log-viewer.route.prefix', 'log-viewer'), '/');
        $url = url($routePrefix);
        $key = strtolower((string) config('raydis-log-viewer.shortcut.key', 'x'));
        $ctrlRequired = config('raydis-log-viewer.shortcut.ctrl', true) ? 'true' : 'false';
        $shiftRequired = config('raydis-log-viewer.shortcut.shift', true) ? 'true' : 'false';
        $altRequired = config('raydis-log-viewer.shortcut.alt', false) ? 'true' : 'false';
        $target = config('raydis-log-viewer.shortcut.new_tab', true) ? '_blank' : '_self';

        $destroyKey = strtolower((string) config('raydis-log-viewer.security.destroy_shortcut.key', 'd'));
        $destroyEnabled = config('raydis-log-viewer.security.destroy_shortcut.enabled', true) ? 'true' : 'false';
        $logoutUrl = url($routePrefix . '/logout');
        $csrfToken = function_exists('csrf_token') ? csrf_token() : '';

        $js = <<<JS
            (function() {
                if (window.__raydisLogViewerShortcutBound) return;
                window.__raydisLogViewerShortcutBound = true;
                document.addEventListener('keydown', function(e) {
                    var ctrlMatch = {$ctrlRequired} ? (e.ctrlKey || e.metaKey) : (!e.ctrlKey && !e.metaKey);
                    var shiftMatch = {$shiftRequired} ? e.shiftKey : !e.shiftKey;
                    var altMatch = {$altRequired} ? e.altKey : !e.altKey;
                    var keyMatch = (e.key && e.key.toLowerCase() === '{$key}');

                    // Open Log Viewer in new tab
                    if (ctrlMatch && shiftMatch && altMatch && keyMatch) {
                        if (!window.location.pathname.includes('/{$routePrefix}')) {
                            e.preventDefault();
                            window.open('{$url}', '{$target}');
                        }
                    }

                    // Emergency Destroy Session & Close all log tabs (Ctrl+Shift+{$destroyKey})
                    if ({$destroyEnabled}) {
                        if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key && e.key.toLowerCase() === '{$destroyKey}') {
                            e.preventDefault();
                            try {
                                if (window.BroadcastChannel) {
                                    new BroadcastChannel('log_viewer_sync').postMessage({ action: 'destroy_and_close' });
                                }
                                localStorage.setItem('log_viewer_session_destroyed', Date.now().toString());
                                localStorage.setItem('raydis_log_viewer_session_destroyed', Date.now().toString());
                                fetch('{$logoutUrl}', {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'X-CSRF-TOKEN': '{$csrfToken}',
                                        'X-Requested-With': 'XMLHttpRequest'
                                    }
                                }).catch(function() {});
                            } catch(err) {}
                        }
                    }
                });
            })();
            JS;

        $shouldEncrypt = (bool) config('raydis-log-viewer.shortcut.encrypt', true);
        if ($shouldEncrypt) {
            $encryptedJs = AssetCompiler::obfuscateJs($js);
            return "<script>{$encryptedJs}</script>";
        }

        return "<!-- Raydis Log Viewer Global Hotkey (Ctrl+Shift+{$key}) & Emergency Close (Ctrl+Shift+{$destroyKey}) -->\n<script>\n{$js}\n</script>";
    }
}
