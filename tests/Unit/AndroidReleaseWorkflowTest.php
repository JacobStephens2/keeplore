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

    public function test_publish_depends_on_a_secret_free_main_ancestry_check(): void
    {
        $workflow = $this->workflow('android-release.yml');
        $this->assertMatchesRegularExpression('/^  release:\n    needs: authorize$/m', $workflow);
        $beforeRelease = strstr($workflow, "\n  release:", true);
        $this->assertStringNotContainsString('secrets.', $beforeRelease);
        $this->assertStringContainsString('fetch-depth: 0', $beforeRelease);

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
            [$status, $output] = $this->runStep('Require a commit on main', ['GITHUB_SHA' => $onMain]);
            $this->assertSame(0, $status, $output);
        }
        [$status, $output] = $this->runStep('Require a commit on main', ['GITHUB_SHA' => $offMainCommit]);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('Release commit must be on main', $output);
    }

    public function test_workflows_pin_actions_to_full_commits_with_version_comments(): void
    {
        foreach (['android-icons.yml', 'android-release.yml', 'keeplore-verification.yml'] as $file) {
            preg_match_all('/^\h*(?:-\h*)?uses:\h*(.+)$/m', $this->workflow($file), $matches);
            $actions = $matches[1];
            if ($file === 'keeplore-verification.yml') {
                $actions = array_filter($actions, static fn (string $ref): bool => str_starts_with($ref, 'shivammathur/setup-php@'));
            }
            $this->assertNotEmpty($actions, $file);
            foreach ($actions as $action) {
                $this->assertMatchesRegularExpression('~^[\w.-]+/[\w.-]+(?:/[\w.-]+)*@[a-f0-9]{40}\h+#\h+v?\d+\.\d+\.\d+$~', $action, $file);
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
        symlink(PROJECT_PATH . '/capacitor/VerifyBundleSigner.java', $this->fixture . '/capacitor/VerifyBundleSigner.java');

        return $this->runStep('Verify and package the release', [
            'ANDROID_HOME' => $this->fixture . '/sdk',
            'EXPECTED_CERT_SHA256' => $expected,
            'PATH' => $this->fixture . '/bin:/usr/bin:/bin',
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

    private function workflow(string $file): string
    {
        return file_get_contents(PROJECT_PATH . '/.github/workflows/' . $file);
    }

    private function runStep(string $name, array $environment): array
    {
        $workflow = $this->workflow('android-release.yml');
        $pattern = '/^      - name: ' . preg_quote($name, '/') . '\n'
            . '(?:^        [^\n]*\n)*?^        run: \|\n((?:^          [^\n]*\n|^\n)+)/m';
        $this->assertSame(1, preg_match($pattern, $workflow, $matches), "Missing shell step $name");
        $script = preg_replace('/^          /m', '', $matches[1]);

        return $this->runCommand(['bash', '-c', $script], $environment);
    }

    private function runCommand(array $command, array $environment): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->fixture,
            $environment + ['PATH' => '/usr/bin:/bin']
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
