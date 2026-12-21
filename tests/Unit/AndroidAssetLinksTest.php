<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Seam: ui/.well-known/assetlinks.json, the Digital Asset Links file
 * Android checks for App Links and the release workflow checks the
 * signing keystore against.
 *
 * The whole file is pinned: the relation, the namespace, the package
 * name and the fingerprint list together. Android grants verified App
 * Links only when every field matches, so a change to any of them -
 * adding, removing or reordering a statement or a trusted certificate
 * included - must change this test on purpose. The only fingerprint
 * is the current release certificate: the replacement keystore
 * created for #355, whose SHA-256 fingerprint keytool reports for the
 * artifact-manager certificate. The previous certificate was retired
 * in #358, so it is no longer trusted.
 */
final class AndroidAssetLinksTest extends TestCase
{
    private const RELEASE_CERT_SHA256 = 'AB:CA:C3:62:AF:47:5E:F2:05:33:A6:15:AF:61:56:48:C7:17:CC:19:56:3F:10:CE:2E:94:0B:69:8E:1E:B3:54';

    public function test_the_file_trusts_exactly_the_release_certificate_for_all_urls(): void
    {
        $links = json_decode(
            (string) file_get_contents(PROJECT_PATH . '/ui/.well-known/assetlinks.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(
            [
                [
                    'relation' => ['delegate_permission/common.handle_all_urls'],
                    'target' => [
                        'namespace' => 'android_app',
                        'package_name' => 'app.keeplore',
                        'sha256_cert_fingerprints' => [self::RELEASE_CERT_SHA256],
                    ],
                ],
            ],
            $links
        );
    }
}
