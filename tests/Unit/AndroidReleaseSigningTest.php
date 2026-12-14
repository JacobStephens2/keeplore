<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam: the release signing config in capacitor/android/app/build.gradle.
 *
 * Signing passwords come only from the environment (Actions secrets in CI).
 * The file must set no literal storePassword or keyPassword, including as
 * an Elvis fallback when the environment variables are unset.
 */
final class AndroidReleaseSigningTest extends TestCase
{
    public function test_release_signing_passwords_have_no_literal_value(): void
    {
        $this->assertSame([], self::literalPasswordProperties($this->gradle()));
    }

    public function test_release_signing_passwords_come_from_the_environment(): void
    {
        $segments = self::signingPasswordSegments($this->gradle());

        $this->assertArrayHasKey('storePassword', $segments, 'build.gradle must configure storePassword');
        $this->assertArrayHasKey('keyPassword', $segments, 'build.gradle must configure keyPassword');
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            implode(' ', $segments['storePassword'])
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEY_PASSWORD["\']\s*\)/',
            implode(' ', $segments['keyPassword'])
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            implode(' ', $segments['keyPassword']),
            'keyPassword falls back to the keystore password when its own variable is unset'
        );
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('gradleSnippets')]
    public function test_the_literal_check_catches_wrapped_and_repeated_literals(string $gradle, array $expected): void
    {
        $this->assertSame($expected, self::literalPasswordProperties($gradle));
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

    /**
     * Every storePassword and keyPassword assignment in the text, with line
     * breaks normalized away so wrapping cannot hide part of an assignment.
     * An assignment runs to the next signing property or the closing brace.
     *
     * @return array<string, list<string>>
     */
    private static function signingPasswordSegments(string $gradle): array
    {
        $normalized = preg_replace('/\s+/', ' ', self::stripLineComments($gradle)) ?? '';

        preg_match_all('/\b(storePassword|keyPassword)\b/', $normalized, $matches, PREG_OFFSET_CAPTURE);
        $segments = [];
        foreach ($matches[0] as $index => [$matched, $start]) {
            $end = strlen($normalized);
            if (preg_match(
                '/\b(?:storeFile|storePassword|storeType|keyAlias|keyPassword'
                . '|enableV[1-4]Signing|v[1-4]SigningEnabled)\b|\}/',
                $normalized,
                $endMatch,
                PREG_OFFSET_CAPTURE,
                $start + strlen($matched)
            ) === 1) {
                $end = $endMatch[0][1];
            }
            $segments[$matches[1][$index][0]][] = substr($normalized, $start, $end - $start);
        }

        return $segments;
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
     * Properties that set a literal password: a quoted string remains after
     * every System.getenv("...") environment read is removed.
     *
     * @return list<string>
     */
    private static function literalPasswordProperties(string $gradle): array
    {
        $literal = [];
        foreach (self::signingPasswordSegments($gradle) as $property => $segments) {
            foreach ($segments as $segment) {
                $withoutEnvReads = preg_replace(
                    '/System\.getenv\(\s*(?:"[^"]*"|\'[^\']*\')\s*\)/',
                    '',
                    $segment
                ) ?? '';
                if (preg_match('/["\']/', $withoutEnvReads) === 1) {
                    $literal[] = $property;
                }
            }
        }

        return array_values(array_unique($literal));
    }
}
