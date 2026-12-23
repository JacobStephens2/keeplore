<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AndroidReleaseWorkflowTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        $path = exec('mktemp -d', $output, $status);
        $this->assertSame(0, $status);
        $this->assertDirectoryExists($path);
        $this->fixture = $path;
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->fixture, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->fixture);
    }

    public function test_packaging_rejects_an_apk_with_a_different_signer(): void
    {
        $this->write(self::BUNDLE, 'fake aab');
        [$status, $output] = $this->packageRelease(str_repeat('a', 64), str_repeat('b', 64));

        $this->assertNotSame(0, $status, 'Packaging accepted a different APK signer: ' . $output);
        $this->assertStringContainsString('APK signer does not match', $output);
        $this->assertDirectoryDoesNotExist($this->fixture . '/dist');
    }

    #[DataProvider('bundleSigners')]
    public function test_packaging_checks_the_bundle_signer(bool $signed, bool $expectedSigner): void
    {
        $this->requireTools('java', 'jar', 'jarsigner', 'keytool');
        $this->write('payload.txt', 'harmless local payload');
        $this->write(self::BUNDLE, '');
        $this->fixtureCommand(['jar', 'cf', self::BUNDLE, 'payload.txt']);

        $expected = str_repeat('b', 64);
        if ($signed) {
            $this->fixtureCommand([
                'keytool', '-genkeypair', '-keystore', 'fixture.p12', '-alias', 'fixture',
                '-dname', 'CN=Local Test', '-keyalg', 'RSA', '-validity', '1',
                '-storepass:env', 'FIXTURE_PASSWORD',
            ]);
            $this->fixtureCommand([
                'jarsigner', '-keystore', 'fixture.p12', '-storepass:env', 'FIXTURE_PASSWORD', self::BUNDLE, 'fixture',
            ]);
            if ($expectedSigner) {
                $this->fixtureCommand([
                    'keytool', '-exportcert', '-file', 'fixture.der', '-keystore', 'fixture.p12',
                    '-alias', 'fixture', '-storepass:env', 'FIXTURE_PASSWORD',
                ]);
                $expected = hash_file('sha256', $this->fixture . '/fixture.der');
            }
        }

        [$status, $output] = $this->packageRelease($expected, $expected);

        if ($expectedSigner) {
            $this->assertSame(0, $status, $output);
            $this->assertFileExists($this->fixture . '/dist/keeplore-v0.0.1.aab');
        } else {
            $this->assertNotSame(0, $status, 'Packaging accepted an unexpected AAB signer: ' . $output);
            $this->assertStringContainsString('AAB signer does not match', $output);
            $this->assertDirectoryDoesNotExist($this->fixture . '/dist');
        }
    }

    public static function bundleSigners(): array
    {
        return ['expected signer' => [true, true], 'different signer' => [true, false], 'unsigned' => [false, false]];
    }

    public function test_release_uses_the_protected_signing_environment(): void
    {
        $release = $this->workflow('android-release.yml')['jobs']['release'];
        $this->assertSame('android-release', $release['environment'] ?? null);
    }

    public function test_only_the_release_job_reads_android_signing_secrets(): void
    {
        $signingSecret = '~\bsecrets\s*(?:\.\s*|\[\s*[\'"])KEEPLORE_ANDROID_(?:KEYSTORE_B64|KEYSTORE_PASSWORD|KEY_PASSWORD)\b~i';
        foreach (glob(PROJECT_PATH . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE) as $path) {
            $file = basename($path);
            $workflow = $this->workflow($file);
            if ($file === 'android-release.yml') {
                unset($workflow['jobs']['release']);
            }

            $values = new \RecursiveIteratorIterator(new \RecursiveArrayIterator($workflow));
            $this->assertSame(
                [],
                preg_grep($signingSecret, iterator_to_array($values, false)),
                "$file: Android signing secrets can only be read by the Android release job."
            );
        }
    }

    public function test_publish_depends_on_a_secret_free_main_ancestry_check(): void
    {
        $workflow = $this->workflow('android-release.yml');
        $authorize = $workflow['jobs']['authorize'];
        $release = $workflow['jobs']['release'];
        $this->assertContains('authorize', (array) $release['needs']);
        $this->assertArrayNotHasKey('if', $release);
        $this->assertStringNotContainsString('secrets.', json_encode([$workflow['env'] ?? [], $authorize]));
        $checkouts = array_filter(
            $authorize['steps'],
            static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@')
        );
        $this->assertCount(1, $checkouts);
        $this->assertSame(0, reset($checkouts)['with']['fetch-depth']);

        $this->fixtureCommand(['git', 'init', '-q', '-b', 'main']);
        $this->commitFixture('first main commit');
        $olderMainCommit = $this->fixtureCommand(['git', 'rev-parse', 'HEAD']);
        $this->commitFixture('main tip');
        $mainTip = $this->fixtureCommand(['git', 'rev-parse', 'HEAD']);
        $this->fixtureCommand(['git', 'update-ref', 'refs/remotes/origin/main', $mainTip]);
        $this->fixtureCommand(['git', 'checkout', '-q', '--detach', $olderMainCommit]);
        $this->commitFixture('off-main commit');
        $offMainCommit = $this->fixtureCommand(['git', 'rev-parse', 'HEAD']);

        foreach ([$olderMainCommit, $mainTip] as $onMain) {
            [$status, $output] = $this->runStep('authorize', 'Require a commit on main', ['GITHUB_SHA' => $onMain]);
            $this->assertSame(0, $status, $output);
        }
        [$status, $output] = $this->runStep('authorize', 'Require a commit on main', ['GITHUB_SHA' => $offMainCommit]);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Release commit must be on main', $output);
    }

    #[DataProvider('versionTagCases')]
    public function test_publishing_requires_claiming_the_version_tag(bool $tagAlreadyExists, bool $uploadFails): void
    {
        $this->fixtureCommand(['git', 'init', '-q', '-b', 'main']);
        $this->commitFixture('planned release');
        $releaseCommit = $this->fixtureCommand(['git', 'rev-parse', 'HEAD']);
        if ($tagAlreadyExists) {
            $this->fixtureCommand(['git', 'checkout', '-qb', 'other']);
            $this->commitFixture('different commit');
            $this->fixtureCommand(['git', 'tag', '0.0.1']);
        }

        $this->write('bin/gh', <<<'BASH'
            #!/usr/bin/env bash
            set -euo pipefail
            if [[ "$1 $2" == "release create" ]]; then
              [[ " $* " == *" --draft "* ]]
              if [[ "$UPLOAD_FAILS" == yes ]]; then
                exit 69
              fi
              : > draft-ready
            elif [[ "$1 $2" == "api repos/fixture/test/git/refs" ]]; then
              [[ -f draft-ready ]]
              [[ "$3" == -f && "$5" == -f && "$7" == --silent ]]
              git update-ref "${4#ref=}" "${6#sha=}" 0000000000000000000000000000000000000000
            elif [[ "$1 $2" == "release edit" ]]; then
              [[ -f draft-ready && "$4 $5" == "--draft=false --verify-tag" ]]
              git rev-parse --verify "refs/tags/$3" > published-commit
            else
              exit 2
            fi
            BASH, true);

        [$status, $output] = $this->runStep('release', 'Publish the GitHub release', [
            'GH_REPO' => 'fixture/test',
            'GITHUB_SHA' => $releaseCommit,
            'PATH' => $this->fixture . '/bin:' . getenv('PATH'),
            'UPLOAD_FAILS' => $uploadFails ? 'yes' : 'no',
            'VERSION' => '0.0.1',
        ]);
        $published = $this->fixture . '/published-commit';
        if ($uploadFails) {
            $this->assertSame(69, $status, $output);
            $this->assertFileDoesNotExist($published);
            [$tagStatus] = $this->runCommand(['git', 'show-ref', '--verify', '--quiet', 'refs/tags/0.0.1'], []);
            $this->assertSame(1, $tagStatus, 'Failed upload reserved the version tag.');
        } elseif ($tagAlreadyExists) {
            $this->assertNotSame(0, $status, 'Publishing accepted a version tag added by another process.');
            $this->assertFileDoesNotExist($published);
        } else {
            $this->assertSame(0, $status, $output);
            $this->assertSame($releaseCommit, trim(file_get_contents($published)));
        }
    }

    public static function versionTagCases(): array
    {
        return ['available tag' => [false, false], 'conflicting tag' => [true, false], 'failed upload' => [false, true]];
    }

    public function test_workflows_pin_actions_to_full_commits_with_version_comments(): void
    {
        foreach (['android-icons.yml', 'android-release.yml', 'keeplore-verification.yml'] as $file) {
            $actions = [];
            foreach ($this->workflow($file)['jobs'] as $job) {
                $actions = array_merge($actions, array_column($job['steps'] ?? [], 'uses'));
            }
            if ($file === 'keeplore-verification.yml') {
                $actions = array_filter($actions, static fn (string $ref): bool => str_starts_with($ref, 'shivammathur/setup-php@'));
            }
            $this->assertNotEmpty($actions, $file);
            $source = file_get_contents(PROJECT_PATH . '/.github/workflows/' . $file);
            foreach (array_count_values($actions) as $action => $usesCount) {
                $this->assertMatchesRegularExpression('/@[a-f0-9]{40}$/', $action, $file);
                $uses = preg_quote($action, '~');
                $commentedUses = preg_match_all(
                    "~^\\h*(?:-\\h*)?uses:\\h*(['\"]?){$uses}\\1\\h+#\\h+v?\\d+\\.\\d+\\.\\d+\\h*$~m",
                    $source
                );
                $this->assertSame(
                    $usesCount,
                    $commentedUses,
                    "$file: missing version comment for $action"
                );
            }
        }
    }

    private const BUNDLE = 'capacitor/android/app/build/outputs/bundle/release/app-release.aab';

    private function packageRelease(string $apkSigner, string $expected): array
    {
        $this->write(
            'sdk/build-tools/36.0.0/apksigner',
            "#!/bin/sh\nprintf 'Verifies\\nSigner #1 certificate SHA-256 digest: %s\\n' $apkSigner\n",
            true
        );
        $this->write('bin/sudo', "#!/bin/sh\nexit 0\n", true);
        $this->write('bin/python3', "#!/bin/sh\nexit 0\n", true);
        $this->write('capacitor/android/app/build/outputs/apk/release/app-release.apk', 'fake apk');
        foreach (['verify-android-release.sh', 'VerifyBundleSigner.java'] as $tool) {
            symlink(dirname(__DIR__, 2) . '/capacitor/' . $tool, $this->fixture . '/capacitor/' . $tool);
        }

        return $this->runStep('release', 'Verify and package the release', [
            'ANDROID_HOME' => $this->fixture . '/sdk',
            'EXPECTED_CERT_SHA256' => $expected,
            'PATH' => $this->fixture . '/bin:' . getenv('PATH'),
            'VERSION' => '0.0.1',
        ]);
    }

    private function fixtureCommand(array $command): string
    {
        [$status, $output] = $this->runCommand($command, ['FIXTURE_PASSWORD' => 'throwaway-fixture']);
        $this->assertSame(0, $status, $output);

        return trim($output);
    }

    private function commitFixture(string $message): void
    {
        $this->fixtureCommand([
            'git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
            '-c', 'commit.gpgsign=false', 'commit', '-q', '--allow-empty', '-m', $message,
        ]);
    }

    private function workflow(string $file): array
    {
        $this->requireTools('ruby');
        [$status, $json] = $this->runCommand([
            'ruby', '-rjson', '-ryaml', '-e', 'puts JSON.generate(YAML.safe_load(File.read(ARGV.fetch(0))))',
            PROJECT_PATH . '/.github/workflows/' . $file,
        ], []);
        $this->assertSame(0, $status, $json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function requireTools(string ...$tools): void
    {
        foreach ($tools as $tool) {
            exec('command -v ' . escapeshellarg($tool), $output, $status);
            if ($status !== 0 && getenv('GITHUB_ACTIONS') !== 'true') {
                $this->markTestSkipped("Install $tool to run this Android release test.");
            }
            $this->assertSame(0, $status, "$tool is required in CI.");
        }
    }

    private function runStep(string $job, string $name, array $environment): array
    {
        $workflow = $this->workflow('android-release.yml');
        $steps = array_column($workflow['jobs'][$job]['steps'], 'run', 'name');
        $this->assertArrayHasKey($name, $steps);

        return $this->runCommand(['bash', '-c', $steps[$name]], $environment);
    }

    private function runCommand(array $command, array $environment): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->fixture,
            $environment + ['PATH' => getenv('PATH') ?: '/usr/bin:/bin']
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function write(string $name, string $contents, bool $executable = false): void
    {
        $path = $this->fixture . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $contents);
        if ($executable) {
            chmod($path, 0700);
        }
    }
}
