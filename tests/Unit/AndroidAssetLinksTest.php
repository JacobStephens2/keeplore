<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Seam: ui/.well-known/assetlinks.json, the Digital Asset Links file
 * Android checks for App Links and the release workflow checks the
 * signing keystore against (it reads the first fingerprint listed for
 * app.keeplore).
 *
 * The first fingerprint must be the current release certificate - the
 * replacement keystore created for #355, whose SHA-256 fingerprint
 * keytool reports for the artifact-manager certificate. Changing the
 * release identity must change this test on purpose.
 */
final class AndroidAssetLinksTest extends TestCase
{
    private const RELEASE_CERT_SHA256 = 'AB:CA:C3:62:AF:47:5E:F2:05:33:A6:15:AF:61:56:48:C7:17:CC:19:56:3F:10:CE:2E:94:0B:69:8E:1E:B3:54';

    public function test_the_release_certificate_is_the_first_fingerprint_for_the_app(): void
    {
        $fingerprints = self::appFingerprints();

        $this->assertSame(self::RELEASE_CERT_SHA256, $fingerprints[0] ?? null);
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
     * @return list<string>
     */
    private static function appFingerprints(): array
    {
        $json = (string) file_get_contents(PROJECT_PATH . '/ui/.well-known/assetlinks.json');
        $links = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        foreach ($links as $link) {
            if (($link['target']['package_name'] ?? null) === 'app.keeplore') {
                return $link['target']['sha256_cert_fingerprints'];
            }
        }

        throw new \RuntimeException('assetlinks.json has no app.keeplore target');
    }
}
