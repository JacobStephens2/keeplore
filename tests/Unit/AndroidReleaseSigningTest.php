<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam: the release signing config in capacitor/android/app/build.gradle.
 *
 * Signing passwords come only from the environment (Actions secrets in CI).
 * Each storePassword and keyPassword assignment must be made solely of
 * System.getenv reads joined by Elvis operators, so no literal password can
 * be set directly or through another expression when variables are unset.
 */
final class AndroidReleaseSigningTest extends TestCase
{
    public function test_release_signing_passwords_have_no_literal_value(): void
    {
        $this->assertSame([], self::passwordPropertiesNotOnlyFromEnvironment($this->gradle()));
    }

    public function test_release_signing_passwords_come_from_the_environment(): void
    {
        $statements = self::signingPasswordStatements($this->gradle());

        $this->assertArrayHasKey('storePassword', $statements, 'build.gradle must configure storePassword');
        $this->assertArrayHasKey('keyPassword', $statements, 'build.gradle must configure keyPassword');
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            implode(' ', $statements['storePassword'])
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEY_PASSWORD["\']\s*\)/',
            implode(' ', $statements['keyPassword'])
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            implode(' ', $statements['keyPassword']),
            'keyPassword falls back to the keystore password when its own variable is unset'
        );
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('gradleSnippets')]
    public function test_the_literal_check_catches_wrapped_and_repeated_literals(string $gradle, array $expected): void
    {
        $this->assertSame($expected, self::passwordPropertiesNotOnlyFromEnvironment($gradle));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function gradleSnippets(): array
    {
        $envOnly = <<<'GRADLE'
            storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")
            keyAlias "artifact-manager"
            keyPassword System.getenv("KEEPLORE_ANDROID_KEY_PASSWORD") ?: System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")
            GRADLE;

        return [
            'environment only' => [$envOnly, []],
            'same-line Elvis literal' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") ?: "probe-literal"',
                    $envOnly
                ),
                ['storePassword'],
            ],
            'Elvis ends the line' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    "storePassword System.getenv(\"KEEPLORE_ANDROID_KEYSTORE_PASSWORD\") ?:\n                \"probe-literal\"",
                    $envOnly
                ),
                ['storePassword'],
            ],
            'Elvis starts the next line' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    "storePassword System.getenv(\"KEEPLORE_ANDROID_KEYSTORE_PASSWORD\")\n                ?: \"probe-literal\"",
                    $envOnly
                ),
                ['storePassword'],
            ],
            'literal assignment before an environment assignment' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    "storePassword \"probe-literal\"\n            storePassword System.getenv(\"KEEPLORE_ANDROID_KEYSTORE_PASSWORD\")",
                    $envOnly
                ),
                ['storePassword'],
            ],
            'direct single-quoted key password' => [
                str_replace(
                    'keyPassword System.getenv("KEEPLORE_ANDROID_KEY_PASSWORD") ?: System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    "keyPassword 'probe-literal'",
                    $envOnly
                ),
                ['keyPassword'],
            ],
            'variable holding a literal as the fallback' => [
                "def fallbackPassword = \"probe-literal\"\n            " . str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") ?: fallbackPassword',
                    $envOnly
                ),
                ['storePassword'],
            ],
            'slashy string literal as the fallback' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") ?: /probe-literal/',
                    $envOnly
                ),
                ['storePassword'],
            ],
            'setter call with a literal after the environment assignment' => [
                str_replace(
                    'keyAlias "artifact-manager"',
                    "keyAlias \"artifact-manager\"\n            setStorePassword(\"probe-literal\")",
                    $envOnly
                ),
                ['storePassword'],
            ],
            'another signing property named inside the password expression' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") ?: (keyAlias != null ? "probe-literal" : "other-literal")',
                    $envOnly
                ),
                ['storePassword'],
            ],
            'password built from character codes' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") ?: new String([112, 114, 111, 98, 101] as char[])',
                    $envOnly
                ),
                ['storePassword'],
            ],
            'another signing property after the password' => [
                $envOnly . "\n            storeType \"PKCS12\"",
                [],
            ],
            'trailing comment with an apostrophe' => [
                str_replace(
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD")',
                    'storePassword System.getenv("KEEPLORE_ANDROID_KEYSTORE_PASSWORD") // the keystore\'s password',
                    $envOnly
                ),
                [],
            ],
        ];
    }

    private function gradle(): string
    {
        return (string) file_get_contents(PROJECT_PATH . '/capacitor/android/app/build.gradle');
    }

    private const PASSWORD_TOKEN = '/\b(?:set)?(storePassword|keyPassword|StorePassword|KeyPassword)\b/';

    /**
     * Every logical statement that sets storePassword or keyPassword,
     * including through a setter call. Wrapped lines are joined first so
     * wrapping cannot hide part of an assignment, and no statement is cut
     * short at a name or brace that appears inside its own expression.
     *
     * @return array<string, list<string>>
     */
    private static function signingPasswordStatements(string $gradle): array
    {
        $statements = [];
        foreach (self::logicalStatements($gradle) as $statement) {
            $normalized = preg_replace('/\s+/', ' ', $statement) ?? '';
            if (preg_match(self::PASSWORD_TOKEN, $normalized, $matches) === 1) {
                $statements[lcfirst($matches[1])][] = $normalized;
            }
        }

        return $statements;
    }

    /**
     * Statements split at line ends and semicolons, joining a line to the
     * next when it ends mid-expression or the next line continues it.
     *
     * @return list<string>
     */
    private static function logicalStatements(string $gradle): array
    {
        $lines = preg_split('/\R/', self::stripLineComments($gradle)) ?: [];
        $statements = [];
        $buffer = '';
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $buffer = trim($buffer . ' ' . trim($lines[$i]));
            if ($buffer === '') {
                continue;
            }
            $next = '';
            for ($j = $i + 1; $j < $count; $j++) {
                if (trim($lines[$j]) !== '') {
                    $next = trim($lines[$j]);
                    break;
                }
            }
            if ($next !== '' && self::continuesOnNextLine($buffer, $next)) {
                continue;
            }
            foreach (self::splitOnSemicolons($buffer) as $statement) {
                if (trim($statement) !== '') {
                    $statements[] = $statement;
                }
            }
            $buffer = '';
        }
        foreach (self::splitOnSemicolons($buffer) as $statement) {
            if (trim($statement) !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    private static function continuesOnNextLine(string $statement, string $next): bool
    {
        return self::hasUnclosedParenthesis($statement)
            || preg_match('/(?:\?:|[?:+.,={\\\\]|\|\||&&)$/', rtrim($statement)) === 1
            || str_starts_with($next, '?:')
            || str_starts_with($next, '.');
    }

    private static function hasUnclosedParenthesis(string $text): bool
    {
        $depth = 0;
        $quote = null;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
        }

        return $depth > 0;
    }

    /**
     * @return list<string>
     */
    private static function splitOnSemicolons(string $text): array
    {
        $parts = [];
        $current = '';
        $quote = null;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\') {
                    $current .= $text[++$i] ?? '';
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;
            } elseif ($char === ';') {
                $parts[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }
        $parts[] = $current;

        return $parts;
    }

    /** Remove // comments, leaving // inside a quoted string in place. */
    private static function stripLineComments(string $gradle): string
    {
        $kept = [];
        foreach (preg_split('/\R/', $gradle) ?: [] as $line) {
            $quote = null;
            $length = strlen($line);
            for ($i = 0; $i < $length; $i++) {
                $char = $line[$i];
                if ($quote !== null) {
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === $quote) {
                        $quote = null;
                    }
                    continue;
                }
                if ($char === '"' || $char === "'") {
                    $quote = $char;
                } elseif ($char === '/' && ($line[$i + 1] ?? '') === '/') {
                    $line = substr($line, 0, $i);
                    break;
                }
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    /**
     * Properties whose assignment is not made solely of environment reads:
     * after every System.getenv("...") read, the property name itself, and
     * the punctuation of an Elvis chain are removed, nothing may remain.
     * A quoted or slashy literal, a variable, a call, or any other
     * construction therefore fails closed instead of passing unrecognized.
     *
     * @return list<string>
     */
    private static function passwordPropertiesNotOnlyFromEnvironment(string $gradle): array
    {
        $flagged = [];
        foreach (self::signingPasswordStatements($gradle) as $property => $statements) {
            foreach ($statements as $statement) {
                if (preg_match(self::PASSWORD_TOKEN, $statement, $matches, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $assignment = substr($statement, $matches[0][1]);
                $withoutEnvReads = preg_replace(
                    '/System\.getenv\(\s*(?:"[^"]*"|\'[^\']*\')\s*\)/',
                    '',
                    $assignment
                ) ?? '';
                $withoutProperty = preg_replace(self::PASSWORD_TOKEN, '', $withoutEnvReads, 1) ?? '';
                $residue = preg_replace('/[\s?:=(){};]+/', '', $withoutProperty) ?? '';
                if ($residue !== '') {
                    $flagged[] = $property;
                }
            }
        }

        return array_values(array_unique($flagged));
    }
}
