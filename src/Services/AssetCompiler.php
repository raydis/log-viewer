<?php

namespace Raydis\LogViewer\Services;

class AssetCompiler
{
    /**
     * Compile both CSS and JS source assets into minified/obfuscated production files.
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
            $obfJs = static::obfuscateJs($rawJs);
            file_put_contents($jsDst, $obfJs);
            $results['js'] = [
                'src' => $jsSrc,
                'dst' => $jsDst,
                'orig_size' => strlen($rawJs),
                'min_size' => strlen($obfJs),
                'reduction' => round((1 - (strlen($obfJs) / strlen($rawJs))) * 100, 2) . '%',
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
     * Obfuscate JavaScript with CSP-safe XOR string-table encryption and single-line compaction.
     * Uses ZERO eval() and ZERO new Function(), so it works under strict Content-Security-Policy
     * (script-src 'self' without 'unsafe-eval') while hiding all URLs, keys, and string literals.
     *
     * @param string $code
     * @return string
     */
    public static function obfuscateJs(string $code): string
    {
        $hash = dechex(crc32($code));
        $keySeed = 'Raydis_LV_' . $hash . '_2026';
        $keyLen = strlen($keySeed);

        $varTable  = '_0x' . substr(md5($keySeed . '_t'), 0, 5);
        $varKey    = '_0x' . substr(md5($keySeed . '_k'), 0, 5);
        $varCache  = '_0x' . substr(md5($keySeed . '_c'), 0, 5);
        $varDecode = '_0x' . substr(md5($keySeed . '_d'), 0, 5);

        $strings = [];
        $stringIndex = [];

        $registerString = function (string $decoded) use (&$strings, &$stringIndex, $keySeed, $keyLen): int {
            if (isset($stringIndex[$decoded])) {
                return $stringIndex[$decoded];
            }
            $idx = count($strings);
            $hex = '';
            $sLen = strlen($decoded);
            for ($j = 0; $j < $sLen; $j++) {
                $hex .= str_pad(dechex(ord($decoded[$j]) ^ ord($keySeed[$j % $keyLen])), 2, '0', STR_PAD_LEFT);
            }
            $strings[] = $hex;
            $stringIndex[$decoded] = $idx;
            return $idx;
        };

        $len = strlen($code);
        $out = '';
        $i = 0;
        $lastNonSpace = '';

        while ($i < $len) {
            $ch = $code[$i];
            $next = ($i + 1 < $len) ? $code[$i + 1] : '';

            // 1. Single-quoted or double-quoted string literal -> XOR-encrypted string table lookup
            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $rawLiteral = $ch;
                $i++;
                while ($i < $len) {
                    $c = $code[$i];
                    $rawLiteral .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $i++;
                        $rawLiteral .= $code[$i];
                    } elseif ($c === $quote) {
                        $i++;
                        break;
                    }
                    $i++;
                }

                $decoded = static::decodeJsStringLiteral($rawLiteral);
                if ($decoded !== null && $decoded !== '' && $decoded !== 'use strict') {
                    // Look ahead for ':' (object property key vs switch case)
                    $look = $i;
                    while ($look < $len && ($code[$look] === ' ' || $code[$look] === "\t" || $code[$look] === "\r" || $code[$look] === "\n")) {
                        $look++;
                    }
                    $nextNonSpace = ($look < $len) ? $code[$look] : '';
                    $isCaseLabel = (bool) preg_match('/\bcase$/', rtrim($out));

                    $idx = $registerString($decoded);
                    if ($nextNonSpace === ':' && !$isCaseLabel && ($lastNonSpace === '{' || $lastNonSpace === ',')) {
                        $out .= "[{$varDecode}({$idx})]";
                    } else {
                        $out .= "{$varDecode}({$idx})";
                    }
                    $lastNonSpace = ')';
                } else {
                    $out .= $rawLiteral;
                    $lastNonSpace = $quote;
                }
                continue;
            }

            // 2. Template literal (`...`) - keep intact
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

            // 5. Regex literal (/.../flags)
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

        // Collapse whitespace & newlines safely while preserving ASI boundaries
        $lines = explode("\n", str_replace("\r\n", "\n", $out));
        $compact = '';
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') {
                continue;
            }
            if ($compact === '') {
                $compact = $t;
                continue;
            }
            $prevChar = substr($compact, -1);
            if ($prevChar === ';' || $prevChar === '{' || $prevChar === ',') {
                $compact .= $t;
            } else {
                $compact .= "\n" . $t;
            }
        }

        // Hex-scramble the XOR key so it is never exposed in plaintext
        $keyHexParts = [];
        for ($k = 0; $k < $keyLen; $k++) {
            $keyHexParts[] = '\\x' . str_pad(dechex(ord($keySeed[$k])), 2, '0', STR_PAD_LEFT);
        }
        $encodedKey = '"' . implode('', $keyHexParts) . '"';
        $tableLiteral = "['" . implode("','", $strings) . "']";

        // CSP-safe decoder wrapper (NO eval, NO new Function)
        return "(function(){'use strict';var {$varKey}={$encodedKey},{$varTable}={$tableLiteral},{$varCache}={};function {$varDecode}(_0xi){if({$varCache}[_0xi]!==undefined)return {$varCache}[_0xi];var _0xh={$varTable}[_0xi],_0xs='',_0xl={$varKey}.length,_0xBytes=[];for(var _0xj=0;_0xj<_0xh.length;_0xj+=2){_0xBytes.push(parseInt(_0xh.substr(_0xj,2),16)^{$varKey}.charCodeAt((_0xj/2)%_0xl));}_0xs=typeof TextDecoder!=='undefined'?new TextDecoder().decode(new Uint8Array(_0xBytes)):String.fromCharCode.apply(null,_0xBytes);{$varCache}[_0xi]=_0xs;return _0xs;}{$compact}})();";
    }

    /**
     * Decode a JS single/double-quoted string literal into raw UTF-8 bytes.
     * Returns null if the literal contains unsupported escapes.
     *
     * @param string $literal
     * @return string|null
     */
    protected static function decodeJsStringLiteral(string $literal): ?string
    {
        $inner = substr($literal, 1, -1);
        $len = strlen($inner);
        $res = '';
        $i = 0;

        while ($i < $len) {
            $c = $inner[$i];
            if ($c !== '\\') {
                $res .= $c;
                $i++;
                continue;
            }
            if ($i + 1 >= $len) {
                return null;
            }
            $next = $inner[$i + 1];
            switch ($next) {
                case '\\': $res .= '\\'; $i += 2; break;
                case '\'': $res .= '\''; $i += 2; break;
                case '"':  $res .= '"';  $i += 2; break;
                case 'n':  $res .= "\n"; $i += 2; break;
                case 'r':  $res .= "\r"; $i += 2; break;
                case 't':  $res .= "\t"; $i += 2; break;
                case '0':  $res .= "\0"; $i += 2; break;
                case 'x':
                    if ($i + 3 < $len && ctype_xdigit(substr($inner, $i + 2, 2))) {
                        $res .= chr((int) hexdec(substr($inner, $i + 2, 2)));
                        $i += 4;
                    } else {
                        return null;
                    }
                    break;
                case 'u':
                    if ($i + 5 < $len && ctype_xdigit(substr($inner, $i + 2, 4))) {
                        $codepoint = (int) hexdec(substr($inner, $i + 2, 4));
                        $utf8 = mb_chr($codepoint, 'UTF-8');
                        if ($utf8 === false) {
                            return null;
                        }
                        $res .= $utf8;
                        $i += 6;
                    } else {
                        return null;
                    }
                    break;
                default:
                    $res .= $next;
                    $i += 2;
                    break;
            }
        }

        return $res;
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

        $trimmed = rtrim($out);
        if (preg_match('/\b(return|throw|case|typeof|instanceof|in|of|delete|void|else|new)$/', $trimmed)) {
            return true;
        }

        return false;
    }
}
