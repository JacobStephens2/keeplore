<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam: ui/.well-known/assetlinks.json, the Digital Asset Links file
 * Android checks for App Links and the release workflow checks the
 * signing keystore against (it reads the first fingerprint listed for
 * app.keeplore).
 *
 * The exact fingerprint list is pinned. The first entry is the current
 * release certificate - the replacement keystore created for #355,
 * whose SHA-256 fingerprint keytool reports for the artifact-manager
 * certificate. The previous certificate stays listed second until #358
 * retires it. Adding, removing or reordering a trusted certificate
 * must change this test on purpose.
 */
final class AndroidAssetLinksTest extends TestCase
{
    private const RELEASE_CERT_SHA256 = 'AB:CA:C3:62:AF:47:5E:F2:05:33:A6:15:AF:61:56:48:C7:17:CC:19:56:3F:10:CE:2E:94:0B:69:8E:1E:B3:54';
    private const PREVIOUS_CERT_SHA256 = 'ED:6B:36:41:F0:9C:EE:1A:88:39:F0:2A:8E:59:AC:1B:53:8E:FF:85:29:10:8C:1D:7F:54:60:7E:3F:57:F7:5C';

    public function test_the_app_trusts_exactly_the_release_and_previous_certificates(): void
    {
        $this->assertSame(
            [self::RELEASE_CERT_SHA256, self::PREVIOUS_CERT_SHA256],
            self::appFingerprints()
        );
    }

    public function test_every_published_fingerprint_is_a_sha256_certificate_fingerprint(): void
    {
        foreach (self::appFingerprints() as $fingerprint) {
            $this->assertMatchesRegularExpression(
                '/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/',
                $fingerprint
            );
        }
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('assetLinkSnippets')]
    public function test_the_parser_reads_only_the_named_package(string $json, ?array $expected): void
    {
        $this->assertSame($expected, self::fingerprintsForPackage($json, 'app.keeplore'));
    }

    /**
     * @return array<string, array{string, list<string>|null}>
     */
    public static function assetLinkSnippets(): array
    {
        $otherFirst = json_encode([
            ['target' => ['package_name' => 'app.other', 'sha256_cert_fingerprints' => ['00:11']]],
            ['target' => ['package_name' => 'app.keeplore', 'sha256_cert_fingerprints' => ['22:33', '44:55']]],
        ]);
        $noMatch = json_encode([
            ['target' => ['package_name' => 'app.other', 'sha256_cert_fingerprints' => ['00:11']]],
        ]);
        $samePackageTwice = json_encode([
            ['target' => ['package_name' => 'app.keeplore', 'sha256_cert_fingerprints' => ['22:33']]],
            ['target' => ['package_name' => 'app.keeplore', 'sha256_cert_fingerprints' => ['44:55', '66:77']]],
        ]);

        return [
            'a second statement for the same package' => [$samePackageTwice, ['22:33', '44:55', '66:77']],
            'the matching package after another package' => [$otherFirst, ['22:33', '44:55']],
            'no matching package' => [$noMatch, null],
            'no links at all' => ['[]', null],
        ];
    }

    /**
     * @return list<string>
     */
    private static function appFingerprints(): array
    {
        $fingerprints = self::fingerprintsForPackage(
            (string) file_get_contents(PROJECT_PATH . '/ui/.well-known/assetlinks.json'),
            'app.keeplore'
        );
        if ($fingerprints === null) {
            throw new \RuntimeException('assetlinks.json has no app.keeplore target');
        }

        return $fingerprints;
    }

    /**
     * @return list<string>|null
     */
    private static function fingerprintsForPackage(string $json, string $package): ?array
    {
        $links = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $fingerprints = null;
        foreach ($links as $link) {
            if (($link['target']['package_name'] ?? null) === $package) {
                $fingerprints = array_merge(
                    $fingerprints ?? [],
                    $link['target']['sha256_cert_fingerprints'] ?? []
                );
            }
        }

        return $fingerprints;
    }
}
