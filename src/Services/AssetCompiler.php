<?php

namespace Raydis\LogViewer\Services;

class AssetCompiler
{
    /**
     * Compile both CSS and JS source assets into minified production files.
     *
     * @param string|null $basePath
     * @return array
     */
    public static function compile(?string $basePath = null): array
    {
        $base = $basePath ?: dirname(__DIR__, 2);
        $cssSrc = $base . '/public/css/raydis-log-viewer.css';
        $cssDst = $base . '/public/css/raydis-log-viewer.min.css';
        $jsSrc = $base . '/public/js/raydis-log-viewer.js';
        $jsDst = $base . '/public/js/raydis-log-viewer.min.js';

        $results = [];

        if (file_exists($cssSrc)) {
            $rawCss = file_get_contents($cssSrc);
            $minCss = static::minifyCss($rawCss);
            file_put_contents($cssDst, $minCss);
            $results['css'] = [
                'src' => $cssSrc,
                'dst' => $cssDst,
                'orig_size' => strlen($rawCss),
                'min_size' => strlen($minCss),
                'reduction' => round((1 - (strlen($minCss) / strlen($rawCss))) * 100, 2) . '%',
            ];
        }

        if (file_exists($jsSrc)) {
            $rawJs = file_get_contents($jsSrc);
            $minJs = static::obfuscateJs($rawJs);
            file_put_contents($jsDst, $minJs);
            $results['js'] = [
                'src' => $jsSrc,
                'dst' => $jsDst,
                'orig_size' => strlen($rawJs),
                'min_size' => strlen($minJs),
                'reduction' => round((1 - (strlen($minJs) / strlen($rawJs))) * 100, 2) . '%',
            ];
        }

        return $results;
    }

    /**
     * Minify CSS source by stripping comments, extra whitespace, trailing semicolons, and zero units.
     * Safely preserves spaces required inside calc() expressions.
     *
     * @param string $css
     * @return string
     */
    public static function minifyCss(string $css): string
    {
        // 1. Strip comments
        $min = preg_replace('!/\*.*?\*/!s', '', $css);

        // 2. Normalize whitespace
        $min = preg_replace('/\s+/', ' ', $min);

        // 3. Remove spaces around structural punctuation (do NOT strip spaces around + or - to protect calc() syntax)
        $min = preg_replace('/\s*([\{\}:;,>~])\s*/', '$1', $min);

        // 4. Remove trailing semicolon before }
        $min = str_replace(';}', '}', $min);

        // 5. Zero values
        $min = preg_replace('/(?<=[\s:,\(])0(?:px|em|rem|%|pt)/', '0', $min);

        // 6. Leading zeroes on decimals
        $min = preg_replace('/(?<=[\s:,\(])0\.(\d+)/', '.$1', $min);

        // 7. Compress 6-digit hex colors if reducible (#ffffff -> #fff)
        $min = preg_replace('/#([0-9a-fA-F])\1([0-9a-fA-F])\2([0-9a-fA-F])\3(?=[^0-9a-fA-F]|$)/', '#$1$2$3', $min);

        return trim($min);
    }

    /**
     * Produce CSP-safe minified JavaScript without eval() or new Function().
     * Compatible with strict Content-Security-Policy (script-src 'self') without 'unsafe-eval'.
     *
     * @param string $code
     * @return string
     */
    public static function obfuscateJs(string $code): string
    {
        return static::safeMinifyJs($code);
    }

    /**
     * Safely minify JavaScript using a stateful lexer so comments inside
     * strings, template literals, and regex literals are never corrupted.
     *
     * @param string $code
     * @return string
     */
    protected static function safeMinifyJs(string $code): string
    {
        $len = strlen($code);
        $out = '';
        $i = 0;
        $lastNonSpace = '';

        while ($i < $len) {
            $ch = $code[$i];
            $next = ($i + 1 < $len) ? $code[$i + 1] : '';

            // 1. Single-quoted or double-quoted string literal
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $out .= $ch;
                $i++;
                while ($i < $len) {
                    $c = $code[$i];
                    $out .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $i++;
                        $out .= $code[$i];
                    } elseif ($c === $quote) {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $lastNonSpace = $quote;
                continue;
            }

            // 2. Template literal (`...`)
            if ($ch === '`') {
                $out .= $ch;
                $i++;
                while ($i < $len) {
                    $c = $code[$i];
                    $out .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $i++;
                        $out .= $code[$i];
                    } elseif ($c === '`') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $lastNonSpace = '`';
                continue;
            }

            // 3. Line comment (// ...)
            if ($ch === '/' && $next === '/') {
                $i += 2;
                while ($i < $len && $code[$i] !== "\n" && $code[$i] !== "\r") {
                    $i++;
                }
                continue;
            }

            // 4. Block comment (/* ... */)
            if ($ch === '/' && $next === '*') {
                $i += 2;
                while ($i + 1 < $len && !($code[$i] === '*' && $code[$i + 1] === '/')) {
                    $i++;
                }
                $i += 2;
                continue;
            }

            // 5. Regex literal (/.../flags) when '/' follows an operator/delimiter
            if ($ch === '/' && static::isRegexStart($lastNonSpace, $out)) {
                $out .= $ch;
                $i++;
                $inClass = false;
                while ($i < $len) {
                    $c = $code[$i];
                    $out .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $i++;
                        $out .= $code[$i];
                    } elseif ($c === '[' && !$inClass) {
                        $inClass = true;
                    } elseif ($c === ']' && $inClass) {
                        $inClass = false;
                    } elseif ($c === '/' && !$inClass) {
                        $i++;
                        break;
                    } elseif ($c === "\n" || $c === "\r") {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $lastNonSpace = '/';
                continue;
            }

            $out .= $ch;
            if ($ch !== ' ' && $ch !== "\t" && $ch !== "\n" && $ch !== "\r") {
                $lastNonSpace = $ch;
            }
            $i++;
        }

        // Trim each line and drop blank lines (preserves newlines for ASI safety)
        $lines = explode("\n", str_replace("\r\n", "\n", $out));
        $clean = [];
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t !== '') {
                $clean[] = $t;
            }
        }

        return implode("\n", $clean);
    }

    /**
     * Determine whether '/' starts a regex literal based on the previous non-whitespace token.
     *
     * @param string $lastNonSpace
     * @param string $out
     * @return bool
     */
    protected static function isRegexStart(string $lastNonSpace, string $out): bool
    {
        if ($lastNonSpace === '') {
            return true;
        }

        if (str_contains('(=,:[!&|?{};~+-*%^<>', $lastNonSpace)) {
            return true;
        }

        // Keywords like return, throw, case, typeof, in, of, delete, void, else
        $trimmed = rtrim($out);
        if (preg_match('/\b(return|throw|case|typeof|instanceof|in|of|delete|void|else|new)$/', $trimmed)) {
            return true;
        }

        return false;
    }
}
