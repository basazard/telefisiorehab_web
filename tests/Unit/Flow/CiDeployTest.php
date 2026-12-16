<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

// CI/CD: the GitHub Actions deploy workflow, the client script that sends a release over SSH, and the gate that is the
// only thing the deploy key may run on the server.

uses(TestCase::class);

const CI_SHA = '0123456789abcdef0123456789abcdef01234567';
const CI_OTHER_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

beforeEach(function () {
    // relative paths: bash on Windows (Git Bash) and Linux alike; every process runs in the app folder
    $this->dir = 'storage/framework/testing/ci-'.uniqid();
    File::ensureDirectoryExists(base_path($this->dir.'/app/scripts'));
    File::ensureDirectoryExists(base_path($this->dir.'/bin'));

    // a stand-in app folder whose deploy.sh only reports how it was called
    file_put_contents(base_path($this->dir.'/app/scripts/deploy.sh'), "echo \"DEPLOY \$1 \$2 \$(tar -xzf \"\$2\" -O RELEASE_COMMIT)\"\n");
    file_put_contents(base_path($this->dir.'/gate.conf'), "STAGING_DIR={$this->dir}/app\nPRODUCTION_DIR=\"{$this->dir}/nowhere\"\n");
});

afterEach(fn () => File::deleteDirectory(base_path($this->dir)));

function ciBash(): bool
{
    return Process::run(['bash', '--version'])->successful();
}

/** A release archive built from $commit, as bytes. */
function ciArchive(string $dir, string $commit): string
{
    $build = base_path("$dir/build");
    File::ensureDirectoryExists("$build/vendor");
    file_put_contents("$build/vendor/autoload.php", '<?php');
    file_put_contents("$build/RELEASE_COMMIT", $commit);
    $result = Process::path($build)->run(['tar', '-czf', '../release.tar.gz', 'vendor', 'RELEASE_COMMIT']);
    expect($result->successful())->toBeTrue($result->errorOutput());
    File::deleteDirectory($build);

    return file_get_contents(base_path("$dir/release.tar.gz"));
}

function gate(string $dir, string $command, string $input = '')
{
    return Process::path(base_path())->env(['SSH_ORIGINAL_COMMAND' => $command, 'CI_DEPLOY_GATE_CONFIG' => "$dir/gate.conf"])
        ->input($input)->run(['bash', 'scripts/ci-deploy-gate.sh']);
}

it('has CI scripts that bash can parse', function () {
    foreach (['scripts/ci-deploy-gate.sh', 'scripts/ci-deploy.sh', 'scripts/build-release.sh'] as $file) {
        $result = Process::run(['bash', '-n', base_path($file)]);
        expect($result->successful())->toBeTrue("$file: ".$result->errorOutput());
    }
})->skip(fn () => ! ciBash(), 'bash is not available');

// ---------------------------------------------------------------- the gate on the server

it('lets the gate save the archive and run deploy.sh for exactly that commit', function () {
    $result = gate($this->dir, 'deploy staging '.CI_SHA, ciArchive($this->dir, CI_SHA));

    expect($result->exitCode())->toBe(0, $result->errorOutput())
        ->and(trim($result->output()))->toBe('DEPLOY staging release-ci.tar.gz '.CI_SHA)
        ->and(file_exists(base_path($this->dir.'/app/release-ci.tar.gz')))->toBeTrue()
        ->and(file_get_contents(base_path($this->dir.'/app/storage/logs/deploy-ci.log')))->toContain('env=staging commit=0123456');
})->skip(fn () => ! ciBash(), 'bash is not available');

it('refuses every other command, and never runs deploy.sh then', function (string $command) {
    $result = gate($this->dir, $command, ciArchive($this->dir, CI_SHA));

    expect($result->exitCode())->toBe(2)
        ->and($result->errorOutput())->toContain('REFUSED')
        ->and($result->output())->not->toContain('DEPLOY');
})->with([
    'empty' => '',
    'a shell' => 'bash',
    'short commit' => 'deploy staging 0123456',
    'unknown environment' => 'deploy dev '.CI_SHA,
    'chained command' => 'deploy staging '.CI_SHA.'; rm -rf ~',
    'second line' => "deploy staging ".CI_SHA."\nrm -rf ~",
    'upper case hash' => 'deploy staging '.strtoupper(CI_SHA),
])->skip(fn () => ! ciBash(), 'bash is not available');

it('refuses an archive of another commit, an empty upload and an unconfigured folder', function () {
    expect(gate($this->dir, 'deploy staging '.CI_SHA, ciArchive($this->dir, CI_OTHER_SHA))->errorOutput())->toContain('was built from')
        ->and(file_exists(base_path($this->dir.'/app/release-ci.tar.gz')))->toBeFalse()
        ->and(file_exists(base_path($this->dir.'/app/release-ci.tar.gz.partial')))->toBeFalse()
        ->and(gate($this->dir, 'deploy staging '.CI_SHA)->errorOutput())->toContain('no archive received')
        ->and(gate($this->dir, 'deploy production '.CI_SHA, ciArchive($this->dir, CI_SHA))->errorOutput())->toContain('no app folder configured');

    unlink(base_path($this->dir.'/gate.conf'));
    expect(gate($this->dir, 'deploy staging '.CI_SHA, 'x')->errorOutput())->toContain('missing');
})->skip(fn () => ! ciBash(), 'bash is not available');

// ---------------------------------------------------------------- the client in GitHub Actions

function ciDeploy(string $dir, array $env, array $args)
{
    // a fake ssh that records its arguments, the key file it was given and what it received on standard input
    file_put_contents(base_path("$dir/bin/ssh"), implode("\n", [
        '#!/usr/bin/env bash',
        'printf "%s\n" "$@" > "'.$dir.'/ssh-args"',
        'cat > "'.$dir.'/ssh-stdin"',
        'echo "$2" > "'.$dir.'/ssh-keyfile"; cp "$2" "'.$dir.'/ssh-keycopy"',
    ])."\n");
    chmod(base_path("$dir/bin/ssh"), 0755);

    return Process::path(base_path())->env($env)
        ->run(['bash', '-c', 'PATH="$PWD/'.$dir.'/bin:$PATH" bash scripts/ci-deploy.sh "$@"', 'ci', ...$args]);
}

it('sends the archive over ssh with a pinned host key and removes the key file', function () {
    $archive = ciArchive($this->dir, CI_SHA);
    $env = ['DEPLOY_SSH_KEY' => "-----BEGIN OPENSSH PRIVATE KEY-----\nGEHEIM\n-----END OPENSSH PRIVATE KEY-----",
        'DEPLOY_KNOWN_HOSTS' => '[203.0.113.10]:65002 ssh-ed25519 AAAAhost', 'DEPLOY_HOST' => '203.0.113.10',
        'DEPLOY_PORT' => '65002', 'DEPLOY_USER' => 'u000000000'];

    $result = ciDeploy($this->dir, $env, ['staging', CI_SHA, $this->dir.'/release.tar.gz']);

    expect($result->exitCode())->toBe(0, $result->errorOutput());
    $args = file(base_path($this->dir.'/ssh-args'), FILE_IGNORE_NEW_LINES);
    expect($args)->toContain('65002', 'StrictHostKeyChecking=yes', 'BatchMode=yes', 'u000000000@203.0.113.10', 'deploy staging '.CI_SHA)
        ->and(file_get_contents(base_path($this->dir.'/ssh-stdin')))->toBe($archive)
        ->and(file_get_contents(base_path($this->dir.'/ssh-keycopy')))->toContain('GEHEIM')
        ->and(str_contains($result->output().$result->errorOutput(), 'GEHEIM'))->toBeFalse()
        ->and(file_exists(base_path(trim(file_get_contents(base_path($this->dir.'/ssh-keyfile'))))))->toBeFalse();
})->skip(fn () => ! ciBash(), 'bash is not available');

it('stops before ssh when a secret is missing or the arguments are wrong', function (array $args, array $unset, string $message) {
    ciArchive($this->dir, CI_SHA);
    $env = ['DEPLOY_SSH_KEY' => 'k', 'DEPLOY_KNOWN_HOSTS' => 'h', 'DEPLOY_HOST' => 'h', 'DEPLOY_PORT' => '65002', 'DEPLOY_USER' => 'u'];
    foreach ($unset as $name) {
        $env[$name] = '';
    }
    $args = array_map(fn ($a) => str_replace('ARCHIVE', $this->dir.'/release.tar.gz', $a), $args);

    $result = ciDeploy($this->dir, $env, $args);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain($message)
        ->and(file_exists(base_path($this->dir.'/ssh-args')))->toBeFalse();
})->with([
    'no key' => [['staging', CI_SHA, 'ARCHIVE'], ['DEPLOY_SSH_KEY'], 'DEPLOY_SSH_KEY is not set'],
    'no host key' => [['staging', CI_SHA, 'ARCHIVE'], ['DEPLOY_KNOWN_HOSTS'], 'DEPLOY_KNOWN_HOSTS is not set'],
    'bad environment' => [['dev', CI_SHA, 'ARCHIVE'], [], 'usage'],
    'short commit' => [['staging', '0123456', 'ARCHIVE'], [], '40-character'],
    'no archive' => [['staging', CI_SHA, 'missing.tar.gz'], [], 'not found'],
])->skip(fn () => ! ciBash(), 'bash is not available');

// ---------------------------------------------------------------- the workflow

it('deploys only after green tests on main, staging first, production after approval', function () {
    $yml = file_get_contents(base_path('.github/workflows/deploy.yml'));

    expect($yml)->toContain("workflows: [tests]")
        ->toContain('types: [completed]')
        ->toContain('branches: [main]')
        ->toContain("vars.CD_ENABLED == 'true'")
        ->toContain("github.event.workflow_run.conclusion == 'success'")
        ->toContain('ref: ${{ github.event.workflow_run.head_sha }}')
        ->toContain('group: deploy-staging')
        ->toContain('group: deploy-production')
        ->toContain('needs: [build, staging]')
        ->toContain('name: production')
        ->toContain('bash scripts/ci-deploy.sh staging')
        ->toContain('bash scripts/ci-deploy.sh production')
        ->toContain('bash scripts/smoke.sh https://staging.telefisiorehab.com --noindex')
        ->toContain('bash scripts/smoke.sh https://telefisiorehab.com --noindex');

    // secrets only as environment variables of the deploy steps, never in a command line or printed
    foreach (preg_split('/\R/', $yml) as $line) {
        if (str_contains($line, 'secrets.')) {
            expect(preg_match('/^\s+DEPLOY_[A-Z_]+: \$\{\{ secrets\.DEPLOY_[A-Z_]+ \}\}$/', $line))->toBe(1, $line);
        }
    }
    expect($yml)->not->toContain('set -x')->not->toContain('pull_request_target');
});

it('builds the same archive contents as the PowerShell build script', function () {
    $sh = file_get_contents(base_path('scripts/build-release.sh'));
    $ps = file_get_contents(base_path('scripts/build-release.ps1'));

    expect($sh)->toContain('composer install --no-dev --optimize-autoloader')
        ->toContain('tar -czf "$OUT" vendor public/build RELEASE_COMMIT')
        ->toContain('git status --porcelain --untracked-files=no')
        ->and($ps)->toContain('tar -czf $Out vendor public/build RELEASE_COMMIT');
});
