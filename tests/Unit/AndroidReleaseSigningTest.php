<?php

namespace Tests\Unit;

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
        foreach ($this->signingPasswordStatements() as $property => $statement) {
            $withoutEnvReads = preg_replace(
                '/System\.getenv\(\s*(?:"[^"]*"|\'[^\']*\')\s*\)/',
                '',
                $statement
            ) ?? '';

            $this->assertDoesNotMatchRegularExpression(
                '/["\']/',
                $withoutEnvReads,
                $property . ' must not set a literal password: ' . trim($statement)
            );
        }
    }

    public function test_release_signing_passwords_come_from_the_environment(): void
    {
        $statements = $this->signingPasswordStatements();

        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            $statements['storePassword']
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEY_PASSWORD["\']\s*\)/',
            $statements['keyPassword']
        );
        $this->assertMatchesRegularExpression(
            '/System\.getenv\(\s*["\']KEEPLORE_ANDROID_KEYSTORE_PASSWORD["\']\s*\)/',
            $statements['keyPassword'],
            'keyPassword falls back to the keystore password when its own variable is unset'
        );
    }

    /**
     * @return array{storePassword: string, keyPassword: string}
     */
    private function signingPasswordStatements(): array
    {
        $gradle = (string) file_get_contents(PROJECT_PATH . '/capacitor/android/app/build.gradle');

        $statements = [];
        $current = '';
        foreach (preg_split('/\R/', $gradle) ?: [] as $line) {
            $trimmed = trim($line);
            if ($current === '' && str_starts_with($trimmed, '//')) {
                continue;
            }
            $current .= ($current === '' ? '' : ' ') . $trimmed;
            // A trailing Elvis, comma, backslash or open paren continues the
            // Groovy statement on the next line.
            if (preg_match('/(?:\?:|,|\\\\|\()\s*$/', $trimmed) === 1) {
                continue;
            }
            if (preg_match('/\b(storePassword|keyPassword)\b/', $current, $matches) === 1) {
                $statements[$matches[1]] = $current;
            }
            $current = '';
        }

        $this->assertArrayHasKey('storePassword', $statements, 'build.gradle must configure storePassword');
        $this->assertArrayHasKey('keyPassword', $statements, 'build.gradle must configure keyPassword');

        return $statements;
    }
}
