<?php

/**
 * Reads the default of each global setting from library/globals.inc.php.
 *
 * The file is tokenized, never run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

final class SettingDefaults
{
    /**
     * Defaults by setting name. A default that is not a plain literal is given as its source text.
     *
     * @return array<string, string>
     */
    public static function parse(string $php): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($php),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $out = [];
        foreach ($tokens as $i => $token) {
            // 'name' => [label, type, default, description]
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_ARROW) === true && ($tokens[$i + 2] ?? null)?->text === '[') {
                $elements = self::elements($tokens, $i + 3);
                if (count($elements) >= 4) {
                    $out[self::literal($token->text)] = self::literal($elements[2]);
                }
            }
        }
        return $out;
    }

    /**
     * Source text of each element of the array whose first element starts at $i.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private static function elements(array $tokens, int $i): array
    {
        $elements = [];
        $text = '';
        $depth = 0;
        for ($count = count($tokens); $i < $count; $i++) {
            $t = $tokens[$i]->text;
            if ($depth === 0 && ($t === ',' || $t === ']')) {
                if ($text !== '') {
                    $elements[] = $text;
                }
                if ($t === ']') {
                    break;
                }
                $text = '';
                continue;
            }
            if (in_array($t, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true)) {
                $depth--;
            }
            $text .= $t;
        }
        return $elements;
    }

    /**
     * The value of a quoted string, or the source text of anything else.
     */
    private static function literal(string $source): string
    {
        return preg_match('/^([\'"])(.*)\1$/s', $source, $m) === 1 && !str_contains($m[2], $m[1]) ? $m[2] : $source;
    }
}
